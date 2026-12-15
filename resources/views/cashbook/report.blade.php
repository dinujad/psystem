@extends('layouts.app')
@section('title', 'Cashbook day report')

@section('css')
@include('delivery._styles')
@include('cashbook._styles')
@endsection

@section('content')
@php
    $money = function ($amount) { return number_format((float) $amount, 2); };
    $isRange = $period['type'] === 'range';
    $today = date('Y-m-d');
    $focus = $today >= $period['from'] && $today <= $period['to'] ? $today : $period['from'];
    $current = $isRange ? ['period' => 'range', 'from' => $period['from'], 'to' => $period['to']] : ['period' => $period['type'], 'date' => $period['from']];
    $link = function (array $change) use ($current, $show) { return route('cashbook.report', array_merge($current, ['show' => $show], $change)); };
@endphp
<div class="dlv cb">
    <div class="dlv-head">
        <div>
            <h1>Cashbook day report</h1>
            <div class="dlv-muted">Which days were ended, which did not balance, and why</div>
        </div>
        <div class="dlv-actions no-print">
            <a href="{{ $link(['export' => 'csv']) }}" class="dlv-btn">Download for Excel</a>
            <button type="button" class="dlv-btn" onclick="window.print()">Print</button>
        </div>
    </div>

    @include('cashbook._tabs')

    <div class="dlv-card cb-filter no-print">
        <div class="cb-period" style="margin-bottom:{{ $isRange ? '12px' : '0' }};">
            @foreach(['day' => 'Daily', 'week' => 'Weekly', 'month' => 'Monthly', 'range' => 'Date range'] as $key => $label)
                <a href="{{ $link(['period' => $key, 'date' => $focus, 'from' => $period['from'], 'to' => $period['to']]) }}" class="{{ $period['type'] === $key ? 'on' : '' }}">{{ $label }}</a>
            @endforeach
        </div>
        @if($isRange)
            <form method="GET" action="{{ route('cashbook.report') }}" class="cb-form">
                <input type="hidden" name="period" value="range">
                <input type="hidden" name="show" value="{{ $show }}">
                <label>From <input type="date" name="from" value="{{ $period['from'] }}"></label>
                <label>To <input type="date" name="to" value="{{ $period['to'] }}"></label>
                <button type="submit" class="dlv-btn main">Show</button>
            </form>
        @endif
    </div>

    <div class="cb-title">
        @if($period['prev'])
            <a href="{{ $link(['date' => $period['prev']]) }}" class="dlv-btn no-print" aria-label="Earlier">‹</a>
        @endif
        <h2>{{ $period['label'] }}</h2>
        @if($period['next'])
            <a href="{{ $link(['date' => $period['next']]) }}" class="dlv-btn no-print" aria-label="Later">›</a>
        @endif
    </div>

    <div class="cb-sums">
        <div class="in"><span>Days with no problem</span><b>{{ $balanced }}</b></div>
        <div class="{{ $counts['problem'] ? 'out' : '' }}"><span>Days to check</span><b>{{ $counts['problem'] }}</b></div>
        <div class="{{ $short > 0 ? 'out' : '' }}"><span>Total short</span><b>{{ $money($short) }}</b></div>
        <div class="{{ $over > 0 ? 'out' : '' }}"><span>Total over</span><b>{{ $money($over) }}</b></div>
    </div>

    <div class="dlv-tabs no-print">
        @foreach(['all' => 'All days', 'problem' => 'To check', 'closed' => 'Ended', 'open' => 'Open', 'missing' => 'Not started'] as $key => $label)
            <a href="{{ $link(['show' => $key]) }}" class="{{ $show === $key ? 'on' : '' }}">{{ $label }} {{ $counts[$key] }}</a>
        @endforeach
    </div>

    <div class="dlv-card cb-book">
        @if(! $rows)
            <div class="cb-empty">No days to show for this period.</div>
        @else
        <div class="dlv-scroll">
            <table class="dlv-table">
                <thead>
                    <tr>
                        <th>Day</th>
                        <th>Result</th>
                        <th class="num">Cash at start</th>
                        <th class="num">Cash in</th>
                        <th class="num">Cash out</th>
                        <th class="num">Should be</th>
                        <th class="num">Counted</th>
                        <th class="num">In banks</th>
                    </tr>
                </thead>
                <tbody>
                @foreach($rows as $row)
                    <tr class="{{ $row->ok || $row->status === 'open' ? '' : 'cb-bad' }}">
                        <td>
                            <a href="{{ route('cashbook.day', $row->date) }}">{{ date('D, d M Y', strtotime($row->date)) }}</a>
                            @if($row->closed_by)
                                <div class="cb-sub">Ended by {{ $row->closed_by }}, {{ date('d M g:i A', strtotime($row->closed_at)) }}</div>
                            @elseif($row->opened_by)
                                <div class="cb-sub">Started by {{ $row->opened_by }}, {{ date('g:i A', strtotime($row->opened_at)) }}</div>
                            @endif
                        </td>
                        <td>
                            @if($row->status === 'missing')
                                <span class="dlv-tag failed">Not started</span>
                                <div class="cb-sub">Money moved on this day</div>
                            @elseif($row->status === 'open')
                                <span class="dlv-tag transit">Open</span>
                            @elseif($row->ok)
                                <span class="dlv-tag delivered">Balanced</span>
                            @endif
                            @if($row->short > 0)
                                <span class="dlv-tag failed">Short {{ $money($row->short) }}</span>
                            @endif
                            @if($row->over > 0)
                                <span class="dlv-tag failed">Over {{ $money($row->over) }}</span>
                            @endif
                            @foreach($row->reasons as $reason)
                                <div class="cb-sub">{{ $reason }}</div>
                            @endforeach
                            @if($row->changed)
                                <div class="cb-red">Changed after it was ended</div>
                            @endif
                            @if($row->no_account > 0)
                                <div class="cb-red">Payments with no account: {{ $money($row->no_account) }}</div>
                            @endif
                            @if($row->reopened)
                                <div class="cb-sub">Reopened {{ $row->reopened }} {{ $row->reopened === 1 ? 'time' : 'times' }}</div>
                            @endif
                        </td>
                        @if($row->status === 'missing')
                            <td colspan="6"></td>
                        @else
                            <td class="num">{{ $money($row->opening) }}</td>
                            <td class="num in">{{ $money($row->in) }}</td>
                            <td class="num out">{{ $money($row->out) }}</td>
                            <td class="num"><strong>{{ $money($row->expected) }}</strong></td>
                            <td class="num">{{ $row->status === 'closed' ? $money($row->counted) : '' }}</td>
                            <td class="num">{{ $money($row->bank) }}</td>
                        @endif
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @endif
    </div>
</div>
@endsection
