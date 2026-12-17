@extends('layouts.app')
@section('title', 'Production Performance')

@section('css')
@include('production.performance._style')
@endsection

@section('content')
<div class="pp">
    <h1>Production Performance</h1>
    <p class="pp-sub">Who is working, who is free and how well everybody works. <a href="{{ route('production.performance.owner') }}">Phone view</a></p>
    <nav class="pp-tabs">
        @foreach($tabs as $key => $label)
        @php $tabCount = ['ratings' => $waitingCount, 'unfinished' => $counts['unfinished'], 'alerts' => $counts['help']][$key] ?? 0; @endphp
        <a href="{{ route('production.performance', ['tab' => $key]) }}" class="{{ $tab === $key ? 'on' : '' }}">{{ $label }}{{ $tabCount ? ' ('.$tabCount.')' : '' }}</a>
        @endforeach
    </nav>

    @if($tab === 'live')
    <div id="ppLive">@include('production.performance._live')</div>
    @elseif($tab === 'ranking')
    @include('production.performance._ranking')
    @elseif($tab === 'employees')
    @include('production.performance._data')
    @include('production.performance._period', ['keep' => ['tab' => 'employees'], 'people' => $staff])
    @if($person)
    @php $liveRow = $team['rows'][$person['id']] ?? null; @endphp
    <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:center;margin-bottom:14px;">
        <h2 style="margin:0;font-size:20px;font-weight:800;">{{ $person['name'] }}</h2>
        <span class="pp-dim">{{ $person['sections'] ?: 'Office' }}</span>
        @if($liveRow)
        <span class="pp-state {{ $liveRow['state'] }}">{{ \App\Services\ProductionPerformance::STATES[$liveRow['state']] }}{{ $liveRow['since'] ? ' '.\App\ProductionJobStage::duration($liveRow['minutes']) : '' }}</span>
        <button type="button" class="pp-btn main" onclick="Assign.open({{ $person['id'] }})">Assign work</button>
        <button type="button" class="pp-btn" onclick="Handover.open({{ $person['id'] }})">Give work to others</button>
        @endif
    </div>
    @include('production.performance._person', ['own' => false, 'ranked' => count(array_filter($rows, fn ($r) => $r['rank']))])
    @else
    <div class="pp-card pp-scroll">
        <table class="pp-table">
            <thead><tr><th>Employee</th><th class="num">At work</th><th class="num">Production</th><th class="num">To-do</th><th class="num">System</th><th class="num">Break</th><th class="num">Free</th><th class="num">Busy</th><th></th></tr></thead>
            <tbody>
            @foreach($rows as $id => $r)
                <tr>
                    <td><b>{{ $r['name'] }}</b><br><small>{{ $r['sections'] ?: 'Office' }}</small></td>
                    @foreach(['attended', 'job', 'todo', 'system', 'break', 'free'] as $k)
                    <td class="num">{{ \App\ProductionJobStage::duration($r[$k]) }}</td>
                    @endforeach
                    <td class="num">{{ $r['busy'] }}%</td>
                    <td class="num"><a class="pp-btn" href="{{ route('production.performance', ['tab' => 'employees', 'user' => $id, 'period' => $period, 'from' => $from->toDateString(), 'to' => $to->toDateString()]) }}">Full report</a></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @endif
    @elseif(in_array($tab, ['breaks', 'handovers', 'times', 'system', 'unfinished', 'ot', 'watch', 'alerts', 'workload', 'machines', 'profit', 'scorecard'], true))
    @include('production.performance._'.$tab)
    @else
    <div class="pp-card">
        <h2>Finished jobs waiting for a final rating</h2>
        @if($waitingRatings)
        @include('production.performance._final')
        @else
        <div class="pp-empty">Every finished job is rated.</div>
        @endif
    </div>
    @endif
</div>
@if($tab === 'ratings')
@include('production.partials._actions', ['actionJobs' => []])
@elseif($tab === 'live' || $tab === 'employees')
@include('production.performance._assign')
@include('partials.handover')
@endif
@endsection

@section('javascript')
<script>
// Any table with the class pp-sortable: press a heading to sort by it.
document.addEventListener('click', function (e) {
    var b = e.target.closest('.pp-sortable .pp-sort');
    if (!b) { return; }
    var th = b.parentNode, table = th.closest('table'), i = th.cellIndex, body = table.tBodies[0], now = th.getAttribute('aria-sort');
    var text = isNaN(parseFloat(body.rows[0] ? body.rows[0].cells[i].dataset.v : '')), down = now === 'none' ? !text : now === 'ascending';
    table.querySelectorAll('th').forEach(function (h) { h.setAttribute('aria-sort', 'none'); });
    th.setAttribute('aria-sort', down ? 'descending' : 'ascending');
    Array.prototype.slice.call(body.rows).sort(function (x, y) {
        var a = x.cells[i].dataset.v, c = y.cells[i].dataset.v;
        return (text ? a.localeCompare(c) : a - c) * (down ? -1 : 1);
    }).forEach(function (r) { body.appendChild(r); });
});
</script>
@include('production.performance._work_js')
@if($tab === 'live')
<script>Assign.live('ppLive', {!! json_encode(route('production.performance.live'), JSON_HEX_TAG) !!});</script>
@endif
@endsection
