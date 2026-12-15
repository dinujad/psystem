<?php

namespace Modules\Accounting\Services;

use App\StaffAdvance;
use Illuminate\Support\Facades\DB;

/**
 * Journals for entries made on the Cashbook pages.
 *
 *  Transfer, petty top-up:   Dr account it went to Cr account it came from
 *  Cash over:                Dr cash              Cr Cash Short and Over
 *  Cash short:               Dr Cash Short and Over  Cr cash
 *                            (Opening Balance Equity when the very first day is started)
 *  Staff advance given:      Dr Staff Advances    Cr cash / bank
 *  Staff advance returned:   Dr cash / bank       Cr Staff Advances
 *  Taken from salary:        Dr Salaries          Cr Staff Advances
 *
 * Cash and bank lines also move the matching Payment Account (JournalPaymentAccountSync).
 * Petty cash spending is a normal expense and is posted like any other expense.
 *
 * Callers must wrap calls in their own DB transaction.
 */
class CashbookPoster
{
    private $poster;
    private $accounts;

    public function __construct(JournalPoster $poster, AccountProvisioner $accounts)
    {
        $this->poster = $poster;
        $this->accounts = $accounts;
    }

    /** Can be reversed from Journal Entries. */
    public function transfer(int $businessId, int $fromAccountId, int $toAccountId, float $amount, string $date, string $reference, ?string $note): string
    {
        return $this->post($businessId, 'transfer_entry', null, $date, $reference, (string) $note,
            $this->cash($businessId, $toAccountId), $this->cash($businessId, $fromAccountId), $amount, true);
    }

    /** Makes the account equal to the cash that was counted. Plus = more cash than the account says. */
    public function cashDifference(int $businessId, int $accountId, float $amount, string $date, bool $firstDay): ?string
    {
        $amount = round($amount, 2);
        if ($amount == 0) {
            return null;
        }
        $cash = $this->cash($businessId, $accountId);
        $other = $firstDay
            ? (int) $this->accounts->system($businessId, $this->currencyId($businessId), AccountProvisioner::OPENING_BALANCE_EQUITY)->id
            : $this->account($businessId, 'Cash Short and Over', 'expense', 'Other Expense', 'Other Miscellaneous Expense',
                'Differences found when the cash was counted.');

        return $this->post($businessId, 'cash_difference', null, $date, 'Cash count', $amount > 0 ? 'Cash over' : 'Cash short',
            $amount > 0 ? $cash : $other, $amount > 0 ? $other : $cash, abs($amount), false);
    }

    public function remove(int $businessId, string $transactionNumber): void
    {
        $this->poster->delete($transactionNumber, $businessId);
    }

    public function staffAdvance(StaffAdvance $advance, string $name): void
    {
        $businessId = (int) $advance->business_id;
        $advances = $this->account($businessId, 'Staff Advances', 'asset', 'Current Assets', 'Employee cash advances',
            'Advances staff still have to pay back.');

        if ($advance->type === StaffAdvance::SALARY) {
            $debit = $this->account($businessId, 'Salaries', 'expense', 'Expense', 'Payroll expenses', 'Staff salaries.');
            $credit = $advances;
            $text = 'Taken from salary';
        } elseif ($advance->type === StaffAdvance::RETURNED) {
            $debit = $this->cash($businessId, (int) $advance->account_id);
            $credit = $advances;
            $text = 'Advance returned';
        } else {
            $debit = $advances;
            $credit = $this->cash($businessId, (int) $advance->account_id);
            $text = 'Advance given';
        }

        $advance->transaction_number = $this->post($businessId, 'staff_advance', 'staff_advance_'.$advance->id,
            $advance->date->format('Y-m-d'), $name, trim($text.'. '.$advance->note), $debit, $credit, (float) $advance->amount, false);
        $advance->save();
    }

    public function removeStaffAdvance(StaffAdvance $advance): void
    {
        $this->poster->delete($advance->transaction_number, (int) $advance->business_id);
        $advance->delete();
    }

    private function post(int $businessId, string $type, ?string $subType, string $date, string $reference, string $notes,
        int $debitId, int $creditId, float $amount, bool $reversible): string
    {
        return $this->poster->post([
            'location_id' => DB::table('business_locations')->where('business_id', $businessId)->orderBy('id')->value('id'),
            'currency_id' => $this->currencyId($businessId),
            'date' => $date,
            'transaction_type' => $type,
            'transaction_sub_type' => $subType,
            'reference' => $reference,
            'notes' => $notes,
            'reversible' => $reversible,
        ], [
            ['account_id' => $debitId, 'debit' => $amount],
            ['account_id' => $creditId, 'credit' => $amount],
        ]);
    }

    private function cash(int $businessId, int $paymentAccountId): int
    {
        return (int) $this->accounts->forPaymentAccount($businessId, $this->currencyId($businessId), $paymentAccountId)->id;
    }

    private function account(int $businessId, string $name, string $type, string $subtype, string $detail, string $notes): int
    {
        return (int) $this->accounts->findOrCreate($businessId, $this->currencyId($businessId), $name, $type, $subtype, $detail, null, $notes)->id;
    }

    private function currencyId(int $businessId): int
    {
        return (int) DB::table('business')->where('id', $businessId)->value('currency_id');
    }
}
