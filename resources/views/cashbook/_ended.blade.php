<div class="dlv-card">
    <table class="dlv-facts">
        <tr><td>Started</td><td>{{ $people[$day->opened_by] ?? 'Unknown' }}, {{ $time($day->opened_at) }}</td></tr>
        @if($day->opening_note)
            <tr><td>Note at start</td><td>{{ $day->opening_note }}</td></tr>
        @endif
        <tr><td>Ended</td><td>{{ $people[$day->closed_by] ?? 'Unknown' }}, {{ $time($day->closed_at) }}</td></tr>
        @if($day->closing_note)
            <tr><td>Note at end</td><td>{{ $day->closing_note }}</td></tr>
        @endif
        @foreach($history as $event)
            <tr>
                <td>Reopened</td>
                <td>{{ $people[$event['by']] ?? 'Unknown' }}, {{ $time($event['at']) }}: {{ $event['reason'] }}</td>
            </tr>
        @endforeach
    </table>
    <div class="cb-sign">
        <span>Prepared by</span>
        <span>Checked by</span>
    </div>
</div>

@if($canReopen && $isLatest)
    <details class="dlv-card no-print">
        <summary style="cursor:pointer;font-weight:800;">Reopen this day</summary>
        <form method="POST" action="{{ route('cashbook.day.reopen', $day->id) }}" style="margin-top:14px;">
            @csrf
            <label class="dlv-field">Why? This stays on the report.
                <input type="text" name="reason" maxlength="190" required>
            </label>
            <button type="submit" class="dlv-btn" style="margin-top:14px;">Reopen</button>
        </form>
    </details>
@endif
