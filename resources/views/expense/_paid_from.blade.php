{{--
    Says which account the money will leave. Filled by expense_paid_from() in app.js.
    Optional: $method_field, $amount_field (selectors), $defaults (method => account), $cheque_later (debited when the cheque clears)
--}}
@php
    $paid_from_accounts = app(\App\Services\PaidFrom::class)->forForm((int) session('user.business_id'));
@endphp
@if(! empty($paid_from_accounts))
    <div class="col-md-12">
        <div class="paid-from-box"
            data-accounts="{{ json_encode($paid_from_accounts) }}"
            data-editing="{{ ! empty($editing) ? 1 : 0 }}"
            data-refund="{{ ! empty($is_refund) ? 1 : 0 }}"
            data-set-default="{{ ! empty($set_default) ? 1 : 0 }}"
            data-method="{{ $method_field ?? 'select.payment_types_dropdown' }}"
            data-amount="{{ $amount_field ?? 'input.payment-amount, input.payment_amount' }}"
            data-defaults="{{ json_encode((object) ($defaults ?? [])) }}"
            data-text-cheque="{{ ! empty($cheque_later) ? __('expense.paid_from_cheque_later') : '' }}"
            data-text-out="{{ __('expense.paid_from_will_debit') }}"
            data-text-in="{{ __('expense.paid_from_will_credit') }}"
            data-text-choose="{{ __('expense.paid_from_required') }}"
            data-text-due="{{ __('expense.paid_from_no_payment') }}"
            data-text-balance="{{ __('expense.paid_from_balance_after') }}"
            data-text-low="{{ __('expense.paid_from_low_balance') }}"
            style="display:none; margin-bottom:15px; padding:10px 14px; border-radius:6px; border:1px solid #d5dbe3; background:#f6f8fb; font-size:14px;"></div>
    </div>
@endif
