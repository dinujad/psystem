{{-- Add a cheque that has no purchase in the system. Needs: $suppliers, $accounts, $chargeAccounts --}}
@php
    $oldPurpose = old('purpose', 'old_bill');
    $typeNames = ['expense' => 'Expenses', 'liability' => 'Liabilities', 'asset' => 'Assets', 'equity' => 'Equity', 'income' => 'Income'];
@endphp
<style>
.chq-add { display:grid; grid-template-columns:repeat(auto-fit,minmax(210px,1fr)); gap:12px; margin-top:14px; padding:16px; border:1px dashed #93c5fd; border-radius:12px; background:#f8fbff; }
.chq-add label { font-size:11px; font-weight:700; color:#6b7280; margin:0; }
.chq-add input, .chq-add select { display:block; width:100%; margin-top:3px; border:1px solid #d1d5db; border-radius:8px; padding:8px; font-size:13px; color:#111827; background:#fff; }
.chq-add .chq-wide { grid-column:1 / -1; }
.chq-add:not([data-purpose="account"]) .chq-charge { display:none; }
.chq-add .chq-help { font-size:12px; color:#6b7280; line-height:1.6; }
</style>
<details style="margin-top:14px;" {{ old('purpose') ? 'open' : '' }}>
    <summary class="rmp-btn">+ Add cheque without a purchase</summary>
    <form method="POST" action="{{ route('inventory.cheques.store') }}" class="chq-add" data-purpose="{{ $oldPurpose }}">
        @csrf
        <label class="chq-wide">What was this cheque for?
            <select name="purpose" onchange="this.form.setAttribute('data-purpose', this.value)">
                <option value="old_bill" {{ $oldPurpose === 'old_bill' ? 'selected' : '' }}>Old supplier bill that is not in this system</option>
                <option value="supplier_balance" {{ $oldPurpose === 'supplier_balance' ? 'selected' : '' }}>Supplier balance already entered in Accounts Payable</option>
                <option value="account" {{ $oldPurpose === 'account' ? 'selected' : '' }}>Rent, tax, machine or other: pick the account</option>
            </select>
        </label>
        <label class="chq-charge chq-wide">Account it was for
            <select name="debit_account_id">
                <option value="">Select</option>
                @foreach($chargeAccounts as $type => $group)
                    <optgroup label="{{ $typeNames[$type] ?? ucfirst($type) }}">
                        @foreach($group as $account)
                            <option value="{{ $account->id }}" {{ (string) old('debit_account_id') === (string) $account->id ? 'selected' : '' }}>{{ $account->name }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
            </select>
        </label>
        <label>Supplier
            <select name="contact_id">
                <option value="">Not a supplier</option>
                @foreach($suppliers as $supplierId => $supplierName)
                    @if(! empty($supplierId))
                        <option value="{{ $supplierId }}" {{ (string) old('contact_id') === (string) $supplierId ? 'selected' : '' }}>{{ $supplierName }}</option>
                    @endif
                @endforeach
            </select>
        </label>
        <label>Or paid to (name)
            <input type="text" name="payee" value="{{ old('payee') }}" maxlength="150" placeholder="If not a supplier">
        </label>
        <label>Amount (Rs.)
            <input type="number" name="amount" value="{{ old('amount') }}" min="0.01" step="0.01" required>
        </label>
        <label>Cheque number
            <input type="text" name="cheque_number" value="{{ old('cheque_number') }}" maxlength="60" required>
        </label>
        <label>Cheque date
            <input type="date" name="cheque_date" value="{{ old('cheque_date') }}" required>
        </label>
        <label>Date given (optional)
            <input type="date" name="issue_date" value="{{ old('issue_date') }}" max="{{ date('Y-m-d') }}">
        </label>
        <label>Cheque is from bank account
            <select name="account_id" required>
                <option value="">Select</option>
                @foreach($accounts as $accountId => $accountName)
                    @if(! empty($accountId))
                        <option value="{{ $accountId }}" {{ (string) old('account_id') === (string) $accountId ? 'selected' : '' }}>{{ $accountName }}</option>
                    @endif
                @endforeach
            </select>
        </label>
        <label>Note (optional)
            <input type="text" name="note" value="{{ old('note') }}" maxlength="190" placeholder="e.g. Old bill no. 1250">
        </label>
        <div class="chq-wide chq-help">
            Adding the cheque records the amount under <strong>Cheques Payable</strong>. The bank balance goes down only when you press "Mark paid".
            If the purchase is in the system, add the cheque from that purchase instead.
        </div>
        <div class="chq-wide"><button type="submit" class="rmp-btn">Save cheque</button></div>
    </form>
</details>
