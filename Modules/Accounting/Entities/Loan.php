<?php

namespace Modules\Accounting\Entities;

use Illuminate\Database\Eloquent\Model;

class Loan extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_CLOSED = 'closed';

    public const METHOD_REDUCING = 'reducing';
    public const METHOD_FLAT = 'flat';

    protected $table = 'accounting_loans';

    protected $guarded = ['id'];

    protected $casts = [
        'start_date' => 'date',
        'first_installment_date' => 'date',
        'closed_at' => 'date',
        'is_existing_loan' => 'boolean',
        'principal_amount' => 'float',
        'original_amount' => 'float',
        'interest_rate' => 'float',
    ];

    public static function lenderTypes(): array
    {
        return [
            'bank' => 'Bank',
            'finance_company' => 'Finance / leasing company',
            'director' => 'Director / owner',
            'individual' => 'Individual',
            'other' => 'Other',
        ];
    }

    public static function interestMethods(): array
    {
        return [
            self::METHOD_REDUCING => 'Reducing balance (equal monthly installment)',
            self::METHOD_FLAT => 'Flat rate (interest on original amount)',
        ];
    }

    public function payments()
    {
        return $this->hasMany(LoanPayment::class, 'loan_id')->orderBy('payment_date')->orderBy('id');
    }

    public function liabilityAccount()
    {
        return $this->belongsTo(ChartOfAccount::class, 'liability_account_id')->withDefault();
    }

    public function interestAccount()
    {
        return $this->belongsTo(ChartOfAccount::class, 'interest_account_id')->withDefault();
    }

    public function chargesAccount()
    {
        return $this->belongsTo(ChartOfAccount::class, 'charges_account_id')->withDefault();
    }

    public function receivedAccount()
    {
        return $this->belongsTo(ChartOfAccount::class, 'received_account_id')->withDefault();
    }

    public function location()
    {
        return $this->belongsTo(BusinessLocation::class, 'location_id')->withDefault();
    }

    public function scopeForBusiness($query, $businessId = null)
    {
        return $query->where('accounting_loans.business_id', $businessId ?: session('business.id'));
    }

    /**
     * Balance still owed, read from the loan's own liability account
     * (credits increase the debt, debits reduce it). Any manual journal
     * adjustment made to that account is therefore included too.
     */
    public function outstandingBalance(): float
    {
        $row = JournalEntry::where('chart_of_account_id', $this->liability_account_id)
            ->where('reversed', 0)
            ->selectRaw('COALESCE(SUM(credit),0) as cr, COALESCE(SUM(debit),0) as dr')
            ->first();

        return round((float) $row->cr - (float) $row->dr, 4);
    }

    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }

    public function lenderTypeLabel(): string
    {
        return self::lenderTypes()[$this->lender_type] ?? ucfirst((string) $this->lender_type);
    }
}
