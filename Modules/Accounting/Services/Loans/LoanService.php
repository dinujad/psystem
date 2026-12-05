<?php

namespace Modules\Accounting\Services\Loans;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Entities\Loan;
use Modules\Accounting\Entities\LoanPayment;
use Modules\Accounting\Services\JournalPoster;

/**
 * Business rules for loans. Every money movement goes through JournalPoster:
 *
 *  Loan received      Dr Bank/Cash (or Opening Balance Equity)   Cr Loan account
 *  Repayment          Dr Loan account        (principal)
 *                     Dr Loan Interest Exp.  (interest)
 *                     Dr Bank Charges        (charges)           Cr Bank/Cash (total)
 */
class LoanService
{
    private const EPSILON = 0.005;

    /** Fields that change the posted disbursement journal. */
    private const FINANCIAL_FIELDS = ['principal_amount', 'start_date', 'received_account_id', 'location_id', 'is_existing_loan'];

    private $poster;
    private $accounts;

    public function __construct(JournalPoster $poster, LoanAccountProvisioner $accounts)
    {
        $this->poster = $poster;
        $this->accounts = $accounts;
    }

    public function create(array $data, int $businessId, int $currencyId, int $userId): Loan
    {
        return DB::transaction(function () use ($data, $businessId, $currencyId, $userId) {
            $loanNo = trim((string) ($data['loan_no'] ?? '')) ?: $this->nextLoanNo($businessId);
            $this->assertLoanNoFree($businessId, $loanNo);

            $liability = $this->accounts->createLiabilityAccount(
                $businessId, $currencyId, $this->accountName($data['lender_name'], $loanNo), $data['term_months'] ?? null
            );

            $loan = new Loan();
            $loan->fill($this->loanAttributes($data));
            $loan->business_id = $businessId;
            $loan->loan_no = $loanNo;
            $loan->liability_account_id = $liability->id;
            $loan->interest_account_id = $data['interest_account_id']
                ?? $this->accounts->interestAccount($businessId, $currencyId)->id;
            $loan->charges_account_id = $data['charges_account_id']
                ?? $this->accounts->chargesAccount($businessId, $currencyId)->id;
            $loan->received_account_id = $this->receivedAccountId($data, $businessId, $currencyId);
            $loan->status = Loan::STATUS_ACTIVE;
            $loan->created_by = $userId;
            $loan->save();

            $loan->disbursement_txn_no = $this->postDisbursement($loan, $currencyId);
            $loan->save();

            return $loan;
        });
    }

    public function update(Loan $loan, array $data, int $currencyId): Loan
    {
        return DB::transaction(function () use ($loan, $data, $currencyId) {
            $loanNo = trim((string) ($data['loan_no'] ?? '')) ?: $loan->loan_no;
            if ($loanNo !== $loan->loan_no) {
                $this->assertLoanNoFree($loan->business_id, $loanNo, $loan->id);
            }

            $attributes = $this->loanAttributes($data);
            $attributes['loan_no'] = $loanNo;
            $attributes['received_account_id'] = $this->receivedAccountId($data, $loan->business_id, $currencyId);
            if (! empty($data['interest_account_id'])) {
                $attributes['interest_account_id'] = $data['interest_account_id'];
            }
            if (! empty($data['charges_account_id'])) {
                $attributes['charges_account_id'] = $data['charges_account_id'];
            }

            $financialChange = false;
            foreach (self::FINANCIAL_FIELDS as $field) {
                if ($this->differs($loan, $field, $attributes[$field] ?? null)) {
                    $financialChange = true;
                    break;
                }
            }

            if ($financialChange && $loan->payments()->exists()) {
                throw ValidationException::withMessages([
                    'principal_amount' => 'Amount, date, location and received-into account cannot be changed after repayments are recorded. Delete the repayments first, or post an adjusting journal entry.',
                ]);
            }

            $loan->fill($attributes);
            $loan->save();

            $liability = $loan->liabilityAccount;
            if ($liability->id) {
                $liability->name = $this->accountName($loan->lender_name, $loan->loan_no);
                $liability->save();
            }

            if ($financialChange) {
                $this->poster->delete($loan->disbursement_txn_no, $loan->business_id);
                $loan->disbursement_txn_no = $this->postDisbursement($loan, $currencyId);
                $loan->save();
            }

            $this->refreshStatus($loan);

            return $loan;
        });
    }

    public function delete(Loan $loan): void
    {
        if ($loan->payments()->exists()) {
            throw ValidationException::withMessages([
                'loan' => 'This loan has repayments recorded. Delete the repayments first.',
            ]);
        }

        DB::transaction(function () use ($loan) {
            $this->poster->delete($loan->disbursement_txn_no, $loan->business_id);
            $this->accounts->retireLiabilityAccount($loan->liabilityAccount);
            $loan->delete();
        });
    }

    public function recordPayment(Loan $loan, array $data, int $currencyId, int $userId): LoanPayment
    {
        return DB::transaction(function () use ($loan, $data, $currencyId, $userId) {
            // Lock the loan row so two people paying at once cannot overpay it.
            Loan::where('id', $loan->id)->lockForUpdate()->first();

            $principal = round((float) ($data['principal_amount'] ?? 0), 4);
            $interest = round((float) ($data['interest_amount'] ?? 0), 4);
            $charges = round((float) ($data['charges_amount'] ?? 0), 4);
            $total = round($principal + $interest + $charges, 4);

            if ($total <= 0) {
                throw ValidationException::withMessages(['principal_amount' => 'Enter a principal, interest or charges amount.']);
            }

            $outstanding = $loan->outstandingBalance();
            if ($principal - $outstanding > self::EPSILON) {
                throw ValidationException::withMessages([
                    'principal_amount' => 'Principal paid ('.number_format($principal, 2).') is more than the balance still owed ('.number_format($outstanding, 2).').',
                ]);
            }

            $interestAccountId = $loan->interest_account_id;
            $chargesAccountId = $loan->charges_account_id;
            if ($interest > 0 && ! $interestAccountId) {
                $interestAccountId = $this->accounts->interestAccount($loan->business_id, $currencyId)->id;
                $loan->interest_account_id = $interestAccountId;
                $loan->save();
            }
            if ($charges > 0 && ! $chargesAccountId) {
                $chargesAccountId = $this->accounts->chargesAccount($loan->business_id, $currencyId)->id;
                $loan->charges_account_id = $chargesAccountId;
                $loan->save();
            }

            $note = 'Loan repayment '.$loan->loan_no.' — '.$loan->lender_name
                .(! empty($data['reference']) ? ' (Ref '.$data['reference'].')' : '');

            $txnNo = $this->poster->post([
                'location_id' => $loan->location_id,
                'currency_id' => $currencyId,
                'date' => $data['payment_date'],
                'transaction_type' => 'loan_repayment',
                'transaction_sub_type' => 'loan_'.$loan->id,
                'reference' => $loan->loan_no,
                'notes' => $note.(! empty($data['notes']) ? ' — '.$data['notes'] : ''),
                'payment_type_id' => $data['payment_type_id'] ?? null,
            ], [
                ['account_id' => $loan->liability_account_id, 'debit' => $principal],
                ['account_id' => $interestAccountId, 'debit' => $interest],
                ['account_id' => $chargesAccountId, 'debit' => $charges],
                ['account_id' => $data['paid_from_account_id'], 'credit' => $total],
            ]);

            $payment = LoanPayment::create([
                'loan_id' => $loan->id,
                'business_id' => $loan->business_id,
                'payment_date' => $data['payment_date'],
                'principal_amount' => $principal,
                'interest_amount' => $interest,
                'charges_amount' => $charges,
                'total_amount' => $total,
                'paid_from_account_id' => $data['paid_from_account_id'],
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'journal_txn_no' => $txnNo,
                'created_by' => $userId,
            ]);

            $this->refreshStatus($loan);

            return $payment;
        });
    }

    public function deletePayment(Loan $loan, LoanPayment $payment): void
    {
        DB::transaction(function () use ($loan, $payment) {
            $this->poster->delete($payment->journal_txn_no, $loan->business_id);
            $payment->delete();
            $this->refreshStatus($loan);
        });
    }

    /** Close the loan when nothing is owed; reopen it if something is again. */
    public function refreshStatus(Loan $loan): void
    {
        $outstanding = $loan->outstandingBalance();

        if ($outstanding <= self::EPSILON) {
            $loan->status = Loan::STATUS_CLOSED;
            $loan->closed_at = LoanPayment::where('loan_id', $loan->id)->max('payment_date')
                ?: now()->toDateString();
        } else {
            $loan->status = Loan::STATUS_ACTIVE;
            $loan->closed_at = null;
        }

        $loan->save();
    }

    private function postDisbursement(Loan $loan, int $currencyId): string
    {
        $what = $loan->is_existing_loan ? 'Existing loan balance brought in' : 'Loan received';

        return $this->poster->post([
            'location_id' => $loan->location_id,
            'currency_id' => $currencyId,
            'date' => $loan->start_date->format('Y-m-d'),
            'transaction_type' => 'loan_disbursement',
            'transaction_sub_type' => 'loan_'.$loan->id,
            'reference' => $loan->loan_no,
            'notes' => $what.' — '.$loan->loan_no.' — '.$loan->lender_name,
        ], [
            ['account_id' => $loan->received_account_id, 'debit' => $loan->principal_amount],
            ['account_id' => $loan->liability_account_id, 'credit' => $loan->principal_amount],
        ]);
    }

    private function receivedAccountId(array $data, int $businessId, int $currencyId): int
    {
        if (! empty($data['is_existing_loan'])) {
            return (int) $this->accounts->openingBalanceEquityAccount($businessId, $currencyId)->id;
        }

        if (empty($data['received_account_id'])) {
            throw ValidationException::withMessages(['received_account_id' => 'Select the bank or cash account the loan money was received into.']);
        }

        return (int) $data['received_account_id'];
    }

    private function loanAttributes(array $data): array
    {
        $isExisting = ! empty($data['is_existing_loan']);

        return [
            'location_id' => $data['location_id'],
            'lender_name' => trim($data['lender_name']),
            'lender_type' => $data['lender_type'] ?? 'bank',
            'facility_ref' => $data['facility_ref'] ?? null,
            'principal_amount' => round((float) $data['principal_amount'], 4),
            'original_amount' => $isExisting && ! empty($data['original_amount']) ? round((float) $data['original_amount'], 4) : null,
            'is_existing_loan' => $isExisting,
            'interest_rate' => round((float) ($data['interest_rate'] ?? 0), 4),
            'interest_method' => $data['interest_method'] ?? Loan::METHOD_REDUCING,
            'term_months' => ! empty($data['term_months']) ? (int) $data['term_months'] : null,
            'start_date' => $data['start_date'],
            'first_installment_date' => $data['first_installment_date'] ?? null,
            'notes' => $data['notes'] ?? null,
        ];
    }

    private function differs(Loan $loan, string $field, $new): bool
    {
        $old = $loan->getAttribute($field);

        if ($field === 'start_date') {
            return optional($old)->format('Y-m-d') !== date('Y-m-d', strtotime((string) $new));
        }
        if ($field === 'principal_amount') {
            return abs((float) $old - (float) $new) > self::EPSILON;
        }
        if ($field === 'is_existing_loan') {
            return (bool) $old !== (bool) $new;
        }

        return (string) $old !== (string) $new;
    }

    private function accountName(string $lender, string $loanNo): string
    {
        return 'Loan - '.trim($lender).' ('.$loanNo.')';
    }

    private function nextLoanNo(int $businessId): string
    {
        $count = Loan::where('business_id', $businessId)->count() + 1;
        do {
            $candidate = 'LN-'.str_pad((string) $count, 4, '0', STR_PAD_LEFT);
            $count++;
        } while (Loan::where('business_id', $businessId)->where('loan_no', $candidate)->exists());

        return $candidate;
    }

    private function assertLoanNoFree(int $businessId, string $loanNo, ?int $exceptId = null): void
    {
        $taken = Loan::where('business_id', $businessId)
            ->where('loan_no', $loanNo)
            ->when($exceptId, function ($q) use ($exceptId) {
                $q->where('id', '!=', $exceptId);
            })
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['loan_no' => 'Loan number '.$loanNo.' is already used.']);
        }
    }
}
