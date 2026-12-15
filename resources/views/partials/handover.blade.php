{{-- Give work to somebody else, always with a reason. Handover.open(user id or null for oneself, key of the work or null). --}}
@once
<style>
.ho-ov { position:fixed; inset:0; background:rgba(17,24,39,.55); z-index:100000; display:none; align-items:center; justify-content:center; padding:16px; }
.ho-ov.ho-on { display:flex; }
.ho-box { background:#fff; border-radius:14px; width:100%; max-width:480px; max-height:calc(100vh - 32px); overflow-y:auto; padding:20px 22px; color:#111827; font-size:14px; }
.ho-box h3 { margin:0 0 14px; font-size:18px; font-weight:800; color:#111827; }
.ho-box p { margin:0 0 12px; color:#374151; white-space:pre-line; }
.ho-box p:empty { display:none; }
.ho-box label { display:block; font-size:13px; font-weight:700; color:#374151; margin:0 0 13px; }
.ho-box input, .ho-box select, .ho-box textarea { display:block; width:100%; margin-top:5px; border:1px solid #9ca3af; border-radius:8px; padding:9px 11px; font-size:14px; font-weight:400; color:#111827; background:#fff; }
.ho-foot { display:flex; flex-wrap:wrap; gap:10px; justify-content:flex-end; margin-top:6px; }
.ho-foot button { border:1px solid #d1d5db; background:#fff; color:#1f2937; border-radius:8px; padding:9px 16px; font-size:14px; font-weight:700; }
.ho-foot button.main { background:#1d4ed8; border-color:#1d4ed8; color:#fff; }
.ho-foot button:disabled { opacity:.5; }
.ho-box p.ho-err { color:#b91c1c; font-weight:700; }
</style>
<div class="ho-ov" id="hoOverlay" role="dialog" aria-modal="true" aria-labelledby="hoTitle">
    <form class="ho-box" id="hoForm" novalidate>
        <h3 id="hoTitle">Give work to somebody else</h3>
        <label>Work<select name="work"></select></label>
        <label>Give to<select name="to"></select></label>
        <label>Reason<textarea name="reason" rows="3" maxlength="500" placeholder="For example: half day, could not finish, did not come"></textarea></label>
        <p id="hoNote"></p>
        <p class="ho-err" id="hoError" role="alert"></p>
        <div class="ho-foot"><button type="button" id="hoClose">Close</button><button type="submit" class="main" id="hoSend">Give</button></div>
    </form>
</div>
<script>
var Handover = (function () {
    var el = function (id) { return document.getElementById(id); };
    var form = el('hoForm'), f = form.elements, busy = false, user = null, work = [];
    var BASE = {!! json_encode(url('work/handover'), JSON_HEX_TAG) !!}, CSRF = {!! json_encode(csrf_token(), JSON_HEX_TAG) !!};
    document.body.appendChild(el('hoOverlay'));

    function option(value, text) { var o = document.createElement('option'); o.value = value; o.textContent = text; return o; }
    function close() { el('hoOverlay').classList.remove('ho-on'); }
    function people() {
        var row = work.filter(function (w) { return w.key === f.work.value; })[0];
        f.to.innerHTML = '';
        f.to.appendChild(option('', row && !row.people.length ? 'Nobody else in this section' : 'Choose'));
        (row ? row.people : []).forEach(function (p) { f.to.appendChild(option(p.id, p.name)); });
    }
    function open(userId, key) {
        user = userId;
        form.reset();
        f.work.innerHTML = f.to.innerHTML = '';
        el('hoError').textContent = el('hoNote').textContent = '';
        el('hoTitle').textContent = 'Give work to somebody else';
        el('hoSend').disabled = true;
        el('hoOverlay').classList.add('ho-on');
        fetch(BASE + (userId ? '?user=' + userId : ''), { headers: { 'Accept': 'application/json' } }).then(function (r) { return r.json(); }).then(function (d) {
            work = d.work || [];
            if (userId && d.name) { el('hoTitle').textContent = 'Give work of ' + d.name + ' to somebody else'; }
            if (!work.length) { el('hoError').textContent = d.work ? 'There is no open work to give.' : (d.message || 'Could not load.'); return; }
            work.forEach(function (w) { f.work.appendChild(option(w.key, w.label)); });
            if (key && work.some(function (w) { return w.key === key; })) { f.work.value = key; }
            people();
            el('hoNote').textContent = userId ? '' : 'The work stays with you until the manager approves.';
            el('hoSend').disabled = false;
        }).catch(function () { el('hoError').textContent = 'No connection. Try again.'; });
    }
    function post(url, body) {
        return fetch(url, {
            method: 'POST', headers: { 'X-CSRF-TOKEN': CSRF, 'Content-Type': 'application/json', 'Accept': 'application/json' }, body: JSON.stringify(body)
        }).then(function (r) { return r.json(); }).then(function (d) {
            if (d.errors) { d.message = d.errors[Object.keys(d.errors)[0]][0]; }
            return d;
        });
    }
    function done(d) {
        alert(d.message || 'Could not save.');
        if (!window.ppRefresh && (window.Prod || !window.MyTasks)) { location.reload(); return; }
        if (window.ppRefresh) { window.ppRefresh(); }
        if (window.MyTasks) { MyTasks.load(); }
    }
    form.addEventListener('change', function (e) { if (e.target.name === 'work') { people(); } });
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (busy) { return; }
        if (!f.to.value) { el('hoError').textContent = 'Choose who takes it over.'; return; }
        if (f.reason.value.trim().length < 3) { el('hoError').textContent = 'Write the reason.'; f.reason.focus(); return; }
        busy = el('hoSend').disabled = true;
        post(BASE, { user: user, work: f.work.value, to: f.to.value, reason: f.reason.value.trim() }).then(function (d) {
            busy = el('hoSend').disabled = false;
            if (!d.success) { el('hoError').textContent = d.message || 'Could not save.'; return; }
            close();
            done(d);
        }).catch(function () { busy = el('hoSend').disabled = false; el('hoError').textContent = 'No connection. Try again.'; });
    });
    el('hoClose').addEventListener('click', close);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { close(); } });

    return {
        open: open,
        answer: function (id, approve) {
            var note = null;
            if (!approve) {
                note = prompt('Why not? The employee sees this.', '');
                if (note === null) { return; }
            }
            return post(BASE + '/' + id + '/answer', { approve: approve, note: note || null }).then(done).catch(function () { alert('No connection. Try again.'); });
        }
    };
})();
</script>
@endonce
