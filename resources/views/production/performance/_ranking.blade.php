@php
    $dur = fn ($m) => \App\ProductionJobStage::duration((int) $m);
    $section = (string) request()->get('section');
    $stageNames = array_diff_key(\App\ProductionJob::allStages(), ['completed' => 1]);
    $shown = $section === '' ? $rows : array_filter($rows, fn ($r) => in_array($section, $r['stages'], true));
    $best = array_slice(array_filter($shown, fn ($r) => $r['rank']), 0, 3, true);
    $place = 0;
@endphp
@include('production.performance._period', ['keep' => ['tab' => 'ranking'], 'sections' => $stageNames, 'section' => $section])
@if($best)
<div class="pp-top">
    @foreach($best as $id => $r)
    <div class="pp-place {{ $loop->first ? 'first' : '' }}">
        <small class="pp-dim">{{ $loop->first ? (in_array($period, ['week', 'last_week']) ? 'Best of the week' : 'Best performance') : 'Place '.$loop->iteration }}</small>
        <strong>{{ $r['name'] }}</strong>
        <div style="margin:6px 0;"><b style="font-size:24px;">{{ $r['score'] }}</b> points</div>
        <div class="pp-dim">{{ $dur($r['worked']) }} worked, {{ $r['jobs_done'] }} {{ $r['jobs_done'] === 1 ? 'job' : 'jobs' }}, {{ $r['todos_done'] }} {{ $r['todos_done'] === 1 ? 'to-do' : 'to-dos' }}</div>
        <div>@include('production.performance._stars', ['value' => $r['rated'] ? $r['quality'] : null, 'count' => null])</div>
    </div>
    @endforeach
</div>
@endif
<div class="pp-card pp-scroll">
    <table class="pp-table">
        <thead><tr><th class="num">Rank</th><th>Employee</th><th class="num">Points</th><th>Work done</th><th>Rated by people</th><th>Speed, by the system</th><th class="num">Jobs</th><th class="num">To-dos</th><th class="num">Worked</th><th class="num">Free</th><th class="num">Busy</th><th>Points lost</th></tr></thead>
        <tbody>
        @forelse($shown as $id => $r)
            @php $was = $before[$id] ?? null; @endphp
            <tr>
                <td class="num"><b style="font-size:17px;">{{ $r['rank'] ? ++$place : '' }}</b>@if($section === '' && $r['rank'] && $was && $was !== $r['rank'])<br><small>{{ $was > $r['rank'] ? '▲ up '.($was - $r['rank']) : '▼ down '.($r['rank'] - $was) }}</small>@endif</td>
                <td><a href="{{ route('production.performance', ['tab' => 'employees', 'user' => $id, 'period' => $period, 'from' => $from->toDateString(), 'to' => $to->toDateString()]) }}"><b>{{ $r['name'] }}</b></a><br><small>{{ $r['sections'] ?: 'Office' }}</small></td>
                <td class="num"><b style="font-size:17px;">{{ $r['rank'] ? $r['score'] : '' }}</b></td>
                <td>@if($r['rank'])<div class="pp-bar" title="{{ $r['work_percent'] }}% of the person with the most work"><i style="width:{{ $r['work_percent'] }}%"></i></div><small>{{ $r['work_percent'] }}%</small>@else<small>No work recorded</small>@endif</td>
                <td>@include('production.performance._stars', ['value' => $r['people'], 'count' => $r['people_count']])</td>
                <td>@include('production.performance._stars', ['value' => $r['speed'], 'count' => $r['speed_count']])</td>
                <td class="num">{{ $r['jobs_done'] }}</td>
                <td class="num">{{ $r['todos_done'] }}</td>
                <td class="num">{{ $dur($r['worked']) }}</td>
                <td class="num">{{ $dur($r['free']) }}</td>
                <td class="num">{{ $r['busy'] }}%</td>
                <td>@if($r['lost'])<span class="pp-bad">-{{ $r['lost'] }}</span> <small>{{ implode(', ', array_filter([$r['faults'] ? $r['faults'].' sent back' : '', $r['overdue'] ? $r['overdue'].' overdue' : '', $r['left_silent'] ? $r['left_silent'].' left without saying' : ''])) }}</small>@endif</td>
            </tr>
        @empty
            <tr><td colspan="12" class="pp-empty">No staff in this section.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
<div class="pp-card">
    <h2>How the points are counted</h2>
    <p style="margin:0;max-width:80ch;">Points = work done × rating. Work done is compared with the person who did the most. A rating of 5 keeps all the points and a rating of 2.5 keeps half, so a lot of badly rated work still ranks low. People's ratings count 70% and the speed rating 30%. The final rating of a finished job counts twice as much as the rating by the next section. Slow work earns less for each hour than fast work. Every job sent back because of a person's mistake costs 5 points, every overdue to-do 2. Somebody with no rating yet is counted as 3.5. Breaks are not free time, and a to-do that falls on a leave day is moved to the next working day.</p>
</div>
