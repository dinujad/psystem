@php
    $typeBadge = ['half_morning' => 'label-danger', 'half_afternoon' => 'label-danger', 'full' => 'label-warning'];
@endphp
<div class="table-responsive">
    <table class="table table-bordered table-striped" id="deduction_board_table" style="width:100%;">
        <thead>
            <tr>
                <th>Name</th>
                <th>Daily rate</th>
                <th>Half days<br><small class="text-muted">(Salary settings amount, or 50% of daily rate)</small></th>
                <th>Late / early leave<br><small class="text-muted">(minutes × hourly rate)</small></th>
                <th>Total deduction</th>
            </tr>
        </thead>
        <tbody>
            @forelse($board['rows'] as $row)
                <tr>
                    <td>
                        <strong>{{ $row['name'] }}</strong>
                        <button type="button" class="btn btn-xs btn-default ded-day-toggle" data-target="#ded_days_{{ $row['user_id'] }}" style="margin-left:6px;">
                            Details
                        </button>
                    </td>
                    <td>
                        @if($row['daily_rate'] > 0)
                            {{ $row['daily_rate_label'] }}
                        @else
                            <span class="text-danger">No salary set</span>
                        @endif
                    </td>
                    <td>
                        {{ $row['half_days'] }} day{{ $row['half_days'] == 1 ? '' : 's' }}
                        <div class="small">{{ $row['half_day_amount_label'] }}</div>
                    </td>
                    <td>
                        {{ $row['short_hours'] }} h
                        <span class="text-muted">({{ $row['short_days'] }} day{{ $row['short_days'] == 1 ? '' : 's' }})</span>
                        <div class="small">{{ $row['short_amount_label'] }}</div>
                    </td>
                    <td><strong>{{ $row['amount_label'] }}</strong></td>
                </tr>
                <tr id="ded_days_{{ $row['user_id'] }}" class="ded-day-detail" style="display:none;background:#fafafa;">
                    <td colspan="5" style="padding:12px;">
                        <table class="table table-condensed" style="margin:0;">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Shift</th>
                                    <th>Half-day mark</th>
                                    <th>In</th>
                                    <th>Out</th>
                                    <th>Day</th>
                                    <th>Late</th>
                                    <th>Early leave</th>
                                    <th class="text-right">Half day</th>
                                    <th class="text-right">Short time</th>
                                    <th class="text-right">Day total</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($row['days'] as $day)
                                    <tr>
                                        <td>{{ \Carbon\Carbon::parse($day['date'])->format('D, d M Y') }}</td>
                                        <td>{{ $day['shift'] }}<div class="small text-muted">{{ $day['shift_time'] }}</div></td>
                                        <td>{{ $day['half_day_mark'] ?: '—' }}</td>
                                        <td>{{ $day['clock_in'] }}</td>
                                        <td>{{ $day['clock_out'] }}</td>
                                        <td><span class="label {{ $typeBadge[$day['type']] ?? 'label-default' }}">{{ $day['type_label'] }}</span></td>
                                        <td>{{ $day['late_minutes'] > 0 ? $day['late_minutes'].' min' : '—' }}</td>
                                        <td>{{ $day['early_minutes'] > 0 ? $day['early_minutes'].' min' : '—' }}</td>
                                        <td class="text-right">@format_currency($day['half_amount'])</td>
                                        <td class="text-right">@format_currency($day['short_amount'])</td>
                                        <td class="text-right"><strong>@format_currency($day['amount'])</strong></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="5" class="text-center text-muted">No half days or late / early leave deductions in this date range.</td>
                </tr>
            @endforelse
        </tbody>
        @if(!empty($board['rows']))
            <tfoot>
                <tr style="background:#f3f4f6;font-weight:700;">
                    <td colspan="2">Total (all staff)</td>
                    <td>{{ $board['totals']['half_days'] }} days<div class="small">{{ $board['totals']['half_day_amount_label'] }}</div></td>
                    <td>{{ $board['totals']['short_hours'] }} h<div class="small">{{ $board['totals']['short_amount_label'] }}</div></td>
                    <td>{{ $board['totals']['amount_label'] }}</td>
                </tr>
            </tfoot>
        @endif
    </table>
</div>
<p class="text-muted" style="margin-top:8px;font-size:12px;">
    Period: {{ \Carbon\Carbon::parse($start)->format('d M Y') }} — {{ \Carbon\Carbon::parse($end)->format('d M Y') }}.
    <b>Half day</b>: left before the shift's half-day mark, or arrived at/after it → the half-day amount in Salary settings, or 50% of the daily rate.
    <b>Late / early leave</b> (when a rate is set, or the shift has it switched on): minutes missed in the part of the shift that should have been worked,
    beyond the grace minutes, × the rate in Salary settings, or the hourly rate. Daily rate = monthly salary ÷ {{ $board['days_per_month'] ?: 'the days in that month' }} (HRM → Settings → Payroll);
    hourly rate = daily rate ÷ shift hours. Holidays, Sundays off and approved leave days are never deducted.
    Amounts come from HRM → Salary settings first, then from the shift (HRM → Attendance → Shifts → Edit). These amounts are added as deductions when payroll is created.
</p>
