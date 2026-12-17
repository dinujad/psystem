@foreach($rows as $h)
<div class="pp-row">
    <div style="flex:1 1 280px;min-width:0;">
        <b>{{ \App\HelpRequest::KINDS[$h->kind] ?? $h->kind }}</b>: {{ $h->user ? \App\ProductionJobAssignment::userDisplayName($h->user) : '' }}
        <small class="pp-dim">{{ $h->created_at->format('h:i A') }}, {{ \App\ProductionJobStage::duration($h->created_at->diffInMinutes(now())) }} ago</small>
        @if($h->job)<br>Job <a href="{{ route('production.show', $h->job_id) }}">{{ $h->job->job_number }} {{ $h->job->title }}</a>@endif
        @if($h->machine)<br>Machine: {{ $h->machine->name }}@endif
        @if($h->note)<br>{{ $h->note }}@endif
    </div>
    <button type="button" class="pp-btn main" onclick="Work.helpAnswer({{ $h->id }})">Answer</button>
</div>
@endforeach
