@include('production.performance._data')
@php $dur = fn ($m) => \App\ProductionJobStage::duration((int) $m); $byState = fn ($s) => array_filter($team['rows'], fn ($r) => $r['state'] === $s); @endphp
<div class="pp-card" style="margin:0;border-radius:14px;">
    <div style="display:flex;flex-wrap:wrap;gap:10px;justify-content:space-between;align-items:center;margin-bottom:12px;">
        <div style="font-size:14px;font-weight:800;color:#1e1b4b;"><i class="fas fa-users" style="color:#1d4ed8;"></i> Team now</div>
        <a class="pp-btn" href="{{ route('production.performance') }}">Production Performance</a>
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:12px;">
        <span class="pp-state working">On work {{ $team['count']['working'] }}</span>
        <span class="pp-state free">Free {{ $team['count']['free'] }}</span>
        <span class="pp-state system">In the system {{ $team['count']['system'] }}</span>
        <span class="pp-state break">On break {{ $team['count']['break'] }}</span>
        <span class="pp-state">Not here {{ $team['count']['left'] + $team['count']['leave'] + $team['count']['out'] }}</span>
    </div>
    @php $homeReady = array_sum(array_map(fn ($s) => count($s['ready']), $team['sections'])); @endphp
    @php $homeGive = $team['handovers']->count(); @endphp
    @if($homeReady || $homeGive || $team['checks'])
    <p style="margin:0 0 12px;"><a href="{{ route('production.performance') }}" style="font-weight:700;">{{ implode(', ', array_filter([$homeReady ? $homeReady.' finished '.($homeReady === 1 ? 'job' : 'jobs').' not moved on' : '', $team['checks'] ? count($team['checks']).' to-do to check' : '', $homeGive ? $homeGive.' '.($homeGive === 1 ? 'request' : 'requests').' to give work to somebody else' : ''])) }}</a></p>
    @endif
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(270px,1fr));gap:18px;">
        <div>
            <b>Free</b>
            @forelse($byState('free') as $r)
            <div style="display:flex;justify-content:space-between;gap:10px;align-items:center;padding:8px 0;border-top:1px solid #f0f1f3;">
                <span>{{ $r['name'] }}<br><small class="pp-dim">{{ $r['sections'] ?: 'Office' }}, free {{ $dur($r['minutes']) }}</small></span>
                <button type="button" class="pp-btn main" onclick="Assign.open({{ $r['id'] }})">Assign work</button>
            </div>
            @empty
            <div class="pp-dim" style="padding:8px 0;">Nobody is free.</div>
            @endforelse
            @if($byState('break'))
            <b style="display:block;margin-top:12px;">On break</b>
            @foreach($byState('break') as $r)
            <div style="padding:8px 0;border-top:1px solid #f0f1f3;">{{ $r['name'] }} <small class="pp-dim">{{ $r['doing'][0]['label'] }}, {{ $dur($r['minutes']) }}</small></div>
            @endforeach
            @endif
        </div>
        <div>
            @if($byState('system'))
            <b style="display:block;">In the system</b>
            @foreach($byState('system') as $r)
            <div style="padding:8px 0;border-top:1px solid #f0f1f3;">{{ $r['name'] }} <small class="pp-dim">{{ $r['system']['page'] }}</small></div>
            @endforeach
            <b style="display:block;margin-top:12px;">On work</b>
            @else
            <b>On work</b>
            @endif
            @forelse(array_slice($byState('working'), 0, 8) as $r)
            <div style="padding:8px 0;border-top:1px solid #f0f1f3;">{{ $r['name'] }} <small class="pp-dim">{{ $dur($r['minutes']) }}</small><br><small class="pp-dim">{{ implode(', ', array_column($r['doing'], 'label')) }}</small></div>
            @empty
            <div class="pp-dim" style="padding:8px 0;">Nobody has started a job or a to-do.</div>
            @endforelse
            @if(count($byState('working')) > 8)<small class="pp-dim">and {{ count($byState('working')) - 8 }} more</small>@endif
        </div>
    </div>
</div>
