{{-- One employee's month in a few lines. $working, $uid (null = no "Why?" link). --}}
@php
    $c = $working['count'];
    $bits = array_filter([
        $c['worked'] + $c['worked_off'] > 0 ? 'worked '.($c['worked'] + $c['worked_off']) : null,
        $c['leave'] > 0 ? 'leave '.$c['leave'] : null,
        $c['sunday'] + $c['holiday'] + $c['weekly_off'] > 0 ? 'Sundays and holidays off '.($c['sunday'] + $c['holiday'] + $c['weekly_off']) : null,
        $c['absent'] > 0 ? 'absent '.$c['absent'] : null,
        $c['not_joined'] > 0 ? 'before joining '.$c['not_joined'] : null,
        $c['no_pay'] > 0 ? 'first days without pay '.$c['no_pay'] : null,
        $c['pending'] > 0 ? 'not reached yet '.$c['pending'] : null,
    ]);
@endphp
<b>Paid days:</b> {{ $working['paid_days'] }} of {{ $working['total_days'] }}
@if($working['unpaid_days'] > 0)
    <span class="label label-danger">{{ $working['unpaid_days'] }} without pay</span>
@endif
<br><small class="text-muted">{{ ucfirst(implode(' · ', $bits)) }}</small>
@if($uid !== null)
    <br><a href="#" class="pay-why small" data-uid="{{ $uid }}" data-show="all"><i class="fa fa-question-circle"></i> Why? See every day</a>
@endif
@if($working['salary'] <= 0)
    <br><span class="text-danger small">No salary is set for this employee (HRM → Salary settings).</span>
@endif
@if(!empty($working['nothing_marked']))
    <br><span class="text-danger small">No attendance is marked this month, so no days are paid. Mark it in HRM → Attendance sheet, or choose "Full salary" in Salary settings.</span>
@endif
@if($working['open_days'] > 0)
    <br><span class="text-danger small">{{ $working['open_days'] }} day(s) have no out time, so OT and late / early leave are not counted for them.</span>
@endif
@if($c['pending'] > 0 && $working['paid_days'] > 0 && $working['pay_period'] === 'month')
    <br><span class="text-warning small">{{ $c['pending'] }} day(s) of this month are not over yet and are counted as worked.</span>
@endif
