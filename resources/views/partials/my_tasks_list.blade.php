@php
    $mtDur = fn ($m) => \App\ProductionJobStage::duration((int) $m);
    $mtRow = 'display:flex;flex-wrap:wrap;gap:10px;justify-content:space-between;align-items:center;padding:10px 0;margin-top:10px;border-top:1px solid #eef0f3;';
    $mtPlain = 'border:1px solid #9ca3af;background:#fff;border-radius:9px;padding:10px 18px;font-weight:700;color:#1f2937;';
    $mtMain = 'border:0;border-radius:9px;padding:10px 22px;font-weight:700;color:#fff;background:';
    $mtLink = 'border:0;background:none;padding:10px 4px;font-weight:700;color:#1d4ed8;';
    $mtBox = 'display:flex;flex-wrap:wrap;gap:8px;align-items:center;';
    $mtName = fn ($user) => \App\ProductionJobAssignment::userDisplayName($user);
@endphp
@php $myLeft = $myLeft ?? collect(); $myHelp = $myHelp ?? collect(); @endphp
@if($myTodos || $myLater || $myPlace || $myRunning || $myDone || $myNamed || $myBreak || $myGiven->isNotEmpty() || $myLeft->isNotEmpty() || $myHelp->isNotEmpty())
<div style="background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:16px;font-size:14px;color:#1f2937;">
    <div style="display:flex;flex-wrap:wrap;gap:10px;justify-content:space-between;align-items:center;">
        <b style="font-size:15px;color:#111827;">My work today</b>
        <span><a href="{{ route('work.my_day') }}" style="font-weight:700;margin-right:12px;">My day</a>
        <a href="{{ route('production.performance.mine') }}" style="font-weight:700;">{{ $myPlace ? 'This week: place '.$myPlace['rank'].' of '.$myPlace['of'].', '.$myPlace['score'].' points' : 'My performance' }}</a></span>
    </div>
    @if($myLeft->isNotEmpty())
    <div style="margin-top:10px;padding:10px 12px;border-radius:10px;background:#fff7ed;border:1px solid #fed7aa;">
        <b style="color:#9a3412;">Not finished from before ({{ $myLeft->count() }})</b>
        @foreach($myLeft as $left)
        <div style="{{ $mtRow }}border-color:#fed7aa;">
            <div style="flex:1 1 200px;min-width:0;"><b>{{ $left->work }}</b>
                <div style="color:#4b5563;font-size:12px;">Left on {{ $left->day->format('D d M') }}{{ $left->percent !== null ? ', '.$left->percent.'% done' : '' }}{{ $left->reason ? '. '.$left->reason : '' }}</div>
            </div>
            <button type="button" data-go-on="{{ $left->id }}" style="{{ $mtMain }}#1d4ed8;">Continue</button>
        </div>
        @endforeach
    </div>
    @endif
    @foreach($myHelp as $help)
    <div style="{{ $mtRow }}">
        <div style="flex:1 1 200px;min-width:0;"><b style="color:#b91c1c;">{{ \App\HelpRequest::KINDS[$help->kind] ?? '' }}</b> asked at {{ $help->created_at->format('h:i A') }}
            <div style="color:#4b5563;font-size:12px;">Your timers are paused. The manager is told.</div>
        </div>
        <button type="button" onclick="HelpUi.sorted({{ $help->id }})" style="{{ $mtPlain }}">It is sorted</button>
    </div>
    @endforeach
    @if($myBreak)
    <div style="{{ $mtRow }}">
        <div style="flex:1 1 200px;min-width:0;"><b>{{ $myBreak->label() }}</b> since {{ $myBreak->started_at->format('h:i A') }} ({{ $mtDur($myBreak->started_at->diffInMinutes(now())) }})
            <div style="color:#4b5563;font-size:12px;">Your timers are paused. They go on when you end the break.</div>
        </div>
        <button type="button" data-break-end style="{{ $mtMain }}#b45309;">End break</button>
    </div>
    @endif
    @foreach($myRunning as $run)
    <div style="{{ $mtRow }}">
        <div style="flex:1 1 200px;min-width:0;">Working on <a href="{{ route('production.show', $run['job']->id) }}"><b>{{ $run['job']->job_number }} {{ $run['job']->title }}</b></a>
            <div style="color:#4b5563;font-size:12px;">Since {{ $run['since']->format('d M, h:i A') }} ({{ $mtDur($run['since']->diffInMinutes(now())) }})</div>
        </div>
        <button type="button" data-pause="{{ $run['job']->id }}" style="{{ $mtPlain }}">Pause</button>
    </div>
    @endforeach
    @foreach($myNamed as $job)
    <div style="{{ $mtRow }}">
        <div style="flex:1 1 200px;min-width:0;">Production job for you: <a href="{{ route('production.show', $job->id) }}"><b>{{ $job->job_number }} {{ $job->title }}</b></a></div>
        <div style="{{ $mtBox }}">
            <button type="button" data-give="job-{{ $job->id }}-{{ $job->current_stage }}" style="{{ $mtLink }}">Give to somebody else</button>
            <a href="{{ route('production.show', $job->id) }}" style="{{ $mtMain }}#1d4ed8;text-decoration:none;">Open</a>
        </div>
    </div>
    @endforeach
    @foreach($myTodos as $todo)
    @php $mtRuns = $todo->status === 'in_progress'; $mtLate = $todo->due_on < now()->toDateString(); @endphp
    <div style="{{ $mtRow }}">
        <div style="flex:1 1 200px;min-width:0;">
            <b>{{ $todo->title }}</b>
            @if($mtLate)
            <span style="color:#b91c1c;font-weight:700;"> Overdue, {{ date('d M', strtotime($todo->due_on)) }}</span>
            @endif
            @if($todo->check_status === 'rejected' && $todo->check_note)
            <div style="color:#b91c1c;font-weight:700;">Sent back: {{ $todo->check_note }}</div>
            @endif
            @if($todo->description)
            <div style="white-space:pre-line;overflow-wrap:anywhere;">{{ $todo->description }}</div>
            @endif
            <div style="color:#4b5563;font-size:12px;">Time allowed {{ $todo->allocatedLabel() }}{{ $todo->task_time ? ', at '.substr((string) $todo->task_time, 0, 5) : '' }}{{ $todo->started_at ? ', worked '.$mtDur(\App\Services\EmployeeTodoPerformance::workedSeconds($todo) / 60).($mtRuns ? '' : ' (paused)') : '' }}{{ $todo->needs_check ? ', the manager checks it' : '' }}</div>
        </div>
        <div style="{{ $mtBox }}">
        <button type="button" data-give="todo-{{ $todo->id }}" style="{{ $mtLink }}">Give to somebody else</button>
        @if($mtRuns)
        <button type="button" data-todo="{{ $todo->id }}" data-do="pause" style="{{ $mtPlain }}">Pause</button>
        @else
        <button type="button" data-todo="{{ $todo->id }}" data-do="start" style="{{ $mtMain }}#1d4ed8;">{{ $todo->started_at ? 'Continue' : 'Start' }}</button>
        @endif
        @if($todo->started_at)
        <button type="button" data-todo="{{ $todo->id }}" data-do="end" data-check="{{ $todo->needs_check ? 1 : 0 }}" style="{{ $mtMain }}#b45309;">End</button>
        @endif
        </div>
    </div>
    @endforeach
    @foreach($myDone as $todo)
    <div style="{{ $mtRow }}">
        <div style="flex:1 1 200px;min-width:0;">{{ $todo->title }}
            <div style="color:#166534;font-size:12px;font-weight:700;">Finished {{ $todo->ended_at->format('h:i A') }}{{ $todo->check_status === 'waiting' ? ', the manager will check it' : '' }}</div>
        </div>
        <button type="button" data-todo="{{ $todo->id }}" data-do="toggle" style="{{ $mtPlain }}">Undo End</button>
    </div>
    @endforeach
    @foreach($myGiven as $given)
    <div style="{{ $mtRow }}">
        <div style="flex:1 1 200px;min-width:0;">{{ $given->work }}
            <div style="color:#4b5563;font-size:12px;">Asked to give it to {{ $mtName($given->toUser) }}. Waiting for the manager.</div>
        </div>
    </div>
    @endforeach
    @if($myLater)
    <div style="margin-top:10px;"><a href="{{ route('employee-todos.my-week') }}">{{ $myLater }} more later this week</a></div>
    @endif
</div>
@endif
