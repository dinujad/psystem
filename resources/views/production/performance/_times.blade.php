{{-- Timers of one person on one day, to correct a wrong one. --}}
@php
    $kindNames = ['job' => 'Production', 'todo' => 'To-do', 'break' => 'Break'];
    $short = fn ($t) => $t ? $t->format('Y-m-d\TH:i') : '';
@endphp
<form class="pp-filter" method="get">
    <input type="hidden" name="tab" value="times">
    <label>Employee<select name="user" onchange="this.form.submit()">
        @foreach($staff as $p)
        <option value="{{ $p['id'] }}" @selected($timeUser === $p['id'])>{{ $p['name'] }}</option>
        @endforeach
    </select></label>
    <label>Day<input type="date" name="date" value="{{ $timeDate }}" max="{{ now()->toDateString() }}" onchange="this.form.submit()"></label>
</form>
<div class="pp-card">
    <h2>Timers on {{ date('D, d M Y', strtotime($timeDate)) }}</h2>
    @if($times)
    <div class="pp-scroll">
    <table class="pp-table">
        <thead><tr><th>Work</th><th>Start</th><th>End</th><th class="num">Time</th><th></th></tr></thead>
        <tbody>
        @foreach($times as $t)
            <tr>
                <td>{{ $t['label'] }}<br><small>{{ $kindNames[$t['kind']] }}</small></td>
                <td style="white-space:nowrap;">{{ $t['start']->format('d M, h:i A') }}</td>
                <td style="white-space:nowrap;">{{ $t['end'] ? $t['end']->format('d M, h:i A') : 'Running' }}@if($t['auto'])<br><small>Stopped by the system</small>@endif</td>
                <td class="num">{{ \App\ProductionJobStage::duration($t['start']->diffInMinutes($t['end'] ?: now())) }}</td>
                <td class="num"><button type="button" class="pp-btn" data-fix="{{ $t['kind'] }}/{{ $t['id'] }}" data-label="{{ $t['label'] }}" data-start="{{ $short($t['start']) }}" data-end="{{ $short($t['end']) }}">Correct</button></td>
            </tr>
        @endforeach
        </tbody>
    </table>
    </div>
    @else
    <div class="pp-empty">No timers on this day.</div>
    @endif
</div>
@if($fixes->isNotEmpty())
<div class="pp-card">
    <h2>Corrected before</h2>
    <div class="pp-scroll">
    <table class="pp-table">
        <thead><tr><th>Work</th><th>Before</th><th>After</th><th>Reason</th><th>By</th></tr></thead>
        <tbody>
        @foreach($fixes as $x)
            <tr>
                <td>{{ $x->work }}</td>
                <td>{{ \App\Services\WorkTimes::span($x->old_start, $x->old_end) }}</td>
                <td>{{ $x->new_start ? \App\Services\WorkTimes::span($x->new_start, $x->new_end) : 'Removed' }}</td>
                <td>{{ $x->reason }}</td>
                <td>{{ $x->fixer ? \App\ProductionJobAssignment::userDisplayName($x->fixer) : '' }}<br><small>{{ $x->created_at->format('d M, h:i A') }}</small></td>
            </tr>
        @endforeach
        </tbody>
    </table>
    </div>
</div>
@endif
@include('partials.handover')
<div class="ho-ov" id="tfOverlay" role="dialog" aria-modal="true" aria-labelledby="tfTitle">
    <form class="ho-box" id="tfForm" novalidate>
        <h3 id="tfTitle">Correct the time</h3>
        <p id="tfLabel"></p>
        <label>Start<input type="datetime-local" name="start"></label>
        <label>End<input type="datetime-local" name="end"></label>
        <label>Reason<textarea name="reason" rows="2" maxlength="500" placeholder="For example: forgot to press End"></textarea></label>
        <p class="ho-err" id="tfError" role="alert"></p>
        <div class="ho-foot">
            <button type="button" id="tfRemove" style="margin-right:auto;color:#b91c1c;">Remove timer</button>
            <button type="button" id="tfClose">Close</button>
            <button type="submit" class="main">Save</button>
        </div>
    </form>
</div>
<script>
(function () {
    var el = function (id) { return document.getElementById(id); };
    var box = el('tfOverlay'), form = el('tfForm'), f = form.elements, error = el('tfError'), key = null, busy = false;
    document.body.appendChild(box);
    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-fix]');
        if (!b) { return; }
        key = b.dataset.fix;
        form.reset();
        error.textContent = '';
        el('tfLabel').textContent = b.dataset.label;
        f.start.value = b.dataset.start;
        f.end.value = b.dataset.end;
        box.classList.add('ho-on');
    });
    function send(remove) {
        if (busy) { return; }
        if (f.reason.value.trim().length < 3) { error.textContent = 'Write the reason.'; f.reason.focus(); return; }
        if (remove && !confirm('Remove this timer? The time is not counted any more.')) { return; }
        busy = true;
        fetch({!! json_encode(url('work/time'), JSON_HEX_TAG) !!} + '/' + key, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': {!! json_encode(csrf_token(), JSON_HEX_TAG) !!}, 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({ start: f.start.value || null, end: f.end.value || null, remove: remove, reason: f.reason.value.trim() })
        }).then(function (r) { return r.json(); }).then(function (d) {
            busy = false;
            if (!d.success) { error.textContent = (d.errors ? d.errors[Object.keys(d.errors)[0]][0] : d.message) || 'Could not save.'; return; }
            location.reload();
        }).catch(function () { busy = false; error.textContent = 'No connection. Try again.'; });
    }
    form.addEventListener('submit', function (e) { e.preventDefault(); send(false); });
    el('tfRemove').addEventListener('click', function () { send(true); });
    el('tfClose').addEventListener('click', function () { box.classList.remove('ho-on'); });
})();
</script>
