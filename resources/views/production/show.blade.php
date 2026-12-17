@extends('layouts.app')
@section('title', $job->job_number . ' — ' . $job->title)

@section('css')
@include('production.partials.convert-product-styles')
<style>
/* ── Layout ─────────────────────────────────────────────────── */
.pjob-page      { padding: 0 20px 60px; max-width: 1200px; margin: 0 auto; }
.pjob-back      { display: inline-flex; align-items: center; gap: 6px; color: #7c5cfc; font-size: 13px; font-weight: 600; text-decoration: none; margin: 18px 0 14px; }
.pjob-back:hover{ text-decoration: none; color: #5b3fd9; }

/* ── Hero header ────────────────────────────────────────────── */
@php $jobStageColor = \App\ProductionJob::stageColor($job->current_stage); @endphp
.pjob-hero      {
    background: linear-gradient(135deg, #0f172a 0%, #1e1b4b 55%, {{ $jobStageColor }} 100%);
    border-radius: 18px;
    padding: 28px 30px;
    color: #fff !important;
    margin-bottom: 22px;
    position: relative;
    overflow: hidden;
    box-shadow: inset 0 -3px 0 {{ $jobStageColor }}, 0 4px 20px rgba(15,23,42,.25);
}
.pjob-hero::after { content: ''; position: absolute; right: -40px; top: -40px; width: 200px; height: 200px; border-radius: 50%; background: {{ $jobStageColor }}33; }
.pjob-hero-top  { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-start; justify-content: space-between; position: relative; z-index: 1; }
.pjob-num       { font-size: 11px; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: #fff !important; opacity: .75; }
.pjob-title-h   { font-size: 22px; font-weight: 800; margin: 4px 0 10px; color: #fff !important; }
.pjob-cust      { font-size: 14px; color: #fff !important; opacity: .9; display: flex; align-items: center; gap: 7px; }
body.theme-admin-pro #scrollable-container .pjob-hero,
body.theme-admin-pro #scrollable-container .pjob-hero .pjob-num,
body.theme-admin-pro #scrollable-container .pjob-hero .pjob-title-h,
body.theme-admin-pro #scrollable-container .pjob-hero .pjob-cust {
    color: #fff !important;
}
.pjob-actions   { display: flex; gap: 8px; flex-wrap: wrap; position: relative; z-index: 1; }

/* Stage badge */
.pjob-stage-badge { display: inline-flex; align-items: center; gap: 7px; background: rgba(255,255,255,.15); backdrop-filter: blur(6px); border: 1px solid rgba(255,255,255,.2); border-radius: 30px; padding: 6px 16px; font-size: 13px; font-weight: 700; color: #fff; }
.pjob-stage-dot   { width: 10px; height: 10px; border-radius: 50%; flex-shrink: 0; }

/* Action buttons */
.pjob-btn       { display: inline-flex; align-items: center; gap: 6px; padding: 9px 18px; border-radius: 10px; font-size: 13px; font-weight: 700; border: none; cursor: pointer; text-decoration: none; transition: all .15s; }
.pjob-btn-adv   { background: #10b981; color: #fff; }
.pjob-btn-adv:hover { background: #059669; color: #fff; text-decoration: none; }
.pjob-btn-edit  { background: rgba(255,255,255,.15); color: #fff; border: 1px solid rgba(255,255,255,.3); }
.pjob-btn-edit:hover { background: rgba(255,255,255,.25); color: #fff; text-decoration: none; }
.pjob-btn-inq   { background: rgba(255,255,255,.12); color: #fff; border: 1px solid rgba(255,255,255,.2); font-size: 12px; }
.pjob-btn-inq:hover { background: rgba(255,255,255,.22); color: #fff; text-decoration: none; }

/* Stage pipeline */
.pjob-pipeline  { display: flex; align-items: center; gap: 0; margin: 16px 0 0; flex-wrap: wrap; }
.pjob-pip-step  { display: flex; flex-direction: column; align-items: center; gap: 4px; flex: 1; min-width: 60px; }
.pjob-pip-dot   { width: 30px; height: 30px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 11px; font-weight: 800; border: 3px solid rgba(255,255,255,.3); color: rgba(255,255,255,.5); }
.pjob-pip-dot.active   { border-color: #fff; color: #fff; background: rgba(255,255,255,.2); }
.pjob-pip-dot.done     { background: rgba(255,255,255,.9); color: #312e81; border-color: #fff; }
.pjob-pip-label { font-size: 9px; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; opacity: .7; text-align: center; }
.pjob-pip-label.active { opacity: 1; }
.pjob-pip-line  { flex: 1; height: 2px; background: rgba(255,255,255,.2); margin-bottom: 16px; min-width: 14px; }
.pjob-pip-line.done { background: rgba(255,255,255,.7); }

/* ── Grid layout ─────────────────────────────────────────────── */
.pjob-grid      { display: grid; grid-template-columns: 1fr 340px; gap: 18px; align-items: start; }
@media (max-width: 900px) { .pjob-grid { grid-template-columns: 1fr; } }

/* ── Cards ───────────────────────────────────────────────────── */
.pjob-card      { background: #fff; border: 1px solid #e5e7eb; border-radius: 14px; overflow: hidden; margin-bottom: 18px; }
.pjob-card-head { padding: 13px 18px; border-bottom: 1px solid #f3f4f6; display: flex; align-items: center; gap: 9px; }
.pjob-card-head h3 { font-size: 14px; font-weight: 800; color: #111827; margin: 0; }
.pjob-card-body { padding: 16px 18px; }
.pjob-card-icon { width: 28px; height: 28px; border-radius: 8px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }

/* ── Info rows ───────────────────────────────────────────────── */
.pjob-info-row  { display: flex; gap: 8px; padding: 6px 0; border-bottom: 1px dashed #f3f4f6; font-size: 13px; }
.pjob-info-row:last-child { border-bottom: none; }
.pjob-info-label { color: #6b7280; font-weight: 600; min-width: 110px; flex-shrink: 0; }
.pjob-info-val  { color: #111827; word-break: break-word; }
.pjob-info-val a { color: #7c5cfc; text-decoration: none; }
.pjob-info-val a:hover { text-decoration: underline; }

/* ── File list ───────────────────────────────────────────────── */
.pjob-file-item { display: flex; align-items: center; gap: 10px; padding: 8px 10px; border-radius: 9px; background: #f9fafb; border: 1px solid #e5e7eb; margin-bottom: 7px; }
.pjob-file-icon { font-size: 20px; flex-shrink: 0; }
.pjob-file-name { font-size: 12px; font-weight: 700; color: #111827; flex: 1; word-break: break-all; }
.pjob-file-meta { font-size: 10px; color: #9ca3af; }
.pjob-file-actions { display: flex; gap: 5px; }
.pjob-file-btn  { padding: 3px 9px; border-radius: 6px; font-size: 11px; font-weight: 700; border: none; cursor: pointer; }
.pjob-file-dl   { background: #ede9fe; color: #7c5cfc; text-decoration: none; }
.pjob-file-dl:hover { background: #ddd6fe; text-decoration: none; }
.pjob-file-del  { background: #fee2e2; color: #ef4444; }
.pjob-file-del:hover { background: #fecaca; }

/* ── Upload area ─────────────────────────────────────────────── */
.pjob-upload-area { border: 2px dashed #d1d5db; border-radius: 10px; padding: 20px; text-align: center; cursor: pointer; transition: border-color .15s; }
.pjob-upload-area:hover, .pjob-upload-area.dragover { border-color: #7c5cfc; background: #f5f3ff; }
.pjob-upload-area p { font-size: 12px; color: #9ca3af; margin: 6px 0 0; }

/* ── Timeline ─────────────────────────────────────────────────── */
.pjob-timeline  { position: relative; padding-left: 28px; }
.pjob-timeline::before { content: ''; position: absolute; left: 9px; top: 6px; bottom: 0; width: 2px; background: #e5e7eb; }
.pjob-tl-item   { position: relative; margin-bottom: 18px; }
.pjob-tl-dot    { position: absolute; left: -22px; top: 3px; width: 14px; height: 14px; border-radius: 50%; border: 3px solid #fff; box-shadow: 0 0 0 2px #e5e7eb; }
.pjob-tl-meta   { font-size: 11px; color: #9ca3af; margin-bottom: 2px; }
.pjob-tl-body   { background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 9px; padding: 8px 12px; }
.pjob-tl-stage  { font-size: 12px; font-weight: 800; }
.pjob-tl-notes  { font-size: 12px; color: #374151; margin-top: 3px; }

/* ── Drive link ─────────────────────────────────────────────────── */
.pjob-drive-row { display: flex; gap: 8px; align-items: center; }
.pjob-drive-input { flex: 1; border: 1px solid #d1d5db; border-radius: 8px; padding: 7px 10px; font-size: 12px; color: #374151; outline: none; }
.pjob-drive-input:focus { border-color: #7c5cfc; }
.pjob-drive-btn { background: #7c5cfc; color: #fff; border: none; border-radius: 8px; padding: 7px 14px; font-size: 12px; font-weight: 700; cursor: pointer; flex-shrink: 0; }
.pjob-drive-btn:hover { background: #5b3fd9; }

/* ── Success toast ───────────────────────────────────────────── */
.prod-toast     { position: fixed; bottom: 28px; right: 24px; background: #111827; color: #fff; border-radius: 12px; padding: 12px 20px; font-size: 13px; font-weight: 600; box-shadow: 0 8px 24px rgba(0,0,0,.2); z-index: 9999; display: none; }
.prod-toast.show { display: block; animation: toastIn .3s ease; }
@keyframes toastIn { from { opacity: 0; transform: translateY(12px); } to { opacity: 1; transform: none; } }

/* ── Task status card ────────────────────────────────────────── */
.pjob-task-card  { border-radius: 12px; padding: 14px 16px; margin-bottom: 8px; }
.pjob-task-idle  { background: #f9fafb; border: 1.5px dashed #d1d5db; }
.pjob-task-active{ background: #fffbeb; border: 1.5px solid #f59e0b; }
.pjob-task-done  { background: #f0fdf4; border: 1.5px solid #22c55e; }
.pjob-task-label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; color: #6b7280; margin-bottom: 6px; }
.pjob-task-row   { display: flex; align-items: center; gap: 8px; }
.pjob-task-time  { font-size: 12px; color: #374151; flex: 1; }
.task-btn        { border: none; border-radius: 9px; padding: 7px 16px; font-size: 13px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 5px; }
.task-btn-start  { background: #7c5cfc; color: #fff; }
.task-btn-start:hover { background: #5b3fd9; }
.task-btn-end    { background: #10b981; color: #fff; }
.task-btn-end:hover { background: #059669; }

/* ── Materials ────────────────────────────────────────────────── */
.pjob-mat-search { width: 100%; border: 1px solid #d1d5db; border-radius: 9px; padding: 9px 12px; font-size: 13px; box-sizing: border-box; outline: none; background: #fff; color: #111827; }
.pjob-mat-search:focus { border-color: #7c5cfc; box-shadow: 0 0 0 3px rgba(124, 92, 252, 0.12); }
.pjob-mat-qty-input { width: 80px; border: 1px solid #d1d5db; border-radius: 8px; padding: 7px 10px; font-size: 13px; text-align: center; outline: none; background: #fff; color: #111827; }
body.theme-admin-pro .pjob-mat-search,
body.theme-admin-pro .pjob-mat-qty-input {
    background: #fff !important;
    background-color: #fff !important;
    color: #111827 !important;
    border-color: #d1d5db !important;
}
.pjob-mat-results { border: 1px solid #e5e7eb; border-radius: 9px; overflow: hidden; margin-top: 4px; max-height: 200px; overflow-y: auto; display: none; }
.pjob-mat-option { padding: 9px 12px; font-size: 12px; cursor: pointer; border-bottom: 1px solid #f3f4f6; display: flex; justify-content: space-between; align-items: center; }
.pjob-mat-option:last-child { border-bottom: none; }
.pjob-mat-option:hover { background: #f5f3ff; }
.pjob-mat-option .mat-name { font-weight: 700; color: #111827; }
.pjob-mat-option .mat-meta { font-size: 11px; color: #9ca3af; }
.pjob-mat-option .mat-price { font-size: 12px; font-weight: 700; color: #7c5cfc; white-space: nowrap; }
.pjob-mat-row   { display: flex; align-items: center; gap: 8px; padding: 8px 10px; background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 9px; margin-bottom: 6px; }
.pjob-mat-name  { font-size: 12px; font-weight: 700; color: #111827; flex: 1; }
.pjob-mat-qty   { font-size: 12px; color: #374151; }
.pjob-mat-sub   { font-size: 12px; font-weight: 700; color: #7c5cfc; white-space: nowrap; }
.pjob-mat-del   { background: #fee2e2; color: #ef4444; border: none; border-radius: 6px; padding: 3px 8px; font-size: 11px; cursor: pointer; }
.pjob-mat-total { text-align: right; font-size: 13px; font-weight: 800; color: #111827; padding: 8px 0 0; border-top: 1px dashed #e5e7eb; margin-top: 4px; }
.pjob-mat-add-row { display: flex; gap: 6px; margin-top: 10px; }
.pjob-mat-qty-input:focus { border-color: #7c5cfc; }
.pjob-mat-add-btn { background: #7c5cfc; color: #fff; border: none; border-radius: 8px; padding: 7px 14px; font-size: 12px; font-weight: 700; cursor: pointer; }

/* ── QC Rating stars ─────────────────────────────────────────── */
.qc-rating-display { display: inline-flex; align-items: center; gap: 4px; }
.qc-star-display   { font-size: 16px; }
.qc-star-display.filled { color: #f59e0b; }
.qc-star-display.empty  { color: #d1d5db; }

.pj-btn { display:inline-flex; align-items:center; min-height:38px; border:1px solid #d1d5db; background:#fff; color:#1f2937; border-radius:9px; padding:8px 14px; font-size:13px; font-weight:700; cursor:pointer; text-decoration:none; }
.pj-btn:hover, .pj-btn:focus { background:#f3f4f6; color:#111827; text-decoration:none; }
.pj-btn.main { background:#1d4ed8; border-color:#1d4ed8; color:#fff; }
.pj-btn.main:hover, .pj-btn.main:focus { background:#1e40af; color:#fff; }
.pj-btn.quiet { border-color:transparent; background:none; color:#b91c1c; }
.pj-btn:focus-visible { outline:2px solid #2563eb; outline-offset:2px; }
.pj-wait { background:#fef3c7; color:#78350f; border-radius:9px; padding:9px 13px; font-size:13px; font-weight:700; }
.pjob-hero .pj-btn.quiet { color:#fecaca; }
.pjob-hero .pj-btn.quiet:hover { background:rgba(255,255,255,.15); color:#fff; }
.pjob-state { position:relative; z-index:1; margin-top:14px; background:#fef3c7; color:#78350f; border-radius:10px; padding:10px 14px; font-size:14px; overflow-wrap:anywhere; }
.pjob-plain { margin:0; font-size:13px; color:#4b5563; }
.pjob-line { display:flex; align-items:center; gap:10px; padding:8px 0; border-bottom:1px solid #f3f4f6; font-size:13px; color:#111827; }
.pjob-line > span:first-child { flex:1; min-width:0; overflow-wrap:anywhere; }
.pjob-line > a { flex:1; }
.pjob-line small { display:block; font-size:12px; color:#4b5563; }
.pjob-task { display:flex; align-items:center; gap:10px; border:1px solid #e5e7eb; border-radius:8px; padding:9px 12px; margin:0; font-size:13px; font-weight:600; color:#111827; cursor:pointer; }
.pjob-task input { width:18px; height:18px; margin:0; flex-shrink:0; }
.pjob-task.done span { text-decoration:line-through; color:#4b5563; }
.pjob-task small { margin-left:auto; color:#4b5563; }
.pjob-pick { display:block; width:100%; text-align:left; margin-top:6px; border:1px solid #d1d5db; background:#fff; border-radius:8px; padding:9px 12px; font-size:13px; color:#111827; }
.pjob-pick:hover { background:#eff6ff; border-color:#1d4ed8; }
</style>
@endsection

@section('content')
<div class="pjob-page">

    <a href="{{ $sectionDashboardUrl ?? route('production.index') }}" class="pjob-back">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 12H5M12 5l-7 7 7 7"/></svg>
        Back to {{ $stages[$job->current_stage] ?? 'Section' }} Dashboard
    </a>

    {{-- Hero --}}
    <div class="pjob-hero">
        <div class="pjob-hero-top">
            <div>
                <div class="pjob-num">{{ $job->job_number }}</div>
                <div class="pjob-title-h">{{ $job->title }}</div>
                <div class="pjob-cust">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2M12 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8z"/></svg>
                    {{ $job->customer_name }}
                    @if($job->customer_phone)
                    &nbsp;·&nbsp;
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07A19.5 19.5 0 0 1 4.69 12 19.79 19.79 0 0 1 1.62 3.23 2 2 0 0 1 3.62 1h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L7.91 8.6a16 16 0 0 0 6 6l.96-.96a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 21.73 16z"/></svg>
                    {{ $job->customer_phone }}
                    @endif
                </div>
                @php
                    try { $trackLink = \App\Services\CustomerTracking::link($job); } catch (\Throwable $e) { $trackLink = null; }
                @endphp
                @if($trackLink)
                <div style="margin-top:6px;font-size:12px;">
                    <button type="button" style="border:0;background:none;padding:0;color:inherit;text-decoration:underline;font-weight:700;opacity:.9;"
                        onclick="navigator.clipboard && navigator.clipboard.writeText({{ json_encode($trackLink) }}).then(function () { alert('Customer tracking link copied. Paste it in WhatsApp.'); }, function () { prompt('Copy this link', {{ json_encode($trackLink) }}); })">Copy customer tracking link</button>
                </div>
                @endif
            </div>
            <div class="pjob-actions">
                <div class="pjob-stage-badge">
                    <div class="pjob-stage-dot" style="background:{{ \App\ProductionJob::stageColor($job->current_stage) }}"></div>
                    {{ $stages[$job->current_stage] }}
                </div>
            </div>
        </div>
        @if($job->status !== 'active')
        <div class="pjob-state">
            <b>{{ $job->status === 'cancelled' ? 'Cancelled' : 'On hold' }}</b>
            {{ $job->status === 'hold' ? (\App\Services\ProductionFlow::HOLD_REASONS[$job->hold_reason] ?? '') : '' }}{{ $job->status_note ? ($job->status === 'hold' ? ': ' : '').$job->status_note : '' }}
            @if($job->status_at) ({{ $job->status_at->format('d M Y, h:i A') }}) @endif
        </div>
        @elseif($currentStageRecord && $currentStageRecord->is_rework)
        <div class="pjob-state">{{ $currentStageRecord->notes }}</div>
        @endif

        {{-- Pipeline progress bar --}}
        <div class="pjob-pipeline" style="margin-top:20px;">
            @php $route = $job->routeStages(); $currentAt = array_search($job->current_stage, $route, true); @endphp
            @foreach($route as $n => $sk)
            @php $sl = $stages[$sk]; $isActive = $n === $currentAt; $isPast = $n < $currentAt; @endphp
            <div class="pjob-pip-step">
                <div class="pjob-pip-dot {{ $isPast ? 'done' : ($isActive ? 'active' : '') }}">
                    @if($isPast) ✓ @else {{ $n + 1 }} @endif
                </div>
                <div class="pjob-pip-label {{ $isActive ? 'active' : '' }}">{{ $sl }}</div>
            </div>
            @if(! $loop->last)
            <div class="pjob-pip-line {{ $isPast ? 'done' : '' }}"></div>
            @endif
            @endforeach
        </div>

        {{-- Action buttons --}}
        <div style="margin-top:16px;display:flex;gap:8px;flex-wrap:wrap;">
            @if($canDoTask && $job->current_stage !== 'completed')
                @include('production.partials._job_buttons', [
                    'work' => $job->status === 'hold' ? 'hold' : ($currentStageRecord ? $currentStageRecord->workStatus() : 'new'),
                    'record' => $currentStageRecord,
                    'request' => $pendingApproval,
                ])
            @endif
            @if($job->current_stage === 'completed' && $job->status !== 'cancelled' && $isMonitor && ! $job->isConverted())
            <button type="button" class="pj-btn" onclick="Prod.reopen({{ $job->id }})">Open again (complaint)</button>
            @endif
            @if($isAdmin)
            <a href="{{ route('production.edit', $job) }}" class="pjob-btn pjob-btn-edit">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                Edit
            </a>
            <a href="{{ route('production.detail', $job) }}" class="pjob-btn pjob-btn-edit" style="background:rgba(245,158,11,.2);border-color:rgba(245,158,11,.4);">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M9 17H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l4 4v6"/><path d="M14 21H9M17 17v4M19 19h-4"/></svg>
                Cost Detail
            </a>
            @endif
            @if($job->inquiry && $isAdmin)
            <a href="{{ route('admin.whatsapp.inquiries.show', $job->inquiry_id) }}" class="pjob-btn pjob-btn-inq">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                Linked Inquiry
            </a>
            @endif
            @if($isAdmin && $job->current_stage === 'completed')
                @if($job->isConverted() && $job->product_id)
                <a href="{{ route('products.index', ['view_product' => $job->product_id]) }}" class="pjob-btn" style="background:rgba(34,197,94,.25);border-color:rgba(34,197,94,.4);color:#86efac;">
                    ✓ View Product
                </a>
                @else
                <button type="button" class="pjob-btn" style="background:rgba(34,197,94,.3);border-color:rgba(34,197,94,.5);color:#fff;" onclick="openConvertModal({{ $job->id }})">
                    Convert to Product
                </button>
                @endif
            @endif
        </div>
    </div>

    {{-- Body grid --}}
    <div class="pjob-grid">

        {{-- LEFT COLUMN --}}
        <div>

            {{-- Job details card --}}
            <div class="pjob-card">
                <div class="pjob-card-head">
                    <div class="pjob-card-icon" style="background:#ede9fe;">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#7c5cfc" stroke-width="2.5"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M9 9h6M9 13h4"/></svg>
                    </div>
                    <h3>Job Details</h3>
                </div>
                <div class="pjob-card-body">
                    <div class="pjob-info-row">
                        <span class="pjob-info-label">Priority</span>
                        <span class="pjob-info-val">
                            <span style="background:{{ \App\ProductionJob::priorityColor($job->priority) }}22;color:{{ \App\ProductionJob::priorityColor($job->priority) }};padding:2px 10px;border-radius:20px;font-size:12px;font-weight:700;">{{ ucfirst($job->priority) }}</span>
                        </span>
                    </div>
                    @if($job->due_date)
                    <div class="pjob-info-row">
                        <span class="pjob-info-label">Due Date</span>
                        <span class="pjob-info-val {{ $job->isOverdue() ? 'tw-text-red-500 tw-font-bold' : '' }}">{{ $job->due_date->format('d M Y') }}</span>
                    </div>
                    @endif
                    <div class="pjob-info-row">
                        <span class="pjob-info-label">Created By</span>
                        <span class="pjob-info-val">{{ $job->creator->name ?? '—' }}</span>
                    </div>
                    <div class="pjob-info-row">
                        <span class="pjob-info-label">Created</span>
                        <span class="pjob-info-val">{{ $job->created_at->format('d M Y, h:i A') }}</span>
                    </div>
                    @if($job->description)
                    <div class="pjob-info-row">
                        <span class="pjob-info-label">Description</span>
                        <span class="pjob-info-val" style="white-space:pre-wrap;">{{ $job->description }}</span>
                    </div>
                    @endif
                </div>
            </div>

            {{-- Invoice and delivery --}}
            @if($canSeeInvoice)
            <div class="pjob-card">
                <div class="pjob-card-head"><h3>Invoice &amp; Delivery</h3></div>
                <div class="pjob-card-body">
                    @if($due)
                    <div class="pjob-info-row"><span class="pjob-info-label">Invoice</span><span class="pjob-info-val"><a href="{{ action([\App\Http\Controllers\SellController::class, 'show'], [$due['sale_id']]) }}">{{ $due['invoice_no'] }}</a></span></div>
                    <div class="pjob-info-row"><span class="pjob-info-label">Total</span><span class="pjob-info-val">Rs. {{ number_format($due['total'], 2) }}</span></div>
                    <div class="pjob-info-row"><span class="pjob-info-label">Still to pay</span><span class="pjob-info-val" style="font-weight:700;color:{{ $due['due'] > 0 ? '#b91c1c' : '#15803d' }};">{{ $due['due'] > 0 ? 'Rs. '.number_format($due['due'], 2) : 'Paid' }}</span></div>
                    @else
                    <p class="pjob-plain">No invoice linked to this job.</p>
                    @endif
                    @if($parcel)
                    <div class="pjob-info-row"><span class="pjob-info-label">Fardar waybill</span><span class="pjob-info-val"><a href="{{ route('delivery.show', $parcel->id) }}">{{ $parcel->waybill_no }}</a> ({{ $parcel->current_status }})</span></div>
                    @endif
                    <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:12px;">
                        @if(! $parcel && $job->status !== 'cancelled' && in_array($job->current_stage, ['dispatch', 'completed'], true))
                        <a href="{{ route('delivery.create', ['job_id' => $job->id]) }}" class="pj-btn main">Send by Fardar</a>
                        @endif
                        @if($isAdmin && $job->sale_id)
                        <button type="button" class="pj-btn" onclick="if(confirm('Remove the invoice link?'))Prod.send('{{ $job->id }}/invoice',{},'DELETE')">Remove invoice link</button>
                        @endif
                    </div>
                    @if($isAdmin && ! $job->sale_id && ! $job->parent_job_id)
                    <label for="invSearch" style="font-size:13px;margin-top:12px;">Link an invoice</label>
                    <input type="text" id="invSearch" class="form-control" placeholder="Invoice no., customer or phone" autocomplete="off">
                    <div id="invResults"></div>
                    @endif
                </div>
            </div>
            @endif

            {{-- Items and parts --}}
            <div class="pjob-card">
                <div class="pjob-card-head"><h3>Items in this job</h3></div>
                <div class="pjob-card-body">
                    @php $itemsOpen = $canDoTask && $job->current_stage !== 'completed' && $job->status !== 'cancelled'; @endphp
                    @forelse($job->items as $item)
                    <div class="pjob-line">
                        <span>{{ $item->name }}</span><b>× {{ (float) $item->quantity }}</b>
                        @if($itemsOpen)
                        <button type="button" class="pj-btn quiet" onclick="if(confirm('Remove this item?'))Prod.send('{{ $job->id }}/items/{{ $item->id }}',{},'DELETE')">Remove</button>
                        @endif
                    </div>
                    @empty
                    <p class="pjob-plain">No items listed. Add them to send finished items ahead of the rest.</p>
                    @endforelse
                    @if($itemsOpen)
                    <form id="itemForm" style="display:flex;flex-wrap:wrap;gap:8px;margin-top:12px;">
                        <input type="text" name="name" class="form-control" style="flex:1 1 180px;width:auto;" maxlength="200" placeholder="Item, such as Banner 6x4" aria-label="Item name" list="itemNames" autocomplete="off" required>
                        <input type="number" name="quantity" class="form-control" style="width:90px;" min="0.001" step="any" value="1" aria-label="Quantity" required>
                        <button type="submit" class="pj-btn">Add</button>
                    </form>
                    @include('production.partials._item_names')
                    @endif
                    @php $family = $job->parent ? $job->parent->parts->where('id', '!=', $job->id)->prepend($job->parent) : $job->parts; @endphp
                    @if($family->isNotEmpty())
                    <h4 style="font-size:13px;font-weight:800;margin:18px 0 6px;">Other parts of this order</h4>
                    @foreach($family as $part)
                    <div class="pjob-line"><a href="{{ route('production.show', $part) }}">{{ $part->job_number }}</a><span>{{ $part->status === 'cancelled' ? 'Cancelled' : $stages[$part->current_stage] }}</span></div>
                    @endforeach
                    @endif
                </div>
            </div>

            {{-- Files card --}}
            <div class="pjob-card">
                <div class="pjob-card-head">
                    <div class="pjob-card-icon" style="background:#fef3c7;">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#f59e0b" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M17 8l-5-5-5 5M12 3v12"/></svg>
                    </div>
                    <h3>Files & Assets</h3>
                </div>
                <div class="pjob-card-body">
                    {{-- Google Drive --}}
                    <div style="margin-bottom:14px;">
                        <div style="font-size:12px;font-weight:700;color:#374151;margin-bottom:6px;display:flex;align-items:center;gap:5px;">
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="#34a853"><path d="M6.28 3l5.72 9.9L3 19.5h4.28L12 11l4.72 8.5H21L12 3H6.28z"/></svg>
                            Google Drive Folder
                        </div>
                        <div class="pjob-drive-row">
                            <input type="url" class="pjob-drive-input" id="driveUrl" value="{{ $job->google_drive_url }}" placeholder="Paste Google Drive link…">
                            @if($canDoTask)<button class="pjob-drive-btn" onclick="saveDriveUrl()">Save</button>@endif
                            @if($job->google_drive_url)
                            <a href="{{ $job->google_drive_url }}" target="_blank" style="background:#e0f2fe;color:#0284c7;border:none;border-radius:8px;padding:7px 14px;font-size:12px;font-weight:700;text-decoration:none;">Open ↗</a>
                            @endif
                        </div>
                    </div>

                    <div style="border-top:1px dashed #e5e7eb;padding-top:14px;">
                        <div style="font-size:12px;font-weight:700;color:#374151;margin-bottom:10px;">Uploaded Files ({{ $job->files->count() + ($job->parent ? $job->parent->files->count() : 0) }})</div>

                        @forelse($job->parent ? $job->files->concat($job->parent->files) : $job->files as $file)
                        <div class="pjob-file-item" data-file="{{ $file->id }}">
                            <div class="pjob-file-icon">{{ $file->icon }}</div>
                            <div style="flex:1;min-width:0;">
                                <div class="pjob-file-name">{{ $file->original_name }}</div>
                                <div class="pjob-file-meta">
                                    @if($file->label) <strong>{{ $file->label }}</strong> · @endif
                                    {{ $file->uploader->name ?? '—' }} · {{ $file->created_at->format('d M, h:i A') }}
                                </div>
                            </div>
                            <div class="pjob-file-actions">
                                <a href="{{ route('production.file.download', $file) }}" class="pjob-file-btn pjob-file-dl">Download</a>
                                @if($canDoTask && (int) $file->job_id === (int) $job->id)
                                <button class="pjob-file-btn pjob-file-del" onclick="deleteFile({{ $file->id }}, this)" aria-label="Delete file">✕</button>
                                @endif
                            </div>
                        </div>
                        @empty
                        <div style="text-align:center;padding:16px;color:#d1d5db;font-size:12px;">No files uploaded yet</div>
                        @endforelse

                        {{-- Upload form --}}
                        <div style="margin-top:12px;{{ $canDoTask ? '' : 'display:none;' }}">
                            <form id="uploadForm" enctype="multipart/form-data">
                                @csrf
                                <div class="pjob-upload-area" id="dropZone" onclick="document.getElementById('fileInput').click()">
                                    <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#d1d5db" stroke-width="1.5" style="margin:0 auto;display:block;"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M17 8l-5-5-5 5M12 3v12"/></svg>
                                    <p>Click or drag files to upload</p>
                                    <p style="font-size:10px;margin-top:3px;">Max 20 MB per file</p>
                                </div>
                                <input type="file" id="fileInput" name="files[]" multiple style="display:none;">
                                <div id="filePreview" style="margin-top:8px;display:none;">
                                    <div id="fileList" style="margin-bottom:8px;font-size:12px;color:#374151;"></div>
                                    <input type="text" id="fileLabel" placeholder="Label (e.g. Logo, Brief)…" style="width:100%;border:1px solid #d1d5db;border-radius:8px;padding:6px 10px;font-size:12px;margin-bottom:7px;">
                                    <button type="button" onclick="uploadFiles()" style="background:#7c5cfc;color:#fff;border:none;border-radius:8px;padding:7px 16px;font-size:12px;font-weight:700;cursor:pointer;width:100%;">Upload Files</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
            {{-- Current section work (team members) --}}
            @php
                $cs = $job->current_stage;
                $myPlan = $job->sectionPlans->firstWhere('stage', $cs);
                $myTasks = $job->tasks->where('stage', $cs);
                $myAssignees = $job->assignments->where('stage', $cs);
                $hasMySectionWork = $cs !== 'completed' && (
                    ($myPlan && ($myPlan->estimated_minutes || $myPlan->notes))
                    || $myTasks->count()
                    || $myAssignees->count()
                );
            @endphp
            @if($canDoTask && $hasMySectionWork)
            <div class="pjob-card">
                <div class="pjob-card-head">
                    <div class="pjob-card-icon" style="background:{{ \App\ProductionJob::stageColor($cs) }}22;">📋</div>
                    <h3>Your Section — {{ $stages[$cs] ?? ucfirst($cs) }}</h3>
                </div>
                <div class="pjob-card-body">
                    @if($myPlan && $myPlan->estimated_minutes)
                    <div style="font-size:13px;font-weight:700;color:#374151;margin-bottom:10px;">⏱ Section estimate: {{ $myPlan->formattedEstimate() }}</div>
                    @endif
                    @if($myPlan && $myPlan->notes)
                    <div style="font-size:12px;color:#6b7280;margin-bottom:10px;white-space:pre-wrap;line-height:1.5;">{{ $myPlan->notes }}</div>
                    @endif
                    @if($myAssignees->count())
                    <div style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:12px;">
                        @foreach($myAssignees as $a)
                        <span style="font-size:11px;background:#f3f4f6;color:#374151;padding:3px 10px;border-radius:20px;font-weight:600;">
                            {{ \App\ProductionJobAssignment::userDisplayName($a->user) }}
                        </span>
                        @endforeach
                    </div>
                    @endif
                    @if($myTasks->count())
                    <div style="display:flex;flex-direction:column;gap:6px;">
                        @foreach($myTasks as $t)
                        <label class="pjob-task {{ $t->is_completed ? 'done' : '' }}">
                            <input type="checkbox" @checked($t->is_completed) @disabled(! $job->isOpen()) onchange="this.disabled=true;Prod.task({{ $job->id }}, {{ $t->id }})">
                            <span>{{ $t->title }}</span>
                            <small>{{ $t->is_completed && $t->completedBy ? \App\ProductionJobAssignment::userDisplayName($t->completedBy) : $t->formattedEstimate() }}</small>
                        </label>
                        @endforeach
                    </div>
                    @endif
                </div>
            </div>
            @endif
            {{-- Section plans & tasks --}}
            @if($isAdmin && ($job->sectionPlans->count() || $job->tasks->count() || $job->assignments->count()))
            <div class="pjob-card">
                <div class="pjob-card-head">
                    <div class="pjob-card-icon" style="background:#ede9fe;">📋</div>
                    <h3>Job Plan</h3>
                </div>
                <div class="pjob-card-body">
                    @foreach(\App\ProductionStageEmployee::workableStages() as $sk)
                    @php
                        $plan = $job->sectionPlans->firstWhere('stage', $sk);
                        $stageTasks = $job->tasks->where('stage', $sk);
                        $stageAssignees = $job->assignments->where('stage', $sk);
                    @endphp
                    @if($plan || $stageTasks->count() || $stageAssignees->count())
                    <div style="margin-bottom:14px;padding-bottom:12px;border-bottom:1px solid #f3f4f6;">
                        <div style="font-size:12px;font-weight:800;color:{{ \App\ProductionJob::stageColor($sk) }};margin-bottom:6px;">
                            {{ $stages[$sk] ?? ucfirst($sk) }}
                            @if($plan && $plan->estimated_minutes)
                            <span style="font-weight:600;color:#6b7280;"> · Est. {{ $plan->formattedEstimate() }}</span>
                            @endif
                        </div>
                        @if($stageAssignees->count())
                        <div style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:8px;">
                            @foreach($stageAssignees as $a)
                            <span style="font-size:11px;background:#f3f4f6;color:#374151;padding:3px 10px;border-radius:20px;font-weight:600;">
                                {{ \App\ProductionJobAssignment::userDisplayName($a->user) }}
                            </span>
                            @endforeach
                        </div>
                        @endif
                        @if($stageTasks->count())
                        <ul style="margin:0;padding-left:18px;font-size:12px;color:#374151;">
                            @foreach($stageTasks as $t)
                            <li style="margin-bottom:4px;">
                                {{ $t->is_completed ? '✓ ' : '' }}{{ $t->title }}
                                @if($t->estimated_minutes)<span style="color:#9ca3af;"> ({{ $t->formattedEstimate() }})</span>@endif
                            </li>
                            @endforeach
                        </ul>
                        @endif
                    </div>
                    @endif
                    @endforeach
                </div>
            </div>
            @endif
            {{-- Materials --}}
            @if(!empty($canRequestMaterials) || $job->materials->count() > 0)
            <div class="pjob-card" id="materialsCard">
                <div class="pjob-card-head">
                    <div class="pjob-card-icon" style="background:#fef3c7;">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#f59e0b" stroke-width="2.5"><path d="M20 7H4a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2z"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>
                    </div>
                    <h3>Raw Materials Issued</h3>
                    <span style="margin-left:auto;font-size:12px;font-weight:700;color:#f59e0b;" id="matTotal">
                        Rs {{ number_format($job->materials->sum(fn($m) => $m->quantity * $m->unit_price), 2) }}
                    </span>
                </div>
                <div class="pjob-card-body">

                    {{-- Existing materials list --}}
                    <div id="matList">
                        @forelse($job->materials as $mat)
                        <div class="pjob-mat-row" data-usage="{{ $mat->id }}" data-sub="{{ $mat->subtotal }}">
                            <div style="flex:1;min-width:0;">
                                <div class="pjob-mat-name">{{ $mat->material->name ?? '—' }} <small style="font-weight:400;color:#4b5563;">{{ $stages[$mat->stage] ?? '' }}</small></div>
                                <div class="pjob-mat-qty">{{ $mat->quantity }} {{ $mat->material->unit?->abbreviation }} × Rs {{ number_format($mat->unit_price, 2) }}</div>
                                @if((float) ($mat->waste_quantity ?? 0) > 0)
                                <div style="font-size:12px;color:#b91c1c;font-weight:700;">Wasted {{ rtrim(rtrim(number_format($mat->waste_quantity, 3), '0'), '.') }} {{ $mat->material->unit?->abbreviation }}{{ $mat->waste_reason ? ': '.$mat->waste_reason : '' }}</div>
                                @endif
                                @if($job->current_stage !== 'completed' || $isProductionManager)
                                <button type="button" style="border:0;background:none;padding:2px 0;color:#1d4ed8;font-size:12px;font-weight:700;" onclick="markWaste({{ $mat->id }}, {{ (float) $mat->quantity }}, {{ (float) ($mat->waste_quantity ?? 0) }})">{{ (float) ($mat->waste_quantity ?? 0) > 0 ? 'Change waste' : 'Some was wasted' }}</button>
                                @endif
                            </div>
                            <span class="pjob-mat-sub">Rs {{ number_format($mat->subtotal, 2) }}</span>
                            @if($isProductionManager && $job->current_stage !== 'completed')
                            <button class="pjob-mat-del" onclick="removeMaterial({{ $mat->id }}, this)">✕</button>
                            @endif
                        </div>
                        @empty
                        <div id="matEmpty" style="text-align:center;padding:12px;color:#d1d5db;font-size:12px;">No materials added yet</div>
                        @endforelse
                    </div>

                    @if(!empty($pendingMaterialRequests) && $pendingMaterialRequests->count())
                    <div style="margin-top:10px;background:#fef3c7;border:1px solid #fde68a;border-radius:10px;padding:10px 12px;">
                        <div style="font-size:11px;font-weight:800;color:#92400e;margin-bottom:6px;">⏳ Pending Material Requests</div>
                        @foreach($pendingMaterialRequests as $pmr)
                        <div style="font-size:12px;color:#78350f;margin-bottom:4px;">
                            {{ $pmr->material->name ?? 'Material' }} —
                            {{ rtrim(rtrim(number_format((float)$pmr->quantity, 4, '.', ''), '0'), '.') }}
                            {{ $pmr->material?->unit?->abbreviation ?? '' }}
                        </div>
                        @endforeach
                        @if(!empty($isProductionManager))
                        <a href="{{ route('production.manager', ['tab' => 'materials']) }}" style="font-size:12px;font-weight:800;color:#1d4ed8;">Open Production Manager Dashboard →</a>
                        @endif
                    </div>
                    @endif

                    {{-- Sections request materials, the manager issues them --}}
                    @if(!empty($canRequestMaterials))
                    <div style="margin-top:12px;border-top:1px dashed #e5e7eb;padding-top:12px;">
                        <div style="font-size:11px;font-weight:700;color:#374151;margin-bottom:4px;text-transform:uppercase;letter-spacing:.05em;">
                            {{ !empty($canIssueMaterials) ? 'Issue Raw Material' : 'Request Raw Material' }}
                        </div>
                        <p style="font-size:11px;color:#9ca3af;margin:0 0 8px;">
                            @if(!empty($canIssueMaterials))
                            Production Manager can issue now — stock will be deducted.
                            @else
                            Send a request to Production Manager. Stock is deducted only after approval.
                            @endif
                        </p>
                        <div style="position:relative;">
                            <input type="text" class="pjob-mat-search" id="matSearch" placeholder="Search material name…" autocomplete="off">
                            <div class="pjob-mat-results" id="matResults"></div>
                        </div>
                        <div id="selectedMat" style="display:none;background:#f5f3ff;border:1px solid #ede9fe;border-radius:9px;padding:9px 12px;margin-top:6px;">
                            <div style="display:flex;justify-content:space-between;align-items:center;">
                                <div>
                                    <div id="selMatName" style="font-size:13px;font-weight:700;color:#111827;"></div>
                                    <div id="selMatMeta" style="font-size:11px;color:#9ca3af;"></div>
                                </div>
                                <button onclick="clearSelectedMat()" style="background:none;border:none;color:#9ca3af;cursor:pointer;font-size:16px;">×</button>
                            </div>
                            <div class="pjob-mat-add-row">
                                <input type="number" id="matQty" class="pjob-mat-qty-input" placeholder="Qty" min="0.001" step="0.001">
                                <button class="pjob-mat-add-btn" onclick="addMaterial()">
                                    {{ !empty($canIssueMaterials) ? 'Issue' : 'Request' }}
                                </button>
                            </div>
                        </div>
                    </div>
                    @endif
                </div>
            </div>
            @endif
        </div>

        {{-- RIGHT COLUMN --}}
        <div>
            @if($isAdmin)
            <div class="pjob-card">
                <div class="pjob-card-head">
                    <div class="pjob-card-icon" style="background:#d1fae5;">💰</div>
                    <h3>Production Cost</h3>
                    <a href="{{ route('production.detail', $job) }}" style="margin-left:auto;font-size:11px;font-weight:700;color:#7c5cfc;text-decoration:none;">Full Detail →</a>
                </div>
                <div class="pjob-card-body">
                    <div class="pjob-info-row">
                        <span class="pjob-info-label">Materials</span>
                        <span class="pjob-info-val">Rs {{ number_format($materialCost, 2) }}</span>
                    </div>
                    <div class="pjob-info-row">
                        <span class="pjob-info-label">Section Labor</span>
                        <span class="pjob-info-val">Rs {{ number_format($stageCost, 2) }}</span>
                    </div>
                    @foreach($stageCosts as $sk => $sc)
                    <div class="pjob-info-row" style="padding-left:12px;">
                        <span class="pjob-info-label" style="min-width:90px;font-size:12px;color:{{ \App\ProductionJob::stageColor($sk) }};">{{ $sc['label'] }}</span>
                        <span class="pjob-info-val" style="font-size:12px;">Rs {{ number_format($sc['amount'], 2) }}</span>
                    </div>
                    @endforeach
                    <div class="pjob-info-row" style="background:#f5f3ff;margin:8px -18px -16px;padding:12px 18px;border-radius:0 0 14px 14px;">
                        <span class="pjob-info-label" style="color:#5b21b6;font-weight:800;">Total Cost</span>
                        <span class="pjob-info-val" style="font-weight:900;color:#5b21b6;font-size:16px;">Rs {{ number_format($totalCost, 2) }}</span>
                    </div>
                    @if($jobRevenue > 0)
                    <div class="pjob-info-row" style="margin-top:10px;">
                        <span class="pjob-info-label">Revenue</span>
                        <span class="pjob-info-val" style="color:#2563eb;font-weight:700;">Rs {{ number_format($jobRevenue, 2) }}</span>
                    </div>
                    <div class="pjob-info-row">
                        <span class="pjob-info-label">Profit / Loss</span>
                        <span class="pjob-info-val" style="font-weight:800;color:{{ $jobProfit >= 0 ? '#15803d' : '#dc2626' }};">Rs {{ number_format($jobProfit, 2) }}</span>
                    </div>
                    @endif
                </div>
            </div>
            @endif

            {{-- Task Timing card --}}
            @if($currentStageRecord && $job->current_stage !== 'completed')
            <div class="pjob-card">
                <div class="pjob-card-head">
                    <div class="pjob-card-icon" style="background:#ede9fe;">⏱</div>
                    <h3 id="taskCardTitle">Task Status — {{ $stages[$job->current_stage] }}</h3>
                </div>
                <div class="pjob-card-body">
                    <div class="pjob-task-card {{ $currentStageRecord->task_ended_at ? 'pjob-task-done' : ($currentStageRecord->task_started_at ? 'pjob-task-active' : 'pjob-task-idle') }}" id="taskCard">
                        @php $workNow = $job->status === 'hold' ? 'hold' : $currentStageRecord->workStatus(); @endphp
                        <div class="pjob-task-label">{{ ['new' => 'Not started', 'progress' => 'In progress', 'paused' => 'Paused', 'ready' => 'Work done', 'hold' => 'On hold'][$workNow] }}</div>
                        @if($currentStageRecord->task_duration !== null)
                        <div style="font-size:13px;margin-top:4px;">Working time: <b>{{ \App\ProductionJobStage::duration($currentStageRecord->task_duration) }}</b></div>
                        @endif
                    </div>
                    @foreach($currentStageRecord->sessions as $ws)
                    <div class="pjob-line">
                        <span>{{ \App\ProductionJobAssignment::userDisplayName($ws->user) }}<small>{{ $ws->started_at->format('d M, h:i A') }} – {{ $ws->ended_at ? $ws->ended_at->format('h:i A') : 'now' }}{{ $ws->auto_ended ? ' (stopped by the system)' : '' }}</small></span>
                        <b>{{ \App\ProductionJobStage::duration($ws->minutes()) }}</b>
                    </div>
                    @endforeach
                </div>
            </div>
            @endif

            @if($job->reworks->isNotEmpty())
            <div class="pjob-card">
                <div class="pjob-card-head"><h3>Sent back and complaints</h3></div>
                <div class="pjob-card-body">
                    @foreach($job->reworks as $rework)
                    <div class="pjob-line"><span>{{ $rework->is_complaint ? 'Complaint after' : 'Returned from' }} {{ $stages[$rework->from_stage] ?? $rework->from_stage }}: {{ $rework->reason }}
                        <small>Mistake: {{ $rework->fault_stage ? ($stages[$rework->fault_stage] ?? ucfirst($rework->fault_stage)) : 'not known' }}{{ $rework->faultUser ? ', '.\App\ProductionJobAssignment::userDisplayName($rework->faultUser) : '' }}</small></span>
                        @if($rework->loss_amount > 0)<b>Rs. {{ number_format($rework->loss_amount, 2) }}</b>@endif</div>
                    @endforeach
                </div>
            </div>
            @endif

            <div class="pjob-card">
                <div class="pjob-card-head"><h3>Full history</h3></div>
                <div class="pjob-card-body" style="max-height:460px;overflow-y:auto;">
                    @foreach($history as $line)
                    <div class="pjob-line"><span>{{ $line['text'] }}<small>{{ \Carbon\Carbon::parse($line['at'])->format('d M Y, h:i A') }}{{ $line['who'] ? ', '.$line['who'] : '' }}</small></span></div>
                    @endforeach
                </div>
            </div>

            @if($finalToRate || $finalRatings->isNotEmpty())
            <div class="pjob-card">
                <div class="pjob-card-head">
                    <h3>Final rating</h3>
                    @if($finalToRate)
                    <button type="button" class="pj-btn {{ $finalRatings->isEmpty() ? 'main' : '' }}" style="margin-left:auto;" onclick="Prod.rateAll({{ json_encode($finalToRate, JSON_UNESCAPED_UNICODE) }})">{{ $finalRatings->isEmpty() ? 'Rate the people' : 'Change' }}</button>
                    @endif
                </div>
                <div class="pjob-card-body">
                    @forelse($finalRatings as $r)
                    <div style="margin-bottom:8px;font-size:13px;">
                        <b>{{ \App\ProductionJobAssignment::userDisplayName($r->ratedUser) }}</b> <span style="color:#4b5563;">{{ $stages[$r->rated_stage] ?? '' }}</span>
                        <span style="color:#b45309;">{{ str_repeat('★', $r->rating) }}</span> {{ $r->rating }}/5
                        @if($r->comment)
                        <div>{{ $r->comment }}</div>
                        @endif
                    </div>
                    @empty
                    <div style="font-size:13px;color:#374151;">The job is finished. Rate everybody who worked on it.</div>
                    @endforelse
                </div>
            </div>
            @endif

            {{-- Stage history card --}}
            <div class="pjob-card">
                <div class="pjob-card-head">
                    <div class="pjob-card-icon" style="background:#d1fae5;">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg>
                    </div>
                    <h3>Stage History</h3>
                </div>
                <div class="pjob-card-body">
                    <div class="pjob-timeline">
                        @forelse($job->stageHistory as $stage)
                        <div class="pjob-tl-item">
                            <div class="pjob-tl-dot" style="background:{{ \App\ProductionJob::stageColor($stage->stage) }}"></div>
                            <div class="pjob-tl-meta">
                                {{ $stage->started_at->format('d M Y, h:i A') }}
                                · {{ $stage->movedBy->name ?? '—' }}
                            </div>
                            <div class="pjob-tl-body">
                                <div class="pjob-tl-stage" style="color:{{ \App\ProductionJob::stageColor($stage->stage) }}">
                                    → {{ \App\ProductionJob::allStages()[$stage->stage] ?? $stage->stage }}
                                </div>
                                @if($stage->notes)
                                <div class="pjob-tl-notes">{{ $stage->notes }}</div>
                                @endif
                                @php $stageRatings = ($employeeRatings[$stage->stage] ?? collect()); @endphp
                                @if($stageRatings->count())
                                @php $raterLabel = \App\ProductionJob::allStages()[$stageRatings->first()->rater_stage] ?? 'next section'; @endphp
                                <div style="margin-top:6px;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;padding:8px 10px;">
                                    <div style="font-size:10px;font-weight:700;color:#92400e;text-transform:uppercase;letter-spacing:.04em;margin-bottom:6px;">Team ratings by {{ $raterLabel }}</div>
                                    @foreach($stageRatings as $r)
                                    @php
                                        $ru = $r->ratedUser;
                                        $rname = $ru ? trim(($ru->surname ?? '') . ' ' . ($ru->first_name ?? '') . ' ' . ($ru->last_name ?? '')) : '';
                                        $rname = $rname ?: ($ru->username ?? 'Employee');
                                    @endphp
                                    <div style="margin-bottom:{{ $loop->last ? '0' : '6px' }};">
                                        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                                            <span style="font-size:12px;font-weight:700;color:#111827;">{{ $rname }}</span>
                                            <span>@for($i = 1; $i <= 5; $i++)<span style="font-size:13px;color:{{ $i <= $r->rating ? '#f59e0b' : '#e5e7eb' }};">★</span>@endfor</span>
                                            <span style="font-size:11px;font-weight:700;color:#92400e;">{{ $r->rating }}/5</span>
                                        </div>
                                        @if($r->comment)
                                        <div style="font-size:11px;color:#374151;font-style:italic;margin-top:2px;">"{{ $r->comment }}"</div>
                                        @endif
                                    </div>
                                    @endforeach
                                </div>
                                @endif
                                @if($stage->task_duration)
                                <div style="font-size:12px;color:#4b5563;margin-top:3px;">Working time {{ \App\ProductionJobStage::duration($stage->task_duration) }}{{ $stage->sessions->isNotEmpty() ? ': '.$stage->sessions->map(fn ($w) => \App\ProductionJobAssignment::userDisplayName($w->user))->unique()->implode(', ') : '' }}</div>
                                @endif
                                @if($stage->completed_at)
                                <div style="font-size:10px;color:#9ca3af;margin-top:3px;">Completed: {{ $stage->completed_at->format('d M Y, h:i A') }}</div>
                                @endif
                            </div>
                        </div>
                        @empty
                        <div style="text-align:center;color:#d1d5db;font-size:12px;padding:16px;">No history yet.</div>
                        @endforelse
                    </div>
                </div>
            </div>

            {{-- QC Quality Rating card (visible when production stage has been rated) --}}
            @if($productionStageRecord && $productionStageRecord->quality_rating)
            <div class="pjob-card">
                <div class="pjob-card-head">
                    <div class="pjob-card-icon" style="background:#fef9c3;">⭐</div>
                    <h3>QC Rating for Production</h3>
                </div>
                <div class="pjob-card-body">
                    <div class="qc-rating-display" style="margin-bottom:8px;">
                        @for($i = 1; $i <= 5; $i++)
                        <span class="qc-star-display {{ $i <= $productionStageRecord->quality_rating ? 'filled' : 'empty' }}">★</span>
                        @endfor
                        <span style="font-size:14px;font-weight:800;color:#111827;margin-left:6px;">{{ $productionStageRecord->quality_rating }}/5</span>
                    </div>
                    @if($productionStageRecord->quality_comment)
                    <div style="background:#fafafa;border:1px solid #e5e7eb;border-radius:8px;padding:10px 12px;font-size:13px;color:#374151;font-style:italic;">
                        "{{ $productionStageRecord->quality_comment }}"
                    </div>
                    @endif
                    @if($productionStageRecord->movedBy)
                    <div style="font-size:11px;color:#9ca3af;margin-top:6px;">Rated by {{ $productionStageRecord->movedBy->name ?? '—' }}</div>
                    @endif
                </div>
            </div>
            @endif

            @if($job->inquiry && $isAdmin)
            {{-- Linked inquiry card (admin only) --}}
            <div class="pjob-card">
                <div class="pjob-card-head">
                    <div class="pjob-card-icon" style="background:#dcfce7;">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#22c55e" stroke-width="2.5"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                    </div>
                    <h3>Linked WhatsApp Inquiry</h3>
                </div>
                <div class="pjob-card-body">
                    <div class="pjob-info-row">
                        <span class="pjob-info-label">Customer</span>
                        <span class="pjob-info-val">{{ $job->inquiry->customer_name ?? '—' }}</span>
                    </div>
                    <div class="pjob-info-row">
                        <span class="pjob-info-label">Phone</span>
                        <span class="pjob-info-val">{{ $job->inquiry->phone_number ?? '—' }}</span>
                    </div>
                    <div class="pjob-info-row">
                        <span class="pjob-info-label">Category</span>
                        <span class="pjob-info-val">{{ $job->inquiry->inquiry_category ?? '—' }}</span>
                    </div>
                    <div class="pjob-info-row">
                        <span class="pjob-info-label">Agent</span>
                        <span class="pjob-info-val">{{ $job->inquiry->agent->name ?? '—' }}</span>
                    </div>
                    <div style="margin-top:10px;display:flex;gap:7px;flex-wrap:wrap;">
                        <a href="{{ route('admin.whatsapp.inquiries.show', $job->inquiry_id) }}" style="background:#ede9fe;color:#7c5cfc;padding:6px 14px;border-radius:8px;font-size:12px;font-weight:700;text-decoration:none;">View Inquiry</a>
                        <a href="{{ route('whatsapp.inbox') }}?phone={{ $job->inquiry->phone_number }}" style="background:#dcfce7;color:#16a34a;padding:6px 14px;border-radius:8px;font-size:12px;font-weight:700;text-decoration:none;">Open in Inbox</a>
                    </div>
                </div>
            </div>
            @endif
        </div>
    </div>

</div>

@include('production.partials._actions', ['actionJobs' => [$job->id => $actionJob]])
@include('partials.handover')

<div id="prodToast" class="prod-toast"></div>

@if($isAdmin && $job->current_stage === 'completed')
@include('production.partials.convert-product-modal')
@endif

@endsection

@section('javascript')
@if($isAdmin && $job->current_stage === 'completed')
@include('production.partials.convert-product-script')
@endif
<script>
const UPLOAD_URL    = '{{ route('production.files.upload', $job) }}';
const DRIVE_URL     = '{{ route('production.drive.update', $job) }}';
const MAT_SEARCH_URL= '{{ route('production.materials.search', $job) }}';
const MAT_ADD_URL   = '{{ route('production.materials.add', $job) }}';
const MAT_REMOVE_BASE = '{{ url('production/' . $job->id . '/materials') }}';
const CSRF          = '{{ csrf_token() }}';

function showToast(msg, isError = false) {
    const t = document.getElementById('prodToast');
    t.textContent = msg;
    t.style.background = isError ? '#ef4444' : '#111827';
    t.classList.add('show');
    setTimeout(() => t.classList.remove('show'), 3000);
}

Prod.live('job={{ $job->id }}');

document.getElementById('itemForm')?.addEventListener('submit', function (e) {
    e.preventDefault();
    Prod.send('{{ $job->id }}/items', { name: this.elements.name.value, quantity: this.elements.quantity.value });
});

// ── Invoice link ─────────────────────────────────────────────
(function () {
    const box = document.getElementById('invSearch');
    if (!box) return;
    const list = document.getElementById('invResults');
    let timer;
    function load() {
        const query = new URLSearchParams({ q: box.value.trim(), phone: {!! json_encode((string) $job->customer_phone, JSON_HEX_TAG | JSON_HEX_AMP) !!} });
        fetch('{{ route('production.invoices.search') }}?' + query, { headers: { 'Accept': 'application/json' } }).then(r => r.json()).then(rows => {
            list.textContent = '';
            rows.forEach(row => {
                const b = document.createElement('button');
                b.type = 'button';
                b.className = 'pjob-pick';
                b.textContent = row.invoice_no + ' · ' + row.customer + ' · ' + row.date + ' · Rs. ' + row.total;
                b.onclick = () => Prod.send('{{ $job->id }}/invoice', { sale_id: row.id });
                list.appendChild(b);
            });
            if (!rows.length && box.value.trim()) list.textContent = 'No invoice found.';
        });
    }
    box.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(load, 300); });
    load(); // invoices with the same phone number
})();

// ── Google Drive ─────────────────────────────────────────────
function saveDriveUrl() {
    const url = document.getElementById('driveUrl').value;
    fetch(DRIVE_URL, {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': CSRF, 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({ google_drive_url: url })
    })
    .then(r => r.json())
    .then(d => { if (d.success) showToast('Drive link saved!'); else showToast('Failed.', true); })
    .catch(() => showToast('Request failed.', true));
}

// ── File upload ──────────────────────────────────────────────
const fileInput = document.getElementById('fileInput');
fileInput.addEventListener('change', () => {
    const preview = document.getElementById('filePreview');
    const list    = document.getElementById('fileList');
    if (fileInput.files.length) {
        list.innerHTML = Array.from(fileInput.files).map(f => `<div>📎 ${f.name}</div>`).join('');
        preview.style.display = 'block';
    } else {
        preview.style.display = 'none';
    }
});

const dropZone = document.getElementById('dropZone');
dropZone.addEventListener('dragover', e => { e.preventDefault(); dropZone.classList.add('dragover'); });
dropZone.addEventListener('dragleave', () => dropZone.classList.remove('dragover'));
dropZone.addEventListener('drop', e => {
    e.preventDefault();
    dropZone.classList.remove('dragover');
    fileInput.files = e.dataTransfer.files;
    fileInput.dispatchEvent(new Event('change'));
});

function uploadFiles() {
    const fd = new FormData();
    fd.append('_token', CSRF);
    Array.from(fileInput.files).forEach((f, i) => { fd.append(`files[${i}]`, f); });
    const lbl = document.getElementById('fileLabel').value;
    if (lbl) fd.append('file_labels[0]', lbl);

    fetch(UPLOAD_URL, { method: 'POST', body: fd })
    .then(r => r.json())
    .then(d => { if (d.success) { showToast('Files uploaded!'); setTimeout(() => location.reload(), 800); } else showToast('Upload failed.', true); })
    .catch(() => showToast('Upload failed.', true));
}

function deleteFile(id, btn) {
    if (! confirm('Delete this file?')) return;
    const url = '{{ url('production/files') }}/' + id;
    fetch(url, { method: 'DELETE', headers: { 'X-CSRF-TOKEN': CSRF, 'Accept': 'application/json' } })
    .then(r => r.json())
    .then(d => {
        if (d.success) { document.querySelector(`[data-file="${id}"]`).remove(); showToast('Deleted.'); }
        else showToast('Failed.', true);
    });
}

// ── Materials ────────────────────────────────────────────────
let selectedMaterial = null;
let matSearchTimeout = null;
const matSearch  = document.getElementById('matSearch');
const matResults = document.getElementById('matResults');

if (matSearch) {
    matSearch.addEventListener('input', () => {
        clearTimeout(matSearchTimeout);
        const q = matSearch.value.trim();
        if (!q) { matResults.style.display = 'none'; return; }
        matSearchTimeout = setTimeout(async () => {
            const r = await fetch(`${MAT_SEARCH_URL}?q=${encodeURIComponent(q)}`, { headers: { 'Accept': 'application/json' } });
            const items = await r.json();
            if (!items.length) { matResults.style.display = 'none'; return; }
            matResults.innerHTML = items.map(m => `
                <div class="pjob-mat-option" onclick='selectMat(${JSON.stringify(m)})'>
                    <div><div class="mat-name">${m.name}</div><div class="mat-meta">${m.category||''} · Stock: ${m.stock} ${m.unit}</div></div>
                    <div class="mat-price">Rs ${parseFloat(m.price).toFixed(2)} / ${m.unit}</div>
                </div>
            `).join('');
            matResults.style.display = 'block';
        }, 280);
    });

    document.addEventListener('click', (e) => {
        if (!e.target.closest('#matSearch') && !e.target.closest('#matResults')) {
            matResults.style.display = 'none';
        }
    });
}

function selectMat(mat) {
    selectedMaterial = mat;
    matResults.style.display = 'none';
    matSearch.value = '';
    document.getElementById('selMatName').textContent = mat.name;
    document.getElementById('selMatMeta').textContent = `${mat.category||''} · Rs ${parseFloat(mat.price).toFixed(2)} / ${mat.unit||'unit'} · Stock: ${mat.stock} ${mat.unit}`;
    document.getElementById('selectedMat').style.display = 'block';
    document.getElementById('matQty').value = '';
    document.getElementById('matQty').focus();
}

function clearSelectedMat() {
    selectedMaterial = null;
    document.getElementById('selectedMat').style.display = 'none';
}

async function addMaterial() {
    if (!selectedMaterial) return;
    const qty = parseFloat(document.getElementById('matQty').value);
    if (!qty || qty <= 0) { showToast('Enter a valid quantity.', true); return; }

    const r = await fetch(MAT_ADD_URL, {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': CSRF, 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({ material_id: selectedMaterial.id, quantity: qty }),
    });
    const d = await r.json();
    if (d.success && d.pending) {
        showToast(d.message || 'Request sent to Production Manager');
        clearSelectedMat();
        setTimeout(() => location.reload(), 800);
        return;
    }
    if (d.success) {
        const u = d.usage;
        const emptyEl = document.getElementById('matEmpty');
        if (emptyEl) emptyEl.remove();
        const row = document.createElement('div');
        row.className = 'pjob-mat-row';
        row.dataset.usage = u.id;
        row.dataset.sub   = u.subtotal;
        row.innerHTML = `
            <div style="flex:1;min-width:0;">
                <div class="pjob-mat-name">${u.name}</div>
                <div class="pjob-mat-qty">${u.quantity} ${u.unit} × Rs ${parseFloat(u.unit_price).toFixed(2)}</div>
            </div>
            <span class="pjob-mat-sub">Rs ${parseFloat(u.subtotal).toFixed(2)}</span>
            <button class="pjob-mat-del" onclick="removeMaterial(${u.id}, this)">✕</button>
        `;
        document.getElementById('matList').appendChild(row);
        recalcMatTotal();
        clearSelectedMat();
        showToast('Material issued!');
    } else {
        showToast(d.message || 'Failed.', true);
    }
}

/** Part of the material used was spoilt: write how much and why. Stock does not change, it was used. */
async function markWaste(id, used, now) {
    const qty = prompt('How much of the ' + used + ' was wasted? (0 = none)', now || '');
    if (qty === null) { return; }
    const reason = Number(qty) > 0 ? prompt('Why was it wasted?', '') : '';
    if (reason === null) { return; }
    const res = await fetch(MAT_REMOVE_BASE + '/' + id + '/waste', {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({ waste_quantity: qty, waste_reason: reason })
    }).then(r => r.json()).catch(() => ({ success: false, message: 'No connection. Try again.' }));
    if (!res.success) { alert(res.message || (res.errors ? Object.values(res.errors)[0][0] : 'Could not save.')); return; }
    location.reload();
}

async function removeMaterial(id, btn) {
    if (!confirm('Remove this material?')) return;
    const r = await fetch(`${MAT_REMOVE_BASE}/${id}`, {
        method: 'DELETE',
        headers: { 'X-CSRF-TOKEN': CSRF, 'Accept': 'application/json' },
    });
    const d = await r.json();
    if (d.success) {
        const row = document.querySelector(`[data-usage="${id}"]`);
        if (row) row.remove();
        recalcMatTotal();
        showToast('Removed.');
    } else showToast(d.message || 'Failed.', true);
}

function recalcMatTotal() {
    let total = 0;
    document.querySelectorAll('.pjob-mat-row').forEach(r => { total += parseFloat(r.dataset.sub || 0); });
    const el = document.getElementById('matTotal');
    if (el) el.textContent = 'Rs ' + total.toFixed(2);
}
</script>
@endsection
