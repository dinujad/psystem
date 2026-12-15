<form method="POST" action="{{ route('cashbook.day.cash_accounts') }}" class="{{ $hasCash ? '' : 'dlv-card no-print' }}" style="{{ $hasCash ? 'margin-top:14px;' : '' }}">
    @csrf
    @if(! $hasCash)
        <h2>Which accounts hold cash you count by hand?</h2>
        <p class="dlv-muted">Tick your cash drawer. The others are treated as bank accounts and filled in from the system.</p>
    @endif
    @foreach($accounts as $id => $account)
        <label class="cb-check">
            <input type="checkbox" name="accounts[]" value="{{ $id }}" {{ $account->is_cash ? 'checked' : '' }}>
            {{ $account->name }}
        </label>
    @endforeach
    <label class="dlv-field" style="max-width:320px;margin-top:12px;">Or make a new cash account
        <input type="text" name="name" maxlength="100" placeholder="Cash in Hand">
    </label>
    <button type="submit" class="dlv-btn {{ $hasCash ? '' : 'main' }}" style="margin-top:14px;">Save</button>
</form>
