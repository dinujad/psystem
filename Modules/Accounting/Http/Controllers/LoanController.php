<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Entities\BusinessLocation;
use Modules\Accounting\Entities\ChartOfAccount;
use Modules\Accounting\Entities\JournalEntry;
use Modules\Accounting\Entities\Loan;
use Modules\Accounting\Entities\LoanPayment;
use Modules\Accounting\Http\Requests\LoanPaymentRequest;
use Modules\Accounting\Http\Requests\LoanRequest;
use Modules\Accounting\Services\FlashService;
use Modules\Accounting\Services\Loans\LoanScheduleCalculator;
use Modules\Accounting\Services\Loans\LoanService;

/**
 * Business loans: thin HTTP layer. Rules live in LoanService, accounting
 * postings in JournalPoster.
 */
class LoanController extends Controller
{
    private $loans;
    private $schedule;

    public function __construct(LoanService $loans, LoanScheduleCalculator $schedule)
    {
        $this->loans = $loans;
        $this->schedule = $schedule;
    }

    public function index(Request $request)
    {
        $this->authorizeAbility('accounting.loans.view');

        $status = $request->input('status', 'active');
        $loans = Loan::forBusiness()
            ->with(['location', 'liabilityAccount'])
            ->when(in_array($status, [Loan::STATUS_ACTIVE, Loan::STATUS_CLOSED], true), function ($q) use ($status) {
                $q->where('status', $status);
            })
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->get();

        $paidTotals = LoanPayment::where('business_id', $this->businessId())
            ->whereIn('loan_id', $loans->pluck('id'))
            ->groupBy('loan_id')
            ->selectRaw('loan_id, SUM(principal_amount) as principal, SUM(interest_amount) as interest, MAX(payment_date) as last_paid')
            ->get()
            ->keyBy('loan_id');

        $rows = $loans->map(function (Loan $loan) use ($paidTotals) {
            $paid = $paidTotals->get($loan->id);

            return (object) [
                'loan' => $loan,
                'outstanding' => $loan->outstandingBalance(),
                'principal_paid' => $paid ? (float) $paid->principal : 0.0,
                'interest_paid' => $paid ? (float) $paid->interest : 0.0,
                'last_paid' => $paid ? $paid->last_paid : null,
                'installment' => $this->schedule->installment($loan),
            ];
        });

        $summary = [
            'active_count' => Loan::forBusiness()->where('status', Loan::STATUS_ACTIVE)->count(),
            'outstanding' => Loan::forBusiness()->where('status', Loan::STATUS_ACTIVE)->get()
                ->sum(function (Loan $loan) {
                    return $loan->outstandingBalance();
                }),
            'interest_this_year' => (float) LoanPayment::where('business_id', $this->businessId())
                ->whereYear('payment_date', now()->year)
                ->sum('interest_amount'),
            'monthly_commitment' => Loan::forBusiness()->where('status', Loan::STATUS_ACTIVE)->get()
                ->sum(function (Loan $loan) {
                    return $this->schedule->installment($loan);
                }),
        ];

        return view('accounting::loans.index', compact('rows', 'summary', 'status'));
    }

    public function create()
    {
        $this->authorizeAbility('accounting.loans.create');

        $loan = new Loan([
            'lender_type' => 'bank',
            'interest_method' => Loan::METHOD_REDUCING,
            'start_date' => now(),
        ]);

        return view('accounting::loans.create', array_merge(compact('loan'), $this->formData()));
    }

    public function store(LoanRequest $request)
    {
        try {
            $loan = $this->loans->create($request->validated(), $this->businessId(), $this->currencyId(), Auth::id());
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return (new FlashService())->onException($e)->redirectBackWithInput();
        }

        $this->flashSuccess('Loan '.$loan->loan_no.' added. Its own account "'.$loan->liabilityAccount->name.'" was created in the Chart of Accounts.');

        return redirect('accounting/loans/'.$loan->id);
    }

    public function show($id)
    {
        $this->authorizeAbility('accounting.loans.view');

        $loan = $this->findLoan($id);
        $loan->load(['payments.paidFromAccount', 'location', 'liabilityAccount', 'interestAccount', 'chargesAccount', 'receivedAccount']);

        $outstanding = $loan->outstandingBalance();
        $schedule = $this->schedule->schedule($loan);
        $installment = $this->schedule->installment($loan);
        $suggested = $this->schedule->suggestNextPayment($loan, $outstanding);
        $bankAccounts = $this->assetAccounts();

        $totals = [
            'principal' => $loan->payments->sum('principal_amount'),
            'interest' => $loan->payments->sum('interest_amount'),
            'charges' => $loan->payments->sum('charges_amount'),
            'total' => $loan->payments->sum('total_amount'),
        ];

        // Journals posted to the loan account outside this screen (manual adjustments).
        $knownTxns = $loan->payments->pluck('journal_txn_no')->push($loan->disbursement_txn_no)->filter();
        $adjustments = JournalEntry::where('chart_of_account_id', $loan->liability_account_id)
            ->where('reversed', 0)
            ->whereNotIn('transaction_number', $knownTxns)
            ->orderBy('date')
            ->get();

        return view('accounting::loans.show', compact(
            'loan', 'outstanding', 'schedule', 'installment', 'suggested', 'bankAccounts', 'totals', 'adjustments'
        ));
    }

    public function edit($id)
    {
        $this->authorizeAbility('accounting.loans.edit');

        $loan = $this->findLoan($id);
        $hasPayments = $loan->payments()->exists();

        return view('accounting::loans.edit', array_merge(compact('loan', 'hasPayments'), $this->formData()));
    }

    public function update(LoanRequest $request, $id)
    {
        $loan = $this->findLoan($id);

        try {
            $this->loans->update($loan, $request->validated(), $this->currencyId());
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return (new FlashService())->onException($e)->redirectBackWithInput();
        }

        (new FlashService())->onUpdate();

        return redirect('accounting/loans/'.$loan->id);
    }

    public function destroy($id)
    {
        $this->authorizeAbility('accounting.loans.delete');

        $loan = $this->findLoan($id);

        try {
            $this->loans->delete($loan);
        } catch (ValidationException $e) {
            (new FlashService())->onWarning(collect($e->errors())->flatten()->first());

            return redirect()->back();
        } catch (\Throwable $e) {
            return (new FlashService())->onException($e)->redirectBackWithInput();
        }

        (new FlashService())->onDelete();

        return redirect('accounting/loans');
    }

    public function storePayment(LoanPaymentRequest $request, $id)
    {
        $loan = $this->findLoan($id);

        try {
            $this->loans->recordPayment($loan, $request->validated(), $this->currencyId(), Auth::id());
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return (new FlashService())->onException($e)->redirectBackWithInput();
        }

        $loan->refresh();
        $this->flashSuccess($loan->isClosed()
            ? 'Repayment recorded. This loan is now fully paid and has been closed.'
            : 'Repayment recorded.');

        return redirect('accounting/loans/'.$loan->id);
    }

    public function destroyPayment($id, $paymentId)
    {
        $this->authorizeAbility('accounting.loans.record_payment');

        $loan = $this->findLoan($id);
        $payment = LoanPayment::where('loan_id', $loan->id)->findOrFail($paymentId);

        try {
            $this->loans->deletePayment($loan, $payment);
        } catch (\Throwable $e) {
            return (new FlashService())->onException($e)->redirectBackWithInput();
        }

        (new FlashService())->onDelete();

        return redirect('accounting/loans/'.$loan->id);
    }

    private function flashSuccess(string $message): void
    {
        session()->flash('status', ['success' => 1, 'msg' => $message]);
    }

    private function formData(): array
    {
        $expenseAccounts = ChartOfAccount::forBusiness()
            ->where('account_type', 'expense')
            ->where('active', 1)
            ->orderBy('name')
            ->get(['id', 'name', 'gl_code']);

        return [
            'locations' => BusinessLocation::forDropdown($this->businessId()),
            'bankAccounts' => $this->assetAccounts(),
            'expenseAccounts' => $expenseAccounts,
            'lenderTypes' => Loan::lenderTypes(),
            'interestMethods' => Loan::interestMethods(),
        ];
    }

    private function assetAccounts()
    {
        return ChartOfAccount::forBusiness()
            ->where('account_type', 'asset')
            ->where('active', 1)
            ->orderBy('name')
            ->get(['id', 'name', 'gl_code', 'payment_account_id']);
    }

    private function findLoan($id): Loan
    {
        return Loan::forBusiness()->findOrFail($id);
    }

    private function authorizeAbility(string $ability): void
    {
        if (! auth()->user()->can($ability)) {
            abort(403, 'Unauthorized action.');
        }
    }

    private function businessId(): int
    {
        return (int) (session('business.id') ?: session('user.business_id'));
    }

    private function currencyId(): int
    {
        return (int) session('business.currency_id');
    }
}
