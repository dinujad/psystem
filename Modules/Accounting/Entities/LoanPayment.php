<?php

namespace Modules\Accounting\Entities;

use Illuminate\Database\Eloquent\Model;

class LoanPayment extends Model
{
    protected $table = 'accounting_loan_payments';

    protected $guarded = ['id'];

    protected $casts = [
        'payment_date' => 'date',
        'principal_amount' => 'float',
        'interest_amount' => 'float',
        'charges_amount' => 'float',
        'total_amount' => 'float',
    ];

    public function loan()
    {
        return $this->belongsTo(Loan::class, 'loan_id');
    }

    public function paidFromAccount()
    {
        return $this->belongsTo(ChartOfAccount::class, 'paid_from_account_id')->withDefault();
    }
}
