{{-- The single breaks of one person. Needs $list. --}}
<table class="pp-table">
    <thead><tr><th>Day</th><th>Break</th><th>From</th><th>To</th><th class="num">Time</th></tr></thead>
    <tbody>
    @foreach(array_reverse($list) as $b)
        <tr>
            <td style="white-space:nowrap;">{{ date('D, d M', $b['start']) }}</td>
            <td>{{ $b['kind'] }}</td>
            <td style="white-space:nowrap;">{{ date('h:i A', $b['start']) }}</td>
            <td style="white-space:nowrap;">{{ $b['end'] ? date('h:i A', $b['end']) : 'On break now' }}@if($b['auto'])<br><small>Not ended by the employee</small>@endif</td>
            <td class="num">{{ \App\ProductionJobStage::duration($b['minutes']) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
