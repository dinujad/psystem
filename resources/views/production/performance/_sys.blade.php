{{-- What one person does in the system now. Needs $sys (or null). --}}
@if($sys && $sys['today'])
@php $sysAgo = fn ($t) => \App\ProductionJobStage::duration(intdiv(now()->getTimestamp() - $t, 60)); @endphp
<div class="pp-sys {{ $sys['state'] }}">
    @if($sys['state'] === 'away')
    <small>Not in the system, last seen {{ date('h:i A', $sys['seen']) }}</small>
    @else
    <span>{{ $sys['page'] ?: 'In the system' }}</span>
    <small>{{ $sys['state'] === 'idle' ? 'Idle '.$sysAgo($sys['input']) : ($sys['page_since'] ? 'On this page '.$sysAgo($sys['page_since']) : 'Now') }}</small>
    @endif
    @if($sys['action'] && $sys['action_at'] && now()->getTimestamp() - $sys['action_at'] < 3600)
    <small>Last: {{ $sys['action'] }}, {{ date('h:i A', $sys['action_at']) }}</small>
    @endif
</div>
@else
<small class="pp-dim">Not in the system today</small>
@endif
