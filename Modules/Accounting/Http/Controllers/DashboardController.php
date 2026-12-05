<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\Loan;
use Modules\Accounting\Services\AccountProvisioner;
use Modules\Accounting\Services\FinancialReportService;
use Modules\Accounting\Services\LedgerService;

/**
 * Accounting dashboard. Every figure comes from the journal (LedgerService),
 * so it matches the Trial Balance, P&L and Balance Sheet.
 */
class DashboardController extends Controller
{
    private $ledger;
    private $reports;

    public function __construct(LedgerService $ledger, FinancialReportService $reports)
    {
        $this->ledger = $ledger;
        $this->reports = $reports;
    }

    public function index()
    {
        $user = auth()->user();
        $allowed = collect((new DataController())->user_permissions())->pluck('value')
            ->contains(function ($permission) use ($user) {
                return $user->can($permission);
            });
        if (! $allowed) {
            abort(403, 'Unauthorized action.');
        }

        $businessId = (int) session('business.id');
        $today = date('Y-m-d');
        $fyStart = $this->reports->financialYearStart($businessId, $today);

        // Balance per account type (as of today).
        $byType = array_fill_keys(LedgerService::TYPE_ORDER, 0.0);
        foreach ($this->ledger->accountTotals($businessId, null, $today) as $account) {
            if (array_key_exists($account->account_type, $byType)) {
                $byType[$account->account_type] += $account->balance;
            }
        }

        $cashIds = $this->ledger->cashAccountIds($businessId);
        $cashBalance = array_sum($this->ledger->balancesFor($businessId, $cashIds, $today));

        $receivables = $this->systemAccountBalance($businessId, AccountProvisioner::ACCOUNTS_RECEIVABLE, $today);
        $payables = $this->systemAccountBalance($businessId, AccountProvisioner::ACCOUNTS_PAYABLE, $today);

        $loansOutstanding = 0.0;
        $activeLoans = 0;
        if (\Illuminate\Support\Facades\Schema::hasTable('accounting_loans')) {
            foreach (Loan::where('business_id', $businessId)->where('status', '!=', Loan::STATUS_CLOSED)->get() as $loan) {
                $loansOutstanding += $loan->outstandingBalance();
                $activeLoans++;
            }
        }

        // Current financial year income / expense.
        $fyTotals = $this->typeTotals($businessId, $fyStart, $today);

        // Last 12 months income vs expense.
        $months = [];
        $monthStart = date('Y-m-01', strtotime('-11 months', strtotime(date('Y-m-01'))));
        $monthly = $this->ledger->entries($businessId, $monthStart, $today)
            ->whereIn('coa.account_type', ['income', 'expense'])
            ->groupBy('ym', 'coa.account_type')
            ->selectRaw("DATE_FORMAT(je.date, '%Y-%m') as ym, coa.account_type, COALESCE(SUM(je.debit),0) as debit, COALESCE(SUM(je.credit),0) as credit")
            ->get();
        for ($i = 0; $i < 12; $i++) {
            $key = date('Y-m', strtotime("+{$i} months", strtotime($monthStart)));
            $months[$key] = ['label' => date('M Y', strtotime($key.'-01')), 'income' => 0.0, 'expense' => 0.0];
        }
        foreach ($monthly as $row) {
            if (isset($months[$row->ym])) {
                $months[$row->ym][$row->account_type] = round(LedgerService::normalBalance($row->account_type, (float) $row->debit, (float) $row->credit), 2);
            }
        }

        // Top expense accounts this financial year.
        $topExpenses = $this->ledger->accountTotals($businessId, $fyStart, $today, null, ['expense'])
            ->filter(function ($a) {
                return $a->balance > 0.004;
            })
            ->sortByDesc('balance')
            ->take(8)
            ->values();

        $counts = [
            'accounts' => DB::table('chart_of_accounts')->where('business_id', $businessId)->where('active', 1)->count(),
            'journals' => $this->ledger->entries($businessId)->distinct()->count('je.transaction_number'),
        ];

        $unbalanced = $this->ledger->unbalancedTransactions($businessId)->count();

        return view('accounting::dashboard.index', [
            'by_type' => $byType,
            'cash_balance' => round($cashBalance, 2),
            'receivables' => $receivables,
            'payables' => $payables,
            'loans_outstanding' => round($loansOutstanding, 2),
            'active_loans' => $activeLoans,
            'fy_start' => $fyStart,
            'fy_income' => $fyTotals['income'],
            'fy_expense' => $fyTotals['expense'],
            'fy_profit' => round($fyTotals['income'] - $fyTotals['expense'], 2),
            'months' => array_values($months),
            'top_expenses' => $topExpenses,
            'counts' => $counts,
            'unbalanced' => $unbalanced,
        ]);
    }

    /** Kept for old links: the dashboard now renders its figures on the server. */
    public function get_totals()
    {
        return redirect('accounting/dashboard');
    }

    private function typeTotals(int $businessId, string $from, string $to): array
    {
        $rows = $this->ledger->entries($businessId, $from, $to)
            ->whereIn('coa.account_type', ['income', 'expense'])
            ->groupBy('coa.account_type')
            ->selectRaw('coa.account_type, COALESCE(SUM(je.debit),0) as debit, COALESCE(SUM(je.credit),0) as credit')
            ->get()
            ->keyBy('account_type');

        $out = ['income' => 0.0, 'expense' => 0.0];
        foreach ($out as $type => $v) {
            if (isset($rows[$type])) {
                $out[$type] = round(LedgerService::normalBalance($type, (float) $rows[$type]->debit, (float) $rows[$type]->credit), 2);
            }
        }

        return $out;
    }

    /** Balance of a system account (looked up, never created here). */
    private function systemAccountBalance(int $businessId, string $name, string $to): float
    {
        $account = DB::table('chart_of_accounts')->where('business_id', $businessId)->where('name', $name)
            ->orderBy('id')->first(['id', 'account_type']);
        if (! $account) {
            return 0.0;
        }

        return round($this->ledger->accountBalance($businessId, (int) $account->id, (string) $account->account_type, $to), 2);
    }
}
