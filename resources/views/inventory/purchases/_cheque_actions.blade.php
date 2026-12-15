{{--
    Buttons for one cheque. Needs:
    $purchaseId   purchase the cheque belongs to, or null for a cheque added on its own
    $chequeId, $state (pending / cleared / returned / settled / void), $number, $date (Y-m-d or ''), $accounts
    Optional: $needsAccount, true when an old cheque was saved without its bank account
--}}
@php
    $isPurchaseCheque = ! empty($purchaseId);
    $paidUrl = $isPurchaseCheque
        ? route('inventory.purchases.payments.mark_cheque_paid', [$purchaseId, $chequeId])
        : route('inventory.cheques.paid', $chequeId);
    $returnUrl = $isPurchaseCheque
        ? route('inventory.purchases.payments.return_cheque', [$purchaseId, $chequeId])
        : route('inventory.cheques.returned', $chequeId);
    $returnTitle = ['pending' => 'Returned / cancel', 'returned' => 'Pay / new cheque'][$state] ?? 'Returned by bank';
@endphp
@once
<style>
.chq-form { margin-top:8px; display:grid; gap:7px; width:230px; max-width:100%; padding:10px; border:1px solid #e5e7eb; border-radius:10px; background:#fafafa; }
.chq-form label { font-size:11px; font-weight:700; color:#6b7280; margin:0; }
.chq-input { border:1px solid #d1d5db; border-radius:8px; padding:6px 8px; font-size:12px; color:#111827; background:#fff; }
.chq-form .chq-input { width:100%; display:block; margin-top:2px; }
.chq-form:not([data-outcome="rebank"]) .chq-rebank, .chq-form:not([data-outcome="pay"]) .chq-pay { display:none; }
</style>
@endonce

@if($state === 'pending')
    <form method="POST" action="{{ $paidUrl }}" onsubmit="return confirm('Mark this cheque as paid by the bank?');" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
        @csrf
        <input type="date" name="cleared_on" value="{{ date('Y-m-d') }}" max="{{ date('Y-m-d') }}" required title="Date the bank paid the cheque" class="chq-input">
        @if(! empty($needsAccount))
            <select name="account_id" required title="Bank account the cheque is paid from" class="chq-input">
                <option value="">Bank account</option>
                @foreach($accounts as $accountId => $accountName)
                    @if(! empty($accountId))
                        <option value="{{ $accountId }}">{{ $accountName }}</option>
                    @endif
                @endforeach
            </select>
        @endif
        <button type="submit" class="rmp-btn" style="padding:6px 10px;background:#059669;">Mark paid</button>
    </form>
@endif

@if($isPurchaseCheque && in_array($state, ['cleared', 'returned'], true))
    <details>
        <summary class="rmp-btn rmp-btn-secondary" style="padding:6px 10px;">Reopen</summary>
        <form method="POST" class="chq-form" action="{{ route('inventory.purchases.payments.reopen_cheque', [$purchaseId, $chequeId]) }}"
              onsubmit="return confirm('Set this cheque as not paid yet? The purchase becomes due again.');">
            @csrf
            <label>Cheque number
                <input type="text" name="cheque_number" value="{{ $number }}" maxlength="60" required class="chq-input">
            </label>
            <label>Cheque date
                <input type="date" name="cheque_date" value="{{ $date }}" required class="chq-input">
            </label>
            <button type="submit" class="rmp-btn" style="padding:6px 10px;background:#b45309;justify-content:center;">Set as pending</button>
        </form>
    </details>
@endif

@if($state !== 'void' && ! ($isPurchaseCheque && $state === 'returned'))
    @php $defaultOutcome = $state === 'pending' || $state === 'returned' ? 'pay' : 'rebank'; @endphp
    <details>
        <summary class="rmp-btn rmp-btn-secondary" style="padding:6px 10px;">{{ $returnTitle }}</summary>
        <form method="POST" class="chq-form" data-outcome="{{ $defaultOutcome }}" action="{{ $returnUrl }}" onsubmit="return confirm('Save this change? The accounts are updated automatically.');">
            @csrf
            <label>What happens now?
                <select name="outcome" class="chq-input" onchange="this.form.setAttribute('data-outcome', this.value)">
                    <option value="pay" {{ $defaultOutcome === 'pay' ? 'selected' : '' }}>Cancel cheque, pay another way</option>
                    <option value="rebank" {{ $defaultOutcome === 'rebank' ? 'selected' : '' }}>Bank it again / new cheque</option>
                    <option value="owe">Cancel cheque, pay later</option>
                    @if(! $isPurchaseCheque)
                        <option value="void">Entered by mistake / nothing owed</option>
                    @endif
                </select>
            </label>
            <label>Date
                <input type="date" name="returned_on" value="{{ date('Y-m-d') }}" max="{{ date('Y-m-d') }}" required class="chq-input">
            </label>
            <label class="chq-pay">Paid by
                <select name="pay_method" class="chq-input">
                    <option value="cash">Cash</option>
                    <option value="bank">Bank transfer</option>
                    <option value="card">Card</option>
                </select>
            </label>
            <label class="chq-pay">Paid from account
                <select name="pay_account_id" class="chq-input">
                    <option value="">Select</option>
                    @foreach($accounts as $accountId => $accountName)
                        @if(! empty($accountId))
                            <option value="{{ $accountId }}">{{ $accountName }}</option>
                        @endif
                    @endforeach
                </select>
            </label>
            <label class="chq-pay">Reference (optional)
                <input type="text" name="pay_reference" maxlength="80" class="chq-input">
            </label>
            <label class="chq-rebank">Cheque number
                <input type="text" name="cheque_number" value="{{ $number }}" maxlength="60" class="chq-input">
            </label>
            <label class="chq-rebank">New cheque date
                <input type="date" name="cheque_date" value="{{ $date }}" class="chq-input">
            </label>
            <label>Reason (optional)
                <input type="text" name="return_reason" maxlength="150" placeholder="e.g. Not enough balance" class="chq-input">
            </label>
            <label>Bank charge (optional)
                <input type="number" name="bank_charge" min="0" step="0.01" placeholder="0.00" class="chq-input">
            </label>
            <button type="submit" class="rmp-btn" style="padding:6px 10px;background:#b91c1c;justify-content:center;">Save</button>
        </form>
    </details>
@endif
