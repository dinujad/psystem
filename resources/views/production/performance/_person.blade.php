{{-- The full report of one person. $own hides who gave each rating. --}}
@php
    $dur = fn ($m) => \App\ProductionJobStage::duration((int) $m);
    $stageNames = \App\ProductionJob::allStages();
    $open = 8; $close = 18;
    foreach ($person['days'] as $d) {
        $open = min($open, (int) date('G', $d['in']));
        $close = max($close, date('Y-m-d', $d['in']) === date('Y-m-d', $d['out']) ? (int) date('G', $d['out']) + 1 : 24);
    }
    $products = \App\Services\ProductionPerformance::byProduct($person['work']);
@endphp
<div class="pp-tiles">
    <div class="pp-tile"><b>{{ $person['rank'] ? $person['rank'].' of '.$ranked : '-' }}</b><span>Rank</span></div>
    <div class="pp-tile"><b>{{ $person['rank'] ? $person['score'] : '-' }}</b><span>Points</span></div>
    <div class="pp-tile"><b>{{ $dur($person['attended']) }}</b><span>At work, {{ $person['day_count'] }} {{ $person['day_count'] === 1 ? 'day' : 'days' }}</span></div>
    <div class="pp-tile"><b>{{ $dur($person['job']) }}</b><span>Production</span></div>
    <div class="pp-tile"><b>{{ $dur($person['todo']) }}</b><span>To-dos</span></div>
    <div class="pp-tile"><b>{{ $dur($person['system']) }}</b><span>In the system, not on a job or to-do</span></div>
    <div class="pp-tile"><b>{{ $dur($person['break']) }}</b><span>Breaks{{ ! empty($personBreaks['count']) ? ', '.$personBreaks['count'].' times' : '' }}</span></div>
    <div class="pp-tile"><b>{{ $dur($person['free']) }}</b><span>Free, {{ $person['attended'] ? 100 - $person['busy'] : 0 }}% of the time</span></div>
    <div class="pp-tile"><b>{{ $person['jobs_done'] }}</b><span>Jobs finished</span></div>
    <div class="pp-tile"><b>{{ $person['todos_done'] }}</b><span>To-dos finished{{ $person['overdue'] ? ', '.$person['overdue'].' overdue' : '' }}</span></div>
</div>
<div class="pp-tiles">
    <div class="pp-tile"><span>Rated by people</span><div>@include('production.performance._stars', ['value' => $person['people'], 'count' => $person['people_count']])</div></div>
    <div class="pp-tile"><span>Speed, by the system</span><div>@include('production.performance._stars', ['value' => $person['speed'], 'count' => $person['speed_count']])</div></div>
    <div class="pp-tile"><span>Sent back, own mistake</span><div>{{ $person['faults'] }}@if($person['loss'] > 0) <small>loss Rs. {{ number_format($person['loss'], 2) }}</small>@endif</div></div>
    <div class="pp-tile"><span>Went home with work not finished</span><div>{{ $person['left'] ?? 0 }}@if(! empty($person['left_silent'])) <small class="pp-bad">{{ $person['left_silent'] }} without saying</small>@endif</div></div>
</div>

<div class="pp-card">
    <h2>Day by day</h2>
    @if($person['days'])
    <div class="pp-scroll">
    <table class="pp-table">
        <thead><tr><th>Day</th><th style="min-width:260px;width:45%;">{{ $open % 12 ?: 12 }} {{ $open < 12 ? 'AM' : 'PM' }} to {{ $close % 12 ?: 12 }} {{ $close % 24 < 12 ? 'AM' : 'PM' }}</th><th>In</th><th>Out</th><th class="num">Production</th><th class="num">To-do</th><th class="num">System</th><th class="num">Break</th><th class="num">Free</th></tr></thead>
        <tbody>
        @foreach($person['days'] as $date => $d)
            <tr>
                <td style="white-space:nowrap;">{{ date('D, d M', strtotime($date)) }}</td>
                <td>@include('production.performance._strip', ['day' => $d, 'date' => $date])</td>
                <td style="white-space:nowrap;">{{ date('h:i A', $d['in']) }}</td>
                <td style="white-space:nowrap;">{{ now()->getTimestamp() - $d['out'] < 90 ? 'Still here' : date('h:i A', $d['out']) }}</td>
                <td class="num">{{ $dur($d['job'] / 60) }}</td>
                <td class="num">{{ $dur($d['todo'] / 60) }}</td>
                <td class="num">{{ $dur($d['system'] / 60) }}</td>
                <td class="num">{{ $dur($d['break'] / 60) }}</td>
                <td class="num">{{ $dur($d['free'] / 60) }}@if(empty($own))<br><a href="{{ route('production.performance', ['tab' => 'times', 'user' => $person['id'], 'date' => $date]) }}"><small>Correct</small></a> <a href="{{ route('production.performance', ['tab' => 'system', 'user' => $person['id'], 'date' => $date]) }}"><small>What was done</small></a>@endif</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    </div>
    <div class="pp-legend"><span><i class="pp-job"></i>Production</span><span><i class="pp-todo"></i>To-do</span><span><i class="pp-system"></i>In the system</span><span><i class="pp-break"></i>Break</span><span><i class="pp-free"></i>Free</span></div>
    @else
    <div class="pp-empty">No attendance or work in this period.</div>
    @endif
</div>

@if(! empty($personBreaks['list']))
<div class="pp-card">
    <h2>Breaks</h2>
    <div class="pp-scroll">@include('production.performance._break_list', ['list' => $personBreaks['list']])</div>
</div>
@endif

<div class="pp-card">
    <h2>Production work</h2>
    @if($person['work'])
    <div class="pp-scroll">
    <table class="pp-table">
        <thead><tr><th>Job</th><th>Product</th><th>Section</th><th class="num">Own time</th><th class="num">Job time</th><th class="num">Usual time</th><th>Speed</th><th>Status</th></tr></thead>
        <tbody>
        @foreach($person['work'] as $w)
            <tr>
                <td><a href="{{ route('production.show', $w['job_id']) }}"><b>{{ $w['number'] }}</b></a> {{ $w['title'] }}<br><small>{{ $w['customer'] }}, {{ date('d M', $w['at']) }}</small></td>
                <td>{{ $w['product'] }}</td>
                <td>{{ $w['stage'] }}@if($w['together'])<br><small>with {{ $w['together'] }} more</small>@endif</td>
                <td class="num">{{ $dur($w['minutes']) }}</td>
                <td class="num">{{ $w['speed'] ? $dur($w['speed']['minutes']) : '' }}</td>
                <td class="num">{{ $w['speed'] && $w['speed']['usual'] ? $dur($w['speed']['usual']) : '' }}</td>
                <td>@if($w['speed'] && $w['speed']['stars'])@include('production.performance._stars', ['value' => $w['speed']['stars'], 'count' => null])<br>@endif<small>{{ $w['speed']['basis'] ?? ($w['rework'] ? 'Done again, not rated' : '') }}</small></td>
                <td>{{ $w['state'] }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    </div>
    @else
    <div class="pp-empty">No production work in this period.</div>
    @endif
</div>

<div class="pp-card">
    <h2>To-dos</h2>
    @if($person['todos'])
    <div class="pp-scroll">
    <table class="pp-table">
        <thead><tr><th>Day</th><th>To-do</th><th class="num">Time allowed</th><th class="num">Time taken</th><th>Speed</th><th>Status</th></tr></thead>
        <tbody>
        @foreach($person['todos'] as $t)
            <tr>
                <td style="white-space:nowrap;">{{ date('D, d M', strtotime($t['date'])) }}</td>
                <td>{{ $t['title'] }}@if($t['category'])<br><small>{{ $t['category'] }}</small>@endif @if($t['note'])<br><small>Done: {{ $t['note'] }}</small>@endif @if($t['proof'])<br><a href="{{ $t['proof'] }}" target="_blank"><small>See the photo</small></a>@endif</td>
                <td class="num">{{ $dur($t['planned']) }}</td>
                <td class="num">{{ $t['actual'] === null ? '' : $dur($t['actual']) }}</td>
                <td>@include('production.performance._stars', ['value' => $t['stars'], 'count' => null])</td>
                <td><span class="{{ $t['state'] === 'Overdue' ? 'pp-bad' : '' }}">{{ $t['state'] }}</span></td>
            </tr>
        @endforeach
        </tbody>
    </table>
    </div>
    @else
    <div class="pp-empty">No to-dos in this period.</div>
    @endif
</div>

<div class="pp-top">
    <div class="pp-card" style="margin:0;">
        <h2>Ratings and comments</h2>
        @forelse($person['ratings'] as $r)
        <div style="padding:8px 0;border-top:1px solid #f0f1f3;">
            @include('production.performance._stars', ['value' => $r->rating, 'count' => null])
            <small>{{ $r->is_final ? 'Final rating' : 'By '.($stageNames[$r->rater_stage] ?? 'the next section') }}, {{ $stageNames[$r->rated_stage] ?? '' }} work on <a href="{{ route('production.show', $r->job_id) }}">{{ $r->job ? $r->job->job_number : 'a job' }}</a>{{ empty($own) && $r->ratedBy ? ', '.\App\ProductionJobAssignment::userDisplayName($r->ratedBy) : '' }}</small>
            @if($r->comment)<div>{{ $r->comment }}</div>@endif
        </div>
        @empty
        <div class="pp-dim">No ratings in this period.</div>
        @endforelse
        @foreach($person['left_reasons'] ?? [] as $reason)
        <div style="padding:8px 0;border-top:1px solid #f0f1f3;"><span class="pp-dim">Left unfinished</span><div>{{ $reason }}</div></div>
        @endforeach
        @foreach($person['reworks'] as $r)
        <div style="padding:8px 0;border-top:1px solid #f0f1f3;"><span class="pp-bad">Sent back</span> <small>@if($r->job)<a href="{{ route('production.show', $r->job_id) }}">{{ $r->job->job_number }}</a>@endif {{ $r->created_at->format('d M') }}</small><div>{{ $r->reason }}</div></div>
        @endforeach
    </div>
    <div class="pp-card" style="margin:0;">
        <h2>Speed by product</h2>
        @forelse($products as $p)
        <div style="padding:8px 0;border-top:1px solid #f0f1f3;">{{ ucfirst($p['product']) }} <small class="pp-dim">{{ $p['stage'] }}</small><br>@include('production.performance._stars', ['value' => $p['stars'], 'count' => null]) <small class="pp-dim">{{ $p['jobs'] }} {{ $p['jobs'] === 1 ? 'job' : 'jobs' }}, {{ $dur($p['minutes']) }} taken, {{ $dur($p['usual']) }} usual</small></div>
        @empty
        <div class="pp-dim">Shows after jobs with a usual time are finished. The system needs {{ \App\Services\ProductionPerformance::MIN_HISTORY }} earlier jobs of the same product.</div>
        @endforelse
    </div>
</div>
