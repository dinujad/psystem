@php $m = fn ($v) => number_format((float) $v, 2); $t = $profit['totals']; @endphp
@include('production.performance._period', ['keep' => ['tab' => 'profit']])
<div class="pp-tiles">
    <div class="pp-tile"><b>{{ count($profit['rows']) }}</b><span>Jobs finished</span></div>
    <div class="pp-tile"><b>Rs. {{ $m($t['revenue']) }}</b><span>Paid by customers</span></div>
    <div class="pp-tile"><b>Rs. {{ $m($t['material']) }}</b><span>Materials{{ $t['waste'] > 0 ? ', Rs. '.$m($t['waste']).' wasted' : '' }}</span></div>
    <div class="pp-tile"><b>Rs. {{ $m($t['labour']) }}</b><span>Staff time, {{ number_format($t['hours'], 1) }} hours</span></div>
    <div class="pp-tile"><b class="{{ $t['real'] < 0 ? 'pp-bad' : '' }}">Rs. {{ $m($t['real']) }}</b><span>Profit after staff time</span></div>
</div>
<div class="pp-card pp-scroll">
    <h2>Profit per job, the lowest first</h2>
    <table class="pp-table pp-sortable">
        <thead><tr>
            <th aria-sort="none"><button type="button" class="pp-sort">Job</button></th>
            <th class="num" aria-sort="none"><button type="button" class="pp-sort">Paid</button></th>
            <th class="num" aria-sort="none"><button type="button" class="pp-sort">Materials</button></th>
            <th class="num" aria-sort="none"><button type="button" class="pp-sort">Waste</button></th>
            <th class="num" aria-sort="none"><button type="button" class="pp-sort">Section charges</button></th>
            <th class="num" aria-sort="none"><button type="button" class="pp-sort">Hours</button></th>
            <th class="num" aria-sort="none"><button type="button" class="pp-sort">Staff time</button></th>
            <th class="num" aria-sort="ascending"><button type="button" class="pp-sort">Profit</button></th>
            <th class="num" aria-sort="none"><button type="button" class="pp-sort">Margin</button></th>
        </tr></thead>
        <tbody>
        @forelse($profit['rows'] as $r)
        <tr>
            <td data-v="{{ $r['job']->job_number }}"><a href="{{ route('production.show', $r['job']->id) }}">{{ $r['job']->job_number }}</a> {{ $r['job']->title }}<br><small>{{ $r['job']->customer_name }}</small></td>
            <td class="num" data-v="{{ $r['revenue'] }}">{{ $m($r['revenue']) }}</td>
            <td class="num" data-v="{{ $r['material'] }}">{{ $m($r['material']) }}</td>
            <td class="num" data-v="{{ $r['waste'] }}">{{ $r['waste'] > 0 ? $m($r['waste']) : '-' }}</td>
            <td class="num" data-v="{{ $r['stage'] }}">{{ $m($r['stage']) }}</td>
            <td class="num" data-v="{{ $r['hours'] }}">{{ number_format($r['hours'], 1) }}</td>
            <td class="num" data-v="{{ $r['labour'] }}">{{ $m($r['labour']) }}</td>
            <td class="num {{ $r['real'] < 0 ? 'pp-bad' : '' }}" data-v="{{ $r['real'] }}">{{ $m($r['real']) }}</td>
            <td class="num" data-v="{{ $r['margin'] ?? -9999 }}">{{ $r['margin'] !== null ? $r['margin'].'%' : '-' }}</td>
        </tr>
        @empty
        <tr><td colspan="9" class="pp-empty">No job finished in this period.</td></tr>
        @endforelse
        </tbody>
    </table>
    <p class="pp-dim" style="margin:10px 0 0;">Profit = paid − materials − section charges − staff time. Staff time = hours on the job timers × the salary per hour of each person (daily pay ÷ 8). Waste is part of the materials, shown so you can see it. Paid comes from the linked invoice.</p>
</div>
@if($waste)
<div class="pp-card pp-scroll">
    <h2>Material wasted</h2>
    <table class="pp-table">
        <thead><tr><th>Material</th><th class="num">Used</th><th class="num">Wasted</th><th class="num">Part</th><th class="num">Cost of waste</th></tr></thead>
        <tbody>
        @foreach($waste as $w)
        <tr><td>{{ $w->name }}</td><td class="num">{{ rtrim(rtrim(number_format($w->used, 3), '0'), '.') }}</td><td class="num">{{ rtrim(rtrim(number_format($w->waste, 3), '0'), '.') }}</td>
            <td class="num">{{ $w->used > 0 ? round(100 * $w->waste / $w->used).'%' : '-' }}</td><td class="num">{{ $m($w->cost) }}</td></tr>
        @endforeach
        </tbody>
    </table>
</div>
@endif
