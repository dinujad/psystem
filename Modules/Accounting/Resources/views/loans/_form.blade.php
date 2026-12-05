@php
    $val = function ($field, $default = null) use ($loan) {
        $current = $loan->getAttribute($field);
        if ($current instanceof \Carbon\Carbon) {
            $current = $current->format('Y-m-d');
        }
        return old($field, $current ?? $default);
    };
    $locked = !empty($hasPayments);
    $isExisting = (bool) $val('is_existing_loan', false);
@endphp

{{ csrf_field() }}

<h4 style="margin-top:0;">Lender</h4>
<div class="row">
    <div class="col-md-3">
        <div class="form-group">
            <label>Lender name *</label>
            <input type="text" name="lender_name" class="form-control" required maxlength="191"
                value="{{ $val('lender_name') }}" placeholder="e.g. Commercial Bank – Maharagama">
        </div>
    </div>
    <div class="col-md-3">
        <div class="form-group">
            <label>Lender type *</label>
            <select name="lender_type" class="form-control" required>
                @foreach ($lenderTypes as $key => $label)
                    <option value="{{ $key }}" {{ ($val('lender_type', 'bank') == $key) ? 'selected' : '' }}>{{ $label }}</option>
                @endforeach
            </select>
        </div>
    </div>
    <div class="col-md-3">
        <div class="form-group">
            <label>Lender's loan / facility no.</label>
            <input type="text" name="facility_ref" class="form-control" maxlength="191" value="{{ $val('facility_ref') }}">
        </div>
    </div>
    <div class="col-md-3">
        <div class="form-group">
            <label>Our loan no.</label>
            <input type="text" name="loan_no" class="form-control" maxlength="50" value="{{ $val('loan_no') }}"
                placeholder="Leave blank to number automatically">
        </div>
    </div>
</div>

<h4>Amount</h4>
@if ($locked)
    <div class="alert alert-info" style="padding:8px 12px;">
        Repayments are already recorded, so the amount, date, location and received-into account are locked.
        Delete the repayments first, or post an adjusting journal entry to the loan's account.
    </div>
@endif
<div class="row">
    <div class="col-md-12">
        <div class="checkbox" style="margin-top:0;">
            <label>
                <input type="hidden" name="is_existing_loan" value="0">
                <input type="checkbox" name="is_existing_loan" value="1" id="is_existing_loan" {{ ($isExisting) ? 'checked' : '' }} {{ ($locked) ? 'disabled' : '' }}>
                <b>This loan was taken before we started using this system</b>
                <span class="text-muted">— enter the balance still owed on the date below, not the original amount</span>
            </label>
            @if ($locked)
                <input type="hidden" name="is_existing_loan" value="{{ $isExisting ? 1 : 0 }}">
            @endif
        </div>
    </div>
    <div class="col-md-3">
        <div class="form-group">
            <label id="principal_label">{{ $isExisting ? 'Balance still owed *' : 'Loan amount received *' }}</label>
            <input type="number" step="0.01" min="0.01" name="principal_amount" class="form-control" required
                value="{{ $val('principal_amount') }}" {{ ($locked) ? 'readonly' : '' }}>
        </div>
    </div>
    <div class="col-md-3 existing-only" style="{{ $isExisting ? '' : 'display:none;' }}">
        <div class="form-group">
            <label>Original loan amount</label>
            <input type="number" step="0.01" min="0" name="original_amount" class="form-control"
                value="{{ $val('original_amount') }}" placeholder="For reference only">
        </div>
    </div>
    <div class="col-md-3">
        <div class="form-group">
            <label id="start_date_label">{{ $isExisting ? 'Balance as at *' : 'Date received *' }}</label>
            <input type="date" name="start_date" class="form-control" required value="{{ $val('start_date') }}" {{ ($locked) ? 'readonly' : '' }}>
        </div>
    </div>
    <div class="col-md-3">
        <div class="form-group">
            <label>Business location *</label>
            @if ($locked)
                <input type="hidden" name="location_id" value="{{ $val('location_id') }}">
            @endif
            <select name="location_id" class="form-control" required {{ ($locked) ? 'disabled' : '' }}>
                @foreach ($locations as $id => $name)
                    <option value="{{ $id }}" {{ ($val('location_id') == $id) ? 'selected' : '' }}>{{ $name }}</option>
                @endforeach
            </select>
        </div>
    </div>
    <div class="col-md-3 new-only" style="{{ $isExisting ? 'display:none;' : '' }}">
        <div class="form-group">
            <label>Received into (bank / cash) *</label>
            @if ($locked && !$isExisting)
                <input type="hidden" name="received_account_id" value="{{ $val('received_account_id') }}">
            @endif
            <select name="received_account_id" class="form-control" {{ ($locked) ? 'disabled' : '' }}>
                <option value="">— Select account —</option>
                @foreach ($bankAccounts as $account)
                    <option value="{{ $account->id }}" {{ ($val('received_account_id') == $account->id) ? 'selected' : '' }}>
                        {{ $account->name }}@if ($account->gl_code) ({{ $account->gl_code }})@endif
                    </option>
                @endforeach
            </select>
            <p class="help-block small">The bank balance goes up by the loan amount.</p>
        </div>
    </div>
</div>

<h4>Terms</h4>
<div class="row">
    <div class="col-md-3">
        <div class="form-group">
            <label>Interest rate (% per year)</label>
            <input type="number" step="0.0001" min="0" max="100" name="interest_rate" class="form-control"
                value="{{ $val('interest_rate', 0) }}">
        </div>
    </div>
    <div class="col-md-3">
        <div class="form-group">
            <label>Interest method *</label>
            <select name="interest_method" class="form-control" required>
                @foreach ($interestMethods as $key => $label)
                    <option value="{{ $key }}" {{ ($val('interest_method', 'reducing') == $key) ? 'selected' : '' }}>{{ $label }}</option>
                @endforeach
            </select>
        </div>
    </div>
    <div class="col-md-3">
        <div class="form-group">
            <label id="term_label">{{ $isExisting ? 'Months remaining' : 'Term (months)' }}</label>
            <input type="number" step="1" min="1" max="600" name="term_months" class="form-control"
                value="{{ $val('term_months') }}" placeholder="Leave blank if no fixed term">
        </div>
    </div>
    <div class="col-md-3">
        <div class="form-group">
            <label>First installment due</label>
            <input type="date" name="first_installment_date" class="form-control" value="{{ $val('first_installment_date') }}">
            <p class="help-block small">Default: one month after the date above.</p>
        </div>
    </div>
</div>

<h4>Accounts <small>optional — defaults are created automatically</small></h4>
<div class="row">
    <div class="col-md-4">
        <div class="form-group">
            <label>Interest goes to</label>
            <select name="interest_account_id" class="form-control">
                <option value="">Loan Interest Expense (automatic)</option>
                @foreach ($expenseAccounts as $account)
                    <option value="{{ $account->id }}" {{ ($val('interest_account_id') == $account->id) ? 'selected' : '' }}>{{ $account->name }}</option>
                @endforeach
            </select>
        </div>
    </div>
    <div class="col-md-4">
        <div class="form-group">
            <label>Bank charges / penalties go to</label>
            <select name="charges_account_id" class="form-control">
                <option value="">Bank Charges (automatic)</option>
                @foreach ($expenseAccounts as $account)
                    <option value="{{ $account->id }}" {{ ($val('charges_account_id') == $account->id) ? 'selected' : '' }}>{{ $account->name }}</option>
                @endforeach
            </select>
        </div>
    </div>
    <div class="col-md-4">
        <div class="form-group">
            <label>Notes</label>
            <textarea name="notes" class="form-control" rows="2" maxlength="2000">{{ $val('notes') }}</textarea>
        </div>
    </div>
</div>

<script>
        (function () {
            var box = document.getElementById('is_existing_loan');
            if (!box) { return; }
            function apply() {
                var existing = box.checked;
                document.querySelectorAll('.existing-only').forEach(function (el) { el.style.display = existing ? '' : 'none'; });
                document.querySelectorAll('.new-only').forEach(function (el) { el.style.display = existing ? 'none' : ''; });
                document.getElementById('principal_label').textContent = existing ? 'Balance still owed *' : 'Loan amount received *';
                document.getElementById('start_date_label').textContent = existing ? 'Balance as at *' : 'Date received *';
                document.getElementById('term_label').textContent = existing ? 'Months remaining' : 'Term (months)';
            }
            box.addEventListener('change', apply);
        })();
</script>
