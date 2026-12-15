{{-- Start break / End break, next to the POS button. --}}
@php
    $brOn = null;
    $brShow = auth()->check() && auth()->user()->user_type === 'user';
    if ($brShow) {
        try {
            $brOn = \App\Services\WorkBreaks::current((int) auth()->id());
            $brOn = $brOn && $brOn->started_at->toDateString() === now()->toDateString() ? $brOn : null;
        } catch (\Throwable $e) {
            $brShow = false; // the table is not there yet
        }
    }
@endphp
@if($brShow)
<button type="button" id="breakButton" aria-haspopup="true" style="border:0;border-radius:8px;padding:7px 12px;font-size:14px;font-weight:600;white-space:nowrap;"></button>
<div id="breakMenu" role="menu" style="display:none;position:fixed;z-index:100000;background:#fff;border:1px solid #d1d5db;border-radius:10px;box-shadow:0 8px 24px rgba(17,24,39,.18);padding:6px;min-width:160px;">
    @foreach(\App\WorkBreak::KINDS as $brKind => $brLabel)
    <button type="button" role="menuitem" data-break="{{ $brKind }}" style="display:block;width:100%;text-align:left;border:0;background:none;color:#111827;border-radius:7px;padding:10px 12px;font-size:14px;font-weight:600;">{{ $brLabel }} break</button>
    @endforeach
</div>
<script>
var WorkBreakUi = (function () {
    var button = document.getElementById('breakButton'), menu = document.getElementById('breakMenu'), busy = false;
    var on = {!! json_encode($brOn ? ['label' => $brOn->label(), 'minutes' => $brOn->started_at->diffInMinutes(now())] : null, JSON_HEX_TAG) !!}, from = Date.now();
    document.addEventListener('DOMContentLoaded', function () { document.body.appendChild(menu); });

    function draw() {
        if (on) {
            var m = on.minutes + Math.floor((Date.now() - from) / 60000);
            button.textContent = 'End break (' + (m >= 60 ? Math.floor(m / 60) + 'h ' : '') + (m % 60) + 'm)';
            button.title = on.label;
        } else {
            button.textContent = 'Start break';
            button.title = 'Tea, lunch or another break';
        }
        button.style.background = on ? '#b45309' : '#fff';
        button.style.color = on ? '#fff' : '#111827';
    }
    function send(path, body, next) {
        if (busy) { return; }
        busy = button.disabled = true;
        menu.style.display = 'none';
        fetch({!! json_encode(url('work/break'), JSON_HEX_TAG) !!} + '/' + path, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': {!! json_encode(csrf_token(), JSON_HEX_TAG) !!}, 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(body)
        }).then(function (r) { return r.json(); }).then(function (d) {
            busy = button.disabled = false;
            if (!d.success) { alert(d.message || 'Could not save.'); return; }
            on = next;
            from = Date.now();
            draw();
            // Only the parts that show timers load again, so a half written form is not lost.
            if (window.Prod) { location.reload(); return; }
            if (window.MyTasks) { MyTasks.load(); }
            if (window.ppRefresh) { window.ppRefresh(); }
        }).catch(function () { busy = button.disabled = false; alert('No connection. Try again.'); });
    }
    function end() { send('end', {}, null); }
    button.addEventListener('click', function (e) {
        e.stopPropagation();
        if (on) { end(); return; }
        var box = button.getBoundingClientRect();
        menu.style.display = menu.style.display === 'none' ? 'block' : 'none';
        menu.style.top = (box.bottom + 6) + 'px';
        menu.style.left = Math.max(8, Math.min(box.left, window.innerWidth - 176)) + 'px';
    });
    menu.addEventListener('click', function (e) {
        var b = e.target.closest('[data-break]');
        if (b) { send('start', { kind: b.dataset.break }, { label: b.textContent, minutes: 0 }); }
    });
    document.addEventListener('click', function (e) { if (!menu.contains(e.target)) { menu.style.display = 'none'; } });
    setInterval(draw, 20000);
    draw();

    return {
        end: end,
        /** Starting a timer ends the break. */
        working: function () { if (on) { on = null; draw(); } }
    };
})();
</script>
@endif
