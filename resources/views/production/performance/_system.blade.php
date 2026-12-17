{{-- System use: who uses it how much, and what one person did on one day. --}}
@php $dur = fn ($m) => $m ? \App\ProductionJobStage::duration((int) $m) : '-'; @endphp
@include('production.performance._period', ['keep' => ['tab' => 'system']])
<div class="pp-card">
    <h2>Use of the system</h2>
    <div class="pp-scroll">
    <table class="pp-table pp-sortable">
        <thead><tr>
            @foreach(['Employee', 'Now', 'Time in use', 'Pages opened', 'Things saved', 'First', 'Last', 'Used most'] as $i => $head)
            <th class="{{ in_array($i, [2, 3, 4]) ? 'num' : '' }}" aria-sort="{{ $i === 2 ? 'descending' : 'none' }}"><button type="button" class="pp-sort">{{ $head }}</button></th>
            @endforeach
        </tr></thead>
        <tbody>
        @foreach($usage as $id => $u)
            <tr>
                <td data-v="{{ $u['name'] }}"><a href="{{ route('production.performance', ['tab' => 'system', 'user' => $id, 'date' => $timeDate]) }}"><b>{{ $u['name'] }}</b></a><br><small>{{ $u['sections'] ?: 'Office' }}</small></td>
                <td data-v="{{ ['active' => 0, 'idle' => 1, 'away' => 2][$u['now']['state'] ?? 'away'] ?? 3 }}" style="min-width:180px;">@include('production.performance._sys', ['sys' => $u['now']])</td>
                <td class="num" data-v="{{ $u['minutes'] }}" style="font-weight:700;">{{ $dur($u['minutes']) }}</td>
                <td class="num" data-v="{{ $u['pages'] }}">{{ $u['pages'] }}</td>
                <td class="num" data-v="{{ $u['actions'] }}">{{ $u['actions'] }}</td>
                <td data-v="{{ $u['first'] ?: 0 }}" style="white-space:nowrap;">{{ $u['first'] ? date('d M, h:i A', $u['first']) : '-' }}</td>
                <td data-v="{{ $u['last'] ?: 0 }}" style="white-space:nowrap;">{{ $u['last'] ? date('d M, h:i A', $u['last']) : '-' }}</td>
                <td data-v="{{ implode(', ', array_keys($u['areas'])) }}"><small>{{ implode(', ', array_keys($u['areas'])) }}</small></td>
            </tr>
        @endforeach
        </tbody>
    </table>
    </div>
    <p class="pp-dim" style="margin:10px 0 0;">Time in use counts only the minutes with mouse, keyboard or a click. A page left open with nobody at it does not count. Press a heading to sort.</p>
</div>

<div class="pp-card">
    <form class="pp-filter" method="get" style="margin-bottom:10px;">
        <input type="hidden" name="tab" value="system">
        <label>Employee<select name="user" onchange="this.form.submit()">
            @foreach($staff as $p)
            <option value="{{ $p['id'] }}" @selected($timeUser === $p['id'])>{{ $p['name'] }}</option>
            @endforeach
        </select></label>
        <label>Day<input type="date" name="date" value="{{ $timeDate }}" max="{{ now()->toDateString() }}" onchange="this.form.submit()"></label>
    </form>
    <h2>What {{ $staff->get($timeUser)['name'] ?? '' }} did on {{ date('D, d M Y', strtotime($timeDate)) }}</h2>
    @if($timeline)
    <div class="pp-scroll" style="max-height:620px;overflow-y:auto;">
    <table class="pp-table">
        <thead><tr><th>Time</th><th>What</th></tr></thead>
        <tbody>
        @foreach($timeline as $t)
            <tr>
                <td style="white-space:nowrap;width:110px;">{{ date('h:i:s A', $t['at']) }}</td>
                <td>@if($t['kind'] === 'action')<b>{{ $t['label'] }}</b>@else Opened <a href="{{ $t['url'] }}" target="_blank" rel="noopener">{{ $t['label'] }}</a>@endif</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    </div>
    @else
    <div class="pp-empty">Nothing on this day.</div>
    @endif
</div>
