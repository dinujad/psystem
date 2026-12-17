@php
    $kinds = \App\Services\SensitiveActions::KINDS;
    $who = fn ($id) => $id ? ($names[$id] ?? 'User #'.$id) : 'System';
    $shown = ['sale_delete', 'payment_delete', 'refund', 'discount', 'price', 'stock'];
@endphp
@include('production.performance._period', ['keep' => ['tab' => 'watch']])
@if($suspicious)
<div class="pp-card" style="border-color:#b91c1c;">
    <h2>Looks wrong ({{ count($suspicious) }})</h2>
    @foreach($suspicious as [$day, $userId, $kind, $text])
    <div class="pp-row"><span><b>{{ $who($userId) }}</b>, {{ date('D d M', strtotime($day)) }}: {{ $text }}</span></div>
    @endforeach
</div>
@endif
<div class="pp-card pp-scroll">
    <h2>By person</h2>
    @if($watchTotals)
    <table class="pp-table">
        <thead><tr><th>Employee</th>@foreach($shown as $k)<th class="num">{{ $kinds[$k] }}</th>@endforeach</tr></thead>
        <tbody>
        @foreach($watchTotals as $userId => $t)
        <tr>
            <td><a href="{{ route('production.performance', ['tab' => 'watch', 'user' => $userId, 'period' => $period, 'from' => $from->toDateString(), 'to' => $to->toDateString()]) }}">{{ $who($userId) }}</a></td>
            @foreach($shown as $k)
            <td class="num">@if(! empty($t[$k]['n'])){{ $t[$k]['n'] }}@if($t[$k]['total'] > 0 && $k !== 'price')<br><small>Rs. {{ number_format($t[$k]['total'], 2) }}</small>@endif @else<span class="pp-dim">-</span>@endif</td>
            @endforeach
        </tr>
        @endforeach
        </tbody>
    </table>
    @else
    <div class="pp-empty">Nothing in this period.</div>
    @endif
</div>
<div class="pp-card">
    <form class="pp-filter" method="get" style="margin-bottom:6px;">
        <input type="hidden" name="tab" value="watch"><input type="hidden" name="period" value="{{ $period }}">
        <input type="hidden" name="from" value="{{ $from->toDateString() }}"><input type="hidden" name="to" value="{{ $to->toDateString() }}">
        <label>What<select name="kind" onchange="this.form.submit()"><option value="">Everything</option>@foreach($kinds as $k => $l)<option value="{{ $k }}" @selected($watchKind === $k)>{{ $l }}</option>@endforeach</select></label>
        <label>Who<select name="user" onchange="this.form.submit()"><option value="">Everybody</option>@foreach($staff as $p)<option value="{{ $p['id'] }}" @selected($watchUser === $p['id'])>{{ $p['name'] }}</option>@endforeach</select></label>
    </form>
    <div class="pp-scroll">
    <table class="pp-table">
        <thead><tr><th>When</th><th>Who</th><th>What</th><th>Before</th><th>After</th><th class="num">Amount</th><th>From</th></tr></thead>
        <tbody>
        @forelse($actions as $a)
        <tr>
            <td>{{ date('d M, h:i A', strtotime($a->at)) }}</td>
            <td>{{ $who($a->user_id) }}</td>
            <td><span class="pp-pill {{ in_array($a->kind, ['sale_delete', 'payment_delete', 'delete'], true) ? 'red' : (in_array($a->kind, ['refund', 'stock', 'discount'], true) ? 'amber' : '') }}">{{ $kinds[$a->kind] ?? $a->kind }}</span><br>{{ $a->label }}</td>
            <td>{{ $a->old_value }}</td>
            <td>{{ $a->new_value }}</td>
            <td class="num">{{ $a->amount !== null ? number_format((float) $a->amount, 2) : '' }}</td>
            <td><small>{{ $a->ip }}</small></td>
        </tr>
        @empty
        <tr><td colspan="7" class="pp-empty">Nothing in this period.</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
    <p class="pp-dim" style="margin:10px 0 0;">Deletes, refunds and stock adjustments are sent to the managers on WhatsApp as they happen. Price changes, discounts and logins are only written here. Shows up to 500 rows.</p>
</div>
