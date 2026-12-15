<?php

namespace Modules\Accounting\Services\Cheques;

use App\IssuedCheque;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\ChartOfAccount;
use Modules\Accounting\Services\AccountProvisioner;
use Modules\Accounting\Services\JournalPoster;
use Modules\Accounting\Services\Loans\LoanAccountProvisioner;

/**
 * Journals for issued cheques.
 *
 *  Issued:               Dr what it was for     Cr Cheques Payable
 *  Paid by the bank:     Dr Cheques Payable     Cr bank
 *  Paid another way:     Dr Cheques Payable     Cr cash / bank used
 *  Returned cheque fee:  Dr Bank Charges        Cr bank
 *
 * The bank balance only moves when money really leaves, and Cheques Payable always
 * equals the cheques still to be paid. Bank lines also move the matching Payment
 * Account (JournalPaymentAccountSync).
 *
 * Purchase cheques are not posted here: the purchase stays in Accounts Payable until
 * its cheque clears. Only their bank fee uses postBankCharge().
 *
 * Callers must wrap calls in their own DB transaction.
 */
class ChequePoster
{
    private $poster;
    private $accounts;

    public function __construct(JournalPoster $poster, AccountProvisioner $accounts)
    {
        $this->poster = $poster;
        $this->accounts = $accounts;
    }

    /** The account a cheque is charged to, from the purpose picked on the form. */
    public function debitAccountId(int $businessId, string $purpose, ?int $chosenAccountId): int
    {
        $currencyId = $this->currencyId($businessId);

        if ($purpose === IssuedCheque::PURPOSE_OLD_BILL) {
            return (int) $this->accounts->system($businessId, $currencyId, AccountProvisioner::OPENING_BALANCE_EQUITY)->id;
        }
        if ($purpose === IssuedCheque::PURPOSE_SUPPLIER_BALANCE) {
            return (int) $this->accounts->system($businessId, $currencyId, AccountProvisioner::ACCOUNTS_PAYABLE)->id;
        }

        return (int) ChartOfAccount::where('business_id', $businessId)->findOrFail($chosenAccountId)->id;
    }

    public function postIssue(IssuedCheque $cheque): void
    {
        $businessId = (int) $cheque->business_id;
        $cheque->issue_txn_no = $this->post($businessId, 'cheque_issue', $cheque->issue_date->format('Y-m-d'),
            'Cheque '.$cheque->cheque_number, 'Cheque '.$cheque->cheque_number.' issued — '.$cheque->payee,
            (int) $cheque->debit_account_id, $this->chequesPayableId($businessId), (float) $cheque->amount, (int) $cheque->id);
        $cheque->save();
    }

    /** Money left: from the cheque's bank, or from $paymentAccountId when paid another way. */
    public function postSettlement(IssuedCheque $cheque, string $date, ?int $paymentAccountId, string $notes): void
    {
        $this->removeSettlement($cheque);

        $businessId = (int) $cheque->business_id;
        $cheque->settle_txn_no = $this->post($businessId, 'cheque_payment', $date,
            'Cheque '.$cheque->cheque_number, $notes,
            $this->chequesPayableId($businessId), $this->bankAccountId($businessId, $paymentAccountId),
            (float) $cheque->amount, (int) $cheque->id);
        $cheque->save();
    }

    public function removeSettlement(IssuedCheque $cheque): void
    {
        $this->poster->delete($cheque->settle_txn_no, (int) $cheque->business_id);
        $cheque->settle_txn_no = null;
        $cheque->save();
    }

    public function removeAll(IssuedCheque $cheque): void
    {
        $this->removeSettlement($cheque);
        $this->poster->delete($cheque->issue_txn_no, (int) $cheque->business_id);
        $cheque->issue_txn_no = null;
        $cheque->save();
    }

    /** Fee the bank took for a returned cheque. Can be reversed from Journal Entries. */
    public function postBankCharge(int $businessId, ?int $paymentAccountId, float $amount, string $date, string $chequeNumber): void
    {
        $charges = $this->accounts->findOrCreate($businessId, $this->currencyId($businessId), LoanAccountProvisioner::CHARGES_NAME,
            'expense', 'Expense', 'Bank charges', null, 'Bank fees, loan charges and penalties.');

        $this->post($businessId, 'cheque_bank_charge', $date, 'Cheque '.$chequeNumber,
            'Bank charge for returned cheque '.$chequeNumber,
            (int) $charges->id, $this->bankAccountId($businessId, $paymentAccountId), $amount, null, true);
    }

    private function post(int $businessId, string $type, string $date, string $reference, string $notes,
        int $debitId, int $creditId, float $amount, ?int $chequeId, bool $reversible = false): string
    {
        return $this->poster->post([
            'location_id' => DB::table('business_locations')->where('business_id', $businessId)->orderBy('id')->value('id'),
            'currency_id' => $this->currencyId($businessId),
            'date' => date('Y-m-d', strtotime($date)),
            'transaction_type' => $type,
            'transaction_sub_type' => $chequeId ? 'cheque_'.$chequeId : null,
            'reference' => $reference,
            'notes' => $notes,
            'reversible' => $reversible,
        ], [
            ['account_id' => $debitId, 'debit' => $amount],
            ['account_id' => $creditId, 'credit' => $amount],
        ]);
    }

    private function chequesPayableId(int $businessId): int
    {
        return (int) $this->accounts->system($businessId, $this->currencyId($businessId), AccountProvisioner::CHEQUES_PAYABLE)->id;
    }

    private function bankAccountId(int $businessId, ?int $paymentAccountId): int
    {
        return (int) $this->accounts->forPaymentAccount($businessId, $this->currencyId($businessId), $paymentAccountId)->id;
    }

    private function currencyId(int $businessId): int
    {
        return (int) DB::table('business')->where('id', $businessId)->value('currency_id');
    }
}
