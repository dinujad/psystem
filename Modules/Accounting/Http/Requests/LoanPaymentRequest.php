<?php

namespace Modules\Accounting\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class LoanPaymentRequest extends FormRequest
{
    public function authorize()
    {
        return $this->user()->can('accounting.loans.record_payment');
    }

    public function rules()
    {
        $businessId = (int) session('business.id');

        return [
            'payment_date' => ['required', 'date_format:Y-m-d'],
            'principal_amount' => ['nullable', 'numeric', 'min:0'],
            'interest_amount' => ['nullable', 'numeric', 'min:0'],
            'charges_amount' => ['nullable', 'numeric', 'min:0'],
            'paid_from_account_id' => ['required', Rule::exists('chart_of_accounts', 'id')->where(function ($q) use ($businessId) {
                $q->where('business_id', $businessId)->where('account_type', 'asset');
            })],
            'reference' => ['nullable', 'string', 'max:191'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function attributes()
    {
        return ['paid_from_account_id' => 'paid from account'];
    }
}
