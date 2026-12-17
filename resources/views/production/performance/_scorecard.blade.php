@php $dur = fn ($m) => \App\ProductionJobStage::duration((int) $m); @endphp
@include('production.performance._period', ['keep' => ['tab' => 'scorecard']])
<div class="pp-cards">
@forelse($cards as $c)
    <div class="pp-card" style="margin:0;break-inside:avoid;">
        <div style="display:flex;gap:12px;align-items:center;margin-bottom:12px;">
            <span class="pp-grade {{ $c['grade'] }}">{{ $c['grade'] }}</span>
            <div style="flex:1;min-width:0;"><b style="font-size:16px;">{{ $c['name'] }}</b><br><small class="pp-dim">{{ $c['sections'] ?: 'Office' }}</small></div>
            <div style="text-align:right;"><b style="font-size:20px;">{{ $c['score'] }}</b><br><small class="pp-dim">{{ $c['rank'] ? 'Place '.$c['rank'] : 'points' }}</small></div>
        </div>
        <div class="pp-kv">
            <span>Work done (production and to-dos)</span><b>{{ $dur($c['worked']) }}</b>
            <span>In the system</span><b>{{ $dur($c['system']) }}</b>
            <span>Free</span><b>{{ $dur($c['free']) }}</b>
            <span>Jobs / to-dos finished</span><b>{{ $c['jobs_done'] }} / {{ $c['todos_done'] }}</b>
            <span>Speed (by the system)</span><b>{{ $c['speed'] !== null ? number_format($c['speed'], 1).' ★' : '-' }}</b>
            <span>Rated by people</span><b>{{ $c['people'] !== null ? number_format($c['people'], 1).' ★' : '-' }}</b>
            <span>Days at work</span><b>{{ $c['came'] }}</b>
            <span>On time</span><b class="{{ $c['on_time'] !== null && $c['on_time'] < 80 ? 'pp-bad' : '' }}">{{ $c['on_time'] !== null ? $c['on_time'].'%' : '-' }}{{ $c['late_days'] ? ', '.$c['late_days'].' late' : '' }}</b>
            <span>OT</span><b>{{ $dur($c['ot']) }}</b>
            <span>Mistakes sent back</span><b class="{{ $c['faults'] ? 'pp-bad' : '' }}">{{ $c['faults'] }}{{ $c['loss'] > 0 ? ', Rs. '.number_format($c['loss'], 2) : '' }}</b>
            <span>Overdue to-dos</span><b class="{{ $c['overdue'] ? 'pp-bad' : '' }}">{{ $c['overdue'] }}</b>
            <span>Left work without saying</span><b class="{{ $c['left_silent'] ? 'pp-bad' : '' }}">{{ $c['left_silent'] }}</b>
            <span>Discounts given / deletes</span><b>{{ $c['discounts'] }} / {{ $c['deletes'] }}</b>
        </div>
        <div style="margin-top:12px;padding-top:10px;border-top:1px solid #f0f1f3;"><small class="pp-dim">Guide for bonus:</small> <b>{{ $c['bonus'] }}</b></div>
    </div>
@empty
    <div class="pp-card pp-empty">Nobody worked in this period.</div>
@endforelse
</div>
<p class="pp-dim" style="margin-top:12px;">Grade from the score: A 80 and more, B 60 to 79, C 40 to 59, D below 40. The score is the same as in Ranking. The bonus guide is only a suggestion. Press Print for a paper copy of every card.</p>
