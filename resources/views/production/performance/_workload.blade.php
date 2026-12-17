@php
    $dur = fn ($m) => \App\ProductionJobStage::duration((int) $m);
    $states = \App\Services\ProductionPerformance::STATES;
@endphp
<div class="pp-card pp-scroll">
    <h2>Work waiting for each person</h2>
    <table class="pp-table">
        <thead><tr><th>Employee</th><th>Now</th><th class="num">Jobs</th><th class="num">To-dos</th><th class="num">Work waiting</th><th class="num">Day left</th><th style="min-width:160px;">Load</th></tr></thead>
        <tbody>
        @foreach($workload as $w)
        <tr>
            <td><b>{{ $w['name'] }}</b><br><small>{{ $w['sections'] ?: 'Office' }}</small></td>
            <td><span class="pp-state {{ $w['state'] }}">{{ $states[$w['state']] ?? $w['state'] }}</span></td>
            <td class="num">{{ count($w['jobs']) }}@if($w['unknown'])<br><small>{{ $w['unknown'] }} without a usual time</small>@endif</td>
            <td class="num">{{ $w['todos'] }}</td>
            <td class="num">{{ $dur($w['total']) }}</td>
            <td class="num">{{ $w['day_left'] ? $dur($w['day_left']) : '-' }}</td>
            <td>@if($w['total'] || $w['day_left'])<div class="pp-load" title="{{ $w['load'] }}% of the time left today"><i class="{{ $w['load'] > 100 ? 'over' : ($w['load'] > 80 ? 'near' : '') }}" style="width:{{ min(100, $w['load']) }}%"></i></div><small>{{ $w['load'] > 900 ? 'Not here today' : $w['load'].'%' }}</small>@endif</td>
        </tr>
        @endforeach
        </tbody>
    </table>
    <p class="pp-dim" style="margin:10px 0 0;">Work waiting = the usual time of each open job not done yet, shared by the people on it, and the time left of today's to-dos. Load = work waiting against the time left in today's shift.</p>
</div>

<div class="pp-card">
    <h2>Jobs with nobody named ({{ count($waitingJobs) }})</h2>
    @forelse($waitingJobs as $row)
    <div class="pp-row">
        <div style="flex:1 1 260px;min-width:0;">
            <a href="{{ route('production.show', $row['job']->id) }}"><b>{{ $row['job']->job_number }} {{ $row['job']->title }}</b></a>
            <span class="pp-pill">{{ $row['stage_label'] }}</span>@if($row['job']->priority === 'urgent')<span class="pp-pill red">Urgent</span>@endif
            <br><small class="pp-dim">{{ $row['due'] ? 'Due '.date('d M', strtotime($row['due'])).', ' : '' }}{{ $row['expected'] ? 'usually '.$dur($row['expected']).' ('.$row['basis'].')' : 'no usual time yet' }}</small>
        </div>
        <div style="display:flex;flex-wrap:wrap;gap:6px;">
            @forelse($row['best'] as $i => $p)
            <button type="button" class="pp-btn {{ $i === 0 ? 'main' : '' }}" title="{{ $p['why'] }}" onclick="ppGive({{ $row['job']->id }}, {{ $p['id'] }}, this)">{{ $i === 0 ? 'Best: ' : '' }}{{ $p['name'] }}</button>
            @empty
            <small class="pp-dim">Nobody in this section.</small>
            @endforelse
        </div>
    </div>
    @if($row['best'])<small class="pp-dim" style="display:block;margin:-6px 0 6px;">{{ $row['best'][0]['name'] }}: {{ $row['best'][0]['why'] }}</small>@endif
    @empty
    <div class="pp-dim">Every open job has somebody named, or anybody in the section can take it.</div>
    @endforelse
</div>

<div class="pp-card">
    <h2>Due date at risk ({{ count($atRisk) }})</h2>
    @forelse($atRisk as $row)
    <div class="pp-row"><span><a href="{{ route('production.show', $row['job']->id) }}"><b>{{ $row['job']->job_number }} {{ $row['job']->title }}</b></a> <span class="pp-pill">{{ $row['stage_label'] }}</span>
        <span class="pp-pill {{ $row['late'] ? 'red' : 'amber' }}">Due {{ date('d M', strtotime($row['due'])) }}</span><br><small>{{ $row['why'] }}</small></span></div>
    @empty
    <div class="pp-dim">No job due in the next 3 days looks late.</div>
    @endforelse
</div>

<div class="pp-card pp-scroll">
    <h2>Skills</h2>
    <p class="pp-dim" style="margin-top:-6px;">Who can do what. The best person for a job is chosen with this. A section member with nothing set counts as "Can do it". Add machines in the Machines tab.</p>
    <table class="pp-table">
        <thead><tr><th>Employee</th>@foreach($skillColumns as $label)<th>{{ $label }}</th>@endforeach</tr></thead>
        <tbody>
        @foreach($staff as $p)
        <tr>
            <td><b>{{ $p['name'] }}</b></td>
            @foreach($skillColumns as $key => $label)
            <td><select class="pp-in" data-user="{{ $p['id'] }}" data-skill="{{ $key }}" onchange="Work.skill(this)" aria-label="{{ $p['name'] }}, {{ $label }}">
                <option value="0">-</option>
                @foreach(\App\Services\WorkPlanner::LEVELS as $level => $name)
                <option value="{{ $level }}" @selected(($skills[$p['id']][$key] ?? 0) === $level)>{{ $name }}</option>
                @endforeach
            </select></td>
            @endforeach
        </tr>
        @endforeach
        </tbody>
    </table>
</div>

<div class="pp-card pp-scroll">
    <h2>How long open jobs should take</h2>
    @if($learned)
    <table class="pp-table">
        <thead><tr><th>Job</th><th>Section</th><th class="num">Usual</th><th class="num">Worked</th><th>From</th></tr></thead>
        <tbody>
        @foreach($learned as $row)
        <tr>
            <td><a href="{{ route('production.show', $row['job']->id) }}">{{ $row['job']->job_number }}</a> {{ $row['job']->title }}</td>
            <td>{{ $row['stage_label'] }}</td>
            <td class="num">{{ $dur($row['expected']) }}</td>
            <td class="num {{ $row['worked'] > $row['expected'] ? 'pp-bad' : '' }}">{{ $dur($row['worked']) }}</td>
            <td><small>{{ $row['basis'] }}</small></td>
        </tr>
        @endforeach
        </tbody>
    </table>
    @else
    <div class="pp-dim">The system learns the usual time after {{ \App\Services\ProductionPerformance::MIN_HISTORY }} finished jobs of the same product, or uses the planned time of a job.</div>
    @endif
</div>
<script>
function ppGive(jobId, userId, btn) {
    if (!confirm('Give this job to ' + btn.textContent.replace('Best: ', '') + '?')) { return; }
    btn.disabled = true;
    fetch({!! json_encode(route('production.performance.assign'), JSON_HEX_TAG) !!}, {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': {!! json_encode(csrf_token(), JSON_HEX_TAG) !!}, 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({ kind: 'job', job_id: jobId, user_id: userId, confirmed: true })
    }).then(function (r) { return r.json(); }).then(function (d) {
        if (!d.success) { btn.disabled = false; alert(d.message || 'Could not save.'); return; }
        location.reload();
    }).catch(function () { btn.disabled = false; alert('No connection. Try again.'); });
}
</script>
