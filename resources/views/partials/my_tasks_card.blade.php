{{-- The to-dos of the person who is logged in, with Start and End. New ones show without a refresh. --}}
@php
    try {
        $mtData = \App\Http\Controllers\ProductionPerformanceController::myTasksData();
    } catch (\Throwable $e) {
        \Log::warning('my tasks card failed: '.$e->getMessage());
        $mtData = null;
    }
@endphp
@if($mtData)
<div class="{{ $mtClass ?? '' }}" id="myTasks" style="margin-bottom:16px;">@include('partials.my_tasks_list', $mtData)</div>
@include('partials.todo_end')
<script>
var MyTasks = (function () {
    var box = document.getElementById('myTasks'), busy = false;
    function load() {
        return fetch({!! json_encode(route('production.performance.my_tasks'), JSON_HEX_TAG) !!}, { headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then(function (r) {
            if (!r.ok) { throw r; }
            return r.text();
        }).then(function (html) { if (!busy) { box.innerHTML = html; } }).catch(function () {});
    }
    function send(b) {
        if (b.dataset.goOn) {
            busy = b.disabled = true;
            fetch({!! json_encode(url('work/leftover'), JSON_HEX_TAG) !!} + '/' + b.dataset.goOn + '/go-on', {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': {!! json_encode(csrf_token(), JSON_HEX_TAG) !!}, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: '{}'
            }).then(function (r) { return r.json(); }).then(function (d) {
                busy = b.disabled = false;
                if (!d.success) { alert(d.message || 'Could not start.'); }
                if (d.success && window.WorkBreakUi) { WorkBreakUi.working(); }
                load();
            }).catch(function () { busy = b.disabled = false; alert('No connection. Try again.'); });
            return;
        }
        var url = b.dataset.pause
            ? {!! json_encode(url('production'), JSON_HEX_TAG) !!} + '/' + b.dataset.pause + '/task/pause'
            : {!! json_encode(url('employee-todos/items'), JSON_HEX_TAG) !!} + '/' + b.dataset.todo + '/' + b.dataset.do;
        busy = b.disabled = true;
        fetch(url, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': {!! json_encode(csrf_token(), JSON_HEX_TAG) !!}, 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: '{}'
        }).then(function (r) { return r.json(); }).then(function (d) {
            busy = b.disabled = false;
            if (!d.success || (d.paused && d.message)) { alert(d.message || 'Could not save.'); }
            if (d.success && b.dataset.do === 'start' && window.WorkBreakUi) { WorkBreakUi.working(); }
            if (d.success && b.dataset.pause) { location.reload(); return; }
            load();
        }).catch(function () { busy = b.disabled = false; alert('No connection. Try again.'); });
    }
    box.addEventListener('click', function (e) {
        var b = e.target.closest('[data-todo],[data-pause],[data-give],[data-break-end],[data-go-on]');
        if (!b || busy) { return; }
        if (b.hasAttribute('data-give')) { Handover.open(null, b.dataset.give || null); return; }
        if (b.hasAttribute('data-break-end')) { if (window.WorkBreakUi) { WorkBreakUi.end(); } return; }
        if (b.dataset.do === 'end') {
            TodoEnd.open(b.dataset.todo, b.dataset.check === '1', function (d) { if (d.message) { alert(d.message); } load(); });
            return;
        }
        send(b);
    });
    setInterval(function () { if (!document.hidden && !busy) { load(); } }, 45000);

    return { load: load };
})();
</script>
@endif
