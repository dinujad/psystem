@php
    $dayBadge = ['normal' => 'label-default', 'sunday' => 'label-warning', 'holiday' => 'label-danger'];
@endphp
<div class="table-responsive">
    <table class="table table-bordered table-striped" id="ot_board_table" style="width:100%;">
        <thead>
            <tr>
                <th>Name</th>
                <th>Normal day OT<br><small class="text-muted">(before shift start + after shift end)</small></th>
                <th>Sunday OT<br><small class="text-muted">(all hours worked)</small></th>
                <th>Holiday OT<br><small class="text-muted">(all hours worked)</small></th>
                <th>Total OT</th>
                <th>OT amount</th>
            </tr>
        </thead>
        <tbody>
            @forelse($board['rows'] as $row)
                <tr>
                    <td>
                        <strong>{{ $row['name'] }}</strong>
                        <button type="button" class="btn btn-xs btn-default ot-day-toggle" data-target="#ot_days_{{ $row['user_id'] }}" style="margin-left:6px;">
                            Details
                        </button>
                    </td>
                    <td>
                        {{ $row['normal_hours'] }} h
                        <span class="text-muted">({{ $row['normal_days'] }} day{{ $row['normal_days'] == 1 ? '' : 's' }})</span>
                        <div class="small text-muted">Early {{ $row['early_hours'] }} h · After {{ $row['after_hours'] }} h</div>
                        <div class="small">{{ $row['normal_amount_label'] }}</div>
                    </td>
                    <td>
                        {{ $row['sunday_hours'] }} h
                        <span class="text-muted">({{ $row['sunday_days'] }} day{{ $row['sunday_days'] == 1 ? '' : 's' }})</span>
                        <div class="small">{{ $row['sunday_amount_label'] }}</div>
                    </td>
                    <td>
                        {{ $row['holiday_hours'] }} h
                        <span class="text-muted">({{ $row['holiday_days'] }} day{{ $row['holiday_days'] == 1 ? '' : 's' }})</span>
                        <div class="small">{{ $row['holiday_amount_label'] }}</div>
                    </td>
                    <td><strong>{{ $row['total_hours'] }} h</strong></td>
                    <td><strong>{{ $row['amount_label'] }}</strong></td>
                </tr>
                <tr id="ot_days_{{ $row['user_id'] }}" class="ot-day-detail" style="display:none;background:#fafafa;">
                    <td colspan="6" style="padding:12px;">
                        <table class="table table-condensed" style="margin:0;">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Day type</th>
                                    <th>In</th>
                                    <th>Out</th>
                                    <th>Shift start</th>
                                    <th>Early OT</th>
                                    <th>After-shift OT</th>
                                    <th>Sunday / holiday OT</th>
                                    <th>Day total</th>
                                    <th class="text-right">Rate / hour</th>
                                    <th class="text-right">Earned</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($row['days'] as $day)
                                    <tr>
                                        <td>{{ \Carbon\Carbon::parse($day['date'])->format('D, d M Y') }}</td>
                                        <td><span class="label {{ $dayBadge[$day['type']] ?? 'label-default' }}">{{ $day['type_label'] }}</span></td>
                                        <td>{{ $day['clock_in'] }}</td>
                                        <td>{{ $day['clock_out'] }}</td>
                                        <td>{{ $day['shift_start'] ?: '—' }}</td>
                                        <td>{{ $day['early_hours'] }} h</td>
                                        <td>{{ $day['after_hours'] }} h</td>
                                        <td>{{ $day['full_day_hours'] }} h</td>
                                        <td><strong>{{ $day['total_hours'] }} h</strong></td>
                                        <td class="text-right">@format_currency($day['rate'])</td>
                                        <td class="text-right"><strong>@format_currency($day['amount'])</strong></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" class="text-center text-muted">No overtime in this date range.</td>
                </tr>
            @endforelse
        </tbody>
        @if(!empty($board['rows']))
            <tfoot>
                <tr style="background:#f3f4f6;font-weight:700;">
                    <td>Total (all staff)</td>
                    <td>{{ $board['totals']['normal_hours'] }} h<div class="small">{{ $board['totals']['normal_amount_label'] }}</div></td>
                    <td>{{ $board['totals']['sunday_hours'] }} h<div class="small">{{ $board['totals']['sunday_amount_label'] }}</div></td>
                    <td>{{ $board['totals']['holiday_hours'] }} h<div class="small">{{ $board['totals']['holiday_amount_label'] }}</div></td>
                    <td>{{ $board['totals']['total_hours'] }} h</td>
                    <td>{{ $board['totals']['amount_label'] }}</td>
                </tr>
            </tfoot>
        @endif
    </table>
</div>
<p class="text-muted" style="margin-top:8px;font-size:12px;">
    Period: {{ \Carbon\Carbon::parse($start)->format('d M Y') }} — {{ \Carbon\Carbon::parse($end)->format('d M Y') }}.
    Normal day OT = time before shift start and after shift end. On Sundays and on holidays added in HRM → Holidays,
    every hour worked is paid at the Sunday / Holiday rate (HRM → Salary settings, then the shift, then the normal OT rate).
</p>
