@php
    $dur = fn ($m) => \App\ProductionJobStage::duration((int) $m);
    $sectionNames = \App\ProductionJob::allStages();
@endphp
@include('production.performance._period', ['keep' => ['tab' => 'machines']])
<div class="pp-card">
    <h2>Add a machine</h2>
    <form class="pp-filter" style="margin:0;" onsubmit="event.preventDefault(); Work.machine(this);">
        <label>Name<input type="text" name="name" maxlength="150" required placeholder="Large format printer"></label>
        <label>Section<select name="stage"><option value="">None</option>@foreach(\App\ProductionStageEmployee::workableStages() as $s)<option value="{{ $s }}">{{ $sectionNames[$s] ?? $s }}</option>@endforeach</select></label>
        <label>Service every (days)<input type="number" name="service_days" min="1" max="3650"></label>
        <label>Last service<input type="date" name="last_service" max="{{ now()->toDateString() }}"></label>
        <button class="pp-btn main">Add</button>
    </form>
</div>
@forelse($machines as $m)
<div class="pp-card">
    <div style="display:flex;flex-wrap:wrap;gap:10px;justify-content:space-between;align-items:center;">
        <h2 style="margin:0;">{{ $m['machine']->name }}
            @if(! $m['machine']->active)<span class="pp-pill">Not used</span>@elseif($m['down'])<span class="pp-pill red">{{ \App\ProductionMachineDown::KINDS[$m['down']->kind] }} since {{ $m['down']->started_at->format('d M, h:i A') }}</span>@else<span class="pp-pill green">Working</span>@endif
            @if($m['service_due'])<span class="pp-pill amber">Service due {{ date('d M', strtotime($m['next'])) }}</span>@endif
        </h2>
        <span>
            @if($m['down'])
            <button type="button" class="pp-btn main" onclick="Work.up({{ $m['machine']->id }})">Working again</button>
            @elseif($m['machine']->active)
            <button type="button" class="pp-btn" onclick="Work.down({{ $m['machine']->id }}, 'broken')">Broken</button>
            <button type="button" class="pp-btn" onclick="Work.down({{ $m['machine']->id }}, 'service')">In service</button>
            @endif
        </span>
    </div>
    @if($m['down'] && $m['down']->reason)<p style="margin:8px 0 0;">{{ $m['down']->reason }}</p>@endif
    <div class="pp-tiles" style="margin:12px 0;">
        <div class="pp-tile"><b>{{ $dur($m['minutes']) }}</b><span>Down in this period, {{ $m['times'] }} {{ $m['times'] === 1 ? 'time' : 'times' }}</span></div>
        <div class="pp-tile"><b>Rs. {{ number_format($m['cost'], 2) }}</b><span>Repair and service</span></div>
        <div class="pp-tile"><b>{{ count($m['jobs']) }}</b><span>Jobs in {{ $m['machine']->stage ? ($sectionNames[$m['machine']->stage] ?? $m['machine']->stage) : 'its section' }} meanwhile</span></div>
        <div class="pp-tile"><b>{{ $m['next'] ? date('d M Y', strtotime($m['next'])) : '-' }}</b><span>Next service{{ $m['machine']->service_days ? ', every '.$m['machine']->service_days.' days' : '' }}</span></div>
    </div>
    @if($m['jobs'])<small class="pp-dim">Jobs that were in the section while it was down: {{ implode(', ', array_slice($m['jobs'], 0, 20)) }}</small>@endif
    @if($m['downs']->isNotEmpty())
    <div class="pp-scroll"><table class="pp-table">
        <thead><tr><th>From</th><th>To</th><th>What</th><th class="num">Down</th><th class="num">Cost</th><th>Reason</th></tr></thead>
        <tbody>
        @foreach($m['downs'] as $d)
        <tr><td>{{ $d->started_at->format('d M, h:i A') }}</td><td>{{ $d->ended_at ? $d->ended_at->format('d M, h:i A') : 'Still down' }}</td><td>{{ \App\ProductionMachineDown::KINDS[$d->kind] ?? $d->kind }}</td>
            <td class="num">{{ $dur($d->minutes()) }}</td><td class="num">{{ number_format($d->cost, 2) }}</td><td>{{ $d->reason }}</td></tr>
        @endforeach
        </tbody>
    </table></div>
    @endif
    <details style="margin-top:10px;"><summary class="pp-dim" style="cursor:pointer;">Change</summary>
        <form class="pp-filter" style="margin:10px 0 0;" onsubmit="event.preventDefault(); Work.machine(this);">
            <input type="hidden" name="id" value="{{ $m['machine']->id }}">
            <label>Name<input type="text" name="name" maxlength="150" required value="{{ $m['machine']->name }}"></label>
            <label>Section<select name="stage"><option value="">None</option>@foreach(\App\ProductionStageEmployee::workableStages() as $s)<option value="{{ $s }}" @selected($m['machine']->stage === $s)>{{ $sectionNames[$s] ?? $s }}</option>@endforeach</select></label>
            <label>Service every (days)<input type="number" name="service_days" min="1" max="3650" value="{{ $m['machine']->service_days }}"></label>
            <label>Last service<input type="date" name="last_service" value="{{ $m['machine']->last_service ? $m['machine']->last_service->toDateString() : '' }}"></label>
            <label style="display:flex;gap:6px;align-items:center;"><input type="checkbox" name="active" value="1" style="min-width:0;height:auto;" @checked($m['machine']->active)> In use</label>
            <button class="pp-btn main">Save</button>
        </form>
    </details>
</div>
@empty
<div class="pp-card pp-empty">No machines yet. Add the machines of the workshop to see when they were down, and to get service reminders.</div>
@endforelse
