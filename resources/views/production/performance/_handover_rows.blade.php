{{-- Work that staff want to give to somebody else. Needs $rows. --}}
@foreach($rows as $h)
<div style="display:flex;flex-wrap:wrap;gap:10px;justify-content:space-between;align-items:center;padding:9px 0;border-top:1px solid #f0f1f3;">
    <span style="flex:1 1 260px;">@if($h->job_id)<a href="{{ route('production.show', $h->job_id) }}"><b>{{ $h->work }}</b></a>@else<b>{{ $h->work }}</b>@endif
        <br>From {{ \App\ProductionJobAssignment::userDisplayName($h->fromUser) }} to {{ \App\ProductionJobAssignment::userDisplayName($h->toUser) }}. Reason: {{ $h->reason }}
        <br><small class="pp-dim">Asked {{ $h->created_at->format('d M, h:i A') }}</small></span>
    <span><button type="button" class="pp-btn main" onclick="Handover.answer({{ $h->id }}, true)">Approve</button> <button type="button" class="pp-btn" onclick="Handover.answer({{ $h->id }}, false)">Reject</button></span>
</div>
@endforeach
