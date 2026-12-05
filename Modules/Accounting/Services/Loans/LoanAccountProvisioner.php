<?php

namespace Modules\Accounting\Services\Loans;

use Modules\Accounting\Entities\ChartOfAccount;
use Modules\Accounting\Services\AccountProvisioner;

/**
 * Chart-of-accounts entries for business loans:
 *
 *  Liability  Loans Payable (group)
 *               └ Loan - <lender> (<loan no>)   one per loan
 *  Expense    Loan Interest Expense             shared
 *  Expense    Bank Charges                      shared (fees / penalties)
 *  Equity     Opening Balance Equity            offset for loans that existed before
 */
class LoanAccountProvisioner
{
    public const PARENT_NAME = 'Loans Payable';
    public const INTEREST_NAME = 'Loan Interest Expense';
    public const CHARGES_NAME = 'Bank Charges';

    private $accounts;

    public function __construct(AccountProvisioner $accounts)
    {
        $this->accounts = $accounts;
    }

    public function createLiabilityAccount(int $businessId, int $currencyId, string $name, ?int $termMonths): ChartOfAccount
    {
        $parent = $this->accounts->findOrCreate($businessId, $currencyId, self::PARENT_NAME, 'liability',
            'Non- Current Liabilities', 'Notes payable', null, 'Group account for business loans. Each loan has its own account under this one.');

        // Due within a year -> current liability, otherwise non-current.
        $isShortTerm = ! empty($termMonths) && $termMonths <= 12;

        return $this->accounts->create($businessId, $currencyId, $name, 'liability',
            $isShortTerm ? 'Current Liabilities' : 'Non- Current Liabilities',
            $isShortTerm ? 'Loan payable' : 'Notes payable',
            $parent->id,
            'Created automatically for a business loan. Balance = amount still owed.');
    }

    public function interestAccount(int $businessId, int $currencyId): ChartOfAccount
    {
        return $this->accounts->findOrCreate($businessId, $currencyId, self::INTEREST_NAME, 'expense',
            'Expense', 'Interest paid', null, 'Interest paid on business loans.');
    }

    public function chargesAccount(int $businessId, int $currencyId): ChartOfAccount
    {
        return $this->accounts->findOrCreate($businessId, $currencyId, self::CHARGES_NAME, 'expense',
            'Expense', 'Bank charges', null, 'Bank fees, loan charges and penalties.');
    }

    public function openingBalanceEquityAccount(int $businessId, int $currencyId): ChartOfAccount
    {
        return $this->accounts->system($businessId, $currencyId, AccountProvisioner::OPENING_BALANCE_EQUITY);
    }

    /**
     * Remove a loan's own account when nothing is posted to it any more;
     * otherwise just deactivate it so history is kept.
     */
    public function retireLiabilityAccount(ChartOfAccount $account): void
    {
        if (empty($account->id)) {
            return;
        }

        if ($account->journal_entries()->exists()) {
            $account->active = 0;
            $account->save();

            return;
        }

        $account->delete();
    }
}
