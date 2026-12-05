<?php

namespace Modules\Accounting\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Single source of truth for account balances and report figures.
 *
 * Rules used everywhere:
 *  - An entry belongs to the business of its account (chart_of_accounts.business_id),
 *    so entries without a location (old opening balances etc.) are still counted.
 *  - Entries with reversed = 1 are ignored. Reversing a journal marks both the
 *    original lines and their reversal lines as reversed, so they cancel out.
 *  - Balances use the account's normal side: assets and expenses are debit
 *    balances (debit - credit); liabilities, equity and income are credit
 *    balances (credit - debit).
 */
class LedgerService
{
    public const DEBIT_NORMAL = ['asset', 'expense'];
    public const TYPE_ORDER = ['asset', 'liability', 'equity', 'income', 'expense'];

    public static function isDebitNormal(string $type): bool
    {
        return in_array($type, self::DEBIT_NORMAL, true);
    }

    /** Balance in the account's normal direction. */
    public static function normalBalance(string $type, float $debit, float $credit): float
    {
        return round(self::isDebitNormal($type) ? $debit - $credit : $credit - $debit, 4);
    }

    /**
     * Base query of counted journal lines for a business.
     */
    public function entries(int $businessId, ?string $from = null, ?string $to = null, $locationId = null)
    {
        return DB::table('journal_entries as je')
            ->join('chart_of_accounts as coa', 'coa.id', '=', 'je.chart_of_account_id')
            ->where('coa.business_id', $businessId)
            ->where('je.reversed', 0)
            ->when($from, function ($q) use ($from) {
                $q->where('je.date', '>=', $from);
            })
            ->when($to, function ($q) use ($to) {
                $q->where('je.date', '<=', $to);
            })
            ->when(! empty($locationId), function ($q) use ($locationId) {
                $q->where('je.location_id', $locationId);
            });
    }

    /**
     * Debit / credit totals per account. Accounts without entries are included
     * (with zeros) when $includeEmpty is true.
     *
     * @return Collection of objects: id, name, gl_code, account_type, parent_id,
     *                    account_subtype_id, account_subtype, active, debit, credit, balance
     */
    public function accountTotals(int $businessId, ?string $from, ?string $to, $locationId = null,
        ?array $types = null, bool $includeEmpty = false): Collection
    {
        $sums = $this->entries($businessId, $from, $to, $locationId)
            ->groupBy('je.chart_of_account_id')
            ->selectRaw('je.chart_of_account_id as id, COALESCE(SUM(je.debit),0) as debit, COALESCE(SUM(je.credit),0) as credit')
            ->get()
            ->keyBy('id');

        $accounts = DB::table('chart_of_accounts as coa')
            ->leftJoin('account_subtypes as st', 'st.id', '=', 'coa.account_subtype_id')
            ->where('coa.business_id', $businessId)
            ->when($types, function ($q) use ($types) {
                $q->whereIn('coa.account_type', $types);
            })
            ->orderByRaw("FIELD(coa.account_type, 'asset','liability','equity','income','expense')")
            ->orderBy('coa.gl_code')
            ->orderBy('coa.name')
            ->get([
                'coa.id', 'coa.name', 'coa.gl_code', 'coa.account_type', 'coa.parent_id', 'coa.active',
                'coa.account_subtype_id', 'st.name as account_subtype', 'coa.payment_account_id',
            ]);

        return $accounts->map(function ($account) use ($sums) {
            $sum = $sums->get($account->id);
            $account->debit = $sum ? round((float) $sum->debit, 4) : 0.0;
            $account->credit = $sum ? round((float) $sum->credit, 4) : 0.0;
            $account->balance = self::normalBalance((string) $account->account_type, $account->debit, $account->credit);

            return $account;
        })->filter(function ($account) use ($includeEmpty) {
            // Inactive accounts still show when they carry a balance, so totals stay complete.
            if (abs($account->debit) > 0.00001 || abs($account->credit) > 0.00001) {
                return true;
            }

            return $includeEmpty && $account->active;
        })->values();
    }

    /** Normal-side balance of one account up to (and including) a date. */
    public function accountBalance(int $businessId, int $accountId, string $type, ?string $to = null, $locationId = null): float
    {
        $row = $this->entries($businessId, null, $to, $locationId)
            ->where('je.chart_of_account_id', $accountId)
            ->selectRaw('COALESCE(SUM(je.debit),0) as debit, COALESCE(SUM(je.credit),0) as credit')
            ->first();

        return self::normalBalance($type, (float) $row->debit, (float) $row->credit);
    }

    /** Normal-side balances for many accounts at once: id => balance. */
    public function balancesFor(int $businessId, array $accountIds, ?string $to = null): array
    {
        if (empty($accountIds)) {
            return [];
        }

        $rows = $this->entries($businessId, null, $to)
            ->whereIn('je.chart_of_account_id', $accountIds)
            ->groupBy('je.chart_of_account_id', 'coa.account_type')
            ->selectRaw('je.chart_of_account_id as id, coa.account_type, COALESCE(SUM(je.debit),0) as debit, COALESCE(SUM(je.credit),0) as credit')
            ->get();

        $out = array_fill_keys($accountIds, 0.0);
        foreach ($rows as $row) {
            $out[$row->id] = self::normalBalance($row->account_type, (float) $row->debit, (float) $row->credit);
        }

        return $out;
    }

    /** Income - expenses for a period (positive = profit). */
    public function netProfit(int $businessId, ?string $from, ?string $to, $locationId = null): float
    {
        $rows = $this->entries($businessId, $from, $to, $locationId)
            ->whereIn('coa.account_type', ['income', 'expense'])
            ->groupBy('coa.account_type')
            ->selectRaw('coa.account_type, COALESCE(SUM(je.debit),0) as debit, COALESCE(SUM(je.credit),0) as credit')
            ->get()
            ->keyBy('account_type');

        $income = isset($rows['income']) ? (float) $rows['income']->credit - (float) $rows['income']->debit : 0.0;
        $expense = isset($rows['expense']) ? (float) $rows['expense']->debit - (float) $rows['expense']->credit : 0.0;

        return round($income - $expense, 4);
    }

    /**
     * Cash and bank accounts: asset accounts in "Cash and Cash Equivalents",
     * or linked to a Payment Account.
     */
    public function cashAccountIds(int $businessId): array
    {
        return DB::table('chart_of_accounts as coa')
            ->leftJoin('account_subtypes as st', 'st.id', '=', 'coa.account_subtype_id')
            ->leftJoin('account_detail_types as dt', 'dt.id', '=', 'coa.detail_type_id')
            ->where('coa.business_id', $businessId)
            ->where('coa.account_type', 'asset')
            ->where(function ($q) {
                $q->whereNotNull('coa.payment_account_id')
                    ->orWhere('st.name', 'like', 'Cash and Cash Equivalents%')
                    ->orWhere('dt.name', 'like', 'Cash%')
                    ->orWhere('dt.name', 'like', '%Bank%')
                    ->orWhere('coa.name', 'like', '%cash%')
                    ->orWhere('coa.name', 'like', '%bank%');
            })
            ->pluck('coa.id')
            ->map(function ($id) {
                return (int) $id;
            })
            ->all();
    }

    /**
     * Journal transactions whose lines do not balance (one-sided legacy entries).
     */
    public function unbalancedTransactions(int $businessId): Collection
    {
        return $this->entries($businessId)
            ->groupBy('je.transaction_number')
            ->havingRaw('ABS(COALESCE(SUM(je.debit),0) - COALESCE(SUM(je.credit),0)) > 0.005')
            ->selectRaw('je.transaction_number, COALESCE(SUM(je.debit),0) as debit, COALESCE(SUM(je.credit),0) as credit, COUNT(*) as line_count, MIN(je.transaction_type) as transaction_type')
            ->get();
    }
}
