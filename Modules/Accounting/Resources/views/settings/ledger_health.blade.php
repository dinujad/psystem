@extends('accounting::settings.layout')

@section('tab-title', 'Ledger health')

@section('tab-content')
    <h4 style="margin-top:0;">Ledger health</h4>
    <p class="text-muted">
        In correct double-entry books every journal has equal debits and credits, so the totals below must match.
        Older versions of the system wrote some one-sided entries (opening balances, mapped sales/purchases/expenses);
        <b>Repair</b> re-posts them correctly.
    </p>

    <table class="table table-bordered" style="max-width:700px;">
        <tr>
            <th style="width:55%;">Total debits</th>
            <td class="text-right">{{ number_format($health['total_debit'], 2) }}</td>
        </tr>
        <tr>
            <th>Total credits</th>
            <td class="text-right">{{ number_format($health['total_credit'], 2) }}</td>
        </tr>
        <tr class="{{ abs($health['difference']) < 0.01 ? 'success' : 'danger' }}">
            <th>Difference (must be 0)</th>
            <td class="text-right"><b>{{ number_format($health['difference'], 2) }}</b></td>
        </tr>
        <tr class="{{ $health['unbalanced_count'] ? 'warning' : '' }}">
            <th>Journals that do not balance</th>
            <td class="text-right">{{ $health['unbalanced_count'] }}</td>
        </tr>
        <tr class="{{ $health['legacy_count'] ? 'warning' : '' }}">
            <th>Old one-sided sales / purchase / expense lines</th>
            <td class="text-right">{{ $health['legacy_count'] }}</td>
        </tr>
        <tr class="{{ $health['opening_mismatch'] ? 'warning' : '' }}">
            <th>Accounts whose opening balance is posted wrongly</th>
            <td class="text-right">{{ $health['opening_mismatch'] }}</td>
        </tr>
    </table>

    <h5><b>Automatic posting</b></h5>
    <table class="table table-condensed" style="max-width:700px;">
        @foreach ($mapped as $label => $account)
            <tr>
                <td style="width:55%;">{{ $label }}</td>
                <td>
                    @if ($account)
                        posted to <b>{{ $account }}</b>
                    @else
                        <span class="text-muted">not posted — choose an account under Transactions</span>
                    @endif
                </td>
            </tr>
        @endforeach
    </table>
    <p class="text-muted small">
        Sales post Dr Accounts Receivable / Cr the sales account; customer payments Dr bank/cash / Cr Accounts Receivable.
        Purchases and expenses post Dr the chosen account / Cr Accounts Payable; their payments Dr Accounts Payable / Cr bank/cash.
        Bank/cash is the chart account linked to the payment's Payment Account (Chart of Accounts → edit → Payment account), otherwise "Cash on Hand".
    </p>

    @if (session('repair_result'))
        @php $r = session('repair_result'); @endphp
        <div class="alert alert-info">
            Last repair: {{ $r['transactions'] }} transactions re-posted, {{ $r['opening_balances'] }} opening balances re-posted,
            {{ $r['removed_legacy'] }} old lines removed, {{ $r['suspense'] }} journals balanced to Suspense,
            {{ $r['locations'] }} lines given a location.
        </div>
    @endif

    @if (!$health['healthy'])
        <form method="post" action="{{ url('accounting/settings/ledger_health/repair') }}"
            onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').innerText = 'Repairing… please wait';">
            {{ csrf_field() }}
            <button type="submit" class="btn btn-primary"><i class="fa fa-wrench"></i> Repair ledger</button>
            <span class="text-muted small" style="margin-left:8px;">Can take a few minutes for many sales. Safe to run more than once.</span>
        </form>
    @else
        <div class="alert alert-success" style="max-width:700px;"><i class="fa fa-check"></i> The ledger balances.</div>
    @endif

    <p class="text-muted small" style="margin-top:12px;">
        Lines the repair could not place go to <b>Suspense (needs review)</b>. Open that account in the Chart of Accounts and move
        each amount to the right account with a journal entry.
    </p>
@endsection
