{{-- Tells the system once a minute that the page is open, and if somebody used the mouse or the keyboard. --}}
@if(auth()->check() && auth()->user()->user_type === 'user')
<script>
// Tells the system once a minute that the page is open and if somebody uses it.
(function () {
    var used = Date.now();
    ['mousemove', 'keydown', 'click', 'scroll', 'touchstart'].forEach(function (ev) {
        window.addEventListener(ev, function () { used = Date.now(); }, { passive: true, capture: true });
    });
    setInterval(function () {
        if (document.hidden) { return; }
        fetch({!! json_encode(url('work/ping'), JSON_HEX_TAG) !!}, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': {!! json_encode(csrf_token(), JSON_HEX_TAG) !!}, 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ active: Date.now() - used < 60000 })
        }).catch(function () {});
    }, 60000);
})();
</script>
@endif
