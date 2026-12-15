@php $today = date('Y-m-d'); @endphp
<form method="POST" action="{{ route('cashbook.jobs.link') }}" class="dlv-card no-print" id="cb-job" style="display:none;">
    @csrf
    <input type="hidden" name="sale_id" value="">
    <h2>Production job for invoice <span data-invoice></span></h2>
    <label class="dlv-field">Job
        <select name="job_id" required>
            <option value="">Choose a job</option>
            @foreach($openJobs as $job)
                <option value="{{ $job->id }}" data-phone="{{ substr(preg_replace('/\D+/', '', (string) $job->customer_phone), -9) }}">{{ $job->job_number }} · {{ $job->customer_name }} · {{ $job->title }}</option>
            @endforeach
        </select>
        <small>Jobs with the same phone number as the customer are listed first.</small>
    </label>
    <div class="dlv-actions" style="margin-top:14px;">
        <button type="submit" class="dlv-btn main">Link job</button>
        <button type="button" class="dlv-btn" data-close>Cancel</button>
    </div>
</form>

<div class="cb-two">
    <form method="POST" action="{{ route('cashbook.staff.store') }}" class="dlv-card no-print">
        @csrf
        <h2>Staff advance</h2>
        <div class="dlv-grid">
            <label class="dlv-field">Staff member
                <select name="user_id" required>
                    <option value="">Choose</option>
                    @foreach($staff as $id => $name)
                        <option value="{{ $id }}" {{ (string) old('user_id') === (string) $id ? 'selected' : '' }}>{{ $name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="dlv-field">What happened
                <select name="type" id="cb-staff-type">
                    @foreach(['given' => 'Advance given', 'returned' => 'Paid back in cash', 'salary' => 'Taken from salary'] as $key => $label)
                        <option value="{{ $key }}" {{ old('type') === $key ? 'selected' : '' }}>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="dlv-field">Amount (Rs.)
                <input type="number" name="amount" min="0.01" step="0.01" required>
            </label>
            <label class="dlv-field">Date
                <input type="date" name="date" value="{{ old('date', $today) }}" max="{{ $today }}" required>
            </label>
            <label class="dlv-field" id="cb-staff-account">Account
                <select name="account_id" required>
                    <option value="">Choose</option>
                    @foreach($accounts as $id => $name)
                        <option value="{{ $id }}" {{ (string) old('account_id') === (string) $id ? 'selected' : '' }}>{{ $name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="dlv-field">Note (optional)
                <input type="text" name="note" maxlength="150" value="{{ old('note') }}">
            </label>
        </div>
        <button type="submit" class="dlv-btn main">Save</button>
    </form>

    <div class="dlv-card">
        <h2>Staff who still owe</h2>
        @if($staffBalances)
            <table class="dlv-facts">
                @foreach($staffBalances as $person)
                    <tr>
                        <td>{{ $person->name }}</td>
                        <td>{{ $money($person->owes) }}</td>
                    </tr>
                @endforeach
            </table>
        @else
            <p class="dlv-muted">No staff advances are open.</p>
        @endif
    </div>
</div>
