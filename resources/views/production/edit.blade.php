@extends('layouts.app')
@section('title', 'Edit ' . $job->job_number)

@section('css')
<style>
.pcreate-page  { padding: 0 20px 60px; max-width: 760px; margin: 0 auto; }
.pcreate-back  { display: inline-flex; align-items: center; gap: 6px; color: #7c5cfc; font-size: 13px; font-weight: 600; text-decoration: none; margin: 18px 0 14px; }
.pcreate-back:hover { text-decoration: none; color: #5b3fd9; }
.pcreate-card  { background: #fff; border: 1px solid #e5e7eb; border-radius: 16px; overflow: hidden; }
.pcreate-head  { background: linear-gradient(135deg, #1e1b4b, #4f46e5); padding: 22px 28px; color: #fff; }
.pcreate-head h2 { font-size: 19px; font-weight: 800; margin: 0 0 4px; color: #fff; }
.pcreate-head p  { font-size: 12px; opacity: .7; margin: 0; }
.pcreate-body  { padding: 26px 28px; }
.pcreate-group { margin-bottom: 16px; }
.pcreate-label { font-size: 12px; font-weight: 700; color: #374151; text-transform: uppercase; letter-spacing: .05em; margin-bottom: 5px; display: block; }
.pcreate-input { width: 100%; border: 1px solid #d1d5db; border-radius: 9px; padding: 9px 12px; font-size: 13px; color: #374151; background: #f9fafb; outline: none; box-sizing: border-box; transition: border-color .15s; }
.pcreate-input:focus { border-color: #7c5cfc; background: #fff; }
.pcreate-row   { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
@media (max-width: 560px) { .pcreate-row { grid-template-columns: 1fr; } }
.pcreate-footer { padding: 16px 28px; border-top: 1px solid #f3f4f6; display: flex; gap: 10px; justify-content: flex-end; }
.pcreate-submit { background: #7c5cfc; color: #fff; border: none; border-radius: 10px; padding: 10px 26px; font-size: 14px; font-weight: 700; cursor: pointer; }
.pcreate-submit:hover { background: #5b3fd9; }
.pcreate-cancel { background: #f3f4f6; color: #374151; border: none; border-radius: 10px; padding: 10px 20px; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; }
.pcreate-sections { border: 0; border-top: 1px solid #e5e7eb; margin: 8px 0 0; padding: 18px 0 0; min-width: 0; }
.pcreate-sections legend { float: left; width: 100%; border: 0; margin: 0 0 4px; font-size: 15px; font-weight: 800; color: #111827; }
.pcreate-sections p { clear: both; font-size: 13px; color: #4b5563; margin: 0 0 8px; }
.pcreate-section { display: grid; grid-template-columns: 190px 1fr; gap: 6px 14px; padding: 10px 0; border-bottom: 1px solid #f3f4f6; font-size: 13px; color: #1f2937; }
.pcreate-section label { display: inline-flex; align-items: center; gap: 8px; margin: 0; font-weight: 500; cursor: pointer; }
.pcreate-section label.name { font-weight: 800; align-self: start; }
.pcreate-section input { width: 16px; height: 16px; margin: 0; flex-shrink: 0; }
.pcreate-section .people { display: flex; flex-wrap: wrap; gap: 8px 18px; }
@media (max-width: 560px) { .pcreate-section { grid-template-columns: 1fr; } }
</style>
@endsection

@section('content')
<div class="pcreate-page">
    <a href="{{ route('production.show', $job) }}" class="pcreate-back">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 12H5M12 5l-7 7 7 7"/></svg>
        Back to Job
    </a>

    <div class="pcreate-card">
        <div class="pcreate-head">
            <h2>Edit {{ $job->job_number }}</h2>
            <p>{{ $job->title }}</p>
        </div>
        <form method="POST" action="{{ route('production.update', $job) }}">
            @csrf @method('PUT')
            <div class="pcreate-body">
                @if($errors->any())
                <div style="background:#fee2e2;border:1px solid #fca5a5;border-radius:9px;padding:10px 14px;margin-bottom:16px;font-size:13px;color:#dc2626;">
                    @foreach($errors->all() as $e) <div>• {{ $e }}</div> @endforeach
                </div>
                @endif

                <div class="pcreate-group">
                    <label class="pcreate-label">Job Title <span style="color:#ef4444">*</span></label>
                    <input type="text" name="title" class="pcreate-input" value="{{ old('title', $job->title) }}" required>
                </div>
                <div class="pcreate-group">
                    <label class="pcreate-label">Description / Notes</label>
                    <textarea name="description" class="pcreate-input" rows="3">{{ old('description', $job->description) }}</textarea>
                </div>
                <div class="pcreate-row">
                    <div class="pcreate-group">
                        <label class="pcreate-label">Priority <span style="color:#ef4444">*</span></label>
                        <select name="priority" class="pcreate-input">
                            @foreach(['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent'] as $v => $l)
                            <option value="{{ $v }}" @selected(old('priority', $job->priority) === $v)>{{ $l }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="pcreate-group">
                        <label class="pcreate-label">Due Date</label>
                        <input type="date" name="due_date" class="pcreate-input" value="{{ old('due_date', $job->due_date?->format('Y-m-d')) }}">
                    </div>
                </div>
                <div class="pcreate-group">
                    <label class="pcreate-label">Google Drive Folder URL</label>
                    <input type="url" name="google_drive_url" class="pcreate-input" value="{{ old('google_drive_url', $job->google_drive_url) }}" placeholder="https://drive.google.com/…">
                </div>

                @php
                    $at = array_search($job->current_stage, $workableStages, true);
                    $sent = old('title') !== null;
                    $route = $sent ? (array) old('route', []) : $job->routeStages();
                @endphp
                @if($at !== false)
                <fieldset class="pcreate-sections">
                    <legend>Sections still to come</legend>
                    <p>Untick a section to leave it out. Leave the people unticked and everybody in the section sees the job.</p>
                    @foreach(array_slice($workableStages, $at) as $sk)
                    @php
                        $now = $sk === $job->current_stage;
                        $chosen = $sent ? array_map('intval', (array) old('assignments.'.$sk, [])) : $job->assignments->where('stage', $sk)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
                    @endphp
                    <div class="pcreate-section">
                        <label class="name"><input type="checkbox" name="route[]" value="{{ $sk }}" @checked($now || in_array($sk, $route, true)) @disabled($now)> {{ $stages[$sk] }}{{ $now ? ' (here now)' : '' }}</label>
                        <div class="people">
                            @forelse($stageEmployees[$sk] as $member)
                            <label><input type="checkbox" name="assignments[{{ $sk }}][]" value="{{ $member->user_id }}" @checked(in_array((int) $member->user_id, $chosen, true))> {{ \App\ProductionJobAssignment::userDisplayName($member->user) }}</label>
                            @empty
                            <span>Nobody in this section yet.</span>
                            @endforelse
                        </div>
                    </div>
                    @endforeach
                    <label style="display:block;margin-top:12px;font-weight:700;">Reason for taking somebody off the job
                        <textarea name="assign_reason" class="pcreate-input" rows="2" maxlength="500" placeholder="Needed only when you untick somebody. It is kept in the history of the job.">{{ old('assign_reason') }}</textarea></label>
                </fieldset>
                @endif
            </div>
            <div class="pcreate-footer">
                <a href="{{ route('production.show', $job) }}" class="pcreate-cancel">Cancel</a>
                <button type="submit" class="pcreate-submit">Save Changes</button>
            </div>
        </form>
    </div>
</div>
@endsection
