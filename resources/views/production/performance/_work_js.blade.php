<script>
/** Buttons of the work pages: answer help, decide on unfinished work, OT, skills and machines. */
var Work = (function () {
    var token = {!! json_encode(csrf_token(), JSON_HEX_TAG) !!}, base = {!! json_encode(url('work'), JSON_HEX_TAG) !!}, busy = false;
    function post(path, body, keep) {
        if (busy) { return Promise.resolve(); }
        busy = true;
        return fetch(base + '/' + path, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': token, 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(body || {})
        }).then(function (r) {
            return r.json().then(function (d) {
                if (!r.ok && !d.message && d.errors) { d.message = Object.values(d.errors)[0][0]; }
                return d;
            });
        }).then(function (d) {
            busy = false;
            if (d.success === false || d.errors) { alert(d.message || 'Could not save.'); return d; }
            if (d.message && !keep) { window.toastr ? toastr.success(d.message) : null; }
            if (!keep) {
                if (window.ppRefresh) { window.ppRefresh(); } else { location.reload(); }
            }
            return d;
        }).catch(function () { busy = false; alert('No connection. Try again.'); });
    }
    function val(row, name) {
        var el = row.querySelector('[name="' + name + '"]');
        return el ? (el.value === '' ? null : el.value) : null;
    }
    return {
        post: post,
        helpAnswer: function (id) {
            var answer = prompt('Your answer. The person gets it on WhatsApp and the timers go on.', 'Coming now.');
            if (answer === null) { return; }
            post('help/' + id + '/answer', { answer: answer });
        },
        decide: function (id, action, btn) {
            var row = btn.closest('[data-row]'), body = { action: action, to: val(row, 'to'), date: val(row, 'date'), note: val(row, 'note') };
            if (action === 'reassign' && !body.to) { alert('Choose who takes it over.'); return; }
            if (action === 'extend' && !body.date) { alert('Choose the new due date.'); return; }
            post('leftover/' + id + '/decide', body);
        },
        ot: function (user, day, approve, btn) {
            var row = btn.closest('[data-row]'), body = { user: user, day: day, approve: approve, hours: val(row, 'hours'), note: val(row, 'note') };
            if (!approve && !body.note) {
                body.note = prompt('Why is this OT not approved?', '');
                if (body.note === null) { return; }
            }
            post('ot', body);
        },
        skill: function (select) {
            post('skill', { user: select.dataset.user, skill: select.dataset.skill, level: select.value }, true).then(function (d) {
                if (d && d.success) { select.style.borderColor = '#16a34a'; }
            });
        },
        machine: function (form) {
            var body = {};
            new FormData(form).forEach(function (v, k) { body[k] = v === '' ? null : v; });
            body.active = form.querySelector('[name=active]') ? form.querySelector('[name=active]').checked : true;
            post('machines', body);
        },
        down: function (id, kind) {
            var reason = prompt(kind === 'service' ? 'What service is done?' : 'What is wrong with it?', '');
            if (reason === null) { return; }
            post('machines/' + id + '/down', { kind: kind, reason: reason });
        },
        up: function (id) {
            var cost = prompt('Cost of the repair or service (Rs.). Leave empty if none.', '');
            if (cost === null) { return; }
            post('machines/' + id + '/up', { cost: cost || 0 });
        }
    };
})();
</script>
