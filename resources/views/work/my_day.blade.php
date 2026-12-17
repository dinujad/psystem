@extends('layouts.app')
@section('title', 'My day')

@section('css')
@include('production.performance._style')
@endsection

@section('content')
@php
    $dur = fn ($m) => \App\ProductionJobStage::duration((int) $m);
    $states = \App\Services\ProductionPerformance::STATES;
    $day = $live['day'] ?? null;
@endphp
<div class="pp" style="max-width:900px;">
    <h1>My day, {{ now()->format('D d M') }}</h1>
    <p class="pp-sub">
        @if($live)
        <span class="pp-state {{ $live['state'] }}">{{ $states[$live['state']] }}</span>
        {{ $live['in'] ? 'In at '.$live['in'] : 'Not marked in yet' }}{{ $live['late'] ? ', '.$dur($live['late']).' late' : '' }}{{ $live['out'] ? ', out at '.$live['out'] : '' }}
        @if($ot) <span class="pp-ot">OT {{ $dur($ot['minutes']) }}, the shift ended at {{ $ot['shift_end'] }}</span>@endif
        @endif
    </p>
    @if($day)
    <div class="pp-tiles">
        <div class="pp-tile"><b>{{ $dur(($day['job'] + $day['todo']) / 60) }}</b><span>Worked on jobs and to-dos</span></div>
        <div class="pp-tile"><b>{{ $dur($day['system'] / 60) }}</b><span>In the system</span></div>
        <div class="pp-tile"><b>{{ $dur($day['break'] / 60) }}</b><span>Breaks</span></div>
        <div class="pp-tile"><b>{{ $dur($day['free'] / 60) }}</b><span>Free</span></div>
        <div class="pp-tile"><b>{{ $me && $me['rank'] ? $me['rank'].' of '.$ranked : '-' }}</b><span>My place this week{{ $me ? ', '.$me['score'].' points' : '' }}</span></div>
    </div>
    @if($day['segments'])
    @php
        $open = min(8, (int) date('G', $day['in'] ?: strtotime('today 08:00')));
        $close = max(18, min(24, (int) date('G', $day['out'] ?: time()) + 1));
    @endphp
    <div class="pp-card">@include('production.performance._strip', ['day' => $day, 'date' => now()->toDateString(), 'open' => $open, 'close' => $close])
        <div class="pp-dim" style="display:flex;justify-content:space-between;font-size:12px;margin-top:4px;"><span>{{ $open % 12 ?: 12 }} {{ $open < 12 ? 'AM' : 'PM' }}</span><span>{{ $close % 12 ?: 12 }} {{ $close % 24 < 12 ? 'AM' : 'PM' }}</span></div>
        <div class="pp-legend"><span><i class="pp-job"></i>Production</span><span><i class="pp-todo"></i>To-do</span><span><i class="pp-system"></i>In the system</span><span><i class="pp-break"></i>Break</span><span><i class="pp-free"></i>Free</span></div>
    </div>
    @endif
    @endif

    <div style="display:flex;flex-wrap:wrap;gap:10px;margin-bottom:16px;">
        <button type="button" class="pp-btn main" style="background:#b91c1c;border-color:#b91c1c;" onclick="HelpUi.open()">Ask for help</button>
        <a class="pp-btn" href="{{ route('employee-todos.my-week') }}">My week</a>
        <a class="pp-btn" href="{{ route('production.performance.mine') }}">My performance</a>
    </div>

    @include('partials.my_tasks_card')

    @if($help->isNotEmpty())
    <div class="pp-card">
        <h2>Help asked today</h2>
        @foreach($help as $h)
        <div class="pp-row"><span><b>{{ \App\HelpRequest::KINDS[$h->kind] ?? '' }}</b> at {{ $h->created_at->format('h:i A') }}{{ $h->note ? ': '.$h->note : '' }}
            @if($h->status === 'done')<br><small class="pp-good">Answered{{ $h->answer ? ': '.$h->answer : '' }}</small>@else<br><small class="pp-bad">Waiting for an answer</small>@endif</span></div>
        @endforeach
    </div>
    @endif
</div>
@include('partials.handover')
@endsection
