{{-- The buttons for what can be done with a job now.
     Needs $job, $work (new, progress, paused, ready, hold), $record (open stage record), $request (waiting approval) and $isProductionManager. --}}
@php
    $mineRunning = $record && $record->sessions->whereNull('ended_at')->where('user_id', auth()->id())->isNotEmpty();
    $laterStages = $job->laterStages();
    $namedHere = $job->assignments->where('stage', $job->current_stage);
    $mineToGive = $mineRunning || $namedHere->where('user_id', auth()->id())->isNotEmpty();
@endphp
@if($job->status === 'cancelled')
    @if($isProductionManager)
        <button type="button" class="pj-btn" onclick="Prod.restore({{ $job->id }})">Open job again</button>
    @endif
@elseif($work === 'hold')
    <button type="button" class="pj-btn main" onclick="Prod.resume({{ $job->id }})">Take off hold</button>
    <button type="button" class="pj-btn" onclick="Prod.cancel({{ $job->id }})">Cancel job</button>
@else
    @if($work === 'new')
        <button type="button" class="pj-btn main" onclick="Prod.start({{ $job->id }}, true)">Start</button>
    @elseif($mineRunning)
        <button type="button" class="pj-btn" onclick="Prod.pause({{ $job->id }})">Pause</button>
    @elseif($work === 'paused')
        <button type="button" class="pj-btn main" onclick="Prod.start({{ $job->id }}, false)">Continue</button>
    @elseif($work === 'progress')
        <button type="button" class="pj-btn" onclick="Prod.start({{ $job->id }}, false)">I am working on this too</button>
    @endif
    @if($work === 'progress' || $work === 'paused')
        <button type="button" class="pj-btn {{ $mineRunning ? 'main' : '' }}" onclick="Prod.end({{ $job->id }})">End</button>
    @endif

    @if($request)
        <span class="pj-wait">Waiting for the manager: {{ \App\Services\ProductionFlow::requestLabel($request) }}</span>
    @else
        @if($laterStages && ($work === 'ready' || $isProductionManager))
            <button type="button" class="pj-btn {{ $work === 'ready' ? 'main' : '' }}" onclick="Prod.move({{ $job->id }})">Move to {{ \App\ProductionJob::allStages()[$laterStages[0]] }}</button>
        @endif
        @if($work === 'ready')
            <button type="button" class="pj-btn" onclick="Prod.start({{ $job->id }}, false)">Work on it again</button>
        @endif
        @if($laterStages && ($job->items->count() > 1 || $job->items->sum('quantity') > 1))
            <button type="button" class="pj-btn" onclick="Prod.items({{ $job->id }})">Send finished items</button>
        @endif
        @if($job->earlierStages())
            <button type="button" class="pj-btn" onclick="Prod.sendBack({{ $job->id }})">Send back</button>
        @endif
        @if($work !== 'ready' && $mineToGive)
            <button type="button" class="pj-btn" onclick="Handover.open(null, 'job-{{ $job->id }}-{{ $job->current_stage }}')">Give to somebody else</button>
        @elseif($work !== 'ready' && $isProductionManager && $namedHere->isNotEmpty())
            <button type="button" class="pj-btn" onclick="Handover.open({{ $namedHere->first()->user_id }}, 'job-{{ $job->id }}-{{ $job->current_stage }}')">Give to somebody else</button>
        @endif
        <button type="button" class="pj-btn" onclick="Prod.hold({{ $job->id }})">Hold</button>
        <button type="button" class="pj-btn quiet" onclick="Prod.cancel({{ $job->id }})">Cancel job</button>
    @endif
@endif
