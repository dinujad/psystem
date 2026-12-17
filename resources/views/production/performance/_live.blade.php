@include('production.performance._data')
@php
    $dur = fn ($m) => \App\ProductionJobStage::duration((int) $m);
    $states = \App\Services\ProductionPerformance::STATES;
    $today = now()->toDateString();
    $open = 8; $close = 18;
    foreach ($team['rows'] as $r) {
        if ($r['day']['in']) {
            $open = min($open, (int) date('G', $r['day']['in']));
            $close = max($close, min(24, (int) date('G', $r['day']['out']) + 1));
        }
    }
@endphp
<div class="pp-tiles">
    <div class="pp-tile"><b>{{ $team['count']['working'] }}</b><span>On work now</span></div>
    <div class="pp-tile"><b>{{ $team['count']['system'] }}</b><span>In the system, not on a job</span></div>
    <div class="pp-tile"><b>{{ $team['count']['free'] }}</b><span>Free now</span></div>
    <div class="pp-tile"><b>{{ $team['count']['break'] }}</b><span>On break now</span></div>
    <div class="pp-tile"><b>{{ $team['count']['left'] }}</b><span>Gone home</span></div>
    <div class="pp-tile"><b>{{ $team['count']['leave'] }}</b><span>On leave</span></div>
    <div class="pp-tile"><b>{{ $team['count']['out'] }}</b><span>Not in today</span></div>
    <div class="pp-tile"><b>{{ array_sum(array_column($team['sections'], 'waiting')) }}</b><span>Jobs waiting, nobody on them</span></div>
    <div class="pp-tile"><b>{{ array_sum(array_map(fn ($s) => count($s['ready']), $team['sections'])) }}</b><span>Finished, not moved on</span></div>
    <div class="pp-tile"><b>{{ $team['count']['ot'] ?? 0 }}</b><span>Working after the shift (OT)</span></div>
</div>

@if(! empty($team['help']) && $team['help']->isNotEmpty())
<div class="pp-card" style="border-color:#b91c1c;">
    <h2>Asking for help ({{ $team['help']->count() }})</h2>
    @include('production.performance._help_rows', ['rows' => $team['help']])
</div>
@endif

@if($team['alerts'])
<div class="pp-card">
    <h2>Needs attention</h2>
    <ul class="pp-alerts">@foreach($team['alerts'] as $alert)<li>{{ $alert }}</li>@endforeach</ul>
</div>
@endif

@if($team['handovers']->isNotEmpty())
<div class="pp-card">
    <h2>Staff want to give work to somebody else ({{ $team['handovers']->count() }})</h2>
    @include('production.performance._handover_rows', ['rows' => $team['handovers']])
</div>
@endif

@if($team['checks'])
<div class="pp-card">
    <h2>To-dos to check ({{ count($team['checks']) }})</h2>
    @foreach($team['checks'] as $check)
    <div style="display:flex;flex-wrap:wrap;gap:10px;justify-content:space-between;align-items:center;padding:9px 0;border-top:1px solid #f0f1f3;">
        <span style="flex:1 1 260px;"><b>{{ $check['name'] }}</b>: {{ $check['title'] }}@if($check['note'])<br>{{ $check['note'] }}@endif @if($check['proof'])<br><a href="{{ $check['proof'] }}" target="_blank">See the photo</a>@endif<br><small class="pp-dim">Took {{ $dur($check['actual']) }} of {{ $dur($check['planned']) }}, {{ $check['at'] }}</small></span>
        <span><button type="button" class="pp-btn main" onclick="Assign.check({{ $check['id'] }}, true)">Approve</button> <button type="button" class="pp-btn" onclick="Assign.check({{ $check['id'] }}, false)">Send back</button></span>
    </div>
    @endforeach
</div>
@endif

<div class="pp-card">
    <h2>Everybody now <span class="pp-dim">at {{ $team['at'] }}</span></h2>
    <div class="pp-scroll">
    <table class="pp-table">
        <thead><tr><th>Employee</th><th>Now</th><th>Doing</th><th>In the system</th><th style="min-width:220px;">Today, {{ $open % 12 ?: 12 }} {{ $open < 12 ? 'AM' : 'PM' }} to {{ $close % 12 ?: 12 }} {{ $close % 24 < 12 ? 'AM' : 'PM' }}</th><th class="num">Worked</th><th class="num">System</th><th class="num">Break</th><th class="num">Free</th><th class="num">To-dos left</th><th></th></tr></thead>
        <tbody>
        @forelse($team['rows'] as $r)
            <tr>
                <td><a href="{{ route('production.performance', ['tab' => 'employees', 'user' => $r['id']]) }}"><b>{{ $r['name'] }}</b></a><br><small>{{ $r['sections'] ?: 'Office' }}</small></td>
                <td><span class="pp-state {{ $r['state'] }}">{{ $states[$r['state']] }}</span>@if($r['since'])<br><small>{{ $dur($r['minutes']) }}</small>@endif
                    @if(! empty($r['ot']))<br><span class="pp-ot" title="Shift ended at {{ $r['ot']['shift_end'] }}">OT {{ $dur($r['ot']['minutes']) }}</span>@endif</td>
                <td style="min-width:170px;">
                    @foreach($r['doing'] as $work)
                    <div>@if($work['type'] === 'break'){{ $work['label'] }}@elseif($work['url'])<a href="{{ $work['url'] }}">{{ $work['label'] }}</a>@else To-do: {{ $work['label'] }}@endif <small>since {{ date('h:i A', $work['since']) }}</small></div>
                    @endforeach
                    @if(! $r['doing'])
                    <small>@if($r['in'])In {{ $r['in'] }}{{ $r['late'] ? ', '.$dur($r['late']).' late' : '' }}{{ $r['out'] ? ', out '.$r['out'] : '' }}@endif</small>
                    @endif
                </td>
                <td style="min-width:170px;">@include('production.performance._sys', ['sys' => $r['system']])</td>
                <td>@if($r['day']['segments'])@include('production.performance._strip', ['day' => $r['day'], 'date' => $today])@endif</td>
                <td class="num">{{ $dur(($r['day']['job'] + $r['day']['todo']) / 60) }}</td>
                <td class="num">{{ $dur($r['day']['system'] / 60) }}</td>
                <td class="num">{{ $dur($r['day']['break'] / 60) }}</td>
                <td class="num">{{ $dur($r['day']['free'] / 60) }}</td>
                <td class="num">{{ $r['waiting_todos'] + $r['overdue'] }}@if($r['overdue'])<br><span class="pp-bad">{{ $r['overdue'] }} overdue</span>@endif</td>
                <td class="num"><button type="button" class="pp-btn {{ $r['state'] === 'free' ? 'main' : '' }}" onclick="Assign.open({{ $r['id'] }})">Assign work</button>@if($r['waiting_todos'] + $r['overdue'] + $r['jobs_open'] || $r['state'] === 'working')<br><button type="button" class="pp-btn" style="margin-top:6px;" onclick="Handover.open({{ $r['id'] }})">Give work to others</button>@endif</td>
            </tr>
        @empty
            <tr><td colspan="11" class="pp-empty">No staff yet. Add people to the sections in Team &amp; Sections.</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
    <div class="pp-legend"><span><i class="pp-job"></i>Production</span><span><i class="pp-todo"></i>To-do</span><span><i class="pp-system"></i>In the system</span><span><i class="pp-break"></i>Break</span><span><i class="pp-free"></i>Free</span></div>
</div>

<div class="pp-card">
    <h2>Sections</h2>
    <div class="pp-secs">
        @foreach($team['sections'] as $stage => $section)
        <div class="pp-sec">
            <h3>{{ $section['label'] }}</h3>
            <div>{{ $section['working'] }} working, {{ count($section['free']) }} free, {{ $section['waiting'] }} of {{ $section['jobs'] }} jobs waiting</div>
            @if($section['free'])<small class="pp-dim">Free: {{ implode(', ', $section['free']) }}</small>@endif
            @if($section['ready'])
            <ul>
                @foreach($section['ready'] as $job)
                <li><span><a href="{{ route('production.show', $job['id']) }}">{{ $job['label'] }}</a>@if($job['late']) <span class="pp-bad">Late</span>@endif<br><small class="pp-dim">Finished {{ date('d M, h:i A', $job['since']) }}, {{ $job['asked'] ? 'waiting for approval' : 'not moved on' }}</small></span>
                    <a class="pp-btn" href="{{ route('production.show', $job['id']) }}">Open</a></li>
                @endforeach
            </ul>
            @endif
            @if($section['queue'])
            <ul>
                @foreach(array_slice($section['queue'], 0, 5) as $job)
                <li><span><a href="{{ route('production.show', $job['id']) }}">{{ $job['label'] }}</a>@if($job['late']) <span class="pp-bad">Late</span>@endif @if($job['since'])<br><small class="pp-dim">Here since {{ date('d M, h:i A', $job['since']) }}</small>@endif</span>
                    <button type="button" class="pp-btn" onclick="Assign.job({{ $job['id'] }})">Give</button></li>
                @endforeach
            </ul>
            @if(count($section['queue']) > 5)<small class="pp-dim">and {{ count($section['queue']) - 5 }} more</small>@endif
            @endif
        </div>
        @endforeach
    </div>
</div>
