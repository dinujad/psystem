<?php

namespace Modules\Accounting\Services\Posting;

use App\Account;
use App\Transaction;
use App\TransactionPayment;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\ChartOfAccount;
use Modules\Accounting\Entities\JournalEntry;
use Modules\Accounting\Entities\PaymentDetail;
use Modules\Accounting\Services\AccountProvisioner;
use Modules\Accounting\Services\JournalPoster;
use Modules\Accounting\Utils\TransactionAccountMap;

/**
 * Posts sales, purchases, expenses (and their returns and payments) to the
 * journal as balanced double entries. Posting is idempotent: syncing a
 * transaction again deletes its earlier lines and posts the current figures,
 * so edits, status changes and deletions are always reflected.
 *
 *  Sale             Dr Accounts Receivable      Cr <sales account>
 *  Sale return      Dr <sales account>          Cr Accounts Receivable
 *  Purchase         Dr <purchase account>       Cr Accounts Payable
 *  Purchase return  Dr Accounts Payable         Cr <purchase account>
 *  Expense          Dr <expense account>        Cr Accounts Payable
 *  Expense refund   Dr Accounts Payable         Cr <expense account>
 *
 *  Customer payment Dr Cash/Bank                Cr Accounts Receivable
 *  Supplier/expense payment  Dr Accounts Payable  Cr Cash/Bank
 *  (refunds and "change returned" lines go the other way)
 *
 * A category is posted only after its account is chosen on the Accounting →
 * Transactions screens. Purchase orders are never posted (no money moves).
 */
class AutoPostingService
{
    public const TAG_MAIN = 'main';
    public const TAG_COUNTER = 'counter';
    public const TAG_CASH = 'cash';

    /** type => [category, journal transaction_type, main side ('debit'|'credit')] */
    public const TYPES = [
        'sell' => ['sale', 'auto_sale', 'credit'],
        'sell_return' => ['sale', 'auto_sale_return', 'debit'],
        'purchase' => ['purchase', 'auto_purchase', 'debit'],
        'purchase_return' => ['purchase', 'auto_purchase_return', 'credit'],
        'expense' => ['expense', 'auto_expense', 'debit'],
        'expense_refund' => ['expense', 'auto_expense_refund', 'credit'],
    ];

    /** Payment direction: parent types where money comes IN to the business. */
    private const MONEY_IN_TYPES = ['sell', 'purchase_return', 'expense_refund'];

    private const SKIP_STATUSES = ['draft', 'quotation', 'proforma', 'ordered', 'pending'];

    private $poster;
    private $accounts;
    private $map;

    public function __construct(JournalPoster $poster, AccountProvisioner $accounts, TransactionAccountMap $map)
    {
        $this->poster = $poster;
        $this->accounts = $accounts;
        $this->map = $map;
    }

    public static function handles(?string $type): bool
    {
        return isset(self::TYPES[$type]);
    }

    public static function transactionKey(int $transactionId): string
    {
        return 'txn:'.$transactionId;
    }

    public static function paymentKey(int $paymentId, int $transactionId): string
    {
        return 'pay:'.$paymentId.':txn:'.$transactionId;
    }

    /**
     * Re-post one transaction (and its payments) from its current state.
     *
     * @param  int|null  $overrideAccountId  post to this account instead of the category default
     */
    public function syncTransaction(int $transactionId, ?int $overrideAccountId = null): void
    {
        DB::transaction(function () use ($transactionId, $overrideAccountId) {
            $transaction = Transaction::find($transactionId);

            // Keep an account chosen for this one transaction (manual MAP) across re-syncs.
            $override = $overrideAccountId ?: $this->previousMainAccount($transactionId, $transaction);

            $this->removeTransactionLines($transactionId, $transaction);

            if (! $transaction || ! $this->isPostable($transaction)) {
                $this->removePaymentLinesForTransaction($transactionId);
                $this->setJournalLink($transactionId, null);

                return;
            }

            [$category, $journalType, $mainSide] = self::TYPES[$transaction->type];
            $default = $this->map->defaultFor((int) $transaction->business_id, $category);
            $mainAccountId = $override ?: ($default['chart_of_account_id'] ?? null);

            if (empty($mainAccountId) || ! $this->accountBelongs((int) $mainAccountId, (int) $transaction->business_id)) {
                $this->removePaymentLinesForTransaction($transactionId);
                $this->setJournalLink($transactionId, null);

                return;
            }

            $currencyId = $this->currencyId((int) $transaction->business_id);
            $counter = $this->counterAccount($category, (int) $transaction->business_id, $currencyId);
            $amount = round((float) $transaction->final_total, 4);
            $counterSide = $mainSide === 'debit' ? 'credit' : 'debit';

            $txnNo = $this->poster->post([
                'location_id' => $this->locationId($transaction),
                'currency_id' => $currencyId,
                'date' => $this->date($transaction->transaction_date),
                'transaction_type' => $journalType,
                'transaction_sub_type' => self::transactionKey($transactionId),
                'reference' => $transaction->invoice_no ?: $transaction->ref_no,
                'notes' => $this->describe($transaction),
                'created_by' => $transaction->created_by,
            ], [
                ['account_id' => (int) $mainAccountId, $mainSide => $amount, 'tag' => self::TAG_MAIN],
                ['account_id' => $counter->id, $counterSide => $amount, 'tag' => self::TAG_COUNTER],
            ]);

            $mainLineId = JournalEntry::where('transaction_number', $txnNo)->where('name', self::TAG_MAIN)->value('id');
            $this->setJournalLink($transactionId, $mainLineId);

            foreach (TransactionPayment::where('transaction_id', $transactionId)->pluck('id') as $paymentId) {
                $this->syncPaymentFor((int) $paymentId, $transaction);
            }
        });
    }

    public function syncPayment(int $paymentId): void
    {
        DB::transaction(function () use ($paymentId) {
            $payment = TransactionPayment::find($paymentId);
            if (! $payment) {
                $this->removePaymentLines($paymentId);

                return;
            }

            $transaction = ! empty($payment->transaction_id) ? Transaction::find($payment->transaction_id) : null;
            if (! $transaction) {
                $this->removePaymentLines($paymentId);

                return;
            }

            $this->syncPaymentFor($paymentId, $transaction);
        });
    }

    /** Remove every automatic line of a transaction and its payments. */
    public function removeTransaction(int $transactionId): void
    {
        DB::transaction(function () use ($transactionId) {
            $this->removeTransactionLines($transactionId, Transaction::find($transactionId));
            $this->removePaymentLinesForTransaction($transactionId);
            $this->setJournalLink($transactionId, null);
        });
    }

    /** Transactions of a category, for bulk (re)posting. */
    public function typesForCategory(string $category): array
    {
        return array_keys(array_filter(self::TYPES, function ($def) use ($category) {
            return $def[0] === $category;
        }));
    }

    private function syncPaymentFor(int $paymentId, Transaction $transaction): void
    {
        $this->removePaymentLines($paymentId);

        $payment = TransactionPayment::find($paymentId);
        if (! $payment || empty($transaction->journal_entry_id) || ! $this->isPostable($transaction)) {
            return;
        }
        // Only follow invoices that are actually posted by this engine.
        if (! JournalEntry::where('transaction_sub_type', self::transactionKey($transaction->id))->exists()) {
            return;
        }

        $amount = round((float) $payment->amount, 4);
        if ($amount <= 0) {
            return;
        }

        [$category] = self::TYPES[$transaction->type];
        $businessId = (int) $transaction->business_id;
        $currencyId = $this->currencyId($businessId);
        $counter = $this->counterAccount($category, $businessId, $currencyId);
        $cash = $this->cashAccount($businessId, $currencyId, $payment->account_id);

        $moneyIn = in_array($transaction->type, self::MONEY_IN_TYPES, true);
        if (! empty($payment->is_return)) {
            $moneyIn = ! $moneyIn;
        }

        $this->poster->post([
            'location_id' => $this->locationId($transaction),
            'currency_id' => $currencyId,
            'date' => $this->date($payment->paid_on ?: $transaction->transaction_date),
            'transaction_type' => 'auto_payment',
            'transaction_sub_type' => self::paymentKey($paymentId, (int) $transaction->id),
            'reference' => $payment->payment_ref_no ?: ($transaction->invoice_no ?: $transaction->ref_no),
            'notes' => ($moneyIn ? 'Payment received' : 'Payment made').' — '.$this->describe($transaction),
            'created_by' => $payment->created_by ?: $transaction->created_by,
        ], [
            ['account_id' => $cash->id, ($moneyIn ? 'debit' : 'credit') => $amount, 'tag' => self::TAG_CASH],
            ['account_id' => $counter->id, ($moneyIn ? 'credit' : 'debit') => $amount, 'tag' => self::TAG_COUNTER],
        ]);
    }

    private function isPostable(Transaction $transaction): bool
    {
        if (! self::handles($transaction->type)) {
            return false;
        }
        if ((float) $transaction->final_total <= 0) {
            return false;
        }
        if (in_array($transaction->status, self::SKIP_STATUSES, true)) {
            return false;
        }
        if (in_array($transaction->sub_status, ['quotation', 'proforma'], true)) {
            return false;
        }
        if ($transaction->type === 'sell' && $transaction->status !== 'final') {
            return false;
        }

        return true;
    }

    private function previousMainAccount(int $transactionId, ?Transaction $transaction): ?int
    {
        $current = JournalEntry::where('transaction_sub_type', self::transactionKey($transactionId))
            ->where('name', self::TAG_MAIN)
            ->value('chart_of_account_id');
        if ($current) {
            return (int) $current;
        }

        // Legacy one-sided posting made before this engine existed.
        if ($transaction && ! empty($transaction->journal_entry_id)) {
            $legacy = JournalEntry::where('id', $transaction->journal_entry_id)
                ->where('transaction_type', 'like', 'map\_%')
                ->value('chart_of_account_id');
            if ($legacy) {
                return (int) $legacy;
            }
        }

        return null;
    }

    private function removeTransactionLines(int $transactionId, ?Transaction $transaction): void
    {
        $this->deleteLines(JournalEntry::where('transaction_sub_type', self::transactionKey($transactionId)));

        if ($transaction && ! empty($transaction->journal_entry_id)) {
            $legacy = JournalEntry::where('id', $transaction->journal_entry_id)
                ->where('transaction_type', 'like', 'map\_%')
                ->first();
            if ($legacy) {
                $this->deleteLines(JournalEntry::where('transaction_number', $legacy->transaction_number));
            }
        }
    }

    private function removePaymentLines(int $paymentId): void
    {
        $this->deleteLines(JournalEntry::where('transaction_sub_type', 'like', 'pay:'.$paymentId.':txn:%'));
    }

    private function removePaymentLinesForTransaction(int $transactionId): void
    {
        $this->deleteLines(JournalEntry::where('transaction_sub_type', 'like', 'pay:%:txn:'.$transactionId));
    }

    private function deleteLines($query): void
    {
        $lines = $query->get(['id', 'payment_detail_id']);
        if ($lines->isEmpty()) {
            return;
        }

        JournalEntry::whereIn('id', $lines->pluck('id'))->delete();

        $details = $lines->pluck('payment_detail_id')->filter()->unique();
        if ($details->isNotEmpty()) {
            PaymentDetail::whereIn('id', $details)->delete();
        }
    }

    /** Written with the query builder so it does not fire model events (no re-queue loop). */
    private function setJournalLink(int $transactionId, $journalEntryId): void
    {
        DB::table('transactions')->where('id', $transactionId)->update(['journal_entry_id' => $journalEntryId]);
    }

    private function counterAccount(string $category, int $businessId, int $currencyId): ChartOfAccount
    {
        return $this->accounts->system(
            $businessId,
            $currencyId,
            $category === 'sale' ? AccountProvisioner::ACCOUNTS_RECEIVABLE : AccountProvisioner::ACCOUNTS_PAYABLE
        );
    }

    /**
     * Chart account for the payment's Payment Account: the chart account linked to
     * it, else one with the same name, else "Cash on Hand".
     */
    private function cashAccount(int $businessId, int $currencyId, $paymentAccountId): ChartOfAccount
    {
        if (! empty($paymentAccountId)) {
            $linked = ChartOfAccount::where('business_id', $businessId)
                ->where('payment_account_id', $paymentAccountId)
                ->where('account_type', 'asset')
                ->orderByDesc('active')
                ->first();
            if ($linked) {
                return $linked;
            }

            $name = Account::where('id', $paymentAccountId)->value('name');
            if ($name) {
                $byName = ChartOfAccount::where('business_id', $businessId)
                    ->where('account_type', 'asset')
                    ->whereRaw('LOWER(TRIM(name)) = ?', [strtolower(trim($name))])
                    ->first();
                if ($byName) {
                    return $byName;
                }
            }
        }

        return $this->accounts->system($businessId, $currencyId, AccountProvisioner::CASH_ON_HAND);
    }

    private function accountBelongs(int $accountId, int $businessId): bool
    {
        return ChartOfAccount::where('id', $accountId)->where('business_id', $businessId)->exists();
    }

    private function locationId(Transaction $transaction)
    {
        return $transaction->location_id
            ?: DB::table('business_locations')->where('business_id', $transaction->business_id)->orderBy('id')->value('id');
    }

    private function currencyId(int $businessId): int
    {
        return (int) DB::table('business')->where('id', $businessId)->value('currency_id');
    }

    private function date($value): string
    {
        $time = ! empty($value) ? strtotime((string) $value) : false;

        return $time ? date('Y-m-d', $time) : date('Y-m-d');
    }

    private function describe(Transaction $transaction): string
    {
        $labels = [
            'sell' => 'Sale',
            'sell_return' => 'Sale return',
            'purchase' => 'Purchase',
            'purchase_return' => 'Purchase return',
            'expense' => 'Expense',
            'expense_refund' => 'Expense refund',
        ];

        return trim(($labels[$transaction->type] ?? 'Transaction').' '.($transaction->invoice_no ?: $transaction->ref_no));
    }
}
