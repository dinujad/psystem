<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Builds the cashbook from what is already recorded; nothing is typed twice.
 *
 * Money moves in exactly two places, and every movement is in only one of them:
 *  1. transaction_payments: sales, purchases, expenses, payroll and customer/supplier payments.
 *     A payment split over several invoices is one movement (the parent row).
 *     Payments "from advance" are skipped: that money was counted when the advance came in.
 *  2. account_transactions that do not belong to a payment: opening balances, deposits,
 *     transfers, and journal lines (loans, issued cheques, staff advances, manual entries).
 */
class CashBook
{
    public const BOOKS = [
        'daily' => 'Daily Cashbook',
        'sales' => 'Sales Cashbook',
        'petty' => 'Petty Cashbook',
        'expenses' => 'Expenses Cashbook',
        'advances' => 'Advance Cashbook',
    ];

    /** Kinds of movement shown in a book. The daily and petty books show every kind. */
    private const BOOK_KINDS = [
        'sales' => ['sale', 'customer', 'sale_return'],
        'expenses' => ['expense', 'salary', 'material', 'purchase', 'supplier', 'purchase_return'],
    ];

    private const JOURNAL_LABELS = [
        'loan_disbursement' => 'Loan received',
        'loan_repayment' => 'Loan repayment',
        'cheque_payment' => 'Cheque paid',
        'cheque_bank_charge' => 'Bank charge',
        'staff_advance' => 'Staff advance',
        'transfer_entry' => 'Transfer',
        'cash_difference' => 'Cash difference',
    ];

    /** +1 = money came in, -1 = money went out. */
    private const SIGN = "(CASE
        WHEN tp.transaction_id IS NULL THEN
            (CASE WHEN tp.payment_type = 'credit' THEN 1 WHEN tp.payment_type = 'debit' THEN -1
                  WHEN c.type = 'supplier' THEN -1 ELSE 1 END)
        WHEN t.type = 'opening_balance' THEN (CASE WHEN c.type = 'supplier' THEN -1 ELSE 1 END)
        WHEN t.type IN ('purchase', 'sell_return', 'expense', 'payroll') THEN -1
        ELSE 1 END) * (CASE WHEN tp.is_return = 1 THEN -1 ELSE 1 END)";

    private const PAYMENTS = "FROM transaction_payments tp
        LEFT JOIN transactions t ON t.id = tp.transaction_id
        LEFT JOIN contacts c ON c.id = COALESCE(tp.payment_for, t.contact_id)
        WHERE tp.business_id = ? AND tp.parent_id IS NULL
          AND (tp.method IS NULL OR tp.method <> 'advance')
          AND (tp.transaction_id IS NULL OR t.id IS NOT NULL)";

    private const ENTRIES = 'FROM account_transactions e
        JOIN accounts a ON a.id = e.account_id
        LEFT JOIN journal_entries j ON j.id = e.journal_entry_id
        WHERE a.business_id = ? AND e.deleted_at IS NULL AND e.transaction_payment_id IS NULL';

    private $businessId;

    public function __construct(int $businessId)
    {
        $this->businessId = $businessId;
    }

    /**
     * @param  array|null  $accountIds  null = every account and payments with no account; [0] = only those with no account
     * @return array rows, oldest first
     */
    public function rows(string $book, string $from, string $to, ?array $accountIds = null): array
    {
        $rows = array_merge($this->paymentRows($from, $to, $accountIds), $this->entryRows($from, $to, $accountIds));
        if (isset(self::BOOK_KINDS[$book])) {
            $rows = array_filter($rows, function ($row) use ($book) {
                return in_array($row->kind, self::BOOK_KINDS[$book], true);
            });
        }
        usort($rows, function ($a, $b) {
            return [$a->at, $a->order, $a->id] <=> [$b->at, $b->order, $b->id];
        });

        return array_values($rows);
    }

    /** Money in hand before this date. */
    public function opening(string $before, ?array $accountIds = null): float
    {
        [$where, $bind] = $this->accountFilter('tp.account_id', $accountIds);
        $payments = DB::select('SELECT SUM(tp.amount * '.self::SIGN.') AS total '.self::PAYMENTS
            .' AND COALESCE(tp.paid_on, tp.created_at) < ?'.$where, array_merge([$this->businessId, $before], $bind));

        [$where, $bind] = $this->accountFilter('e.account_id', $accountIds);
        $entries = DB::select("SELECT SUM(CASE WHEN e.type = 'credit' THEN e.amount ELSE -e.amount END) AS total "
            .self::ENTRIES.' AND e.operation_date < ?'.$where, array_merge([$this->businessId, $before], $bind));

        return round((float) $payments[0]->total + (float) $entries[0]->total, 2);
    }

    /** Balance of every account before this date: account id => balance. */
    public function balances(string $before): array
    {
        $result = [];
        $payments = DB::select('SELECT tp.account_id AS acc, SUM(tp.amount * '.self::SIGN.') AS total '.self::PAYMENTS
            .' AND tp.account_id IS NOT NULL AND COALESCE(tp.paid_on, tp.created_at) < ? GROUP BY tp.account_id', [$this->businessId, $before]);
        $entries = DB::select("SELECT e.account_id AS acc, SUM(CASE WHEN e.type = 'credit' THEN e.amount ELSE -e.amount END) AS total "
            .self::ENTRIES.' AND e.operation_date < ? GROUP BY e.account_id', [$this->businessId, $before]);
        foreach (array_merge($payments, $entries) as $row) {
            $result[$row->acc] = round(($result[$row->acc] ?? 0) + (float) $row->total, 2);
        }

        return $result;
    }

    /**
     * Money in and out per day and account: [date][account id, 0 = no account] => {in, out}.
     * Corrections made when a day was started or ended are not movements, so they are left out.
     */
    public function movements(string $from, string $to): array
    {
        if ($from > $to) {
            return [];
        }
        $sign = self::SIGN;
        $bind = [$this->businessId, $from, $this->dayAfter($to)];
        $payments = DB::select("SELECT DATE(COALESCE(tp.paid_on, tp.created_at)) AS moved_on, COALESCE(tp.account_id, 0) AS acc,
                SUM(CASE WHEN $sign > 0 THEN tp.amount ELSE 0 END) AS money_in, SUM(CASE WHEN $sign < 0 THEN tp.amount ELSE 0 END) AS money_out
            ".self::PAYMENTS.' AND COALESCE(tp.paid_on, tp.created_at) >= ? AND COALESCE(tp.paid_on, tp.created_at) < ?
            GROUP BY moved_on, acc', $bind);
        $entries = DB::select("SELECT DATE(e.operation_date) AS moved_on, e.account_id AS acc,
                SUM(CASE WHEN e.type = 'credit' THEN e.amount ELSE 0 END) AS money_in, SUM(CASE WHEN e.type = 'credit' THEN 0 ELSE e.amount END) AS money_out
            ".self::ENTRIES." AND e.operation_date >= ? AND e.operation_date < ?
              AND (j.transaction_type IS NULL OR j.transaction_type <> 'cash_difference')
            GROUP BY moved_on, acc", $bind);

        $result = [];
        foreach (array_merge($payments, $entries) as $row) {
            $sum = $result[$row->moved_on][$row->acc] ?? (object) ['in' => 0.0, 'out' => 0.0];
            $sum->in = round($sum->in + (float) $row->money_in, 2);
            $sum->out = round($sum->out + (float) $row->money_out, 2);
            $result[$row->moved_on][$row->acc] = $sum;
        }

        return $result;
    }

    /**
     * Purchases and expenses made in the period, paid or not. Information only: the money
     * itself is in rows() on the day it was paid, so nothing here is added to a balance.
     */
    public function bills(string $from, string $to): array
    {
        $bills = DB::select("SELECT t.id, t.type, t.sub_type, t.status, t.ref_no, t.transaction_date AS at, t.final_total AS total, t.additional_notes AS note,
                t.expense_category_id, t.expense_for, c.name AS contact_name, c.supplier_business_name,
                (SELECT MIN(ip.id) FROM inventory_purchases ip WHERE ip.transaction_id = t.id) AS raw_id
            FROM transactions t LEFT JOIN contacts c ON c.id = t.contact_id
            WHERE t.business_id = ? AND t.type IN ('purchase', 'expense') AND t.transaction_date >= ? AND t.transaction_date < ?
            ORDER BY t.transaction_date, t.id", [$this->businessId, $from, $this->dayAfter($to)]);

        $paid = [];
        foreach (array_chunk(array_column($bills, 'id'), 500) as $ids) {
            foreach (DB::select('SELECT tp.transaction_id, tp.amount, tp.method, tp.is_return, COALESCE(tp.account_id, p.account_id) AS acc
                FROM transaction_payments tp LEFT JOIN transaction_payments p ON p.id = tp.parent_id
                WHERE tp.amount <> 0 AND tp.transaction_id IN ('.$this->marks($ids).')', $ids) as $payment) {
                $paid[$payment->transaction_id][] = $payment;
            }
        }
        $accounts = $this->names('accounts', 'name', array_column(array_merge([], ...array_values($paid)), 'acc'));
        $categories = $this->names('expense_categories', 'name', array_column($bills, 'expense_category_id'));
        $staff = $this->staffNames(array_column($bills, 'expense_for'));

        foreach ($bills as $bill) {
            $bill->total = (float) $bill->total;
            $bill->paid = 0.0;
            $from = [];
            foreach ($paid[$bill->id] ?? [] as $payment) {
                $bill->paid += $payment->is_return ? -(float) $payment->amount : (float) $payment->amount;
                $from[] = $payment->method === 'advance' ? 'Advance' : ($accounts[$payment->acc] ?? 'No account');
            }
            $bill->paid = round($bill->paid, 2);
            $bill->due = round(max(0, $bill->total - $bill->paid), 2);
            $bill->from = implode(', ', array_unique($from));
            $bill->title = $bill->type === 'expense' ? ($categories[$bill->expense_category_id] ?? 'Expense')
                : ($bill->sub_type === 'raw_material' ? 'Raw material purchase' : 'Purchase');
            $bill->party = $bill->contact_name ?: $bill->supplier_business_name ?: ($staff[$bill->expense_for] ?? null);
        }

        return $bills;
    }

    private function paymentRows(string $from, string $to, ?array $accountIds): array
    {
        [$where, $bind] = $this->accountFilter('tp.account_id', $accountIds);
        $found = DB::select('SELECT tp.id, tp.transaction_id, tp.amount, tp.method, tp.note, tp.payment_ref_no, tp.cheque_number,
                tp.account_id, tp.is_return, tp.is_advance, COALESCE(tp.paid_on, tp.created_at) AS paid_at, '.self::SIGN." AS sign,
                t.type AS t_type, t.sub_type, t.invoice_no, t.ref_no, t.additional_notes, t.expense_category_id, t.expense_for,
                c.name AS contact_name, c.supplier_business_name, c.type AS contact_type
            ".self::PAYMENTS.' AND COALESCE(tp.paid_on, tp.created_at) >= ? AND COALESCE(tp.paid_on, tp.created_at) < ?'.$where,
            array_merge([$this->businessId, $from, $this->dayAfter($to)], $bind));

        $accounts = $this->names('accounts', 'name', array_column($found, 'account_id'));
        $categories = $this->names('expense_categories', 'name', array_column($found, 'expense_category_id'));
        $staff = $this->staffNames(array_column($found, 'expense_for'));
        $split = $this->splitInvoices(array_column(array_filter($found, function ($p) {
            return ! $p->transaction_id;
        }), 'id'));

        $rows = [];
        foreach ($found as $p) {
            $kind = $this->paymentKind($p);
            $category = [
                'salary' => 'Salaries', 'material' => 'Raw materials', 'purchase' => 'Goods purchases',
                'supplier' => 'Supplier payments', 'purchase_return' => 'Purchase returns',
            ][$kind] ?? null;
            if ($kind === 'expense') {
                $category = $categories[$p->expense_category_id] ?? 'No category';
            }
            $party = $p->contact_name ?: $p->supplier_business_name;
            if (! $party && $p->expense_for) {
                $party = $staff[$p->expense_for] ?? null;
            }
            $out = $p->sign < 0;

            $rows[] = $this->row([
                'id' => (int) $p->id,
                'source' => 'payment',
                'at' => $p->paid_at,
                'order' => 1,
                'kind' => $kind,
                'title' => $this->paymentTitle($kind, $p, $out, $category),
                'party' => $party,
                'ref' => $p->transaction_id ? ($p->invoice_no ?: $p->ref_no) : implode(', ', $split[$p->id] ?? []),
                'note' => $p->note ?: ($kind === 'expense' ? $p->additional_notes : null),
                'category' => $category,
                'method' => $p->method,
                'cheque' => $p->cheque_number,
                'account' => $accounts[$p->account_id] ?? null,
                'account_id' => (int) $p->account_id,
                'sale_id' => in_array($p->t_type, ['sell', 'sales_order'], true) ? (int) $p->transaction_id : null,
                'in' => $out ? 0.0 : (float) $p->amount,
                'out' => $out ? (float) $p->amount : 0.0,
            ]);
        }

        return $rows;
    }

    private function paymentKind(object $p): string
    {
        switch ($p->t_type) {
            case null:
            case 'opening_balance':
                if ($p->contact_type === 'supplier' || ($p->contact_type === 'both' && $p->sign < 0)) {
                    return 'supplier';
                }

                return 'customer';
            case 'sell_return': return 'sale_return';
            case 'purchase': return $p->sub_type === 'raw_material' ? 'material' : 'purchase';
            case 'purchase_return': return 'purchase_return';
            case 'expense':
            case 'expense_refund': return 'expense';
            case 'payroll': return 'salary';
            default: return 'sale';
        }
    }

    private function paymentTitle(string $kind, object $p, bool $out, ?string $category): string
    {
        switch ($kind) {
            case 'sale': return $out ? 'Change given back' : 'Sale payment';
            case 'customer': return $out ? 'Refund to customer' : 'Customer payment';
            case 'supplier': return $out ? 'Supplier payment' : 'Refund from supplier';
            case 'sale_return': return 'Sale return refund';
            case 'expense': return $out ? $category : 'Refund: '.$category;
            case 'salary': return 'Salary';
            case 'material': return 'Raw material purchase';
            case 'purchase_return': return 'Purchase return refund';
            default: return 'Purchase';
        }
    }

    private function entryRows(string $from, string $to, ?array $accountIds): array
    {
        [$where, $bind] = $this->accountFilter('e.account_id', $accountIds);
        $found = DB::select('SELECT e.id, e.type, e.sub_type, e.amount, e.note, e.operation_date, e.transfer_transaction_id, a.name AS account_name,
                j.transaction_number, j.transaction_type, j.reference, j.notes AS journal_notes, o.name AS other_account
            '.str_replace('WHERE a.business_id', 'LEFT JOIN account_transactions oe ON oe.id = e.transfer_transaction_id
            LEFT JOIN accounts o ON o.id = oe.account_id WHERE a.business_id', self::ENTRIES)
            .' AND e.operation_date >= ? AND e.operation_date < ?'.$where,
            array_merge([$this->businessId, $from, $this->dayAfter($to)], $bind));

        // With every account in view, money moved between two of them is neither in nor out.
        $net = [];
        foreach ($found as $e) {
            $group = $this->transferGroup($e);
            $net[$group] = ($net[$group] ?? 0) + ($e->type === 'credit' ? 1 : -1) * (float) $e->amount;
        }

        $rows = [];
        foreach ($found as $e) {
            if ($accountIds === null && abs($net[$this->transferGroup($e)]) < 0.005) {
                continue;
            }
            $in = $e->type === 'credit';
            if ($e->transaction_number) {
                $title = self::JOURNAL_LABELS[$e->transaction_type] ?? 'Journal entry';
            } elseif ($e->sub_type === 'opening_balance') {
                $title = 'Opening balance';
            } elseif ($e->other_account) {
                $title = $in ? 'Transfer from '.$e->other_account : 'Transfer to '.$e->other_account;
            } else {
                $title = $e->sub_type === 'deposit' ? 'Deposit' : 'Account entry';
            }

            $rows[] = $this->row([
                'id' => (int) $e->id,
                'source' => 'entry',
                'at' => $e->operation_date,
                'order' => $e->sub_type === 'opening_balance' ? 0 : 2,
                'kind' => $e->transaction_type === 'staff_advance' ? 'staff_advance' : 'other',
                'title' => $title,
                'ref' => $e->reference,
                'note' => $e->transaction_number ? $e->journal_notes : strip_tags((string) $e->note),
                'account' => $e->account_name,
                'in' => $in ? (float) $e->amount : 0.0,
                'out' => $in ? 0.0 : (float) $e->amount,
            ]);
        }

        return $rows;
    }

    /** Both sides of one transfer share this key; anything else is on its own. */
    private function transferGroup(object $e): string
    {
        if ($e->transaction_number) {
            return 'j'.$e->transaction_number;
        }

        return $e->transfer_transaction_id
            ? 't'.min($e->id, $e->transfer_transaction_id)
            : 'e'.$e->id;
    }

    /**
     * Advances received and given in the period.
     *
     *  Customer: a part payment taken for an invoice before the work is finished (see saleStages),
     *            or money paid that is not used on any invoice yet.
     *  Supplier: money paid for goods that are still on order, or not used on any purchase.
     *  Staff:    staff_advances.
     */
    public function advances(string $from, string $to): array
    {
        $until = $this->dayAfter($to);
        $paid = DB::select("SELECT tp.id, tp.transaction_id, tp.amount, tp.method, tp.note, tp.account_id, t.type AS t_type,
                COALESCE(tp.paid_on, tp.created_at) AS paid_at, t.invoice_no, t.ref_no, t.final_total, c.name, c.supplier_business_name, c.mobile
            FROM transaction_payments tp
            JOIN transactions t ON t.id = tp.transaction_id
            LEFT JOIN contacts c ON c.id = t.contact_id
            WHERE tp.business_id = ? AND (tp.method IS NULL OR tp.method <> 'advance') AND COALESCE(tp.is_return, 0) = 0
              AND (t.type IN ('sell', 'sales_order') OR (t.type = 'purchase' AND t.status = 'ordered'))
              AND COALESCE(tp.paid_on, tp.created_at) >= ? AND COALESCE(tp.paid_on, tp.created_at) < ?",
            [$this->businessId, $from, $until]);

        // Customer / supplier payments, less the part already used on invoices.
        $loose = DB::select('SELECT tp.id, tp.amount, tp.method, tp.note, tp.account_id, tp.is_advance, c.type AS contact_type,
                COALESCE(tp.paid_on, tp.created_at) AS paid_at, c.name, c.supplier_business_name, '.self::SIGN.' AS sign,
                (SELECT SUM(k.amount) FROM transaction_payments k WHERE k.parent_id = tp.id) AS used
            '.self::PAYMENTS.' AND tp.transaction_id IS NULL
              AND COALESCE(tp.paid_on, tp.created_at) >= ? AND COALESCE(tp.paid_on, tp.created_at) < ?',
            [$this->businessId, $from, $until]);

        $staff = DB::select('SELECT * FROM staff_advances WHERE business_id = ? AND date >= ? AND date < ?',
            [$this->businessId, $from, $until]);

        $sales = $this->saleStages(array_column(array_filter($paid, function ($p) {
            return $p->t_type !== 'purchase';
        }), 'transaction_id'));
        $accounts = $this->names('accounts', 'name',
            array_merge(array_column($paid, 'account_id'), array_column($loose, 'account_id'), array_column($staff, 'account_id')));
        $people = $this->staffNames(array_column($staff, 'user_id'));

        $rows = [];
        foreach ($paid as $p) {
            $supplier = $p->t_type === 'purchase';
            if (! $supplier && ($sales['stage'][$p->id] ?? null) !== 'advance') {
                continue;
            }
            $total = round((float) $p->final_total, 2);
            $rows[] = $this->row([
                'id' => (int) $p->id, 'source' => 'payment', 'at' => $p->paid_at,
                'kind' => $supplier ? 'supplier' : 'customer',
                'title' => $supplier ? 'Advance for goods on order' : 'Customer advance',
                'party' => $p->name ?: $p->supplier_business_name,
                'ref' => $p->invoice_no ?: $p->ref_no,
                'note' => $p->note,
                'method' => $p->method, 'account' => $accounts[$p->account_id] ?? null,
                'sale_id' => $supplier ? null : (int) $p->transaction_id,
                'phone' => $p->mobile,
                'total' => $total,
                'due' => $supplier ? null : max(0, round($total - ($sales['paid'][$p->transaction_id] ?? 0), 2)),
                'in' => $supplier ? 0.0 : (float) $p->amount,
                'out' => $supplier ? (float) $p->amount : 0.0,
            ]);
        }

        foreach ($loose as $p) {
            $left = round((float) $p->amount - (float) $p->used, 2);
            if ($left <= 0) {
                continue;
            }
            $in = $p->sign > 0;
            $supplier = $p->contact_type === 'supplier' || ($p->contact_type === 'both' && ! $in);
            $rows[] = $this->row([
                'id' => (int) $p->id, 'source' => 'payment', 'at' => $p->paid_at,
                'kind' => $supplier ? 'supplier' : 'customer',
                'title' => $in === $supplier ? 'Advance returned' : ($supplier ? 'Supplier advance' : 'Customer advance'),
                'party' => $p->name ?: $p->supplier_business_name,
                'note' => $p->note ?: 'Not for an invoice',
                'method' => $p->method, 'account' => $accounts[$p->account_id] ?? null,
                'in' => $in ? $left : 0.0, 'out' => $in ? 0.0 : $left,
            ]);
        }

        foreach ($staff as $s) {
            $titles = ['given' => 'Staff advance', 'returned' => 'Advance returned', 'salary' => 'Taken from salary'];
            $rows[] = $this->row([
                'id' => (int) $s->id, 'source' => 'staff', 'at' => $s->date, 'order' => 2,
                'kind' => 'staff',
                'title' => $titles[$s->type] ?? $s->type,
                'party' => $people[$s->user_id] ?? null,
                'note' => $s->type === 'salary' ? trim('Rs. '.number_format((float) $s->amount, 2).' '.$s->note) : $s->note,
                'account' => $accounts[$s->account_id] ?? null,
                'in' => $s->type === 'returned' ? (float) $s->amount : 0.0,
                'out' => $s->type === 'given' ? (float) $s->amount : 0.0,
            ]);
        }

        usort($rows, function ($a, $b) {
            return [$a->at, $a->order, $a->id] <=> [$b->at, $b->order, $b->id];
        });

        return $rows;
    }

    /**
     * What each payment of these invoices was: advance, part, balance or full.
     *
     * A payment that leaves something to pay is an advance when it is the first one, or when the
     * production job linked to the invoice was not finished yet. Later ones are part payments.
     *
     * @return array ['stage' => [payment id => stage], 'paid' => [sale id => total paid]]
     */
    public function saleStages(array $saleIds): array
    {
        $result = ['stage' => [], 'paid' => []];
        $saleIds = $this->ids($saleIds);
        if (! $saleIds) {
            return $result;
        }

        $in = $this->marks($saleIds);
        $doneOn = [];
        foreach (DB::select("SELECT COALESCE(j.sale_id, m.sale_id) AS sale_id, j.current_stage, j.updated_at,
                (SELECT MAX(s.completed_at) FROM production_job_stages s WHERE s.job_id = j.id) AS completed_at
            FROM production_jobs j LEFT JOIN production_jobs m ON m.id = j.parent_job_id
            WHERE COALESCE(j.sale_id, m.sale_id) IN ($in) AND j.status <> 'cancelled'", $saleIds) as $job) {
            // Several jobs for one invoice: finished when the last one is.
            $date = $job->current_stage === 'completed' ? ($job->completed_at ?: $job->updated_at) : '9999-12-31';
            $doneOn[$job->sale_id] = max($doneOn[$job->sale_id] ?? '', $date);
        }

        $payments = DB::select("SELECT tp.id, tp.transaction_id, tp.amount, tp.is_return, t.final_total,
                COALESCE(tp.paid_on, tp.created_at) AS paid_at
            FROM transaction_payments tp JOIN transactions t ON t.id = tp.transaction_id
            WHERE tp.transaction_id IN ($in) ORDER BY paid_at, tp.id", $saleIds);

        foreach ($payments as $p) {
            $sale = $p->transaction_id;
            $first = ! isset($result['paid'][$sale]);
            $result['paid'][$sale] = ($result['paid'][$sale] ?? 0) + ($p->is_return ? -1 : 1) * (float) $p->amount;
            if ($p->is_return) {
                continue;
            }
            if ($result['paid'][$sale] >= (float) $p->final_total - 0.005) {
                $result['stage'][$p->id] = $first ? 'full' : 'balance';
            } else {
                $result['stage'][$p->id] = $first || $p->paid_at < ($doneOn[$sale] ?? '') ? 'advance' : 'part';
            }
        }

        return $result;
    }

    /** Staff who still owe an advance. */
    public function staffBalances(): array
    {
        $rows = DB::select("SELECT user_id,
                SUM(CASE WHEN type = 'given' THEN amount ELSE 0 END) AS given,
                SUM(CASE WHEN type = 'returned' THEN amount ELSE 0 END) AS returned,
                SUM(CASE WHEN type = 'salary' THEN amount ELSE 0 END) AS salary
            FROM staff_advances WHERE business_id = ? GROUP BY user_id", [$this->businessId]);
        $names = $this->staffNames(array_column($rows, 'user_id'));

        $result = [];
        foreach ($rows as $row) {
            $row->owes = round((float) $row->given - (float) $row->returned - (float) $row->salary, 2);
            $row->name = $names[$row->user_id] ?? 'Staff '.$row->user_id;
            if ($row->owes > 0) {
                $result[] = $row;
            }
        }

        return $result;
    }

    /** Rows grouped by day with totals; the balance runs on from the opening balance. */
    public static function byDay(array $rows, ?float $opening): array
    {
        $days = [];
        $balance = $opening;
        foreach ($rows as $row) {
            $date = substr($row->at, 0, 10);
            if (! isset($days[$date])) {
                $days[$date] = (object) ['date' => $date, 'rows' => [], 'in' => 0.0, 'out' => 0.0, 'balance' => null];
            }
            if ($balance !== null) {
                $balance = round($balance + $row->in - $row->out, 2);
            }
            $row->balance = $balance;
            $days[$date]->rows[] = $row;
            $days[$date]->in = round($days[$date]->in + $row->in, 2);
            $days[$date]->out = round($days[$date]->out + $row->out, 2);
            $days[$date]->balance = $balance;
        }

        return array_values($days);
    }

    /** Dates for day / week (Monday to Sunday) / month / range, and the dates to step back and forward to. */
    public static function period(string $type, ?string $date, ?string $from, ?string $to): array
    {
        $day = self::parse($date) ?: new \DateTimeImmutable('today');

        if ($type === 'range') {
            $start = self::parse($from) ?: $day;
            $end = self::parse($to) ?: $day;
            if ($end < $start) {
                [$start, $end] = [$end, $start];
            }

            return ['type' => 'range', 'from' => $start->format('Y-m-d'), 'to' => $end->format('Y-m-d'),
                'label' => $start->format('d M Y').' to '.$end->format('d M Y'), 'prev' => null, 'next' => null];
        }
        if ($type === 'week') {
            $start = $day->modify('-'.($day->format('N') - 1).' days');
            $end = $start->modify('+6 days');

            return ['type' => 'week', 'from' => $start->format('Y-m-d'), 'to' => $end->format('Y-m-d'),
                'label' => $start->format('d M').' to '.$end->format('d M Y'),
                'prev' => $start->modify('-7 days')->format('Y-m-d'), 'next' => $start->modify('+7 days')->format('Y-m-d')];
        }
        if ($type === 'month') {
            $start = $day->modify('first day of this month');

            return ['type' => 'month', 'from' => $start->format('Y-m-d'), 'to' => $start->format('Y-m-t'),
                'label' => $start->format('F Y'),
                'prev' => $start->modify('-1 month')->format('Y-m-d'), 'next' => $start->modify('+1 month')->format('Y-m-d')];
        }

        return ['type' => 'day', 'from' => $day->format('Y-m-d'), 'to' => $day->format('Y-m-d'),
            'label' => $day->format('l, d F Y'),
            'prev' => $day->modify('-1 day')->format('Y-m-d'), 'next' => $day->modify('+1 day')->format('Y-m-d')];
    }

    private static function parse(?string $date): ?\DateTimeImmutable
    {
        $parsed = $date ? \DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;

        return $parsed && $parsed->format('Y-m-d') === $date ? $parsed : null;
    }

    /** Invoice numbers a customer / supplier payment was used on: payment id => [numbers]. */
    private function splitInvoices(array $paymentIds): array
    {
        $paymentIds = $this->ids($paymentIds);
        if (! $paymentIds) {
            return [];
        }
        $result = [];
        foreach (DB::select('SELECT tp.parent_id, t.invoice_no, t.ref_no FROM transaction_payments tp
            JOIN transactions t ON t.id = tp.transaction_id WHERE tp.parent_id IN ('.$this->marks($paymentIds).')', $paymentIds) as $row) {
            if ($row->invoice_no || $row->ref_no) {
                $result[$row->parent_id][] = $row->invoice_no ?: $row->ref_no;
            }
        }

        return $result;
    }

    private function names(string $table, string $column, array $ids): array
    {
        $ids = $this->ids($ids);
        if (! $ids) {
            return [];
        }
        $rows = DB::select("SELECT id, $column AS name FROM $table WHERE id IN (".$this->marks($ids).')', $ids);

        return array_column($rows, 'name', 'id');
    }

    public function staffNames(array $ids): array
    {
        $ids = $this->ids($ids);
        if (! $ids) {
            return [];
        }
        $names = [];
        foreach (DB::select('SELECT id, surname, first_name, last_name FROM users WHERE id IN ('.$this->marks($ids).')', $ids) as $user) {
            $names[$user->id] = trim(preg_replace('/\s+/', ' ', $user->surname.' '.$user->first_name.' '.$user->last_name));
        }

        return $names;
    }

    private function accountFilter(string $column, ?array $accountIds): array
    {
        if ($accountIds === null) {
            return ['', []];
        }
        if (! $accountIds) {
            return [' AND 1 = 0', []];
        }

        // Account 0 stands for "no account chosen".
        return [' AND COALESCE('.$column.', 0) IN ('.$this->marks($accountIds).')', array_values($accountIds)];
    }

    private function ids(array $ids): array
    {
        return array_values(array_unique(array_map('intval', array_filter($ids))));
    }

    private function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    private function dayAfter(string $date): string
    {
        return date('Y-m-d', strtotime($date.' +1 day'));
    }

    private function row(array $values): object
    {
        return (object) ($values + [
            'order' => 1, 'title' => '', 'party' => null, 'ref' => null, 'note' => null, 'category' => null,
            'method' => null, 'cheque' => null, 'account' => null, 'account_id' => null, 'sale_id' => null, 'stage' => null,
            'total' => null, 'due' => null, 'balance' => null, 'phone' => null,
        ]);
    }
}
