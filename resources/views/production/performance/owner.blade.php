@extends('layouts.app')
@section('title', 'Owner view')

@section('css')
@include('production.performance._style')
<style>
.ow { max-width:640px; }
.ow .pp-tiles { grid-template-columns:repeat(2,minmax(0,1fr)); }
.ow .pp-tile { min-width:0; overflow-wrap:anywhere; }
.ow .pp-tile b { font-size:22px; }
.ow-person { display:flex; justify-content:space-between; gap:10px; align-items:center; padding:9px 0; border-top:1px solid #f0f1f3; }
.ow-person:first-of-type { border-top:0; }
</style>
@endsection

@section('content')
@php $dur = fn ($m) => \App\ProductionJobStage::duration((int) $m); $states = \App\Services\ProductionPerformance::STATES; $live = $o['live']; @endphp
<div class="pp ow">
    <h1>Today, {{ now()->format('D d M, h:i A') }}</h1>
    <p class="pp-sub"><a href="{{ route('production.performance') }}">Full Production Performance</a></p>

    @if($o['help']->isNotEmpty())
    <div class="pp-card" style="border-color:#b91c1c;">
        <h2>Asking for help ({{ $o['help']->count() }})</h2>
        @include('production.performance._help_rows', ['rows' => $o['help']])
    </div>
    @endif

    <div class="pp-tiles">
        <div class="pp-tile"><b>Rs. {{ number_format($o['sales']['total'], 0) }}</b><span>{{ $o['sales']['n'] }} sales today</span></div>
        <div class="pp-tile"><b>Rs. {{ number_format($o['sales']['paid'], 0) }}</b><span>Money received</span></div>
        <div class="pp-tile"><b>Rs. {{ number_format($o['sales']['expenses'], 0) }}</b><span>Expenses</span></div>
        <div class="pp-tile"><b>{{ $o['jobs']['done'] }}</b><span>Jobs finished today</span></div>
        <div class="pp-tile"><b>{{ $o['jobs']['open'] }}</b><span>Open jobs, {{ $o['jobs']['due'] }} due today</span></div>
        <div class="pp-tile"><b class="{{ $o['jobs']['late'] ? 'pp-bad' : '' }}">{{ $o['jobs']['late'] }}</b><span>Past the due date{{ $o['jobs']['hold'] ? ', '.$o['jobs']['hold'].' on hold' : '' }}</span></div>
    </div>

    <div class="pp-card">
        <h2>{{ $live['count']['working'] }} on work, {{ $live['count']['system'] }} in the system, {{ $live['count']['free'] }} free, {{ $live['count']['break'] }} on break</h2>
        @foreach($live['rows'] as $r)
        @if(! in_array($r['state'], ['out', 'leave'], true))
        <div class="ow-person">
            <div style="min-width:0;"><b>{{ $r['name'] }}</b><br>
                <small class="pp-dim">@if($r['doing']){{ $r['doing'][0]['label'] }}@elseif(! empty($r['system']['page']) && $r['state'] === 'system'){{ $r['system']['page'] }}@else{{ $r['sections'] ?: 'Office' }}@endif</small></div>
            <div style="text-align:right;"><span class="pp-state {{ $r['state'] }}">{{ $states[$r['state']] }}</span>@if($r['since'])<br><small>{{ $dur($r['minutes']) }}</small>@endif
                @if(! empty($r['ot']))<br><span class="pp-ot">OT {{ $dur($r['ot']['minutes']) }}</span>@endif</div>
        </div>
        @endif
        @endforeach
        @if($live['count']['out'] + $live['count']['leave'])<p class="pp-dim" style="margin:8px 0 0;">Not in: {{ $live['count']['out'] }}, on leave: {{ $live['count']['leave'] }}</p>@endif
    </div>

    @if($live['alerts'] || $o['left'])
    <div class="pp-card">
        <h2>Needs a look</h2>
        <ul class="pp-alerts">
            @foreach(array_slice($live['alerts'], 0, 8) as $alert)<li>{{ $alert }}</li>@endforeach
            @if($o['left'])<li><a href="{{ route('production.performance', ['tab' => 'unfinished']) }}">{{ $o['left'] }} unfinished work waiting for a decision</a></li>@endif
        </ul>
    </div>
    @endif

    @if($o['watch']->isNotEmpty())
    <div class="pp-card">
        <h2>Watch today</h2>
        @foreach($o['watch'] as $a)
        <div class="ow-person"><span>{{ $a->label }}</span><small class="pp-dim">{{ date('h:i A', strtotime($a->at)) }}</small></div>
        @endforeach
        <p style="margin:8px 0 0;"><a href="{{ route('production.performance', ['tab' => 'watch', 'period' => 'today']) }}">See everything</a></p>
    </div>
    @endif
</div>
@endsection

@section('javascript')
@include('production.performance._work_js')
<script>setInterval(function () { if (!document.hidden) { location.reload(); } }, 120000);</script>
@endsection
