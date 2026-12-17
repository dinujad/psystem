@php
    $dur = fn ($m) => \App\ProductionJobStage::duration((int) $m);
    $stateLabel = ['approved' => ['Approved', 'green'], 'rejected' => ['Not approved', 'red'], 'waiting' => ['Waiting', 'amber'], 'not_needed' => ['Counts', '']];
@endphp
@include('production.performance._period', ['keep' => ['tab' => 'ot']])
<div class="pp-card">
    @if($otOn)
    <p style="margin:0;">OT needs approval from <b>{{ date('d M Y', strtotime($otFrom)) }}</b>. Salary counts only approved OT. Change this in Production Manager → Settings.</p>
    @else
    <p style="margin:0;">All OT counts for salary as worked. To approve OT first, switch on <b>OT needs approval</b> in Production Manager → Settings.</p>
    @endif
</div>
<div class="pp-tiles">
    <div class="pp-tile"><b>{{ $dur(array_sum(array_column($ot, 'minutes'))) }}</b><span>OT worked</span></div>
    <div class="pp-tile"><b>{{ $dur(array_sum(array_column($ot, 'counted'))) }}</b><span>Counted for salary</span></div>
    <div class="pp-tile"><b>{{ array_sum(array_column($ot, 'waiting')) }}</b><span>Days waiting for approval</span></div>
    <div class="pp-tile"><b>Rs. {{ number_format(array_sum(array_column($ot, 'amount')), 2) }}</b><span>OT pay, as counted now</span></div>
</div>
@forelse($ot as $person)
<div class="pp-card">
    <h2>{{ $person['name'] }} <span class="pp-dim">{{ $dur($person['minutes']) }} worked, {{ $dur($person['counted']) }} counted{{ $person['waiting'] ? ', '.$person['waiting'].' waiting' : '' }}</span></h2>
    <div class="pp-scroll">
    <table class="pp-table">
        <thead><tr><th>Day</th><th>In / Out</th><th class="num">OT</th><th>Done in the OT time</th><th>Approval</th>@if($otOn)<th></th>@endif</tr></thead>
        <tbody>
        @foreach($person['days'] as $d)
        <tr data-row>
            <td>{{ date('D d M', strtotime($d['date'])) }}<br><small>{{ $d['type_label'] }}</small></td>
            <td>{{ $d['clock_in'] }} – {{ $d['clock_out'] }}@if($d['shift_start'])<br><small>Shift from {{ $d['shift_start'] }}</small>@endif</td>
            <td class="num">{{ $dur($d['minutes']) }}@if($d['counted'] !== $d['minutes'])<br><small>{{ $dur($d['counted']) }} counted</small>@endif</td>
            <td style="min-width:200px;">@if($d['work'])@foreach($d['work'] as $w)<div>{{ $w }}</div>@endforeach @else<small class="pp-bad">No job or to-do timer in this time</small>@endif</td>
            <td><span class="pp-pill {{ $stateLabel[$d['state']][1] }}">{{ $stateLabel[$d['state']][0] }}</span>@if($d['by'])<br><small>{{ $d['by'] }}</small>@endif @if($d['note'])<br><small>{{ $d['note'] }}</small>@endif</td>
            @if($otOn)
            <td class="num">
                @if($d['state'] !== 'not_needed')
                <input type="number" name="hours" class="pp-in" style="width:80px;" step="0.25" min="0" placeholder="{{ number_format($d['minutes'] / 60, 2) }}" title="Hours to approve. Empty = all">
                <input type="text" name="note" class="pp-in" style="width:130px;" placeholder="Note">
                <button type="button" class="pp-btn main" onclick="Work.ot({{ $person['user_id'] }}, '{{ $d['date'] }}', true, this)">Approve</button>
                <button type="button" class="pp-btn" onclick="Work.ot({{ $person['user_id'] }}, '{{ $d['date'] }}', false, this)">Reject</button>
                @endif
            </td>
            @endif
        </tr>
        @endforeach
        </tbody>
    </table>
    </div>
</div>
@empty
<div class="pp-card pp-empty">No OT in this period. OT comes from HRM attendance and the shift times.</div>
@endforelse
