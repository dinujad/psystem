<?php

namespace Modules\Accounting\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Accounting\Entities\Loan;

class LoanRequest extends FormRequest
{
    public function authorize()
    {
        $ability = $this->isMethod('post') && ! $this->route('id') ? 'accounting.loans.create' : 'accounting.loans.edit';

        return $this->user()->can($ability);
    }

    public function rules()
    {
        $businessId = (int) session('business.id');
        $coa = function (array $types) use ($businessId) {
            return Rule::exists('chart_of_accounts', 'id')->where(function ($q) use ($businessId, $types) {
                $q->where('business_id', $businessId)->whereIn('account_type', $types);
            });
        };

        return [
            'loan_no' => ['nullable', 'string', 'max:50'],
            'lender_name' => ['required', 'string', 'max:191'],
            'lender_type' => ['required', Rule::in(array_keys(Loan::lenderTypes()))],
            'facility_ref' => ['nullable', 'string', 'max:191'],
            'location_id' => ['required', Rule::exists('business_locations', 'id')->where('business_id', $businessId)],
            'is_existing_loan' => ['nullable', 'boolean'],
            'principal_amount' => ['required', 'numeric', 'gt:0'],
            'original_amount' => ['nullable', 'numeric', 'gt:0'],
            'interest_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'interest_method' => ['required', Rule::in(array_keys(Loan::interestMethods()))],
            'term_months' => ['nullable', 'integer', 'min:1', 'max:600'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'first_installment_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'received_account_id' => ['nullable', 'required_unless:is_existing_loan,1', $coa(['asset'])],
            'interest_account_id' => ['nullable', $coa(['expense'])],
            'charges_account_id' => ['nullable', $coa(['expense'])],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function attributes()
    {
        return [
            'principal_amount' => 'loan amount',
            'received_account_id' => 'received into account',
            'term_months' => 'term (months)',
        ];
    }
}
