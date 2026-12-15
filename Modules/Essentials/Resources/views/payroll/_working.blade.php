{{-- Day-by-day reasons behind a salary. $working from EssentialsUtil::salaryWorking(), $uid. --}}
@php
    $tone = ['worked' => 'label-success', 'worked_off' => 'label-primary', 'leave' => 'label-info', 'sunday' => 'label-default',
        'holiday' => 'label-default', 'weekly_off' => 'label-default', 'pending' => 'label-warning', 'absent' => 'label-danger',
        'not_joined' => 'label-danger', 'no_pay' => 'label-danger'];
    $filters = array_filter([
        'all' => 'Every day',
        'unpaid' => $working['unpaid_days'] > 0 ? 'Without pay ('.$working['unpaid_days'].')' : null,
        'normal' => $working['ot']['normal']['amount'] > 0 ? 'Normal day OT' : null,
        'sunday' => $working['ot']['sunday']['amount'] > 0 ? 'Sunday work' : null,
        'holiday' => $working['ot']['holiday']['amount'] > 0 ? 'Holiday work' : null,
        'half' => $working['cuts']['half_amount'] > 0 ? 'Half days' : null,
        'short' => $working['cuts']['short_amount'] > 0 ? 'Late / early leave' : null,
    ]);
@endphp
<div class="pay-work" id="pay_work_box_{{ $uid }}">
    <div style="margin-bottom:8px;">
        @foreach($filters as $key => $label)
            <button type="button" class="btn btn-xs {{ $key === 'all' ? 'btn-primary' : 'btn-default' }} pay-work-filter" data-show="{{ $key }}">{{ $label }}</button>
        @endforeach
    </div>
    <div class="table-responsive">
        <table class="table table-condensed table-bordered" style="background:#fff;margin:0;">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Day</th>
                    <th>In</th>
                    <th>Out</th>
                    <th>Paid day</th>
                    <th class="text-right">OT / Sunday / holiday pay</th>
                    <th class="text-right">Half day</th>
                    <th class="text-right">Late / early leave</th>
                </tr>
            </thead>
            <tbody>
                @foreach($working['days'] as $day)
                    @php
                        $tags = array_filter([
                            $day['paid'] ? null : 'unpaid',
                            $day['ot_amount'] > 0 ? $day['ot_type'] : null,
                            $day['half'] > 0 ? 'half' : null,
                            $day['short'] > 0 ? 'short' : null,
                        ]);
                        $missed = array_filter([
                            $day['late_minutes'] > 0 ? $day['late_minutes'].' min late' : null,
                            $day['early_minutes'] > 0 ? 'left '.$day['early_minutes'].' min early' : null,
                        ]);
                    @endphp
                    <tr class="pay-work-day" data-tags="{{ implode(' ', $tags) }}">
                        <td style="white-space:nowrap;">{{ date('D, d M', strtotime($day['date'])) }}</td>
                        <td><span class="label {{ $tone[$day['status']] ?? 'label-default' }}" style="white-space:normal;display:inline-block;">{{ $day['reason'] }}</span></td>
                        <td>{{ $day['in'] }}</td>
                        <td>{{ $day['out'] }}</td>
                        <td>{{ $day['paid'] ? 'Yes' : 'No' }}</td>
                        <td class="text-right">
                            @if($day['ot_amount'] > 0)
                                @format_currency($day['ot_amount'])
                                <br><small class="text-muted">{{ number_format($day['ot_hours'], 2) }} h × @format_currency($day['ot_rate'])</small>
                            @endif
                        </td>
                        <td class="text-right">
                            @if($day['half'] > 0)
                                − @format_currency($day['half'])
                                <br><small class="text-muted">{{ $day['half_label'] }}</small>
                            @endif
                        </td>
                        <td class="text-right">
                            @if($day['short'] > 0)
                                − @format_currency($day['short'])
                            @endif
                            @if(!empty($missed))
                                <br><small class="text-muted">{{ implode(', ', $missed) }}</small>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
