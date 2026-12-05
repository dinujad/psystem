<?php

namespace Modules\Accounting\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds the figures for the financial statements. Every report reads from
 * LedgerService, so they all agree with each other and with account balances.
 */
class FinancialReportService
{
    private $ledger;

    public function __construct(LedgerService $ledger)
    {
        $this->ledger = $ledger;
    }

    /**
     * Trial balance for a period: opening balance, period movements and
     * closing balance shown in the Debit or Credit column.
     */
    public function trialBalance(int $businessId, string $from, string $to, $locationId = null): array
    {
        $dayBefore = date('Y-m-d', strtotime($from.' -1 day'));
        $opening = $this->ledger->accountTotals($businessId, null, $dayBefore, $locationId)->keyBy('id');
        $period = $this->ledger->accountTotals($businessId, $from, $to, $locationId)->keyBy('id');

        $ids = $opening->keys()->merge($period->keys())->unique();
        $rows = collect();
        foreach ($ids as $id) {
            $base = $period->get($id) ?: $opening->get($id);
            $open = $opening->get($id);
            $move = $period->get($id);

            $openNet = $open ? $open->debit - $open->credit : 0.0;
            $debit = $move ? $move->debit : 0.0;
            $credit = $move ? $move->credit : 0.0;
            $closeNet = round($openNet + $debit - $credit, 4);

            $rows->push((object) [
                'id' => $base->id,
                'name' => $base->name,
                'gl_code' => $base->gl_code,
                'account_type' => $base->account_type,
                'account_subtype' => $base->account_subtype,
                'opening' => round($openNet, 4),
                'debit' => $debit,
                'credit' => $credit,
                'closing_debit' => $closeNet > 0 ? $closeNet : 0.0,
                'closing_credit' => $closeNet < 0 ? abs($closeNet) : 0.0,
            ]);
        }

        $rows = $this->sortByType($rows);

        $totals = [
            'debit' => $rows->sum('debit'),
            'credit' => $rows->sum('credit'),
            'closing_debit' => $rows->sum('closing_debit'),
            'closing_credit' => $rows->sum('closing_credit'),
        ];
        $totals['difference'] = round($totals['closing_debit'] - $totals['closing_credit'], 2);

        return ['groups' => $rows->groupBy('account_type'), 'totals' => $totals];
    }

    /** Income statement for a period. */
    public function profitAndLoss(int $businessId, string $from, string $to, $locationId = null): array
    {
        $accounts = $this->ledger->accountTotals($businessId, $from, $to, $locationId, ['income', 'expense']);

        $income = $accounts->where('account_type', 'income')->values();
        $expense = $accounts->where('account_type', 'expense')->values();

        $totalIncome = round($income->sum('balance'), 4);
        $costOfSales = round($expense->filter(function ($a) {
            return stripos((string) $a->account_subtype, 'cost of sales') !== false;
        })->sum('balance'), 4);
        $totalExpense = round($expense->sum('balance'), 4);

        return [
            'income' => $income->groupBy(function ($a) {
                return $a->account_subtype ?: 'Income';
            }),
            'expense' => $expense->groupBy(function ($a) {
                return $a->account_subtype ?: 'Expense';
            }),
            'total_income' => $totalIncome,
            'cost_of_sales' => $costOfSales,
            'gross_profit' => round($totalIncome - $costOfSales, 4),
            'total_expense' => $totalExpense,
            'net_profit' => round($totalIncome - $totalExpense, 4),
        ];
    }

    /**
     * Balance sheet as at a date. Income and expenses are not closed to equity
     * by journal, so their net to date is shown as "Profit / loss to date"
     * under equity; that is what makes Assets = Liabilities + Equity.
     */
    public function balanceSheet(int $businessId, string $to, $locationId = null): array
    {
        $accounts = $this->ledger->accountTotals($businessId, null, $to, $locationId, ['asset', 'liability', 'equity']);

        $sections = [];
        foreach (['asset', 'liability', 'equity'] as $type) {
            $list = $accounts->where('account_type', $type)->values();
            $sections[$type] = [
                'groups' => $list->groupBy(function ($a) use ($type) {
                    return $a->account_subtype ?: ucfirst($type);
                }),
                'total' => round($list->sum('balance'), 4),
            ];
        }

        $yearStart = $this->financialYearStart($businessId, $to);
        $currentYearProfit = $this->ledger->netProfit($businessId, $yearStart, $to, $locationId);
        $priorProfit = $this->ledger->netProfit($businessId, null, date('Y-m-d', strtotime($yearStart.' -1 day')), $locationId);

        $totalEquity = round($sections['equity']['total'] + $currentYearProfit + $priorProfit, 4);
        $liabilitiesAndEquity = round($sections['liability']['total'] + $totalEquity, 4);

        return [
            'sections' => $sections,
            'retained_earnings' => $priorProfit,
            'current_year_profit' => $currentYearProfit,
            'year_start' => $yearStart,
            'total_assets' => $sections['asset']['total'],
            'total_liabilities' => $sections['liability']['total'],
            'total_equity' => $totalEquity,
            'total_liabilities_equity' => $liabilitiesAndEquity,
            'difference' => round($sections['asset']['total'] - $liabilitiesAndEquity, 2),
        ];
    }

    /**
     * Cash flow (direct method) for a period. Each journal that moves cash/bank
     * is split by its other accounts and classified as operating, investing or
     * financing. Transfers between cash accounts cancel out.
     */
    public function cashFlow(int $businessId, string $from, string $to, $locationId = null): array
    {
        $cashIds = $this->ledger->cashAccountIds($businessId);
        $empty = [
            'cash_accounts' => collect(),
            'opening' => 0.0, 'closing' => 0.0, 'net_change' => 0.0,
            'sections' => ['operating' => [], 'investing' => [], 'financing' => []],
            'section_totals' => ['operating' => 0.0, 'investing' => 0.0, 'financing' => 0.0],
            'difference' => 0.0,
        ];
        if (empty($cashIds)) {
            return $empty;
        }

        $dayBefore = date('Y-m-d', strtotime($from.' -1 day'));
        $opening = $this->sumNet($businessId, $cashIds, null, $dayBefore, $locationId);
        $closing = $this->sumNet($businessId, $cashIds, null, $to, $locationId);

        $txnNumbers = $this->ledger->entries($businessId, $from, $to, $locationId)
            ->whereIn('je.chart_of_account_id', $cashIds)
            ->distinct()
            ->pluck('je.transaction_number');

        $lines = collect();
        foreach ($txnNumbers->chunk(500) as $chunk) {
            $lines = $lines->merge(
                $this->ledger->entries($businessId, $from, $to, $locationId)
                    ->leftJoin('account_subtypes as st', 'st.id', '=', 'coa.account_subtype_id')
                    ->leftJoin('chart_of_accounts as parent', 'parent.id', '=', 'coa.parent_id')
                    ->whereIn('je.transaction_number', $chunk->all())
                    ->get([
                        'je.transaction_number', 'je.chart_of_account_id', 'je.debit', 'je.credit',
                        'coa.name', 'coa.account_type', 'st.name as subtype', 'parent.name as parent_name',
                    ])
            );
        }

        $buckets = ['operating' => [], 'investing' => [], 'financing' => []];
        foreach ($lines->groupBy('transaction_number') as $txnLines) {
            $cashDelta = 0.0;
            $others = [];
            foreach ($txnLines as $line) {
                $net = (float) $line->debit - (float) $line->credit;
                if (in_array((int) $line->chart_of_account_id, $cashIds, true)) {
                    $cashDelta += $net;
                } else {
                    $others[] = [$line, -$net];
                }
            }
            if (abs($cashDelta) < 0.00001) {
                continue;
            }

            $base = array_sum(array_map(function ($o) {
                return $o[1];
            }, $others));
            if (empty($others) || abs($base) < 0.00001) {
                $buckets['operating']['Other / unclassified'] = ($buckets['operating']['Other / unclassified'] ?? 0) + $cashDelta;
                continue;
            }

            foreach ($others as [$line, $amount]) {
                $share = $cashDelta * ($amount / $base);
                $section = $this->cashFlowSection($line);
                $buckets[$section][$line->name] = ($buckets[$section][$line->name] ?? 0) + $share;
            }
        }

        $totals = [];
        foreach ($buckets as $section => $rows) {
            arsort($buckets[$section]);
            $buckets[$section] = array_map(function ($v) {
                return round($v, 2);
            }, $buckets[$section]);
            $totals[$section] = round(array_sum($rows), 2);
        }

        $netChange = round($closing - $opening, 2);

        return [
            'cash_accounts' => DB::table('chart_of_accounts')->whereIn('id', $cashIds)->orderBy('name')->pluck('name'),
            'opening' => round($opening, 2),
            'closing' => round($closing, 2),
            'net_change' => $netChange,
            'sections' => $buckets,
            'section_totals' => $totals,
            'difference' => round($netChange - array_sum($totals), 2),
        ];
    }

    /**
     * General ledger for one account: opening balance and every line with a
     * running balance (account's normal side).
     */
    public function accountLedger(int $businessId, int $accountId, string $from, string $to, $locationId = null): array
    {
        $account = DB::table('chart_of_accounts')->where('business_id', $businessId)->where('id', $accountId)->first();
        if (! $account) {
            return ['account' => null, 'opening' => 0, 'lines' => collect(), 'closing' => 0, 'debit' => 0, 'credit' => 0];
        }

        $dayBefore = date('Y-m-d', strtotime($from.' -1 day'));
        $opening = $this->ledger->accountBalance($businessId, $accountId, $account->account_type, $dayBefore, $locationId);

        $lines = $this->ledger->entries($businessId, $from, $to, $locationId)
            ->where('je.chart_of_account_id', $accountId)
            ->leftJoin('business_locations as bl', 'bl.id', '=', 'je.location_id')
            ->orderBy('je.date')
            ->orderBy('je.id')
            ->get(['je.id', 'je.date', 'je.transaction_number', 'je.transaction_type', 'je.reference', 'je.notes', 'je.debit', 'je.credit', 'bl.name as location']);

        $running = $opening;
        $debitNormal = LedgerService::isDebitNormal($account->account_type);
        foreach ($lines as $line) {
            $line->debit = (float) $line->debit;
            $line->credit = (float) $line->credit;
            $running += $debitNormal ? $line->debit - $line->credit : $line->credit - $line->debit;
            $line->balance = round($running, 4);
        }

        return [
            'account' => $account,
            'opening' => $opening,
            'lines' => $lines,
            'debit' => $lines->sum('debit'),
            'credit' => $lines->sum('credit'),
            'closing' => round($running, 4),
        ];
    }

    /** Ledger summary: each account's opening, movements and closing for a period. */
    public function ledgerSummary(int $businessId, string $from, string $to, $locationId = null): Collection
    {
        $tb = $this->trialBalance($businessId, $from, $to, $locationId);

        return $tb['groups']->map(function ($rows) {
            return $rows->map(function ($row) {
                $debitNormal = LedgerService::isDebitNormal($row->account_type);
                $row->opening_balance = $debitNormal ? $row->opening : -$row->opening;
                $closeNet = $row->closing_debit - $row->closing_credit;
                $row->closing_balance = $debitNormal ? $closeNet : -$closeNet;

                return $row;
            });
        });
    }

    private function cashFlowSection($line): string
    {
        $subtype = strtolower((string) $line->subtype);
        $type = $line->account_type;

        if ($type === 'equity') {
            return 'financing';
        }
        if ($type === 'liability') {
            $isLoan = stripos((string) $line->parent_name, 'loan') !== false || stripos((string) $line->name, 'loan') === 0;

            return ($isLoan || strpos($subtype, 'non') === 0) ? 'financing' : 'operating';
        }
        if ($type === 'asset' && (strpos($subtype, 'fixed') !== false || strpos($subtype, 'non') === 0)) {
            return 'investing';
        }

        return 'operating';
    }

    private function sumNet(int $businessId, array $accountIds, ?string $from, ?string $to, $locationId): float
    {
        $row = $this->ledger->entries($businessId, $from, $to, $locationId)
            ->whereIn('je.chart_of_account_id', $accountIds)
            ->selectRaw('COALESCE(SUM(je.debit),0) as debit, COALESCE(SUM(je.credit),0) as credit')
            ->first();

        return (float) $row->debit - (float) $row->credit;
    }

    private function sortByType(Collection $rows): Collection
    {
        $order = array_flip(LedgerService::TYPE_ORDER);

        return $rows->sort(function ($a, $b) use ($order) {
            return [$order[$a->account_type] ?? 9, (string) $a->gl_code, $a->name]
                <=> [$order[$b->account_type] ?? 9, (string) $b->gl_code, $b->name];
        })->values();
    }

    /** Start of the financial year containing $date (business setting fy_start_month). */
    public function financialYearStart(int $businessId, string $date): string
    {
        $month = (int) (DB::table('business')->where('id', $businessId)->value('fy_start_month') ?: 1);
        $time = strtotime($date);
        $year = (int) date('Y', $time);
        if ((int) date('n', $time) < $month) {
            $year--;
        }

        return sprintf('%04d-%02d-01', $year, $month);
    }
}
