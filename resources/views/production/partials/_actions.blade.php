{{-- Move, send back, hold, cancel, send items and rating windows for production jobs.
     Needs $actionJobs (job id => data from ProductionController::actionData) and $isProductionManager. --}}
@php $paFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE; @endphp
<style>
.pa-ov { position:fixed; inset:0; background:rgba(17,24,39,.55); z-index:100000; display:none; align-items:center; justify-content:center; padding:16px; }
.pa-ov.pa-on { display:flex; }
.pa-box { background:#fff; border-radius:14px; width:100%; max-width:480px; max-height:calc(100vh - 32px); display:flex; flex-direction:column; box-shadow:0 20px 60px rgba(0,0,0,.3); }
.pa-head { padding:18px 22px 12px; border-bottom:1px solid #e5e7eb; }
.pa-head h3 { margin:0; font-size:17px; font-weight:800; color:#111827; }
.pa-head p { margin:4px 0 0; font-size:13px; color:#4b5563; overflow-wrap:anywhere; }
.pa-body { padding:16px 22px; overflow-y:auto; }
.pa-foot { padding:14px 22px; border-top:1px solid #e5e7eb; display:flex; gap:10px; justify-content:flex-end; }
.pa-field { margin-bottom:14px; }
.pa-field label { display:block; font-size:13px; font-weight:700; color:#374151; margin-bottom:5px; }
.pa-field input, .pa-field select, .pa-field textarea { width:100%; border:1px solid #9ca3af; border-radius:8px; padding:9px 11px; font-size:14px; color:#111827; background:#fff; }
.pa-field input:focus, .pa-field select:focus, .pa-field textarea:focus { outline:2px solid #2563eb; outline-offset:1px; }
.pa-hint { font-size:12px; color:#4b5563; margin-top:4px; }
.pa-note { background:#fffbeb; border:1px solid #fde68a; color:#78350f; border-radius:8px; padding:9px 12px; font-size:13px; margin-bottom:14px; }
.pa-btn { border:1px solid #d1d5db; background:#fff; color:#374151; border-radius:9px; padding:10px 18px; font-size:14px; font-weight:700; cursor:pointer; }
.pa-btn.main { background:#1d4ed8; border-color:#1d4ed8; color:#fff; }
.pa-btn.bad { background:#b91c1c; border-color:#b91c1c; color:#fff; }
.pa-btn:disabled { opacity:.55; cursor:not-allowed; }
.pa-item { display:grid; grid-template-columns:1fr 100px; gap:10px; align-items:center; padding:8px 0; border-bottom:1px solid #f3f4f6; font-size:14px; color:#111827; }
.pa-item small { color:#4b5563; display:block; }
.pa-person { border:1px solid #e5e7eb; border-radius:10px; padding:10px 12px; margin-bottom:10px; }
.pa-stars button { background:none; border:none; padding:0 3px; font-size:30px; line-height:1; color:#d1d5db; cursor:pointer; }
.pa-stars button.on { color:#d97706; }
.pa-toast { position:fixed; bottom:28px; left:50%; transform:translateX(-50%); background:#111827; color:#fff; border-radius:10px; padding:12px 20px; font-size:14px; font-weight:600; z-index:100001; display:none; max-width:92vw; }
.pa-toast.bad { background:#b91c1c; }
.pa-live { position:fixed; top:70px; left:50%; transform:translateX(-50%); z-index:99999; background:#1d4ed8; color:#fff; border:none; border-radius:20px; padding:9px 18px; font-size:13px; font-weight:700; cursor:pointer; box-shadow:0 6px 20px rgba(0,0,0,.25); display:none; }
@media (max-width:520px) {
    .pa-ov { align-items:flex-end; padding:0; }
    .pa-box { max-width:none; border-radius:14px 14px 0 0; max-height:92vh; }
    .pa-foot { flex-direction:column-reverse; }
    .pa-btn { width:100%; padding:13px; }
}
</style>
<div id="paRoot">
    <div class="pa-ov" id="paOverlay" role="dialog" aria-modal="true" aria-labelledby="paTitle">
        <form class="pa-box" id="paForm" novalidate>
            <div class="pa-head"><h3 id="paTitle"></h3><p id="paJob"></p></div>
            <div class="pa-body" id="paBody"></div>
            <div class="pa-foot">
                <button type="button" class="pa-btn" id="paClose">Close</button>
                <button type="button" class="pa-btn" id="paSkip" style="display:none;">Skip and start</button>
                <button type="submit" class="pa-btn main" id="paSave"></button>
            </div>
        </form>
    </div>
    <div class="pa-toast" id="paToast" role="status"></div>
    <button type="button" class="pa-live" id="paLive">Something changed. Refresh</button>
</div>
<script>
var Prod = (function () {
    var JOBS = {!! json_encode((object) $actionJobs, $paFlags) !!};
    var TEAMS = {!! json_encode((object) \App\Services\ProductionFlow::teams(), $paFlags) !!};
    var STAGES = {!! json_encode(\App\ProductionJob::allStages(), $paFlags) !!};
    var HOLD = {!! json_encode(\App\Services\ProductionFlow::HOLD_REASONS, $paFlags) !!};
    var MANAGER = {{ ! empty($isProductionManager) ? 'true' : 'false' }};
    var EVERY_MOVE = {{ \App\Services\ProductionFlow::settings()['approve_every_move'] ? 'true' : 'false' }};
    var BASE = {!! json_encode(url('production'), $paFlags) !!};
    var CSRF = {!! json_encode(csrf_token(), $paFlags) !!};
    var el = function (id) { return document.getElementById(id); };
    var submit = null, skip = null, closed = null, busy = false, toastTimer;

    // Outside the page content, so nothing around it can shift or hide the window.
    document.body.appendChild(el('paRoot'));

    function esc(text) { var d = document.createElement('div'); d.textContent = text == null ? '' : text; return d.innerHTML.replace(/"/g, '&quot;'); }
    function options(list, first) {
        return (first ? '<option value="">' + esc(first) + '</option>' : '') + list.map(function (o) { return '<option value="' + esc(o[0]) + '">' + esc(o[1]) + '</option>'; }).join('');
    }
    function field(label, control, hint) {
        return '<div class="pa-field"><label>' + esc(label) + control + '</label>' + (hint ? '<div class="pa-hint">' + esc(hint) + '</div>' : '') + '</div>';
    }
    function toast(message, bad) {
        var t = el('paToast');
        t.textContent = message;
        t.className = 'pa-toast' + (bad ? ' bad' : '');
        t.style.display = 'block';
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { t.style.display = 'none'; }, bad ? 6000 : 3000);
    }
    function close() { var then = closed; el('paOverlay').classList.remove('pa-on'); submit = skip = closed = null; if (then) { then(); } }
    function open(id, title, html, button, onSubmit, look) {
        var job = JOBS[id];
        el('paTitle').textContent = title;
        el('paJob').textContent = job.number + ' · ' + job.title;
        el('paBody').innerHTML = html;
        el('paSave').textContent = button;
        el('paSave').className = 'pa-btn ' + (look || 'main');
        el('paSkip').style.display = 'none';
        el('paClose').textContent = 'Close';
        submit = onSubmit;
        el('paOverlay').classList.add('pa-on');
        var first = el('paBody').querySelector('input,select,textarea');
        if (first) { first.focus(); }
    }
    function values() {
        var out = {};
        new FormData(el('paForm')).forEach(function (value, key) { out[key] = value === '' ? null : value; });
        return out;
    }

    /** Sends an action. A question from the server is asked here and sent again with the answer. */
    function send(path, data, method) {
        if (busy) { return Promise.resolve(null); }
        busy = true;
        el('paSave').disabled = true;
        data = data || {};
        return fetch(BASE + '/' + path, {
            method: method || 'POST',
            headers: { 'X-CSRF-TOKEN': CSRF, 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(data)
        }).then(function (r) { return r.json(); }).then(function (d) {
            busy = false;
            el('paSave').disabled = false;
            if (d.confirm) {
                if (confirm(d.message)) {
                    data.confirmed = (data.confirmed || []).concat(d.confirm);
                    return send(path, data, method);
                }
                return d;
            }
            if (d.rate_first && JOBS[parseInt(path, 10)]) {
                rateBefore(parseInt(path, 10), '/task/end', 'Save and end', d.message);
                return d;
            }
            if (!d.success) {
                var first = d.errors ? d.errors[Object.keys(d.errors)[0]][0] : d.message;
                toast(first || 'Could not save.', true);
                return d;
            }
            closed = null;
            close();
            toast(d.message || 'Saved.');
            if (d.rate) {
                rateAll(d.rate);
                closed = function () { location.reload(); };
                return d;
            }
            // Work finished here: offer the next section at once, so the job does not stay behind.
            if (d.move_now && JOBS[parseInt(path, 10)]) {
                move(parseInt(path, 10));
                el('paClose').textContent = 'Later';
                closed = function () { location.reload(); };
                return d;
            }
            setTimeout(function () { location.reload(); }, 900);
            return d;
        }).catch(function () {
            busy = false;
            el('paSave').disabled = false;
            toast('No connection. Try again.', true);
        });
    }

    function move(id) {
        var job = JOBS[id];
        var html = field('Move to', '<select name="to">' + options(job.later.map(function (s, i) { return [s.key, s.label + (i ? ' (skip ahead)' : '')]; })) + '</select>')
            + '<div class="pa-note" id="paApproval" style="display:none;">The Production Manager must approve this first.</div>'
            + field('Notes for the next section (optional)', '<textarea name="notes" rows="2" maxlength="500"></textarea>')
            + field(job.label + ' labour cost, Rs (optional)', '<input type="number" name="stage_rate" min="0" step="0.01">')
            + field('Labour cost note (optional)', '<input type="text" name="stage_rate_notes" maxlength="300">');
        if (job.stage === 'quality') {
            html += field('Workshop quality (optional)', '<select name="quality_rating">' + options([[5, '5 - Very good'], [4, '4 - Good'], [3, '3 - Fair'], [2, '2 - Poor'], [1, '1 - Very poor']], 'Not rated') + '</select>')
                + field('Quality comment (optional)', '<textarea name="quality_comment" rows="2" maxlength="500"></textarea>');
        }
        open(id, 'Move job', html, 'Move', function () { send(id + '/advance', values()); });
        var to = el('paForm').elements.to;
        var show = function () {
            var ask = !MANAGER && (EVERY_MOVE || to.selectedIndex > 0);
            el('paApproval').style.display = ask ? 'block' : 'none';
            el('paSave').textContent = ask ? 'Ask for approval' : 'Move';
        };
        to.addEventListener('change', show);
        show();
    }

    /** Also opens a completed job again when $complaint is set. */
    function sendBack(id, complaint) {
        var job = JOBS[id];
        var faults = Object.keys(STAGES).filter(function (s) { return s !== 'completed'; }).map(function (s) { return [s, STAGES[s]]; })
            .concat([['customer', 'Customer'], ['material', 'Bad material']]);
        var html = (MANAGER || complaint ? '' : '<div class="pa-note">The Production Manager must approve this first.</div>')
            + field(complaint ? 'Which section corrects it?' : 'Send back to', '<select name="to">' + options(job.earlier.map(function (s) { return [s.key, s.label]; }).reverse()) + '</select>')
            + field('What is wrong?', '<textarea name="reason" rows="3" maxlength="500" required></textarea>')
            + field('Whose mistake? (optional)', '<select name="fault_stage">' + options(faults, 'Not known') + '</select>')
            + field('Person (optional)', '<select name="fault_user_id"><option value="">Not named</option></select>', 'The person named here loses points in the ranking.')
            + field('Loss, Rs (optional)', '<input type="number" name="loss_amount" min="0" step="0.01">', 'For the returns report only. New material issued for the reprint is added to the job cost separately.');
        open(id, complaint ? 'Open the job again' : 'Send job back', html, complaint ? 'Open again' : (MANAGER ? 'Send back' : 'Ask for approval'), function () {
            var data = values();
            if (!data.reason) { toast('Write what is wrong.', true); return; }
            send(id + (complaint ? '/reopen' : '/send-back'), data);
        });
        var f = el('paForm').elements;
        f.fault_stage.addEventListener('change', function () {
            f.fault_user_id.innerHTML = options((TEAMS[f.fault_stage.value] || []).map(function (u) { return [u.id, u.name]; }), 'Not named');
        });
    }

    function hold(id) {
        open(id, 'Put job on hold',
            field('Why?', '<select name="reason">' + options(Object.keys(HOLD).map(function (k) { return [k, HOLD[k]]; })) + '</select>')
            + field('Note (optional)', '<textarea name="note" rows="2" maxlength="500"></textarea>'),
            'Put on hold', function () { send(id + '/hold', values()); });
    }

    function cancel(id) {
        open(id, 'Cancel job',
            (MANAGER ? '' : '<div class="pa-note">The Production Manager must approve this first.</div>')
            + field('Why is it cancelled?', '<textarea name="reason" rows="3" maxlength="500" required></textarea>'),
            MANAGER ? 'Cancel this job' : 'Ask for approval', function () {
                var data = values();
                if (!data.reason) { toast('Write why the job is cancelled.', true); return; }
                send(id + '/cancel', data);
            }, 'bad');
    }

    function items(id) {
        var job = JOBS[id];
        var html = '<div class="pa-hint" style="margin-bottom:8px;">Enter how many are finished here. They go ahead as a separate part; the rest stays.</div>'
            + job.items.map(function (item) {
                return '<label class="pa-item"><span>' + esc(item.name) + '<small>' + item.quantity + ' here</small></span>'
                    + '<input class="form-control" type="number" data-item="' + item.id + '" min="0" max="' + item.quantity + '" step="any" placeholder="0"></label>';
            }).join('')
            + '<div style="height:14px;"></div>'
            + field('Send to', '<select name="to">' + options(job.later.map(function (s, i) { return [s.key, s.label + (i ? ' (skip ahead)' : '')]; })) + '</select>', MANAGER ? '' : 'Skipping a section needs the Production Manager.')
            + field('Notes (optional)', '<textarea name="notes" rows="2" maxlength="500"></textarea>');
        open(id, 'Send finished items ahead', html, 'Send items', function () {
            var data = values();
            data.items = {};
            el('paBody').querySelectorAll('[data-item]').forEach(function (box) { if (parseFloat(box.value) > 0) { data.items[box.dataset.item] = parseFloat(box.value); } });
            if (!Object.keys(data.items).length) { toast('Enter how many of each item are finished.', true); return; }
            send(id + '/send-items', data);
        });
    }

    function personRow(p) {
        return '<div class="pa-person" data-person="' + p.id + '" data-stage="' + esc(p.stage || '') + '" data-rating="' + (p.rating || 0) + '"><b>' + esc(p.name) + '</b>'
            + (p.label ? ' <span class="pa-hint">' + esc(p.label) + '</span>' : '') + '<div class="pa-stars">'
            + [1, 2, 3, 4, 5].map(function (n) { return '<button type="button" data-star="' + n + '"' + (n <= (p.rating || 0) ? ' class="on"' : '') + ' aria-label="' + n + ' of 5">★</button>'; }).join('')
            + '</div><input class="form-control" type="text" maxlength="500" placeholder="Comment (optional)" aria-label="Comment for ' + esc(p.name) + '" value="' + esc(p.comment || '') + '"></div>';
    }
    function ratedPeople() {
        return [].filter.call(el('paBody').querySelectorAll('[data-person]'), function (row) { return +row.dataset.rating; }).map(function (row) {
            return { user_id: +row.dataset.person, stage: row.dataset.stage, rating: +row.dataset.rating, comment: row.querySelector('input').value || null };
        });
    }

    /** The finished job: one rating for everybody who worked on it, from design to dispatch. */
    function rateAll(data) {
        JOBS[data.job] = JOBS[data.job] || data;
        open(data.job, 'Final rating of the job', '<div class="pa-hint" style="margin-bottom:10px;">Look at the finished work, then rate everybody who worked on it.</div>'
            + data.people.map(personRow).join(''), 'Save final rating', function () {
            var ratings = ratedPeople();
            if (!ratings.length) { toast('Give stars to at least one person.', true); return; }
            send(data.job + '/final-rating', { ratings: ratings });
        });
        el('paClose').textContent = 'Later';
    }

    /** First start in a section asks for a rating of the people who did the work before. */
    function start(id, rate) {
        var people = rate ? JOBS[id].rate : [];
        if (!people.length) { return send(id + '/task/start'); }
        rateBefore(id, '/task/start', 'Save and start', 'You can also do this later. It is asked again when you end the work.');
        skip = function () { send(id + '/task/start'); };
        el('paSkip').textContent = 'Later, start now';
        el('paSkip').style.display = '';
    }
    function rateBefore(id, path, button, note) {
        var people = JOBS[id].rate;
        open(id, 'Rate the work you received', '<div class="pa-note">' + esc(note) + '</div>' + people.map(personRow).join(''), button, function () {
            var ratings = ratedPeople().map(function (r) { return { rated_user_id: r.user_id, rating: r.rating, comment: r.comment }; });
            if (path === '/task/end' && ratings.length < people.length) { toast('Give stars to everybody.', true); return; }
            send(id + path, { ratings: ratings });
        });
    }

    el('paBody').addEventListener('click', function (e) {
        var star = e.target.closest('[data-star]');
        if (!star) { return; }
        var row = star.closest('[data-person]');
        row.dataset.rating = row.dataset.rating === star.dataset.star ? 0 : star.dataset.star;
        row.querySelectorAll('[data-star]').forEach(function (s) { s.classList.toggle('on', +s.dataset.star <= +row.dataset.rating); });
    });
    el('paForm').addEventListener('submit', function (e) { e.preventDefault(); if (submit) { submit(); } });
    el('paSkip').addEventListener('click', function () { if (skip) { skip(); } });
    el('paClose').addEventListener('click', close);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { close(); } });

    // ── The page follows what others do ────────────────────────────────────
    function live(query) {
        var last = null;
        function typing() {
            var a = document.activeElement;
            return el('paOverlay').classList.contains('pa-on') || document.querySelector('.modal.in')
                || (a && /^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName)) || busy;
        }
        function check() {
            if (document.hidden) { return; }
            fetch(BASE + '/pulse?' + query, { headers: { 'Accept': 'application/json' } }).then(function (r) { return r.json(); }).then(function (d) {
                if (!d.code) { return; }
                if (last === null) { last = d.code; return; }
                if (d.code === last) { return; }
                if (typing()) { el('paLive').style.display = 'block'; } else { location.reload(); }
            }).catch(function () {});
        }
        check();
        setInterval(check, 20000);
        document.addEventListener('visibilitychange', check);
        el('paLive').addEventListener('click', function () { location.reload(); });
    }

    return {
        move: move, sendBack: sendBack, hold: hold, cancel: cancel, items: items, start: start, rateAll: rateAll, send: send, toast: toast, live: live,
        end: function (id) { if (confirm('Is the work of this section finished?')) { send(id + '/task/end'); } },
        pause: function (id) { send(id + '/task/pause'); },
        reopen: function (id) { sendBack(id, true); },
        resume: function (id) { send(id + '/resume'); },
        restore: function (id) { send(id + '/restore'); },
        task: function (id, task) { send(id + '/tasks/' + task + '/toggle').then(function (d) { if (!d || !d.success) { setTimeout(function () { location.reload(); }, 2500); } }); }
    };
})();
</script>
