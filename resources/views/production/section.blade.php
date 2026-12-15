@extends('layouts.app')
@section('title', $stageLabel . ' Dashboard')

@section('css')
<style>
.sec-page    { padding: 0 20px 60px; max-width: 1100px; margin: 0 auto; }
.sec-back    { display: inline-flex; align-items: center; gap: 6px; color: #7c5cfc; font-size: 13px; font-weight: 600; text-decoration: none; margin: 18px 0 14px; }
.sec-back:hover { color: #5b3fd9; text-decoration: none; }

.sec-hero    {
    border-radius: 16px;
    padding: 24px 28px;
    margin-bottom: 18px;
    color: #fff !important;
    background: linear-gradient(135deg, #0f172a 0%, #1e1b4b 55%, {{ $stageColor }} 100%);
    box-shadow: inset 0 -3px 0 {{ $stageColor }}, 0 4px 20px rgba(15,23,42,.25);
    position: relative;
    overflow: hidden;
}
.sec-hero::before {
    content: '';
    position: absolute;
    right: -40px;
    top: -40px;
    width: 160px;
    height: 160px;
    border-radius: 50%;
    background: {{ $stageColor }}33;
    pointer-events: none;
}
.sec-hero h1 {
    font-size: 22px;
    font-weight: 800;
    margin: 0 0 6px;
    color: #fff !important;
    position: relative;
    z-index: 1;
}
.sec-hero p  {
    margin: 0;
    font-size: 13px;
    color: #fff !important;
    opacity: .9;
    position: relative;
    z-index: 1;
}
.sec-head-info {
    margin-top: 10px;
    font-size: 12px;
    color: #fff !important;
    background: rgba(255,255,255,.14);
    border: 1px solid rgba(255,255,255,.2);
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 6px 12px;
    border-radius: 20px;
    position: relative;
    z-index: 1;
}
.sec-head-info strong { color: #fff !important; }

/* Beat theme text overrides inside scrollable container */
body.theme-admin-pro #scrollable-container .sec-hero,
body.theme-admin-pro #scrollable-container .sec-hero h1,
body.theme-admin-pro #scrollable-container .sec-hero p,
body.theme-admin-pro #scrollable-container .sec-hero strong,
body.theme-admin-pro #scrollable-container .sec-head-info,
body.theme-admin-pro #scrollable-container .sec-head-info * {
    color: #fff !important;
}

.sec-tabs    { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 16px; }
.sec-tab     { padding: 8px 14px; border-radius: 20px; font-size: 12px; font-weight: 700; text-decoration: none; background: #fff; border: 1px solid #e5e7eb; color: #374151; }
.sec-tab:hover { text-decoration: none; border-color: {{ $stageColor }}; color: {{ $stageColor }}; }
.sec-tab.active { background: {{ $stageColor }}; border-color: {{ $stageColor }}; color: #fff; }
.sec-tab .cnt { opacity: .85; margin-left: 4px; }

.sec-nav     { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 16px; }
.sec-nav a   { font-size: 11px; font-weight: 700; padding: 5px 12px; border-radius: 20px; text-decoration: none; background: #f3f4f6; color: #6b7280; }
.sec-nav a:hover { background: #ede9fe; color: #5b3fd9; text-decoration: none; }
.sec-nav a.active { background: #ede9fe; color: #5b3fd9; }

.sec-bar     { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 12px 16px; display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 18px; }
.sec-bar input { flex: 1; min-width: 180px; border: 1px solid #d1d5db; border-radius: 8px; padding: 8px 12px; font-size: 13px; }
.sec-btn     { background: {{ $stageColor }}; color: #fff; border: none; border-radius: 8px; padding: 8px 16px; font-size: 13px; font-weight: 700; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; }
.sec-btn:hover { opacity: .9; color: #fff; text-decoration: none; }
.sec-btn.outline { background: #fff; color: {{ $stageColor }}; border: 1.5px solid {{ $stageColor }}; }

.sec-list    { display: flex; flex-direction: column; gap: 12px; }
.sec-job     { background: #fff; border: 1px solid #e5e7eb; border-radius: 14px; overflow: hidden; }
.sec-job-head { padding: 14px 18px; display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-start; justify-content: space-between; border-left: 4px solid {{ $stageColor }}; }
.sec-job-num  { font-size: 10px; font-weight: 700; color: #9ca3af; text-transform: uppercase; letter-spacing: .06em; }
.sec-job-title { font-size: 16px; font-weight: 800; color: #111827; margin: 2px 0 6px; }
.sec-job-meta  { font-size: 12px; color: #6b7280; display: flex; flex-wrap: wrap; gap: 12px; }
.sec-status    { font-size: 11px; font-weight: 800; padding: 4px 12px; border-radius: 20px; text-transform: uppercase; letter-spacing: .04em; white-space: nowrap; }
.sec-status.new      { background: #f3f4f6; color: #6b7280; }
.sec-status.progress { background: #fef3c7; color: #b45309; }
.sec-status.ready    { background: #dcfce7; color: #15803d; }

.sec-job-body { padding: 0 18px 14px; font-size: 13px; color: #374151; }
.sec-job-desc { background: #f9fafb; border-radius: 8px; padding: 10px 12px; margin-bottom: 10px; white-space: pre-wrap; line-height: 1.5; }
.sec-tags     { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 10px; }
.sec-tag      { font-size: 10px; font-weight: 700; padding: 3px 10px; border-radius: 20px; }

.sec-job-foot { padding: 12px 18px; border-top: 1px solid #f3f4f6; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }

.sec-empty   { text-align: center; padding: 48px 20px; background: #fff; border: 1px dashed #e5e7eb; border-radius: 14px; color: #9ca3af; }

/* Work list */
.sec-job.urgent { border-color:#dc2626; }
.sec-status.paused { background:#e0e7ff; color:#3730a3; }
.sec-status.hold { background:#fee2e2; color:#991b1b; }
.sec-job-meta { align-items:center; }
.sec-line { margin:0 18px 10px; padding:8px 12px; border-radius:8px; background:#f3f4f6; color:#1f2937; font-size:13px; overflow-wrap:anywhere; }
.sec-line.warn { background:#fef3c7; color:#78350f; }
.sec-line.bad { background:#fee2e2; color:#7f1d1d; font-weight:700; }
.sec-items { display:flex; flex-wrap:wrap; gap:6px; margin-bottom:10px; }
.sec-items span { border:1px solid #d1d5db; border-radius:8px; padding:5px 10px; font-size:13px; color:#111827; }
.sec-tasks { display:flex; flex-direction:column; gap:6px; margin-bottom:10px; }
.sec-tasks label { display:flex; align-items:center; gap:10px; border:1px solid #e5e7eb; border-radius:8px; padding:9px 12px; margin:0; font-weight:600; color:#111827; cursor:pointer; }
.sec-tasks input { width:18px; height:18px; margin:0; flex-shrink:0; }
.sec-tasks label.done span { text-decoration:line-through; color:#4b5563; }
.sec-tasks small { margin-left:auto; color:#4b5563; }

.pj-btn { display:inline-flex; align-items:center; min-height:38px; border:1px solid #d1d5db; background:#fff; color:#1f2937; border-radius:9px; padding:8px 14px; font-size:13px; font-weight:700; cursor:pointer; text-decoration:none; }
.pj-btn:hover, .pj-btn:focus { background:#f3f4f6; color:#111827; text-decoration:none; }
.pj-btn.main { background:#1d4ed8; border-color:#1d4ed8; color:#fff; }
.pj-btn.main:hover, .pj-btn.main:focus { background:#1e40af; color:#fff; }
.pj-btn.quiet { border-color:transparent; background:none; color:#b91c1c; }
.pj-btn:focus-visible { outline:2px solid #2563eb; outline-offset:2px; }
.pj-wait { background:#fef3c7; color:#78350f; border-radius:9px; padding:9px 13px; font-size:13px; font-weight:700; }
</style>
@endsection

@section('content')
<div class="sec-page">

    @if($isAdmin)
    <a href="{{ route('production.index') }}" class="sec-back">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 12H5M12 5l-7 7 7 7"/></svg>
        Full Production Board
    </a>
    @endif

    <div class="sec-hero">
        <h1>{{ $stageLabel }} Dashboard</h1>
        <p>Jobs in your section — start tasks, update work, and move completed jobs forward.</p>
        @if($sectionHead && $sectionHead->user)
        @php
            $hu = $sectionHead->user;
            $hname = trim(($hu->surname ?? '') . ' ' . ($hu->first_name ?? '') . ' ' . ($hu->last_name ?? ''));
        @endphp
        <div class="sec-head-info">
            👑 Section Head: <strong>{{ $hname ?: $hu->username }}</strong>
            @if($sectionHead->whatsapp_number) · 📱 {{ $sectionHead->whatsapp_number }} @endif
        </div>
        @endif
    </div>

    @include('partials.my_attendance_card')
    @include('partials.my_tasks_card')
    @if($waitingRatings)
    <div style="background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:16px;margin-bottom:16px;font-size:14px;color:#1f2937;">
        <b style="font-size:15px;color:#111827;">Finished jobs: rate everybody who worked on them ({{ count($waitingRatings) }})</b>
        @include('production.performance._final')
    </div>
    @endif

    @if(count($myStages) > 1)
    <div class="sec-nav">
        @foreach($myStages as $sk)
        <a href="{{ route('production.section', $sk) }}" class="{{ $sk === $stage ? 'active' : '' }}">{{ $stages[$sk] ?? ucfirst($sk) }}</a>
        @endforeach
    </div>
    @endif

    <div class="sec-tabs">
        @foreach(['all' => 'All', 'new' => 'New', 'progress' => 'In progress', 'ready' => 'Ready to move', 'hold' => 'On hold', 'coming' => 'Coming here', 'sent' => 'Sent on'] as $key => $label)
        <a href="{{ route('production.section', ['stage' => $stage, 'filter' => $key, 'q' => $search]) }}"
           class="sec-tab {{ $filter === $key ? 'active' : '' }}">
            {{ $label }}<span class="cnt">({{ $stats[$key] }})</span>
        </a>
        @endforeach
    </div>

    <form method="GET" action="{{ route('production.section', $stage) }}" class="sec-bar">
        @if($filter !== 'all')<input type="hidden" name="filter" value="{{ $filter }}">@endif
        <input type="text" name="q" placeholder="Search job, customer, number…" value="{{ $search }}" aria-label="Search jobs">
        <button type="submit" class="sec-btn">Search</button>
        @if($search)
        <a href="{{ route('production.section', ['stage' => $stage, 'filter' => $filter !== 'all' ? $filter : null]) }}" class="sec-btn outline">Clear</a>
        @endif
        @if($isAdmin)
        <a href="{{ route('production.start-job') }}" class="sec-btn outline" style="margin-left:auto;">+ Start Job</a>
        @endif
    </form>

    <div class="sec-list">
        @forelse($jobs as $job)
        @php
            $record = $elsewhere ? null : $openStages->get($job->id);
            $work = $elsewhere ? null : $workStatus[$job->id];
            $workLabels = ['new' => 'Not started', 'progress' => 'In progress', 'paused' => 'Paused', 'ready' => 'Work done', 'hold' => 'On hold'];
            $priColor = \App\ProductionJob::priorityColor($job->priority);
            $plan = $job->sectionPlans->firstWhere('stage', $stage);
            $stageTasks = $job->tasks->where('stage', $stage);
            $stageAssignees = $job->assignments->where('stage', $stage);
            $working = $record ? $record->sessions->whereNull('ended_at') : collect();
            $jobDue = $dues[$job->id] ?? null;
        @endphp
        <div class="sec-job {{ $job->priority === 'urgent' && $work !== 'hold' ? 'urgent' : '' }}">
            <div class="sec-job-head">
                <div style="flex:1;min-width:0;">
                    <div class="sec-job-num">{{ $job->job_number }}</div>
                    <div class="sec-job-title">{{ $job->title }}</div>
                    <div class="sec-job-meta">
                        <span class="sec-tag" style="background:{{ $priColor }}22;color:#111827;border:1px solid {{ $priColor }};">{{ ucfirst($job->priority) }}</span>
                        <span>{{ $job->customer_name }}</span>
                        @if($job->customer_phone)<span>{{ $job->customer_phone }}</span>@endif
                        @if($job->due_date)
                        <span style="{{ $job->isOverdue() ? 'color:#b91c1c;font-weight:700;' : '' }}">Due {{ $job->due_date->isToday() ? 'today' : $job->due_date->format('d M Y') }}{{ $job->isOverdue() ? ' (late)' : '' }}</span>
                        @endif
                        @if($plan && $plan->estimated_minutes)
                        <span>Estimate {{ $plan->formattedEstimate() }}</span>
                        @endif
                    </div>
                </div>
                @if($elsewhere)
                <span class="sec-status new">{{ $job->status === 'hold' ? 'On hold in ' : 'In ' }}{{ $stages[$job->current_stage] }}</span>
                @else
                <span class="sec-status {{ $work }}">{{ $workLabels[$work] }}</span>
                @endif
            </div>

            @if($work === 'hold')
            <div class="sec-line warn">{{ \App\Services\ProductionFlow::HOLD_REASONS[$job->hold_reason] ?? 'On hold' }}{{ $job->status_note ? ': '.$job->status_note : '' }}@if($job->status_at) (since {{ $job->status_at->format('d M') }})@endif</div>
            @endif
            @if($record && $record->is_rework)
            <div class="sec-line bad">{{ $record->notes }}</div>
            @elseif($record && $record->notes)
            <div class="sec-line">Note: {{ $record->notes }}</div>
            @endif
            @if($jobDue && $jobDue['to_collect'] > 0)
            <div class="sec-line bad">Rs. {{ number_format($jobDue['to_collect'], 2) }} still unpaid on invoice {{ $jobDue['invoice_no'] }}.</div>
            @endif
            @if($working->isNotEmpty())
            <div class="sec-line">Working now: {{ $working->map(fn ($s) => \App\ProductionJobAssignment::userDisplayName($s->user))->unique()->implode(', ') }}</div>
            @endif

            <div class="sec-job-body">
                @if($job->items->isNotEmpty())
                <div class="sec-items">
                    @foreach($job->items as $item)
                    <span>{{ $item->name }} <b>× {{ (float) $item->quantity }}</b></span>
                    @endforeach
                </div>
                @endif
                @if($plan && $plan->notes)
                <div class="sec-job-desc">{{ $plan->notes }}</div>
                @endif
                @if($job->description)
                <div class="sec-job-desc">{{ $job->description }}</div>
                @endif
                @if($stageAssignees->count())
                <div style="margin-bottom:10px;">For: {{ $stageAssignees->map(fn ($a) => \App\ProductionJobAssignment::userDisplayName($a->user))->implode(', ') }}</div>
                @endif
                @if($stageTasks->count())
                <div class="sec-tasks">
                    @foreach($stageTasks as $t)
                    <label class="{{ $t->is_completed ? 'done' : '' }}">
                        <input type="checkbox" @checked($t->is_completed) @disabled($elsewhere || $work === 'hold') onchange="this.disabled=true;Prod.task({{ $job->id }}, {{ $t->id }})">
                        <span>{{ $t->title }}</span>
                        @if($t->formattedEstimate())<small>{{ $t->formattedEstimate() }}</small>@endif
                    </label>
                    @endforeach
                </div>
                @endif
                @if($job->google_drive_url || $job->files->count())
                <div class="sec-tags">
                    @if($job->google_drive_url)
                    <a href="{{ $job->google_drive_url }}" target="_blank" rel="noopener" class="sec-tag" style="background:#dcfce7;color:#166534;">Google Drive</a>
                    @endif
                    @if($job->files->count())
                    <span class="sec-tag" style="background:#e0e7ff;color:#3730a3;">{{ $job->files->count() }} {{ $job->files->count() === 1 ? 'file' : 'files' }}</span>
                    @endif
                </div>
                @endif
            </div>

            <div class="sec-job-foot">
                <a href="{{ route('production.show', $job) }}" class="pj-btn">Open</a>
                @if(! $elsewhere)
                    @include('production.partials._job_buttons', ['request' => $pendingApprovals->get($job->id)])
                @endif
            </div>
        </div>
        @empty
        <div class="sec-empty">
            <strong>{{ $filter === 'all' ? 'No jobs in this section' : 'No jobs in this list' }}</strong>
            <div style="margin-top:6px;font-size:13px;">New jobs show here when they arrive in {{ $stageLabel }}.</div>
        </div>
        @endforelse
    </div>
</div>
@include('production.partials._actions')
@include('partials.handover')
@endsection

@section('javascript')
@include('partials.my_attendance_script')
<script>
Prod.live({!! json_encode('stage='.$stage) !!});
</script>
@endsection
