{{-- Help button next to the break button, and the question about unfinished work before Out. --}}
@if(auth()->check() && auth()->user()->user_type === 'user')
<button type="button" id="helpButton" title="Need help, material is over, or a machine broke" style="border:0;border-radius:8px;padding:7px 12px;font-size:14px;font-weight:600;white-space:nowrap;background:#fff;color:#b91c1c;">Help</button>
<div id="wtOverlay" style="display:none;position:fixed;inset:0;z-index:100001;background:rgba(17,24,39,.45);overflow-y:auto;padding:30px 12px;">
    <div role="dialog" aria-modal="true" aria-labelledby="wtTitle" style="background:#fff;max-width:560px;margin:0 auto;border-radius:14px;padding:20px;color:#1f2937;font-size:14px;box-shadow:0 16px 40px rgba(17,24,39,.3);">
        <h3 id="wtTitle" style="margin:0 0 6px;font-size:18px;font-weight:800;color:#111827;"></h3>
        <p id="wtSub" style="margin:0 0 12px;color:#4b5563;"></p>
        <div id="wtBody"></div>
        <div id="wtError" role="alert" style="color:#b91c1c;font-weight:700;margin-top:10px;"></div>
        <div style="display:flex;flex-wrap:wrap;gap:8px;justify-content:flex-end;margin-top:16px;">
            <button type="button" id="wtCancel" style="border:1px solid #9ca3af;background:#fff;border-radius:9px;padding:10px 18px;font-weight:700;color:#1f2937;">Cancel</button>
            <button type="button" id="wtOk" style="border:0;border-radius:9px;padding:10px 22px;font-weight:700;color:#fff;background:#1d4ed8;"></button>
        </div>
    </div>
</div>
<script>
var WorkTools = (function () {
    var token = {!! json_encode(csrf_token(), JSON_HEX_TAG) !!}, base = {!! json_encode(url('work'), JSON_HEX_TAG) !!};
    var overlay = document.getElementById('wtOverlay'), body = document.getElementById('wtBody'), err = document.getElementById('wtError'), ok = document.getElementById('wtOk'), onOk = null, busy = false;
    var field = 'display:block;width:100%;margin-top:4px;border:1px solid #9ca3af;border-radius:8px;padding:8px 10px;font-size:14px;background:#fff;color:#111827;';
    document.addEventListener('DOMContentLoaded', function () { document.body.appendChild(overlay); });
    function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
    function open(title, sub, html, okText, action) {
        document.getElementById('wtTitle').textContent = title;
        document.getElementById('wtSub').textContent = sub;
        body.innerHTML = html;
        err.textContent = '';
        ok.textContent = okText;
        onOk = action;
        overlay.style.display = 'block';
        var first = body.querySelector('input,select,textarea');
        if (first) { first.focus(); }
    }
    function close() { overlay.style.display = 'none'; onOk = null; }
    function call(method, path, data) {
        return fetch(base + '/' + path, {
            method: method,
            headers: { 'X-CSRF-TOKEN': token, 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: method === 'GET' ? undefined : JSON.stringify(data || {})
        }).then(function (r) {
            return r.json().then(function (d) {
                if (d.errors && !d.message) { d.message = Object.values(d.errors)[0][0]; }
                if (!r.ok && d.success === undefined) { d.success = false; }
                return d;
            });
        });
    }
    ok.addEventListener('click', function () {
        if (!onOk || busy) { return; }
        busy = ok.disabled = true;
        err.textContent = '';
        onOk().then(function () { busy = ok.disabled = false; }, function (m) { busy = ok.disabled = false; err.textContent = m || 'No connection. Try again.'; });
    });
    document.getElementById('wtCancel').addEventListener('click', close);
    body.addEventListener('change', function (e) {
        var box = document.getElementById('wtMachineBox'), row = e.target.closest('[data-key]');
        if (e.target.name === 'wtKind' && box) { box.style.display = e.target.value === 'machine' ? 'block' : 'none'; }
        if (row && e.target.type === 'radio') { row.querySelector('[data-to]').style.display = e.target.value === 'give' ? 'block' : 'none'; }
    });
    overlay.addEventListener('keydown', function (e) { if (e.key === 'Escape') { close(); } });

    // ── Help ─────────────────────────────────────────────────────────────
    function help() {
        call('GET', 'help').then(function (o) {
            var html = '<fieldset style="border:0;margin:0;padding:0;"><legend style="font-weight:700;font-size:14px;margin-bottom:6px;border:0;">What do you need?</legend>';
            Object.keys(o.kinds).forEach(function (k, i) {
                html += '<label style="display:flex;gap:8px;align-items:center;font-weight:600;padding:6px 0;"><input type="radio" name="wtKind" value="' + k + '"' + (i === 0 ? ' checked' : '') + '> ' + esc(o.kinds[k]) + '</label>';
            });
            html += '</fieldset>';
            if (o.jobs.length) {
                html += '<label style="display:block;margin-top:10px;font-weight:700;">Job<select id="wtJob" style="' + field + '"><option value="">None</option>';
                o.jobs.forEach(function (j, i) { html += '<option value="' + j.id + '"' + (i === 0 ? ' selected' : '') + '>' + esc(j.name) + '</option>'; });
                html += '</select></label>';
            }
            if (o.machines.length) {
                html += '<label id="wtMachineBox" style="display:none;margin-top:10px;font-weight:700;">Machine<select id="wtMachine" style="' + field + '"><option value="">Choose</option>';
                o.machines.forEach(function (m) { html += '<option value="' + m.id + '">' + esc(m.name) + '</option>'; });
                html += '</select></label>';
            }
            html += '<label style="display:block;margin-top:10px;font-weight:700;">Note<textarea id="wtNote" rows="2" maxlength="500" style="' + field + '" placeholder="What is the problem? Which material?"></textarea></label>';
            open('Ask for help', 'The manager gets a WhatsApp message. Your timers stop until it is answered.', html, 'Send', function () {
                var kind = body.querySelector('[name=wtKind]:checked').value, job = document.getElementById('wtJob'), machine = document.getElementById('wtMachine');
                return call('POST', 'help', { kind: kind, job_id: job ? job.value || null : null, machine_id: machine && kind === 'machine' ? machine.value || null : null, note: document.getElementById('wtNote').value }).then(function (d) {
                    if (!d.success) { throw d.message; }
                    close();
                    alert(d.message);
                    refresh();
                });
            });
        }).catch(function () { alert('No connection. Try again.'); });
    }
    function refresh() {
        if (window.MyTasks) { MyTasks.load(); }
        if (window.ppRefresh) { window.ppRefresh(); }
    }
    document.getElementById('helpButton').addEventListener('click', help);

    // ── Before Out ───────────────────────────────────────────────────────
    function ask(then) {
        call('GET', 'leaving').then(function (o) {
            if (!o.work || !o.work.length) { then(); return; }
            var html = '';
            o.work.forEach(function (w, i) {
                html += '<div data-key="' + esc(w.key) + '" style="border:1px solid #e5e7eb;border-radius:10px;padding:12px;margin-bottom:10px;">'
                    + '<b>' + esc(w.label) + '</b>' + (w.running ? ' <small style="color:#1d4ed8;font-weight:700;">timer on</small>' : '')
                    + '<div style="display:flex;flex-wrap:wrap;gap:12px;margin-top:8px;">';
                Object.keys(o.choices).forEach(function (c) {
                    html += '<label style="display:flex;gap:6px;align-items:center;font-weight:600;"><input type="radio" name="wtc' + i + '" value="' + c + '"' + (c === 'continue' ? ' checked' : '') + '> ' + esc(o.choices[c]) + '</label>';
                });
                html += '</div><div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:8px;">'
                    + '<label style="flex:0 0 120px;font-weight:600;">% done<input type="number" min="0" max="100" data-f="percent" style="' + field + '"></label>'
                    + '<label data-to style="flex:1 1 160px;display:none;font-weight:600;">Give to<select data-f="to" style="' + field + '"><option value="">Choose</option>';
                (w.people || []).forEach(function (p) { html += '<option value="' + p.id + '">' + esc(p.name) + '</option>'; });
                html += '</select></label><label style="flex:1 1 200px;font-weight:600;">Reason<input type="text" maxlength="500" data-f="reason" style="' + field + '" placeholder="Needed for Give and Blocked"></label></div></div>';
            });
            open('Work not finished today', 'Say what happens to each one before you go. Nothing is closed. The timers stop when you mark Out.', html, 'Save and mark Out', function () {
                var answers = {};
                body.querySelectorAll('[data-key]').forEach(function (row) {
                    var c = row.querySelector('input[type=radio]:checked');
                    answers[row.dataset.key] = {
                        choice: c ? c.value : '', percent: row.querySelector('[data-f=percent]').value,
                        reason: row.querySelector('[data-f=reason]').value, to: row.querySelector('[data-f=to]').value
                    };
                });
                return call('POST', 'leaving', { answers: answers }).then(function (d) {
                    if (!d.success) { throw d.message; }
                    close();
                    then();
                });
            });
        }).catch(function () { then(); }); // never stop somebody from going home
    }

    return {
        help: help, ask: ask,
        sorted: function (id) {
            call('POST', 'help/' + id + '/sorted').then(function (d) { if (d.message) { alert(d.message); } refresh(); }).catch(function () { alert('No connection. Try again.'); });
        }
    };
})();
var WorkLeaving = { ask: WorkTools.ask };
var HelpUi = { sorted: WorkTools.sorted, open: WorkTools.help };
</script>
@endif
