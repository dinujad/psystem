@php
    $kindNames = ['free' => 'Free too long', 'idle' => 'Idle in the system', 'slow' => 'Taking longer than usual', 'deadline' => 'Due date at risk', 'urgent' => 'Urgent job',
        'help' => 'Help not answered', 'service' => 'Machine service', 'down' => 'Machine down', 'quiet' => 'Timer on, nobody there', 'watch' => 'Looks wrong'];
    $on = fn ($v) => (int) $v > 0 ? $v : 'off';
@endphp
<div class="pp-card" @if($helpOpen->isNotEmpty()) style="border-color:#b91c1c;" @endif>
    <h2>Asking for help now ({{ $helpOpen->count() }})</h2>
    @if($helpOpen->isNotEmpty())
    @include('production.performance._help_rows', ['rows' => $helpOpen])
    @else
    <div class="pp-dim">Nobody is waiting. Staff ask from <b>Help</b> next to the break button. Their timers stop until it is answered.</div>
    @endif
</div>
<div class="pp-card">
    <h2>Alerts are sent to the managers when</h2>
    <ul style="margin:0;padding-left:18px;line-height:1.9;">
        <li>Somebody is free for <b>{{ $on($settings['alert_free']) }}</b> minutes, or idle in the system for <b>{{ $on($settings['alert_idle']) }}</b> minutes</li>
        <li>Section work takes <b>{{ $on($settings['alert_over']) }}%</b> longer than usual</li>
        <li>A job will probably miss the due date: <b>{{ $settings['alert_deadline'] ? 'on' : 'off' }}</b>. An urgent job has nobody on it for an hour: <b>{{ $settings['alert_urgent'] ? 'on' : 'off' }}</b></li>
        <li>Help is not answered in <b>{{ $on($settings['alert_help']) }}</b> minutes</li>
        <li>A timer runs after the shift with nothing done in the system for <b>{{ $on($settings['alert_quiet']) }}</b> minutes (nothing is stopped, it may be OT)</li>
        <li>Somebody goes home with work not finished: <b>{{ $settings['alert_unfinished'] ? 'on' : 'off' }}</b>. Deletes, refunds, stock adjustments: <b>{{ $settings['alert_sensitive'] ? 'on' : 'off' }}</b></li>
        <li>Machines due for service or down for more than a day, and things that look wrong (night work, two computers, many discounts or deletes)</li>
    </ul>
    <p style="margin:10px 0 0;"><a href="{{ route('production.manager', ['tab' => 'settings']) }}">Change in Production Manager → Settings</a></p>
</div>
<div class="pp-card pp-scroll">
    <h2>Sent in the last 14 days</h2>
    <table class="pp-table">
        <thead><tr><th>When</th><th>Alert</th><th>Message</th></tr></thead>
        <tbody>
        @forelse($alerts as $a)
        <tr><td style="white-space:nowrap;">{{ date('d M, h:i A', strtotime($a->sent_at)) }}</td><td><span class="pp-pill">{{ $kindNames[$a->kind] ?? $a->kind }}</span></td><td style="white-space:pre-line;">{{ str_replace('*', '', $a->text) }}</td></tr>
        @empty
        <tr><td colspan="3" class="pp-empty">No alerts sent yet.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
