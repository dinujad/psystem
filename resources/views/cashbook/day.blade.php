@extends('layouts.app')
@section('title', 'Cashbook day')

@section('css')
@include('delivery._styles')
@include('cashbook._styles')
@endsection

@section('content')
@php
    $money = function ($amount) { return number_format((float) $amount, 2); };
    $cash = array_filter($lines, function ($line) { return $line->is_cash; });
    $banks = array_filter($lines, function ($line) { return ! $line->is_cash; });
    $changed = array_filter($lines, function ($line) { return $line->moved; });
    $statusLabels = ['none' => 'Not started', 'open' => 'Open', 'closed' => 'Ended'];
    $statusTags = ['none' => 'pending', 'open' => 'transit', 'closed' => 'delivered'];
    $time = function ($value) { return $value ? date('d M, g:i A', strtotime($value)) : ''; };
@endphp
<div class="dlv cb">
    <div class="dlv-head">
        <div>
            <h1>Cashbook day</h1>
            <div class="dlv-muted">Count the cash, start the day, and settle it at the end</div>
        </div>
        <div class="dlv-actions no-print">
            <a href="{{ route('cashbook.index', ['book' => 'daily', 'period' => 'day', 'date' => $date]) }}" class="dlv-btn">See every entry</a>
            <button type="button" class="dlv-btn" onclick="window.print()">Print</button>
        </div>
    </div>

    @if($errors->any())
        <div class="dlv-note bad no-print">
            @foreach($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    @include('cashbook._tabs')

    <div class="cb-title">
        <a href="{{ route('cashbook.day', date('Y-m-d', strtotime($date.' -1 day'))) }}" class="dlv-btn no-print" aria-label="Day before">‹</a>
        <h2>{{ date('l, d F Y', strtotime($date)) }} <span class="dlv-tag {{ $statusTags[$status] }}">{{ $statusLabels[$status] }}</span></h2>
        @if($date < date('Y-m-d'))
            <a href="{{ route('cashbook.day', date('Y-m-d', strtotime($date.' +1 day'))) }}" class="dlv-btn no-print" aria-label="Day after">›</a>
        @endif
    </div>

    @if($openDay && $openDay->date !== $date)
        <div class="dlv-note bad no-print">
            {{ date('l, d F', strtotime($openDay->date)) }} was started but not ended.
            <a href="{{ route('cashbook.day', $openDay->date) }}">Go and end it</a>
        </div>
    @elseif($blocked)
        <div class="dlv-note no-print">{{ $blocked }}</div>
    @endif

    @if($status !== 'none')
        <div class="cb-sums">
            <div><span>Cash at start</span><b>{{ $money($totals->opening) }}</b></div>
            <div class="in"><span>Cash in</span><b>{{ $money($totals->in) }}</b></div>
            <div class="out"><span>Cash out</span><b>{{ $money($totals->out) }}</b></div>
            <div class="final"><span>Cash should be</span><b>{{ $money($totals->expected) }}</b></div>
            @if($status === 'closed')
                <div class="{{ $totals->short > 0 ? 'out' : '' }}">
                    <span>Cash counted</span><b>{{ $money($totals->counted) }}</b>
                </div>
            @endif
            <div><span>In bank accounts</span><b>{{ $money($totals->bank) }}</b></div>
        </div>
    @endif

    @if($changed)
        <div class="dlv-note bad">
            <strong>Changed after the day was ended.</strong>
            @foreach($changed as $line)
                <div>{{ $line->name }}: entries for this day now add up to {{ $money(abs($line->changed)) }} {{ $line->changed < 0 ? 'less' : 'more' }} than when it was ended.</div>
            @endforeach
        </div>
    @endif

    @if($problems)
        @include('cashbook._problems')
    @endif

    @if(! $hasCash)
        @include('cashbook._cash_accounts')
    @elseif($status === 'none')
        @if(! $blocked)
            @include('cashbook._start')
        @endif
    @else
        <div class="dlv-card cb-book">
            <div class="dlv-scroll">
                <table class="dlv-table">
                    <thead>
                        <tr>
                            <th>Account</th>
                            <th class="num">At start</th>
                            <th class="num">In</th>
                            <th class="num">Out</th>
                            <th class="num">{{ $status === 'closed' ? 'Should be' : 'Should be now' }}</th>
                            @if($status === 'closed')
                                <th class="num">Counted</th>
                                <th class="num">Difference</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                    @foreach(['Cash' => $cash, 'Bank accounts' => $banks] as $group => $groupLines)
                        @if($groupLines)
                            <tr class="cb-day"><td colspan="{{ $status === 'closed' ? 7 : 5 }}">{{ $group }}</td></tr>
                        @endif
                        @foreach($groupLines as $line)
                            <tr class="{{ $line->diff != 0 ? 'cb-bad' : '' }}">
                                <td>
                                    <strong>{{ $line->name }}</strong>
                                    @if($line->is_cash && abs($line->opening - $line->opening_expected) > 0.005)
                                        <div class="cb-sub">At start {{ $money(abs($line->opening - $line->opening_expected)) }} {{ $line->opening < $line->opening_expected ? 'less' : 'more' }} than expected</div>
                                    @endif
                                    @if($line->reason)
                                        <div class="cb-sub">{{ $line->reason }}</div>
                                    @endif
                                    @if($line->notes_count)
                                        <div class="cb-sub">
                                            @foreach(json_decode($line->notes_count, true) ?: [] as $note => $count)
                                                {{ $note === 'coins' ? 'Coins '.$money($count) : $note.' × '.$count }}{{ $loop->last ? '' : ', ' }}
                                            @endforeach
                                        </div>
                                    @endif
                                </td>
                                <td class="num">{{ $money($line->opening) }}</td>
                                <td class="num in">{{ $line->in > 0 ? $money($line->in) : '' }}</td>
                                <td class="num out">{{ $line->out > 0 ? $money($line->out) : '' }}</td>
                                <td class="num"><strong class="{{ $line->expected < 0 ? 'cb-red' : '' }}">{{ $money($line->expected) }}</strong></td>
                                @if($status === 'closed')
                                    <td class="num">{{ $line->closing === null ? 'Not checked' : $money($line->closing) }}</td>
                                    <td class="num">
                                        @if($line->closing === null)
                                        @elseif($line->diff == 0)
                                            <span class="dlv-tag delivered">Balanced</span>
                                        @else
                                            <span class="dlv-tag failed">{{ $line->diff < 0 ? 'Short' : 'Over' }} {{ $money(abs($line->diff)) }}</span>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        @if($status === 'open')
            @include('cashbook._end')
        @else
            @include('cashbook._ended')
        @endif
    @endif

    @if($bills)
        @include('cashbook._bills')
    @endif

    @if($hasCash)
        <details class="dlv-card no-print">
            <summary style="cursor:pointer;font-weight:800;">Accounts counted by hand: {{ implode(', ', array_column(array_filter($accounts, function ($a) { return $a->is_cash; }), 'name')) }}</summary>
            @include('cashbook._cash_accounts')
        </details>
    @endif
</div>
@endsection

@section('javascript')
<script>
(function () {
    var money = function (n) { return n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };

    // Compare the typed amount with what should be there.
    document.querySelectorAll('[data-count]').forEach(function (box) {
        var input = box.querySelector('[data-counted]');
        var result = box.querySelector('[data-result]');
        var reason = box.querySelector('[data-reason]');
        var expected = parseFloat(box.dataset.count);
        var show = function () {
            var empty = input.value === '';
            var diff = empty ? 0 : Math.round((parseFloat(input.value) - expected) * 100) / 100;
            result.className = 'dlv-tag ' + (empty ? '' : diff === 0 ? 'delivered' : 'failed');
            result.textContent = empty ? 'Not counted yet' : diff === 0 ? 'Balanced' : (diff < 0 ? 'Short ' : 'Over ') + money(Math.abs(diff));
            box.classList.toggle('cb-off', diff !== 0);
            if (reason) {
                reason.style.display = diff !== 0 ? '' : 'none';
                reason.querySelector('[data-why]').required = diff !== 0;
            }
        };
        input.addEventListener('input', show);
        box.querySelectorAll('[data-note]').forEach(function (note) {
            note.addEventListener('input', function () {
                var total = 0;
                box.querySelectorAll('[data-note]').forEach(function (n) { total += (parseFloat(n.value) || 0) * parseFloat(n.dataset.note); });
                input.value = total.toFixed(2);
                show();
            });
        });
        show();
    });

    document.querySelectorAll('.cb form[method=POST]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (form.dataset.ask && ! confirm(form.dataset.ask)) { event.preventDefault(); return; }
            form.querySelectorAll('button[type=submit]').forEach(function (b) { b.disabled = true; });
        });
    });
})();
</script>
@endsection
