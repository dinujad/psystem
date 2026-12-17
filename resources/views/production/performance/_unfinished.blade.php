@php
    $name = fn ($user) => $user ? \App\ProductionJobAssignment::userDisplayName($user) : '';
    $choiceClass = ['continue' => 'blue', 'give' => 'green', 'blocked' => 'red', 'none' => 'amber'];
@endphp
<div class="pp-card">
    <h2>Left unfinished, waiting for a decision ({{ $leftovers['open']->count() }})</h2>
    <p class="pp-dim" style="margin-top:-6px;">Work somebody went home without finishing. Nothing is closed by the system. It goes away by itself when the person continues it or it is finished.</p>
    @forelse($leftovers['open'] as $row)
    <div class="pp-row" data-row>
        <div style="flex:1 1 320px;min-width:0;">
            <b>{{ $name($row->user) }}</b>, {{ $row->day->format('D d M') }}
            <span class="pp-pill {{ $choiceClass[$row->choice] ?? '' }}">{{ \App\WorkLeftover::CHOICES[$row->choice] ?? $row->choice }}</span>
            <div>@if($row->job_id)<a href="{{ route('production.show', $row->job_id) }}">{{ $row->work }}</a>@else{{ $row->work }}@endif
                @if($row->job && $row->job->due_date)<small class="{{ $row->job->due_date->toDateString() < now()->toDateString() ? 'pp-bad' : 'pp-dim' }}">due {{ $row->job->due_date->format('d M') }}</small>@endif</div>
            @if($row->percent !== null)<small class="pp-dim">{{ $row->percent }}% done.</small>@endif
            @if($row->reason)<small> {{ $row->reason }}</small>@endif
        </div>
        <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;">
            <select name="to" class="pp-in" aria-label="Give to">
                <option value="">Give to…</option>
                @foreach($staff as $p)
                @if($p['id'] !== (int) $row->user_id && (! $row->stage || in_array($row->stage, $p['stages'], true)))
                <option value="{{ $p['id'] }}">{{ $p['name'] }}</option>
                @endif
                @endforeach
            </select>
            <button type="button" class="pp-btn main" onclick="Work.decide({{ $row->id }}, 'reassign', this)">Give</button>
            <input type="date" name="date" class="pp-in" min="{{ now()->toDateString() }}" aria-label="New due date">
            <button type="button" class="pp-btn" onclick="Work.decide({{ $row->id }}, 'extend', this)">Move due date</button>
            <button type="button" class="pp-btn" onclick="Work.decide({{ $row->id }}, 'keep', this)">Keep with {{ $name($row->user) }}</button>
        </div>
    </div>
    @empty
    <div class="pp-empty">Nothing is waiting. Everybody finished or said what happens to their work.</div>
    @endforelse
</div>

<div class="pp-card pp-scroll">
    <h2>Decided in the last 14 days</h2>
    @if($leftovers['done']->isNotEmpty())
    <table class="pp-table">
        <thead><tr><th>Day</th><th>Employee</th><th>Work</th><th>Said</th><th>What happened</th><th>By</th></tr></thead>
        <tbody>
        @foreach($leftovers['done'] as $row)
        <tr>
            <td>{{ $row->day->format('d M') }}</td>
            <td>{{ $name($row->user) }}</td>
            <td>{{ $row->work }}</td>
            <td><span class="pp-pill {{ $choiceClass[$row->choice] ?? '' }}">{{ \App\WorkLeftover::CHOICES[$row->choice] ?? $row->choice }}</span>@if($row->reason)<br><small>{{ $row->reason }}</small>@endif</td>
            <td>{{ \App\WorkLeftover::OUTCOMES[$row->outcome] ?? '' }}{{ $row->toUser ? ': '.$name($row->toUser) : '' }}@if($row->note)<br><small>{{ $row->note }}</small>@endif</td>
            <td><small>{{ $row->handler ? $name($row->handler) : 'By itself' }}{{ $row->handled_at ? ', '.$row->handled_at->format('d M h:i A') : '' }}</small></td>
        </tr>
        @endforeach
        </tbody>
    </table>
    @else
    <div class="pp-empty">Nothing yet.</div>
    @endif
</div>
