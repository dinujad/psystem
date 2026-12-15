<?php

namespace App\Http\Controllers;

use App\Contact;
use App\IssuedCheque;
use App\Utils\ChequeRegister;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Services\Cheques\ChequePoster;

/**
 * Cheques that are not tied to a purchase (old supplier bills, rent, ...).
 * They are listed with purchase cheques on the Purchase cheques page.
 */
class IssuedChequeController extends Controller
{
    private $poster;

    public function __construct(ChequePoster $poster)
    {
        $this->poster = $poster;
    }

    public function store(Request $request)
    {
        $this->authorizeAccess();
        $businessId = $this->businessId();

        $data = $request->validate([
            'purpose' => ['required', Rule::in([
                IssuedCheque::PURPOSE_OLD_BILL, IssuedCheque::PURPOSE_SUPPLIER_BALANCE, IssuedCheque::PURPOSE_ACCOUNT,
            ])],
            'contact_id' => ['nullable', 'integer', Rule::exists('contacts', 'id')->where('business_id', $businessId)],
            'payee' => ['nullable', 'required_without:contact_id', 'string', 'max:150'],
            'cheque_number' => ['required', 'string', 'max:60'],
            'cheque_date' => ['required', 'date'],
            'issue_date' => ['nullable', 'date', 'before_or_equal:today'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'account_id' => ['required', 'integer', self::accountRule($businessId)],
            'debit_account_id' => ['nullable', 'required_if:purpose,'.IssuedCheque::PURPOSE_ACCOUNT, 'integer',
                Rule::exists('chart_of_accounts', 'id')->where('business_id', $businessId)],
            'note' => ['nullable', 'string', 'max:190'],
        ], [
            'payee.required_without' => 'Pick a supplier or type who the cheque was given to.',
            'account_id.required' => 'Pick the bank account the cheque is from.',
            'debit_account_id.required_if' => 'Pick what this cheque was for (for example Rent).',
        ]);

        $number = trim($data['cheque_number']);
        if (ChequeRegister::exists($businessId, $number, (int) $data['account_id'])) {
            throw ValidationException::withMessages([
                'cheque_number' => 'Cheque '.$number.' is already in the system. Search for it under "Paid / old cheques" or "Returned" and reopen it.',
            ]);
        }

        $payee = $data['payee'] ?? null;
        if (! empty($data['contact_id'])) {
            $contact = Contact::findOrFail($data['contact_id']);
            $payee = $contact->supplier_business_name ?: $contact->name;
        }
        // Old cheques: use the cheque date when the day it was given is not known.
        $chequeDate = date('Y-m-d', strtotime($data['cheque_date']));
        $issueDate = ! empty($data['issue_date']) ? $data['issue_date'] : min($chequeDate, date('Y-m-d'));

        DB::transaction(function () use ($data, $businessId, $number, $payee, $chequeDate, $issueDate) {
            $cheque = IssuedCheque::create([
                'business_id' => $businessId,
                'contact_id' => $data['contact_id'] ?? null,
                'payee' => $payee,
                'cheque_number' => $number,
                'cheque_date' => $chequeDate,
                'issue_date' => $issueDate,
                'amount' => round((float) $data['amount'], 2),
                'account_id' => $data['account_id'],
                'purpose' => $data['purpose'],
                'debit_account_id' => $this->poster->debitAccountId($businessId, $data['purpose'], (int) ($data['debit_account_id'] ?? 0)),
                'status' => IssuedCheque::PENDING,
                'note' => $data['note'] ?? null,
                'created_by' => auth()->id(),
            ]);
            $this->poster->postIssue($cheque);
            $this->log($cheque, 'Cheque added');
        });

        return redirect()->route('inventory.purchases.due_cheques', ['filter' => 'all', 'q' => $number])
            ->with($this->flash('success', 'Cheque added', 'The cheque is pending. Mark it paid when the bank pays it.'));
    }

    public function markPaid(Request $request, int $id)
    {
        $this->authorizeAccess();
        $data = $request->validate([
            'cleared_on' => ['required', 'date', 'before_or_equal:today'],
        ], ['cleared_on.before_or_equal' => 'The paid date cannot be in the future.']);

        return $this->change($id, function (IssuedCheque $cheque) use ($data) {
            if ($cheque->status !== IssuedCheque::PENDING) {
                return $this->flash('error', 'Not changed', 'Only a pending cheque can be marked paid.');
            }

            $this->poster->postSettlement($cheque, $data['cleared_on'], (int) $cheque->account_id,
                'Cheque '.$cheque->cheque_number.' paid by bank — '.$cheque->payee);
            $cheque->update(['status' => IssuedCheque::CLEARED, 'settled_on' => $data['cleared_on']]);
            $this->log($cheque, 'Cheque paid by bank');

            return $this->flash('success', 'Cheque paid', 'The amount is taken out of the bank account.');
        });
    }

    /**
     * The bank returned the cheque, it must be cancelled, or it was marked paid by mistake.
     */
    public function returned(Request $request, int $id)
    {
        $this->authorizeAccess();
        $data = $request->validate(
            self::returnRules($this->businessId(), ['rebank', 'pay', 'owe', 'void']),
            self::returnMessages()
        );

        return $this->change($id, function (IssuedCheque $cheque) use ($data) {
            if ($cheque->status === IssuedCheque::VOID) {
                return $this->flash('error', 'Not changed', 'This cheque was cancelled.');
            }

            $returnedOn = $data['returned_on'];
            $outcome = $data['outcome'];
            $reason = $data['return_reason'] ?? null;
            $oldNumber = $cheque->cheque_number;

            // If it had been marked paid, that payment is taken back first.
            $this->poster->removeSettlement($cheque);
            $cheque->fill([
                'settled_on' => null, 'settle_method' => null, 'settle_account_id' => null, 'settle_reference' => null,
                'returned_on' => $returnedOn, 'return_reason' => $reason,
            ]);

            if ($outcome === 'rebank') {
                $cheque->fill([
                    'status' => IssuedCheque::PENDING,
                    'cheque_number' => trim($data['cheque_number']),
                    'cheque_date' => $data['cheque_date'],
                ])->save();
                $message = 'The cheque is pending again with the date you entered.';
            } elseif ($outcome === 'pay') {
                $cheque->fill([
                    'status' => IssuedCheque::SETTLED,
                    'settled_on' => $returnedOn,
                    'settle_method' => $data['pay_method'],
                    'settle_account_id' => $data['pay_account_id'],
                    'settle_reference' => $data['pay_reference'] ?? null,
                ]);
                $this->poster->postSettlement($cheque, $returnedOn, (int) $data['pay_account_id'],
                    'Cheque '.$oldNumber.' cancelled, paid by '.$data['pay_method'].' — '.$cheque->payee);
                $message = 'The cheque is cancelled and the payment is recorded.';
            } elseif ($outcome === 'void') {
                $cheque->status = IssuedCheque::VOID;
                $this->poster->removeAll($cheque);
                $message = 'The cheque is cancelled and its accounting entries are removed.';
            } else {
                $cheque->fill(['status' => IssuedCheque::RETURNED])->save();
                $message = 'The cheque is listed under Returned until you pay it.';
            }

            $charge = round((float) ($data['bank_charge'] ?? 0), 2);
            if ($charge > 0) {
                $this->poster->postBankCharge((int) $cheque->business_id, (int) $cheque->account_id, $charge, $returnedOn, $oldNumber);
            }

            $this->log($cheque, 'Cheque returned', [
                'outcome' => $outcome, 'reason' => $reason, 'old_number' => $oldNumber, 'bank_charge' => $charge,
            ]);

            return $this->flash('success', 'Cheque updated', $message);
        });
    }

    /** Shared with purchase cheques (InventoryPurchaseController::returnCheque). */
    public static function returnRules(int $businessId, array $outcomes): array
    {
        return [
            'outcome' => ['required', Rule::in($outcomes)],
            'returned_on' => ['required', 'date', 'before_or_equal:today'],
            'return_reason' => ['nullable', 'string', 'max:150'],
            'bank_charge' => ['nullable', 'numeric', 'min:0'],
            'cheque_number' => ['nullable', 'required_if:outcome,rebank', 'string', 'max:60'],
            'cheque_date' => ['nullable', 'required_if:outcome,rebank', 'date'],
            'pay_method' => ['nullable', 'required_if:outcome,pay', 'in:cash,bank,card'],
            'pay_account_id' => ['nullable', 'required_if:outcome,pay', 'integer', self::accountRule($businessId)],
            'pay_reference' => ['nullable', 'string', 'max:80'],
        ];
    }

    public static function returnMessages(): array
    {
        return [
            'returned_on.before_or_equal' => 'The date cannot be in the future.',
            'cheque_number.required_if' => 'Enter the cheque number.',
            'cheque_date.required_if' => 'Enter the new cheque date.',
            'pay_account_id.required_if' => 'Pick the account the money is paid from.',
        ];
    }

    private static function accountRule(int $businessId)
    {
        return Rule::exists('accounts', 'id')->where('business_id', $businessId)->where('is_closed', 0);
    }

    private function change(int $id, callable $action)
    {
        $flash = DB::transaction(function () use ($id, $action) {
            // Locked, so a double click cannot post the same payment twice.
            $cheque = IssuedCheque::where('business_id', $this->businessId())->lockForUpdate()->findOrFail($id);

            return $action($cheque);
        });

        return back()->with($flash);
    }

    private function authorizeAccess(): void
    {
        $user = auth()->user();
        if (! $user->can('purchase.create') && ! $user->can('send_notifications') && ! $user->can('production.access')) {
            abort(403, 'Unauthorized.');
        }
    }

    private function businessId(): int
    {
        return (int) request()->session()->get('user.business_id');
    }

    private function flash(string $type, string $title, string $text): array
    {
        return ['swal_popup' => compact('type', 'title', 'text')];
    }

    private function log(IssuedCheque $cheque, string $action, array $extra = []): void
    {
        activity()->performedOn($cheque)
            ->withProperties($extra + ['cheque_number' => $cheque->cheque_number, 'amount' => $cheque->amount, 'status' => $cheque->status])
            ->log($action);
    }
}
