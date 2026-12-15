{{-- The window to finish a to-do, with a note and a photo. TodoEnd.open(id, needs approval, done). --}}
@once
@include('partials.handover')
<div class="ho-ov" id="teOverlay" role="dialog" aria-modal="true" aria-labelledby="teTitle">
    <form class="ho-box" id="teForm" novalidate>
        <h3 id="teTitle">Finish the to-do</h3>
        <p id="teMessage"></p>
        <label><span id="teNoteLabel"></span><textarea name="note" rows="3" maxlength="1000"></textarea></label>
        <label>Photo of the finished work (optional)<input type="file" name="photo" accept="image/*"></label>
        <p class="ho-err" id="teError" role="alert"></p>
        <div class="ho-foot"><button type="button" id="teClose">Not yet</button><button type="submit" class="main" id="teSend">Finish</button></div>
    </form>
</div>
<script>
var TodoEnd = (function () {
    var el = function (id) { return document.getElementById(id); };
    var form = el('teForm'), f = form.elements, id = null, done = null, busy = false;
    document.body.appendChild(el('teOverlay'));
    function close() { el('teOverlay').classList.remove('ho-on'); }

    /** Phone photos are big: make them small before sending. */
    function small(file) {
        return new Promise(function (ok) {
            if (!file || !document.createElement('canvas').toBlob) { ok(file); return; }
            var img = new Image(), url = URL.createObjectURL(file);
            img.onerror = function () { URL.revokeObjectURL(url); ok(file); };
            img.onload = function () {
                URL.revokeObjectURL(url);
                var k = Math.min(1, 1600 / Math.max(img.width, img.height)), c = document.createElement('canvas');
                c.width = Math.round(img.width * k);
                c.height = Math.round(img.height * k);
                c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
                c.toBlob(function (blob) { ok(blob && blob.size < file.size ? blob : file); }, 'image/jpeg', 0.82);
            };
            img.src = url;
        });
    }
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (busy) { return; }
        busy = el('teSend').disabled = true;
        el('teError').textContent = '';
        small(f.photo.files[0]).then(function (photo) {
            var body = new FormData();
            if (f.note.value.trim()) { body.append('note', f.note.value.trim()); }
            if (photo) { body.append('photo', photo, photo.name || 'photo.jpg'); }
            return fetch({!! json_encode(url('employee-todos/items'), JSON_HEX_TAG) !!} + '/' + id + '/end', {
                method: 'POST', headers: { 'X-CSRF-TOKEN': {!! json_encode(csrf_token(), JSON_HEX_TAG) !!}, 'Accept': 'application/json' }, body: body
            });
        }).then(function (r) { return r.json(); }).then(function (d) {
            busy = el('teSend').disabled = false;
            if (!d.success) {
                if (d.ask_note) { el('teNoteLabel').textContent = 'What did you do?'; f.note.focus(); }
                el('teError').textContent = (d.errors ? d.errors[Object.keys(d.errors)[0]][0] : d.message) || 'Could not save.';
                return;
            }
            close();
            done(d);
        }).catch(function () { busy = el('teSend').disabled = false; el('teError').textContent = 'No connection. Try again.'; });
    });
    el('teClose').addEventListener('click', close);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { close(); } });

    return {
        open: function (todo, check, after) {
            id = todo;
            done = after;
            form.reset();
            el('teNoteLabel').textContent = check ? 'What did you do?' : 'What did you do? (optional)';
            el('teMessage').textContent = check ? 'The manager approves this to-do. Add a photo or write what you did.' : '';
            el('teError').textContent = '';
            el('teOverlay').classList.add('ho-on');
        }
    };
})();
</script>
@endonce
