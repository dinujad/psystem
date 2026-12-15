@php
    $status = $task->status ?: ($task->is_completed ? 'completed' : 'pending');
    $tier = $task->performance_tier;
    $alloc = (int) ($task->allocated_minutes ?: 60);
    $allocH = intdiv($alloc, 60);
    $allocM = $alloc % 60;
    $allocLabel = $allocH > 0 && $allocM > 0 ? "{$allocH}h {$allocM}m" : ($allocH > 0 ? "{$allocH}h" : "{$allocM}m");
    $classes = 'et-task status-'.$status;
    if ($task->is_completed) $classes .= ' done';
    if ($tier) $classes .= ' tier-'.$tier;
    $startedLabel = $task->started_at ? \Carbon\Carbon::parse($task->started_at)->format('H:i') : null;
    $endedLabel = $task->ended_at ? \Carbon\Carbon::parse($task->ended_at)->format('d M H:i') : null;
@endphp
<div class="{{ $classes }}" id="task-{{ $task->id }}{{ !empty($sectionPrefix) ? '-'.$sectionPrefix : '' }}" data-id="{{ $task->id }}"
    data-title="{{ $task->title }}"
    data-description="{{ $task->description }}"
    data-time="{{ $task->task_time ? substr((string) $task->task_time, 0, 5) : '' }}"
    data-checklist="{{ (int) $task->checklist_count }}"
    data-allocated="{{ $alloc }}"
    data-check="{{ $task->needs_check ? 1 : 0 }}"
    data-category="{{ (int) $task->category_id }}"
    data-day="{{ (int) $task->day_of_week }}">
    <div class="et-task-row">
        @if($canManage ?? false)
        <input type="checkbox" {{ $task->is_completed ? 'checked' : '' }} disabled title="Employee uses Start / End">
        @endif
        <div style="flex:1;">
            <div class="et-task-title">{{ $task->title }}</div>
            @if(!empty($task->description))
            <div class="et-task-desc" onclick="openTaskDetailModal(this)"
                 data-title="{{ $task->title }}"
                 data-desc="{{ $task->description }}"
                 data-cat="{{ $task->category?->name ?? 'General' }}"
                 data-time="{{ $task->task_time ? substr($task->task_time, 0, 5) : '' }}"
                 data-alloc="{{ $allocLabel }}"
                 data-status="{{ $status }}"
                 title="Click to view full job description">
                <i class="fas fa-align-left et-desc-icon"></i>
                <span class="et-desc-text">{{ $task->description }}</span>
            </div>
            @endif
            <div class="et-task-meta">
                <span class="et-alloc"><i class="far fa-hourglass"></i> {{ $allocLabel }}</span>
                @if($task->task_time)<span><i class="far fa-clock"></i> {{ substr($task->task_time, 0, 5) }}</span>@endif
                @if($task->checklist_count > 1)<span><i class="far fa-check-square"></i> {{ $task->checklist_count }}</span>@endif
                @if($status === 'paused')
                <span><i class="fas fa-pause"></i> Paused</span>
                @elseif($startedLabel && ! $endedLabel)
                <span><i class="fas fa-play"></i> Started {{ $startedLabel }}</span>
                @endif
                @if($task->needs_check && ! $task->is_completed)<span><i class="fas fa-user-check"></i> Manager approves</span>@endif
                @if($task->carried_due)<span>From {{ date('d M', strtotime($task->carried_due)) }}</span>@endif
                @if($task->is_completed)
                    @if($task->earned_star)<span class="et-badge-pill star" style="padding:2px 6px;"><i class="fas fa-star"></i></span>@endif
                    @if($tier === 'super')<span class="et-badge-pill super" style="padding:2px 6px;">Super</span>
                    @elseif($tier === 'great')<span class="et-badge-pill great" style="padding:2px 6px;">Great</span>@endif
                    @if($task->check_status === 'waiting')
                    <span class="et-badge-pill" style="padding:2px 6px;">{{ ($canManage ?? false) ? 'Waiting for your check' : 'Manager will check' }}</span>
                    @endif
                    <span class="et-done-at"><i class="fas fa-check"></i> {{ $endedLabel ?: 'Done' }}</span>
                @elseif($status === 'overdue')
                <span style="color:#dc2626;font-weight:700;">Overdue</span>
                @endif
            </div>
            @if($task->check_status === 'rejected' && $task->check_note && ! $task->is_completed)
            <div style="color:#b91c1c;font-weight:700;font-size:12px;">Sent back: {{ $task->check_note }}</div>
            @endif
            @if($task->finish_note)
            <div style="font-size:12px;color:#374151;">Done: {{ $task->finish_note }}</div>
            @endif
            @if($task->proof_file)
            <div style="font-size:12px;"><a href="{{ route('work.proof', $task->id) }}" target="_blank">See the photo</a></div>
            @endif
            @if($personalOnly ?? false)
            <div class="et-task-actions">
                @if(! $task->is_completed && ! $task->started_at)
                <button type="button" class="et-btn-sm et-btn-start" onclick="startTask({{ $task->id }})"><i class="fas fa-play"></i> Start</button>
                @elseif(! $task->is_completed && $task->started_at)
                @if($status === 'in_progress')
                <button type="button" class="et-btn-sm" onclick="pauseTask({{ $task->id }})"><i class="fas fa-pause"></i> Pause</button>
                @else
                <button type="button" class="et-btn-sm et-btn-start" onclick="startTask({{ $task->id }})"><i class="fas fa-play"></i> Continue</button>
                @endif
                <button type="button" class="et-btn-sm et-btn-end" onclick="endTask({{ $task->id }})"><i class="fas fa-stop"></i> End</button>
                @elseif(app(\App\Services\EmployeeTodoPerformance::class)->canUndo($task))
                <button type="button" class="et-btn-sm" onclick="undoTask({{ $task->id }})">Undo End</button>
                @endif
                @if(! $task->is_completed)
                <button type="button" class="et-btn-sm" onclick="Handover.open(null, 'todo-{{ $task->id }}')">Give to somebody else</button>
                @endif
            </div>
            @endif
            @if($canManage ?? false)
            <div class="et-task-admin-actions">
                @if($task->check_status === 'waiting')
                <button type="button" class="et-task-edit" onclick="approveTask({{ $task->id }}, true)">Approve</button>
                <button type="button" class="et-task-edit" onclick="approveTask({{ $task->id }}, false)">Send back</button>
                @elseif($task->is_completed)
                <button type="button" class="et-task-edit" onclick="undoTask({{ $task->id }})">Open again</button>
                @endif
                <button type="button" class="et-task-edit" onclick="openEditTask(this)">Edit</button>
                <button type="button" class="et-task-del" onclick="deleteTask({{ $task->id }})">Remove</button>
            </div>
            @endif
        </div>
    </div>
</div>
