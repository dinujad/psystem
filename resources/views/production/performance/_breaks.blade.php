@php
    $dur = fn ($m) => $m ? \App\ProductionJobStage::duration((int) $m) : '-';
    $took = array_filter($breaks, fn ($b) => $b['count']);
    $onNow = array_filter($breaks, fn ($b) => $b['on']);
    $heads = ['Employee', 'Total', 'Breaks', 'Average a day', 'Longest', 'Tea', 'Lunch', 'Other'];
@endphp
@include('production.performance._period', ['keep' => ['tab' => 'breaks']])
<div class="pp-tiles">
    <div class="pp-tile"><b>{{ count($onNow) }}</b><span>On break now</span></div>
    <div class="pp-tile"><b>{{ count($took) }}</b><span>People took a break</span></div>
    <div class="pp-tile"><b>{{ array_sum(array_column($breaks, 'count')) }}</b><span>Breaks</span></div>
    <div class="pp-tile"><b>{{ $dur(array_sum(array_column($breaks, 'total'))) }}</b><span>Break time, everybody together</span></div>
</div>
<div class="pp-card">
    <h2>Who took breaks</h2>
    <div class="pp-scroll">
    <table class="pp-table" id="ppBreaks">
        <thead><tr>
            @foreach($heads as $i => $head)
            <th class="{{ $i ? 'num' : '' }}" aria-sort="{{ $i === 1 ? 'descending' : 'none' }}"><button type="button" class="pp-sort">{{ $head }}</button></th>
            @endforeach
        </tr></thead>
        <tbody>
        @foreach($breaks as $id => $b)
            @php $values = [$b['total'], $b['count'], $b['average'], $b['longest'], $b['kinds']['tea'], $b['kinds']['lunch'], $b['kinds']['other']]; @endphp
            <tr>
                <td data-v="{{ $b['name'] }}"><a href="{{ route('production.performance', ['tab' => 'employees', 'user' => $id, 'period' => $period, 'from' => $from->toDateString(), 'to' => $to->toDateString()]) }}"><b>{{ $b['name'] }}</b></a>@if($b['on']) <span class="pp-state break">On break</span>@endif<br><small>{{ $b['sections'] ?: 'Office' }}</small></td>
                @foreach($values as $i => $v)
                <td class="num" data-v="{{ $v }}" style="{{ $i === 0 ? 'font-weight:700;' : '' }}">{{ $i === 1 ? $v : $dur($v) }}</td>
                @endforeach
            </tr>
        @endforeach
        </tbody>
    </table>
    </div>
    <p class="pp-dim" style="margin:10px 0 0;">Press a heading to sort. Break time is not counted as free time.</p>
</div>
@if($took)
<div class="pp-card">
    <h2>Every break</h2>
    @foreach($took as $b)
    <details style="border-top:1px solid #f0f1f3;padding:10px 0;">
        <summary style="cursor:pointer;display:list-item;"><b>{{ $b['name'] }}</b> <span class="pp-dim">{{ $b['count'] }} {{ $b['count'] === 1 ? 'break' : 'breaks' }}, {{ $dur($b['total']) }}</span></summary>
        <div class="pp-scroll">@include('production.performance._break_list', ['list' => $b['list']])</div>
    </details>
    @endforeach
</div>
@endif
<script>
document.getElementById('ppBreaks').addEventListener('click', function (e) {
    var b = e.target.closest('.pp-sort');
    if (!b) { return; }
    var th = b.parentNode, i = th.cellIndex, body = this.tBodies[0], text = i === 0, now = th.getAttribute('aria-sort');
    var down = now === 'none' ? !text : now === 'ascending';
    this.querySelectorAll('th').forEach(function (h) { h.setAttribute('aria-sort', 'none'); });
    th.setAttribute('aria-sort', down ? 'descending' : 'ascending');
    Array.prototype.slice.call(body.rows).sort(function (x, y) {
        var a = x.cells[i].dataset.v, c = y.cells[i].dataset.v;
        return (text ? a.localeCompare(c) : a - c) * (down ? -1 : 1);
    }).forEach(function (r) { body.appendChild(r); });
});
</script>
