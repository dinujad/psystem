{{-- Give a to-do or a waiting job to somebody. Opened with Assign.open(user id) or Assign.job(job id). --}}
@php $asCategories = \App\TaskCategory::forBusiness((int) session('user.business_id'))->where('is_active', 1)->orderBy('sort_order')->orderBy('name')->get(); @endphp
<style>
.as-ov { position:fixed; inset:0; background:rgba(17,24,39,.55); z-index:100000; display:none; align-items:center; justify-content:center; padding:16px; }
.as-ov.as-on { display:flex; }
.as-box { background:#fff; border-radius:14px; width:100%; max-width:480px; max-height:calc(100vh - 32px); overflow-y:auto; padding:20px 22px; color:#111827; font-size:14px; }
.as-box h3 { margin:0 0 14px; font-size:18px; font-weight:800; }
.as-box label { display:block; font-size:13px; font-weight:700; color:#374151; margin:0 0 13px; }
.as-tick { display:flex !important; gap:8px; align-items:center; }
.as-box input:not([type=radio]):not([type=checkbox]), .as-box select, .as-box textarea { display:block; width:100%; margin-top:5px; border:1px solid #9ca3af; border-radius:8px; padding:9px 11px; font-size:14px; font-weight:400; color:#111827; background:#fff; }
.as-kind { display:flex; gap:18px; margin-bottom:14px; border:0; padding:0; }
.as-kind label { margin:0; font-size:14px; }
.as-two { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
.as-foot { display:flex; gap:10px; justify-content:flex-end; margin-top:6px; }
.as-err { color:#b91c1c; font-weight:700; margin:0 0 10px; }
.as-busy { background:#fffbeb; border:1px solid #f59e0b; border-radius:10px; padding:14px 16px; margin-bottom:16px; }
.as-busy b { display:block; font-size:16px; margin-bottom:6px; }
.as-busy span { white-space:pre-line; }
.as-toast { position:fixed; bottom:28px; left:50%; transform:translateX(-50%); background:#111827; color:#fff; border-radius:10px; padding:12px 20px; font-weight:600; z-index:100001; display:none; }
</style>
<div id="asRoot">
    <div class="as-ov" id="asOverlay" role="dialog" aria-modal="true" aria-labelledby="asTitle">
        <div class="as-box">
            <form id="asForm" novalidate>
                <h3 id="asTitle">Assign work</h3>
                <label>Employee<select name="user_id"></select></label>
                <fieldset class="as-kind">
                    <label><input type="radio" name="kind" value="todo" checked> To-do</label>
                    <label><input type="radio" name="kind" value="job"> Production job</label>
                </fieldset>
                <div data-kind="todo">
                    <label>What to do<input name="title" maxlength="200"></label>
                    <label>Details (optional)<textarea name="description" rows="2" maxlength="5000"></textarea></label>
                    <div class="as-two">
                        <label>Day<input type="date" name="date" value="{{ now()->toDateString() }}" min="{{ now()->toDateString() }}"></label>
                        <label>Time allowed<select name="minutes">
                            @foreach([15 => '15 minutes', 30 => '30 minutes', 60 => '1 hour', 90 => '1½ hours', 120 => '2 hours', 180 => '3 hours', 240 => '4 hours', 360 => '6 hours', 480 => '8 hours'] as $m => $l)
                            <option value="{{ $m }}" @selected($m === 60)>{{ $l }}</option>
                            @endforeach
                        </select></label>
                    </div>
                    @if($asCategories->count() > 1)
                    <label>Category<select name="category_id">
                        @foreach($asCategories as $c)
                        <option value="{{ $c->id }}">{{ $c->name }}</option>
                        @endforeach
                    </select></label>
                    @endif
                    <label>How often<select name="repeat">
                        <option value="">Only once</option>
                        @foreach(\App\Http\Controllers\ProductionPerformanceController::REPEATS as $k => $l)
                        <option value="{{ $k }}">{{ $l }}</option>
                        @endforeach
                    </select></label>
                    <label class="as-tick"><input type="checkbox" name="needs_check" value="1"> I check it when it is finished (with a photo or a note)</label>
                </div>
                <div data-kind="job" style="display:none;">
                    <label>Waiting job<select name="job_id"></select></label>
                    <p class="pp-dim">A job with a name on it can be worked on only by the named people and the section head.</p>
                </div>
                <p class="as-err" id="asError" role="alert"></p>
                <div class="as-foot">
                    <button type="button" class="pp-btn" data-as-close>Close</button>
                    <button type="submit" class="pp-btn main">Assign</button>
                </div>
            </form>
            <div id="asAsk" style="display:none;">
                <div class="as-busy" role="alert"><b id="asAskTitle"></b><span id="asAskText"></span></div>
                <div class="as-foot">
                    <button type="button" class="pp-btn" id="asBack">Choose somebody else</button>
                    <button type="button" class="pp-btn main" id="asAnyway">Assign anyway</button>
                </div>
            </div>
        </div>
    </div>
    <div class="as-toast" id="asToast" role="status"></div>
</div>
<script>
var Assign = (function () {
    var el = function (id) { return document.getElementById(id); };
    var form = el('asForm'), f = form.elements, busy = false, jobId = null;
    document.body.appendChild(el('asRoot'));

    function data() { return JSON.parse(document.querySelector('.pp-data').textContent); }
    function option(value, text) { var o = document.createElement('option'); o.value = value; o.textContent = text; return o; }
    function kind() { return form.querySelector('[name=kind]:checked').value; }
    function person() { return data().people.filter(function (p) { return p.id == f.user_id.value; })[0]; }

    /** Free people come first. For a chosen job only the team of its section shows. */
    function people(keep) {
        var job = kind() === 'job' && jobId ? data().jobs.filter(function (j) { return j.id == jobId; })[0] : null;
        f.user_id.innerHTML = '';
        data().people.forEach(function (p) {
            if (!job || p.stages.indexOf(job.stage) >= 0) { f.user_id.appendChild(option(p.id, p.name + ' (' + p.note + ')')); }
        });
        if (keep) { f.user_id.value = keep; }
        if (f.user_id.selectedIndex < 0) { f.user_id.selectedIndex = 0; }
    }
    function jobs() {
        var p = person();
        f.job_id.innerHTML = '';
        data().jobs.forEach(function (j) {
            if (jobId ? j.id == jobId : p && p.stages.indexOf(j.stage) >= 0) { f.job_id.appendChild(option(j.id, j.label)); }
        });
        if (!f.job_id.options.length) { f.job_id.appendChild(option('', 'No waiting job in the sections of this person')); }
    }
    function show() {
        form.querySelectorAll('[data-kind]').forEach(function (box) { box.style.display = box.dataset.kind === kind() ? '' : 'none'; });
        jobs();
    }
    function ask(on) { form.style.display = on ? 'none' : ''; el('asAsk').style.display = on ? '' : 'none'; }
    function start(user, type) {
        form.reset();
        el('asError').textContent = '';
        ask(false);
        form.querySelector('[name=kind][value=' + type + ']').checked = true;
        people(user);
        show();
        el('asOverlay').classList.add('as-on');
        (type === 'todo' ? f.title : f.user_id).focus();
    }
    function close() { el('asOverlay').classList.remove('as-on'); }

    function send(confirmed) {
        if (busy) { return; }
        busy = true;
        var body = {};
        new FormData(form).forEach(function (v, k) { body[k] = v === '' ? null : v; });
        body.confirmed = !!confirmed;
        el('asError').textContent = '';
        fetch({!! json_encode(route('production.performance.assign'), JSON_HEX_TAG) !!}, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': {!! json_encode(csrf_token(), JSON_HEX_TAG) !!}, 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(body)
        }).then(function (r) { return r.json(); }).then(function (d) {
            busy = false;
            if (d.confirm) {
                el('asAskTitle').textContent = d.title;
                el('asAskText').textContent = d.message;
                ask(true);
                el('asBack').focus();
                return;
            }
            if (!d.success) {
                ask(false);
                el('asError').textContent = (d.errors ? d.errors[Object.keys(d.errors)[0]][0] : d.message) || 'Could not save.';
                return;
            }
            close();
            el('asToast').textContent = d.message;
            el('asToast').style.display = 'block';
            setTimeout(function () { el('asToast').style.display = 'none'; }, 3000);
            if (window.ppRefresh) { window.ppRefresh(); }
        }).catch(function () { busy = false; ask(false); el('asError').textContent = 'No connection. Try again.'; });
    }

    form.addEventListener('change', function (e) {
        if (e.target.name === 'kind') {
            if (kind() === 'todo') { jobId = null; }
            people(f.user_id.value);
            show();
        }
        if (e.target.name === 'user_id') { jobs(); }
    });
    form.addEventListener('submit', function (e) { e.preventDefault(); send(false); });
    el('asAnyway').addEventListener('click', function () { send(true); });
    el('asBack').addEventListener('click', function () { ask(false); f.user_id.focus(); });
    el('asRoot').querySelector('[data-as-close]').addEventListener('click', close);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { close(); } });

    /** Loads the board again every half minute, but not while the window is open. */
    function live(box, url) {
        window.ppRefresh = function () {
            return fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then(function (r) {
                if (!r.ok) { throw r; }
                return r.text();
            }).then(function (html) {
                if (!el('asOverlay').classList.contains('as-on')) { el(box).innerHTML = html; }
            }).catch(function () {});
        };
        setInterval(function () { if (!document.hidden) { window.ppRefresh(); } }, 30000);
    }

    /** Approve a to-do that was finished very fast, or send it back. */
    function check(id, approve) {
        var note = null;
        if (!approve) {
            note = prompt('What is missing? The employee sees this.', '');
            if (note === null) { return; }
        }
        return fetch({!! json_encode(url('production/performance/check'), JSON_HEX_TAG) !!} + '/' + id, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': {!! json_encode(csrf_token(), JSON_HEX_TAG) !!}, 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({ approve: approve, note: note || null })
        }).then(function (r) { return r.json(); }).then(function (d) {
            el('asToast').textContent = d.message || 'Could not save.';
            el('asToast').style.display = 'block';
            setTimeout(function () { el('asToast').style.display = 'none'; }, 3000);
            if (window.ppRefresh) { window.ppRefresh(); }
        }).catch(function () { alert('No connection. Try again.'); });
    }

    return {
        check: check,
        open: function (user) { jobId = null; start(user, 'todo'); },
        job: function (id) { jobId = id; start(null, 'job'); },
        live: live
    };
})();
</script>
