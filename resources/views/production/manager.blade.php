@extends('layouts.app')
@section('title', 'Production Manager Dashboard')

@section('css')
<style>
.pm-page { padding: 0 20px 60px; max-width: 1100px; margin: 0 auto; }
.pm-hero {
    border-radius: 16px; padding: 24px 28px; margin: 18px 0;
    color: #fff !important;
    background: linear-gradient(135deg, #0f172a 0%, #1e3a5f 55%, #2563eb 100%);
    box-shadow: 0 4px 20px rgba(15,23,42,.25);
}
.pm-hero h1 { font-size: 22px; font-weight: 800; margin: 0 0 6px; color: #fff !important; }
.pm-hero p { margin: 0; font-size: 13px; color: #fff !important; opacity: .9; }
.pm-tabs { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 12px; }
.pm-tab {
    padding: 8px 14px; border-radius: 20px; font-size: 12px; font-weight: 700;
    text-decoration: none; background: #fff; border: 1px solid #e5e7eb; color: #374151;
}
.pm-tab:hover { text-decoration: none; border-color: #2563eb; color: #2563eb; }
.pm-tab.active { background: #2563eb; border-color: #2563eb; color: #fff; }
.pm-tab .cnt { opacity: .85; margin-left: 4px; }
.pm-card {
    background: #fff; border: 1px solid #e5e7eb; border-radius: 14px;
    padding: 16px 18px; margin-bottom: 12px;
}
.pm-card-top { display: flex; flex-wrap: wrap; gap: 12px; justify-content: space-between; align-items: flex-start; }
.pm-job-num { font-size: 10px; font-weight: 700; color: #9ca3af; text-transform: uppercase; letter-spacing: .06em; }
.pm-title { font-size: 16px; font-weight: 800; color: #111827; margin: 2px 0 6px; }
.pm-meta { font-size: 12px; color: #6b7280; display: flex; flex-wrap: wrap; gap: 10px; }
.pm-arrow {
    display: inline-flex; align-items: center; gap: 8px; margin-top: 10px;
    font-size: 13px; font-weight: 700; color: #111827;
}
.pm-badge {
    font-size: 11px; font-weight: 800; padding: 4px 12px; border-radius: 20px;
    text-transform: uppercase; letter-spacing: .04em;
}
.pm-badge.pending { background: #fef3c7; color: #b45309; }
.pm-badge.approved { background: #dcfce7; color: #15803d; }
.pm-badge.rejected { background: #fee2e2; color: #b91c1c; }
.pm-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 14px; }
.pm-btn {
    border: none; border-radius: 8px; padding: 8px 14px; font-size: 12px;
    font-weight: 700; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center;
}
.pm-btn-view { background: #f3f4f6; color: #374151; }
.pm-btn-approve { background: #15803d; color: #fff; }
.pm-btn-reject { background: #b91c1c; color: #fff; }
.pm-notes { margin-top: 10px; font-size: 12px; color: #4b5563; background: #f9fafb; border-radius: 8px; padding: 10px 12px; }
.pm-empty { text-align: center; padding: 48px 20px; color: #6b7280; background: #fff; border: 1px solid #e5e7eb; border-radius: 14px; }
.pm-toast {
    position: fixed; bottom: 24px; right: 24px; background: #111827; color: #fff;
    padding: 12px 18px; border-radius: 10px; font-size: 13px; font-weight: 600;
    opacity: 0; pointer-events: none; transition: opacity .2s; z-index: 9999;
}
.pm-toast.show { opacity: 1; }
.pm-settings > label { display:flex; gap:12px; align-items:flex-start; padding:12px 0; margin:0; border-bottom:1px solid #f3f4f6; font-weight:400; cursor:pointer; }
.pm-settings input[type=checkbox] { width:18px; height:18px; margin:2px 0 0; flex-shrink:0; }
.pm-settings b { font-size:14px; color:#111827; }
.pm-settings small { display:block; font-size:13px; color:#4b5563; margin-top:2px; }
.pm-numbers { padding:14px 0; max-width:480px; }
.pm-btn-save { background:#1d4ed8; color:#fff; padding:10px 18px; font-size:14px; }
.pm-month { display:flex; flex-wrap:wrap; align-items:center; gap:10px; margin-bottom:14px; font-size:14px; color:#111827; }
.pm-month label { margin:0; }
.pm-month input { border:1px solid #9ca3af; border-radius:8px; padding:7px 10px; background:#fff; }
.pm-table { margin:0; font-size:13px; color:#1f2937; }
.pm-table th { color:#374151; border-top:0 !important; }
.pm-type-tabs { display:flex; flex-wrap:wrap; gap:8px; margin-bottom:14px; }
.pm-type-tab {
    flex:1 1 140px; text-align:center; padding:12px; border-radius:12px; font-weight:800; font-size:13px;
    text-decoration:none; border:1.5px solid #e5e7eb; background:#fff; color:#374151;
}
.pm-type-tab.active { border-color:#2563eb; background:#eff6ff; color:#1d4ed8; }
.pm-type-tab:hover { text-decoration:none; }
</style>
@endsection

@section('content')
@php
    $tab = $tab ?? 'moves';
    $movePending = $moveCounts['pending'] ?? 0;
    $matPending = $materialCounts['pending'] ?? 0;
@endphp
<div class="pm-page">
    <div class="pm-hero">
        <h1>Production Manager Dashboard</h1>
        <p>Approve what the sections ask for and see what had to be done again.</p>
    </div>

    <div class="pm-type-tabs">
        <a href="{{ route('production.manager', ['tab' => 'moves', 'filter' => $filter]) }}" class="pm-type-tab {{ $tab === 'moves' ? 'active' : '' }}">
            Approvals {{ $movePending > 0 ? '('.$movePending.')' : '' }}
        </a>
        <a href="{{ route('production.manager', ['tab' => 'materials', 'filter' => $filter]) }}" class="pm-type-tab {{ $tab === 'materials' ? 'active' : '' }}">
            Material Requests {{ $matPending > 0 ? '('.$matPending.')' : '' }}
        </a>
        <a href="{{ route('production.manager', ['tab' => 'returns']) }}" class="pm-type-tab {{ $tab === 'returns' ? 'active' : '' }}">Returns</a>
        <a href="{{ route('production.manager', ['tab' => 'settings']) }}" class="pm-type-tab {{ $tab === 'settings' ? 'active' : '' }}">Settings</a>
    </div>

    @if($tab === 'settings')
    <form method="POST" action="{{ route('production.settings.save') }}" class="pm-card pm-settings">
        @csrf
        <label><input type="checkbox" name="approve_every_move" value="1" @checked($settings['approve_every_move'])>
            <span><b>Approve every move</b><small>Off: a normal move to the next section goes through at once. Sending back, skipping a section and cancelling always need you.</small></span></label>
        <label><input type="checkbox" name="notify_ready" value="1" @checked($settings['notify_ready'])>
            <span><b>Tell the customer when the job is ready</b><small>WhatsApp message when the job reaches Dispatch.</small></span></label>
        <label><input type="checkbox" name="notify_out" value="1" @checked($settings['notify_out'])>
            <span><b>Tell the customer when the job is handed over</b><small>Not sent for a Fardar parcel. That one has its own message.</small></span></label>
        <label><input type="checkbox" name="remind_jobs" value="1" @checked($settings['remind_jobs'])>
            <span><b>Remind about stuck jobs every morning</b><small>One WhatsApp message to the managers and section heads: late jobs, due today or tomorrow, on hold, not started, finished but not moved on.</small></span></label>
        <label><input type="checkbox" name="day_summary" value="1" @checked($settings['day_summary'])>
            <span><b>Summary of the day in the evening</b><small>One WhatsApp message to the managers after 7 PM: for every person the work, breaks, free time, time in the system, jobs and to-dos finished.</small></span></label>
        <label><input type="checkbox" name="todo_messages" value="1" @checked($settings['todo_messages'])>
            <span><b>To-do messages</b><small>To the employee when the time is nearly over, when it is time to start and when a to-do is late. To the person who gave the to-do when it is finished or late.</small></span></label>
        <label><input type="checkbox" name="weekly_report" value="1" @checked($settings['weekly_report'])>
            <span><b>Week report every Monday morning</b><small>The best three, work, free time, jobs, mistakes, OT, deletes and discounts of the last 7 days, compared with the week before.</small></span></label>
        <label><input type="checkbox" name="alert_unfinished" value="1" @checked($settings['alert_unfinished'])>
            <span><b>Tell when somebody goes home with work not finished</b><small>Before Out, staff say what happens to each job and to-do. Going without saying, or blocked work, is sent to you. Nothing is closed.</small></span></label>
        <label><input type="checkbox" name="alert_sensitive" value="1" @checked($settings['alert_sensitive'])>
            <span><b>Tell at once about deletes, refunds and stock adjustments</b><small>Price changes, discounts and logins are written in Production Performance → Watch.</small></span></label>
        <label><input type="checkbox" name="alert_deadline" value="1" @checked($settings['alert_deadline'])>
            <span><b>Warn about jobs that will miss the due date</b><small>From the usual time of each section, learned from earlier jobs of the same product.</small></span></label>
        <label><input type="checkbox" name="alert_urgent" value="1" @checked($settings['alert_urgent'])>
            <span><b>Warn when an urgent job has nobody on it for an hour</b></span></label>
        <label><input type="checkbox" name="ot_approval" value="1" @checked($settings['ot_approval'])>
            <span><b>OT needs approval</b><small>Salary counts only the OT you approve in Production Performance → OT. It starts from the day you switch it on{{ $settings['ot_approval_from'] ? ' (on since '.date('d M Y', strtotime($settings['ot_approval_from'])).')' : '' }}, so earlier OT does not change.</small></span></label>
        <label><input type="checkbox" name="track_link" value="1" @checked($settings['track_link'])>
            <span><b>Tracking link for the customer</b><small>The message when the job starts has a link where the customer sees the section the job is in. No prices or staff names.</small></span></label>
        <label><input type="checkbox" name="notify_delay" value="1" @checked($settings['notify_delay'])>
            <span><b>Tell the customer when the job is late</b><small>One WhatsApp message the day after the due date, with the tracking link.</small></span></label>
        <div class="pm-numbers">
            <b>Alerts to the managers</b> <small>(0 = off)</small>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:10px;margin-top:8px;">
                <label style="font-weight:400;">Free for (minutes)<input type="number" name="alert_free" min="0" max="600" class="form-control" value="{{ $settings['alert_free'] }}"></label>
                <label style="font-weight:400;">Idle in the system for (minutes)<input type="number" name="alert_idle" min="0" max="600" class="form-control" value="{{ $settings['alert_idle'] }}"></label>
                <label style="font-weight:400;">Section work longer than usual by (%)<input type="number" name="alert_over" min="0" max="1000" class="form-control" value="{{ $settings['alert_over'] }}"></label>
                <label style="font-weight:400;">Help not answered in (minutes)<input type="number" name="alert_help" min="0" max="600" class="form-control" value="{{ $settings['alert_help'] }}"></label>
                <label style="font-weight:400;">Timer on after the shift, nothing done for (minutes)<input type="number" name="alert_quiet" min="0" max="600" class="form-control" value="{{ $settings['alert_quiet'] }}"></label>
                <label style="font-weight:400;">Many discounts: this many in a day<input type="number" name="many_discounts" min="0" max="1000" class="form-control" value="{{ $settings['many_discounts'] }}"></label>
                <label style="font-weight:400;">Night starts at (hour, 0–23)<input type="number" name="night_from" min="0" max="23" class="form-control" value="{{ $settings['night_from'] }}"></label>
                <label style="font-weight:400;">Night ends at (hour, 0–23)<input type="number" name="night_to" min="0" max="23" class="form-control" value="{{ $settings['night_to'] }}"></label>
            </div>
        </div>
        <div class="pm-numbers">
            <label for="managerNumbers"><b>WhatsApp numbers of the Production Manager</b></label>
            <input type="text" id="managerNumbers" name="manager_numbers" class="form-control" maxlength="300" value="{{ old('manager_numbers', $settings['manager_numbers']) }}" placeholder="0771234567, 0717654321">
            <small>Approval and material requests go to these numbers. Separate them with a comma.</small>
        </div>
        <button type="submit" class="pm-btn pm-btn-save">Save settings</button>
    </form>
    @elseif($tab === 'returns')
    <form method="GET" class="pm-month">
        <input type="hidden" name="tab" value="returns">
        <label for="returnsMonth">Month</label>
        <input type="month" id="returnsMonth" name="month" value="{{ $month }}" onchange="this.form.submit()">
        <span><b>{{ $returns->count() }}</b> returned, loss <b>Rs. {{ number_format($returns->sum('loss_amount'), 2) }}</b></span>
    </form>
    @if($returns->isEmpty())
    <div class="pm-empty"><strong>No job was sent back this month</strong></div>
    @else
    @php $faultName = fn ($key) => $key ? ($stages[$key] ?? ['customer' => 'Customer', 'material' => 'Bad material'][$key] ?? $key) : 'Not known'; @endphp
    <div class="pm-card" style="overflow-x:auto;">
        <table class="table pm-table">
            <thead><tr><th>Whose mistake</th><th class="text-right">Returns</th><th class="text-right">Loss, Rs.</th></tr></thead>
            <tbody>
                @foreach($returns->groupBy('fault_stage')->sortByDesc(fn ($rows) => $rows->sum('loss_amount')) as $fault => $rows)
                <tr><td>{{ $faultName($fault) }}</td><td class="text-right">{{ $rows->count() }}</td><td class="text-right">{{ number_format($rows->sum('loss_amount'), 2) }}</td></tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <div class="pm-card" style="overflow-x:auto;">
        <table class="table pm-table">
            <thead><tr><th>Date</th><th>Job</th><th>Sent back</th><th>What was wrong</th><th>Whose mistake</th><th class="text-right">Loss, Rs.</th></tr></thead>
            <tbody>
                @foreach($returns as $row)
                <tr>
                    <td style="white-space:nowrap;">{{ $row->created_at->format('d M Y') }}</td>
                    <td>@if($row->job)<a href="{{ route('production.show', $row->job) }}">{{ $row->job->job_number }}</a>@endif</td>
                    <td>{{ $stages[$row->from_stage] ?? $row->from_stage }} to {{ $stages[$row->to_stage] ?? $row->to_stage }}</td>
                    <td>{{ $row->reason }}</td>
                    <td>{{ $faultName($row->fault_stage) }}{{ $row->faultUser ? ', '.\App\ProductionJobAssignment::userDisplayName($row->faultUser) : '' }}</td>
                    <td class="text-right">{{ number_format($row->loss_amount, 2) }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @endif
    @else
    <div class="pm-tabs">
        @foreach(['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'all' => 'All'] as $key => $label)
        <a href="{{ route('production.manager', ['tab' => $tab, 'filter' => $key]) }}" class="pm-tab {{ $filter === $key ? 'active' : '' }}">
            {{ $label }} <span class="cnt">{{ $counts[$key] ?? 0 }}</span>
        </a>
        @endforeach
    </div>

    @if($tab === 'materials')
        @forelse($materialRequests as $req)
            @php
                $job = $req->job;
                $mat = $req->material;
                $requester = $req->requester;
                $reqName = $requester
                    ? trim(($requester->surname ?? '').' '.($requester->first_name ?? '').' '.($requester->last_name ?? ''))
                    : '—';
                $reqName = trim($reqName) !== '' ? $reqName : ($requester->username ?? 'User');
                $unit = $mat?->unit?->abbreviation ?? '';
            @endphp
            <div class="pm-card">
                <div class="pm-card-top">
                    <div>
                        <div class="pm-job-num">{{ $job->job_number ?? 'Job #'.$req->job_id }} · {{ $stages[$req->stage ?: 'production'] ?? $req->stage }}</div>
                        <div class="pm-title">{{ $mat->name ?? 'Material' }}</div>
                        <div class="pm-meta">
                            <span>Qty: <strong>{{ rtrim(rtrim(number_format((float)$req->quantity, 4, '.', ''), '0'), '.') }} {{ $unit }}</strong></span>
                            <span>Job: {{ $job->title ?? '—' }}</span>
                            <span>👤 {{ $job->customer_name ?? '—' }}</span>
                            <span>Requested by {{ $reqName }}</span>
                            <span>{{ $req->created_at?->format('d M Y, h:i A') }}</span>
                        </div>
                        @if($req->notes)
                        <div class="pm-notes"><strong>Notes:</strong> {{ $req->notes }}</div>
                        @endif
                        @if($req->review_notes && $req->status !== 'pending')
                        <div class="pm-notes"><strong>Manager note:</strong> {{ $req->review_notes }}</div>
                        @endif
                    </div>
                    <span class="pm-badge {{ $req->status }}">{{ $req->status }}</span>
                </div>
                <div class="pm-actions">
                    @if($job)
                    <a href="{{ route('production.show', $job) }}" class="pm-btn pm-btn-view">Open Job</a>
                    @endif
                    @if($req->status === 'pending')
                    <button type="button" class="pm-btn pm-btn-approve" onclick="reviewMat({{ $req->id }}, 'approve', this)">Approve &amp; Issue</button>
                    <button type="button" class="pm-btn pm-btn-reject" onclick="reviewMat({{ $req->id }}, 'reject', this)">Reject</button>
                    @endif
                </div>
            </div>
        @empty
            <div class="pm-empty">
                <div style="font-size:32px;margin-bottom:8px;">📦</div>
                <strong>No {{ $filter === 'all' ? '' : $filter.' ' }}material requests</strong>
                <div style="margin-top:6px;font-size:12px;">When a section asks for raw materials, it shows here.</div>
            </div>
        @endforelse
        <div style="margin-top:16px;">{{ $materialRequests instanceof \Illuminate\Contracts\Pagination\Paginator ? $materialRequests->links() : '' }}</div>
    @else
        @forelse($requests as $req)
            @php
                $job = $req->job;
                $fromLabel = $stages[$req->from_stage] ?? ucfirst($req->from_stage);
                $payload = $req->payload ?? [];
                $fault = $payload['fault_stage'] ?? null;
                $requester = $req->requester;
                $reqName = $requester
                    ? trim(($requester->surname ?? '').' '.($requester->first_name ?? '').' '.($requester->last_name ?? ''))
                    : '—';
                $reqName = trim($reqName) !== '' ? $reqName : ($requester->username ?? 'User');
            @endphp
            <div class="pm-card" id="approval-{{ $req->id }}">
                <div class="pm-card-top">
                    <div>
                        <div class="pm-job-num">{{ $job->job_number ?? 'Job #'.$req->job_id }}</div>
                        <div class="pm-title">{{ $job->title ?? 'Production job' }}</div>
                        <div class="pm-meta">
                            <span>👤 {{ $job->customer_name ?? '—' }}</span>
                            <span>Requested by {{ $reqName }}</span>
                            <span>{{ $req->created_at?->format('d M Y, h:i A') }}</span>
                        </div>
                        <div class="pm-arrow">
                            <span style="background:#ede9fe;color:#5b3fd9;padding:4px 10px;border-radius:8px;">{{ $fromLabel }}</span>
                            <span style="background:{{ in_array($req->type, ['return', 'cancel'], true) ? '#fee2e2;color:#991b1b' : '#dbeafe;color:#1d4ed8' }};padding:4px 10px;border-radius:8px;">{{ \App\Services\ProductionFlow::requestLabel($req) }}</span>
                        </div>
                        @if($req->notes)
                        <div class="pm-notes"><strong>{{ in_array($req->type, ['return', 'cancel'], true) ? 'Reason' : 'Handover notes' }}:</strong> {{ $req->notes }}</div>
                        @endif
                        @if($req->type === 'return')
                        <div class="pm-notes">Mistake: <strong>{{ $fault ? ($stages[$fault] ?? ['customer' => 'Customer', 'material' => 'Bad material'][$fault] ?? $fault) : 'Not known' }}</strong>@if(! empty($payload['loss_amount'])), loss <strong>Rs. {{ number_format((float) $payload['loss_amount'], 2) }}</strong>@endif</div>
                        @endif
                        @if($req->review_notes && $req->status !== 'pending')
                        <div class="pm-notes"><strong>Manager note:</strong> {{ $req->review_notes }}</div>
                        @endif
                    </div>
                    <span class="pm-badge {{ $req->status }}">{{ $req->status }}</span>
                </div>

                <div class="pm-actions">
                    @if($job)
                    <a href="{{ route('production.show', $job) }}" class="pm-btn pm-btn-view">Open Job</a>
                    @endif
                    @if($req->status === 'pending')
                    <button type="button" class="pm-btn pm-btn-approve" onclick="reviewMove({{ $req->id }}, 'approve', this)">Approve</button>
                    <button type="button" class="pm-btn pm-btn-reject" onclick="reviewMove({{ $req->id }}, 'reject', this)">Reject</button>
                    @endif
                </div>
            </div>
        @empty
            <div class="pm-empty">
                <div style="font-size:32px;margin-bottom:8px;">✅</div>
                <strong>No {{ $filter === 'all' ? '' : $filter.' ' }}requests</strong>
                <div style="margin-top:6px;font-size:12px;">When a section asks to send back, skip or cancel, it shows here.</div>
            </div>
        @endforelse
        <div style="margin-top:16px;">{{ $requests instanceof \Illuminate\Contracts\Pagination\Paginator ? $requests->links() : '' }}</div>
    @endif
    @endif
</div>

@include('production.partials._actions', ['actionJobs' => [], 'isProductionManager' => true])

<div id="pmToast" class="pm-toast"></div>
@endsection

@section('javascript')
<script>
@if(in_array($tab, ['moves', 'materials'], true))
Prod.live('');
@endif
const CSRF = '{{ csrf_token() }}';
const MOVE_BASE = '{{ url('production/approvals') }}';
const MAT_BASE = '{{ url('production/material-requests') }}';

function toast(msg, isError) {
    const t = document.getElementById('pmToast');
    t.textContent = msg;
    t.style.background = isError ? '#ef4444' : '#111827';
    t.classList.add('show');
    setTimeout(() => t.classList.remove('show'), 2800);
}

function reviewMove(id, action, btn) {
    const note = prompt(action === 'reject' ? 'Rejection note (optional):' : 'Approval note (optional):', '');
    if (note === null) return;
    btn.disabled = true;
    fetch(`${MOVE_BASE}/${id}/${action}`, {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': CSRF, 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({ review_notes: note || null })
    })
    .then(r => r.json())
    .then(d => {
        if (!d.success) { toast(d.message || 'Failed.', true); btn.disabled = false; return; }
        toast(d.message || 'Done');
        setTimeout(() => location.reload(), 700);
    })
    .catch(() => { toast('Request failed.', true); btn.disabled = false; });
}

function reviewMat(id, action, btn) {
    const note = prompt(action === 'reject' ? 'Rejection note (optional):' : 'Approval note (optional):', '');
    if (note === null) return;
    btn.disabled = true;
    fetch(`${MAT_BASE}/${id}/${action}`, {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': CSRF, 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({ review_notes: note || null })
    })
    .then(r => r.json())
    .then(d => {
        if (!d.success) { toast(d.message || 'Failed.', true); btn.disabled = false; return; }
        toast(d.message || 'Done');
        setTimeout(() => location.reload(), 700);
    })
    .catch(() => { toast('Request failed.', true); btn.disabled = false; });
}
</script>
@endsection
