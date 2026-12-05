<?php

namespace Modules\Accounting\Services\Loans;

use Carbon\Carbon;
use Modules\Accounting\Entities\Loan;

/**
 * Expected repayment plan for a loan. This is guidance only (to pre-fill the
 * repayment form and show what is due); what is actually paid is whatever is
 * recorded as a repayment, because the lender's statement is the authority.
 */
class LoanScheduleCalculator
{
    /**
     * @return array<int, array{no:int, due_date:Carbon, opening:float, installment:float, interest:float, principal:float, closing:float}>
     */
    public function schedule(Loan $loan): array
    {
        $months = (int) $loan->term_months;
        $principal = (float) $loan->principal_amount;

        if ($months <= 0 || $principal <= 0) {
            return [];
        }

        $rate = $this->monthlyRate($loan);
        $firstDue = $loan->first_installment_date
            ? Carbon::parse($loan->first_installment_date)
            : Carbon::parse($loan->start_date)->addMonthNoOverflow();

        $rows = [];
        $balance = $principal;
        $emi = $this->installment($loan);

        for ($i = 1; $i <= $months; $i++) {
            if ($loan->interest_method === Loan::METHOD_FLAT) {
                $interest = $principal * $rate;
                $principalPart = $principal / $months;
            } else {
                $interest = $balance * $rate;
                $principalPart = $emi - $interest;
            }

            // Last installment clears any rounding remainder.
            if ($i === $months || $principalPart > $balance) {
                $principalPart = $balance;
            }

            $closing = $balance - $principalPart;
            $rows[] = [
                'no' => $i,
                'due_date' => $firstDue->copy()->addMonthsNoOverflow($i - 1),
                'opening' => round($balance, 2),
                'installment' => round($principalPart + $interest, 2),
                'interest' => round($interest, 2),
                'principal' => round($principalPart, 2),
                'closing' => round(max($closing, 0), 2),
            ];
            $balance = $closing;
        }

        return $rows;
    }

    /** Expected monthly installment (0 when the loan has no term). */
    public function installment(Loan $loan): float
    {
        $months = (int) $loan->term_months;
        $principal = (float) $loan->principal_amount;
        if ($months <= 0 || $principal <= 0) {
            return 0.0;
        }

        $rate = $this->monthlyRate($loan);

        if ($loan->interest_method === Loan::METHOD_FLAT) {
            return round($principal / $months + $principal * $rate, 2);
        }

        if ($rate <= 0) {
            return round($principal / $months, 2);
        }

        return round($principal * $rate / (1 - pow(1 + $rate, -$months)), 2);
    }

    /**
     * Suggested split for the next repayment given what is still owed.
     *
     * @return array{principal: float, interest: float}
     */
    public function suggestNextPayment(Loan $loan, float $outstanding): array
    {
        if ($outstanding <= 0) {
            return ['principal' => 0.0, 'interest' => 0.0];
        }

        $rate = $this->monthlyRate($loan);
        $months = (int) $loan->term_months;

        if ($loan->interest_method === Loan::METHOD_FLAT) {
            $interest = (float) $loan->principal_amount * $rate;
            $principal = $months > 0 ? (float) $loan->principal_amount / $months : 0.0;
        } else {
            $interest = $outstanding * $rate;
            $emi = $this->installment($loan);
            $principal = $emi > 0 ? $emi - $interest : 0.0;
        }

        return [
            'principal' => round(min(max($principal, 0), $outstanding), 2),
            'interest' => round(max($interest, 0), 2),
        ];
    }

    private function monthlyRate(Loan $loan): float
    {
        return max((float) $loan->interest_rate, 0) / 100 / 12;
    }
}
