<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\BusinessLocation;
use Modules\Accounting\Entities\ChartOfAccount;
use Modules\Accounting\Entities\JournalEntry;
use Modules\Accounting\Services\AccountProvisioner;
use Modules\Accounting\Services\FlashService;
use Modules\Accounting\Services\JournalPoster;
use Modules\Accounting\Services\LedgerService;

/**
 * Reconcile an account (usually a bank account) with its statement.
 * A difference is posted as a balanced journal between the account and
 * "Reconciliation Differences", so the books keep balancing.
 */
class ReconcileController extends Controller
{
    private $ledger;

    public function __construct(LedgerService $ledger)
    {
        $this->ledger = $ledger;
    }

    public function index()
    {
        $this->authorizeReconcile();

        $chart_of_accounts = ChartOfAccount::with('account_subtype')->forBusiness()->where('active', 1)->orderBy('gl_code')->get();
        foreach ($chart_of_accounts as $account) {
            $account->append(['last_opening_balance', 'last_reconcile_transaction_id']);
        }

        return view('accounting::reconcile.index', compact('chart_of_accounts'));
    }

    public function start_reconcile(Request $request)
    {
        $this->authorizeReconcile();

        $request->validate([
            'ending_balance' => ['required', 'numeric'],
            'ending_date' => ['required', 'date'],
            'chart_of_account_id' => ['required'],
        ]);

        $businessId = (int) session('business.id');
        $chart_of_account = ChartOfAccount::forBusiness()->findOrFail($request->chart_of_account_id);
        $endingDate = date('Y-m-d', strtotime($request->ending_date));

        $entries = $this->ledger->entries($businessId, null, $endingDate)
            ->where('je.chart_of_account_id', $chart_of_account->id)
            ->orderBy('je.date')
            ->orderBy('je.id')
            ->get(['je.date', 'je.notes', 'je.debit', 'je.credit']);

        if ($entries->isEmpty()) {
            (new FlashService())->onWarning(trans('accounting::general.chart_of_account_has_no_journal_entries', [
                'chart_of_account_name' => $chart_of_account->name,
            ]));

            return redirect('accounting/reconcile')->withInput();
        }

        $debitNormal = $chart_of_account->isDebitNormal();
        $running = 0.0;
        foreach ($entries as $entry) {
            $entry->debit = (float) $entry->debit;
            $entry->credit = (float) $entry->credit;
            $running += $debitNormal ? $entry->debit - $entry->credit : $entry->credit - $entry->debit;
            $entry->balance = round($running, 4);
        }

        $bookBalance = round($running, 4);
        $endingBalance = round((float) $request->ending_balance, 4);

        return view('accounting::reconcile.start_reconcile', [
            'chart_of_accounts' => ChartOfAccount::forBusiness()->with('account_subtype')->orderBy('gl_code')->get(),
            'chart_of_account_id' => $chart_of_account->id,
            'chart_of_account' => $chart_of_account,
            'entries' => $entries,
            'opening_balance' => (float) $chart_of_account->last_opening_balance,
            'ending_balance' => $endingBalance,
            'ending_date' => $endingDate,
            'book_balance' => $bookBalance,
            'difference' => round($endingBalance - $bookBalance, 4),
            'total_debit' => $entries->sum('debit'),
            'no_debit' => $entries->where('debit', '>', 0)->count(),
            'total_credit' => $entries->sum('credit'),
            'no_credit' => $entries->where('credit', '>', 0)->count(),
            'currency_code' => currency_code(),
        ]);
    }

    public function store_reconcile(Request $request, JournalPoster $poster, AccountProvisioner $accounts)
    {
        $this->authorizeReconcile();

        $request->validate([
            'ending_balance' => ['required', 'numeric'],
            'ending_date' => ['required', 'date'],
            'chart_of_account_id' => ['required'],
        ]);

        $businessId = (int) session('business.id');
        $chart_of_account = ChartOfAccount::forBusiness()->findOrFail($request->chart_of_account_id);
        $endingDate = date('Y-m-d', strtotime($request->ending_date));
        $endingBalance = round((float) $request->ending_balance, 4);

        // Recalculate on the server; never trust a difference sent by the browser.
        $bookBalance = $this->ledger->accountBalance($businessId, $chart_of_account->id, $chart_of_account->account_type, $endingDate);
        $difference = round($endingBalance - $bookBalance, 4);

        try {
            DB::transaction(function () use ($poster, $accounts, $chart_of_account, $businessId, $difference, $endingDate, $endingBalance) {
                if (abs($difference) >= 0.005) {
                    $currencyId = (int) session('business.currency_id');
                    $diffAccount = $accounts->system($businessId, $currencyId, AccountProvisioner::RECONCILIATION_DIFFERENCES);
                    $locationId = BusinessLocation::where('business_id', $businessId)->orderBy('id')->value('id');

                    // Raise (or lower) the account's balance by the difference on its normal side.
                    $increaseSide = $chart_of_account->isDebitNormal() ? 'debit' : 'credit';
                    $accountSide = $difference > 0 ? $increaseSide : ($increaseSide === 'debit' ? 'credit' : 'debit');
                    $otherSide = $accountSide === 'debit' ? 'credit' : 'debit';
                    $amount = abs($difference);

                    $poster->post([
                        'location_id' => $locationId,
                        'currency_id' => $currencyId,
                        'date' => $endingDate,
                        'transaction_type' => 'reconcile_entry',
                        'reference' => 'Reconcile '.$endingDate,
                        'notes' => 'Reconciliation of '.$chart_of_account->name.' to statement balance '.number_format($endingBalance, 2),
                    ], [
                        ['account_id' => $chart_of_account->id, $accountSide => $amount],
                        ['account_id' => $diffAccount->id, $otherSide => $amount],
                    ]);
                }

                $chart_of_account->reconcile_opening_balance = $endingBalance;
                $chart_of_account->save();
            });
        } catch (\Throwable $e) {
            return (new FlashService())->onException($e)->redirectBackWithInput();
        }

        session()->flash('status', ['success' => 1, 'msg' => trans('accounting::general.reconcile_success', ['account' => $chart_of_account->name])]);

        return redirect('accounting/reconcile');
    }

    public function undo_reconcile(Request $request, JournalPoster $poster)
    {
        $this->authorizeReconcile();

        $request->validate([
            'chart_of_account_id' => ['required'],
            'last_reconcile_transaction_id' => ['required'],
        ]);

        $businessId = (int) session('business.id');
        $chart_of_account = ChartOfAccount::forBusiness()->findOrFail($request->chart_of_account_id);
        $entry = JournalEntry::where('id', $request->last_reconcile_transaction_id)
            ->where('chart_of_account_id', $chart_of_account->id)
            ->where('transaction_type', 'reconcile_entry')
            ->firstOrFail();

        try {
            DB::transaction(function () use ($poster, $entry, $businessId, $chart_of_account) {
                // Mark the whole reconcile journal (both lines) as reversed.
                JournalEntry::where('transaction_number', $entry->transaction_number)->update(['reversed' => 1, 'reversible' => 0]);

                $chart_of_account->reconcile_opening_balance = $this->ledger->accountBalance(
                    $businessId, $chart_of_account->id, $chart_of_account->account_type
                );
                $chart_of_account->save();
            });
        } catch (\Throwable $e) {
            (new FlashService())->onException($e);

            return redirect('accounting/reconcile');
        }

        session()->flash('status', ['success' => 1, 'msg' => trans('accounting::general.undo_reconcile_success', ['account' => $chart_of_account->name])]);

        return redirect('accounting/reconcile');
    }

    private function authorizeReconcile(): void
    {
        $user = auth()->user();
        if (! $user->can('accounting.journal_entries.create') && ! $user->can('accounting.manage_accounts')) {
            abort(403, 'Unauthorized action.');
        }
    }
}
