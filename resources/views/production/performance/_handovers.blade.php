@php
    $pending = $handovers->where('status', 'pending');
    $answered = $handovers->where('status', '!=', 'pending');
    $name = fn ($user) => $user ? \App\ProductionJobAssignment::userDisplayName($user) : '';
@endphp
@include('partials.handover')
@if($pending->isNotEmpty())
<div class="pp-card">
    <h2>Waiting for approval ({{ $pending->count() }})</h2>
    @include('production.performance._handover_rows', ['rows' => $pending])
</div>
@endif
@include('production.performance._period', ['keep' => ['tab' => 'handovers']])
<div class="pp-card pp-scroll">
    @if($answered->isNotEmpty())
    <table class="pp-table">
        <thead><tr><th>When</th><th>Work</th><th>From</th><th>To</th><th>Reason</th><th>Asked by</th><th>Answer</th></tr></thead>
        <tbody>
        @foreach($answered as $h)
            <tr>
                <td style="white-space:nowrap;">{{ $h->created_at->format('d M, h:i A') }}</td>
                <td>@if($h->job_id)<a href="{{ route('production.show', $h->job_id) }}">{{ $h->work }}</a>@else{{ $h->work }}@endif</td>
                <td>{{ $name($h->fromUser) }}</td>
                <td>{{ $name($h->toUser) }}</td>
                <td>{{ $h->reason }}</td>
                <td>{{ $name($h->requester) }}</td>
                <td>{{ $h->status === 'approved' ? 'Given' : 'Rejected' }} by {{ $name($h->reviewer) }}<br><small>{{ $h->reviewed_at ? $h->reviewed_at->format('d M, h:i A') : '' }}{{ $h->review_note ? ', '.$h->review_note : '' }}</small></td>
            </tr>
        @endforeach
        </tbody>
    </table>
    @else
    <div class="pp-empty">No work was given to somebody else in this period.</div>
    @endif
</div>
