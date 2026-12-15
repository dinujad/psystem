@extends('layouts.app')
@section('title', 'Salary settings')

@php
    $perLabel = ['month' => 'month', 'week' => 'week', 'day' => 'day'];
    $one_day = $days_per_month ? 'monthly salary ÷ '.$days_per_month : 'monthly salary ÷ days in the month';

    // What is used for an amount, and where it comes from: own → default → shift → system rule.
    $used = function ($row, $key) use ($default, $one_day) {
        if ($row['own'][$key] !== null) {
            return [$row['own'][$key], 'own'];
        }
        if ($default[$key] !== null) {
            return [$default[$key], 'default'];
        }
        $shift = $row['shift'];
        if (in_array($key, ['ot_rate_per_hour', 'sunday_ot_rate_per_hour', 'holiday_ot_rate_per_hour'], true)) {
            if (isset($shift[$key]) && $shift[$key] !== null && $key !== 'ot_rate_per_hour') {
                return [$shift[$key], 'shift'];
            }
            if ($key !== 'ot_rate_per_hour' && $row['rules']['ot_rate_per_hour'] !== null) {
                return [$row['rules']['ot_rate_per_hour'], 'same as OT'];
            }
            $amount = $shift['ot_rate_per_hour'] ?? 0;

            return [$amount, $amount > 0 ? 'shift' : 'none'];
        }
        if ($key === 'half_day_amount') {
            return [null, ! empty($shift['half_day']) ? 'half of one day' : 'none'];
        }

        return [null, ! empty($shift['short_time']) ? 'hourly salary' : 'none'];
    };
    $sourceText = ['own' => 'set for this employee', 'default' => 'default for everyone', 'shift' => 'from the shift'];
@endphp

@section('css')
<style>
    .ss-card { background:#fff; border:1px solid #e5e7eb; border-radius:10px; padding:16px 18px; margin-bottom:16px; }
    .ss-card h4 { margin:0 0 4px; font-weight:700; }
    .ss-facts { display:flex; flex-wrap:wrap; gap:10px 28px; margin-top:12px; }
    .ss-facts div { min-width:120px; }
    .ss-facts small { display:block; color:#6b7280; }
    .ss-facts b { font-size:15px; }
    #ss_table th { vertical-align:bottom; }
    #ss_table td { vertical-align:middle; }
    #ss_table .src { display:block; font-size:11px; color:#6b7280; }
    #ss_table .own { color:#1d4ed8; font-weight:700; }
    #ss_modal .help-block { margin-bottom:0; }
    #ss_modal h5 { font-weight:700; border-bottom:1px solid #e5e7eb; padding-bottom:6px; margin:18px 0 12px; }
</style>
@endsection

@section('content')
@include('essentials::layouts.nav_hrm')
<section class="content-header">
    <h1>Salary settings</h1>
</section>

<section class="content">
    @if(!$ready)
        <div class="alert alert-warning">Run <b>php artisan migrate</b> on the server first. Until then salaries work the way they did before.</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger">
            @foreach($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <div class="ss-card">
        <button type="button" class="btn btn-primary pull-right ss-edit" data-row="{{ json_encode(['id' => 0, 'name' => 'Default for everyone', 'own' => $default]) }}" @if(!$ready) disabled @endif>
            <i class="fa fa-edit"></i> Change
        </button>
        <h4>Default for everyone</h4>
        <span class="text-muted">Used for every employee unless you set something else for that person.</span>
        <div class="ss-facts">
            <div><small>Monthly salary</small><b>{{ $default['salary_by'] === 'full' ? 'Full salary' : 'By attendance' }}</b></div>
            <div><small>Sundays and holidays off</small><b>{{ $default['pay_off_days'] === null || $default['pay_off_days'] ? 'Paid' : 'Not paid' }}</b></div>
            <div><small>Approved leave</small><b>{{ $default['pay_leave'] === null || $default['pay_leave'] ? 'Paid' : 'Not paid' }}</b></div>
            @foreach(['late_rate_per_hour' => 'Late / hour', 'early_rate_per_hour' => 'Early leave / hour', 'half_day_amount' => 'Half day', 'ot_rate_per_hour' => 'OT / hour', 'sunday_ot_rate_per_hour' => 'Sunday / hour', 'holiday_ot_rate_per_hour' => 'Holiday / hour'] as $key => $label)
                <div>
                    <small>{{ $label }}</small>
                    <b>@if($default[$key] !== null) @format_currency($default[$key]) @else <span class="text-muted">From the shift</span> @endif</b>
                </div>
            @endforeach
            <div><small>One day of salary</small><b>{{ ucfirst($one_day) }}</b></div>
        </div>
    </div>

    <div class="ss-card">
        <h4>Employees</h4>
        <p class="text-muted">Blue amounts are set for that employee. Others come from the default or from the shift.</p>
        <div class="table-responsive">
            <table class="table table-bordered table-striped" id="ss_table" style="width:100%;">
                <thead>
                    <tr>
                        <th>Employee</th>
                        <th>Salary</th>
                        <th>Joined</th>
                        <th>Late<br>/ hour</th>
                        <th>Early leave<br>/ hour</th>
                        <th>Half day</th>
                        <th>OT<br>/ hour</th>
                        <th>Sunday<br>/ hour</th>
                        <th>Holiday<br>/ hour</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($rows as $row)
                        <tr>
                            <td>
                                <b>{{ $row['name'] }}</b>
                                <span class="src">{{ $row['shift']['name'] ?? 'No shift assigned' }}{{ $row['allow_login'] ? '' : ' · no login' }}</span>
                            </td>
                            <td>
                                @if($row['salary'])
                                    @format_currency($row['salary'])
                                    <span class="src">per {{ $perLabel[$row['pay_period']] ?? 'month' }} · {{ $row['rules']['salary_by'] === 'full' ? 'full salary' : 'by attendance' }}</span>
                                @else
                                    <span class="text-danger">Not set</span>
                                @endif
                            </td>
                            <td>
                                @if($row['own']['joined_on'])
                                    {{ @format_date($row['own']['joined_on']) }}
                                    @if($row['own']['no_pay_days'] > 0)
                                        <span class="src">first {{ $row['own']['no_pay_days'] }} days no pay<br>pay starts {{ @format_date($row['rules']['pay_from']) }}</span>
                                    @endif
                                @else
                                    —
                                @endif
                            </td>
                            @foreach(['late_rate_per_hour', 'early_rate_per_hour', 'half_day_amount', 'ot_rate_per_hour', 'sunday_ot_rate_per_hour', 'holiday_ot_rate_per_hour'] as $key)
                                @php list($amount, $source) = $used($row, $key); @endphp
                                <td>
                                    @if($source === 'none')
                                        <span class="text-muted">—</span>
                                    @elseif($amount === null)
                                        <span class="src">{{ $source }}</span>
                                    @else
                                        <span class="{{ $source === 'own' ? 'own' : '' }}" title="{{ $sourceText[$source] ?? $source }}">@format_currency($amount)</span>
                                        @if($source !== 'own')<span class="src">{{ $source }}</span>@endif
                                    @endif
                                </td>
                            @endforeach
                            <td>
                                <button type="button" class="btn btn-xs btn-primary ss-edit" data-row="{{ json_encode(array_intersect_key($row, array_flip(['id', 'name', 'salary', 'pay_period', 'own']))) }}" @if(!$ready) disabled @endif>
                                    <i class="fa fa-edit"></i> Edit
                                </button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</section>

<div class="modal fade" id="ss_modal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            {!! Form::open(['url' => action([\Modules\Essentials\Http\Controllers\SalarySettingsController::class, 'store']), 'method' => 'post', 'id' => 'ss_form']) !!}
            <input type="hidden" name="user_id" value="0">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                <h4 class="modal-title"></h4>
            </div>
            <div class="modal-body">
                <div class="ss-person">
                    <h5 style="margin-top:0;">Salary and start date</h5>
                    <div class="row">
                        <div class="col-sm-3 form-group">
                            <label for="ss_salary">Salary</label>
                            <input type="number" step="0.01" min="0" class="form-control" name="essentials_salary" id="ss_salary">
                        </div>
                        <div class="col-sm-3 form-group">
                            <label for="ss_period">Per</label>
                            <select class="form-control" name="essentials_pay_period" id="ss_period">
                                <option value="month">Month</option>
                                <option value="week">Week</option>
                                <option value="day">Day</option>
                            </select>
                        </div>
                        <div class="col-sm-3 form-group">
                            <label for="ss_joined">Join date</label>
                            <input type="date" class="form-control" name="joined_on" id="ss_joined">
                        </div>
                        <div class="col-sm-3 form-group">
                            <label for="ss_no_pay_first" style="font-weight:700;">
                                <input type="checkbox" name="no_pay_first" id="ss_no_pay_first" value="1"> First days without pay
                            </label>
                            <div class="input-group">
                                <input type="number" min="1" max="92" step="1" class="form-control" name="no_pay_days" id="ss_no_pay_days" value="15">
                                <span class="input-group-addon">days</span>
                            </div>
                        </div>
                    </div>
                    <p class="help-block">Days before the join date are never paid. First days without pay are calendar days counted from the join date; OT on those days is not paid either.</p>
                </div>

                <h5>Days that are paid</h5>
                <div class="row">
                    <div class="col-sm-4 form-group">
                        <label for="ss_salary_by">Salary</label>
                        <select class="form-control" name="salary_by" id="ss_salary_by">
                            <option value="" class="ss-inherit"></option>
                            <option value="attendance">By attendance (absent days not paid)</option>
                            <option value="full">Full salary (absent days not taken off)</option>
                        </select>
                    </div>
                    <div class="col-sm-4 form-group">
                        <label for="ss_off">Sundays and holidays off</label>
                        <select class="form-control" name="pay_off_days" id="ss_off">
                            <option value="" class="ss-inherit"></option>
                            <option value="1">Paid</option>
                            <option value="0">Not paid</option>
                        </select>
                    </div>
                    <div class="col-sm-4 form-group">
                        <label for="ss_leave">Approved leave</label>
                        <select class="form-control" name="pay_leave" id="ss_leave">
                            <option value="" class="ss-inherit"></option>
                            <option value="1">Paid</option>
                            <option value="0">Not paid</option>
                        </select>
                    </div>
                </div>

                <h5>Deductions</h5>
                <div class="row">
                    <div class="col-sm-4 form-group">
                        <label for="ss_late">Late, per hour</label>
                        <input type="number" step="0.01" min="0" class="form-control" name="late_rate_per_hour" id="ss_late">
                    </div>
                    <div class="col-sm-4 form-group">
                        <label for="ss_early">Leaving before the shift ends, per hour</label>
                        <input type="number" step="0.01" min="0" class="form-control" name="early_rate_per_hour" id="ss_early">
                    </div>
                    <div class="col-sm-4 form-group">
                        <label for="ss_half">Half day, each</label>
                        <input type="number" step="0.01" min="0" class="form-control" name="half_day_amount" id="ss_half">
                    </div>
                </div>

                <h5>Extra pay</h5>
                <div class="row">
                    <div class="col-sm-4 form-group">
                        <label for="ss_ot">OT, per hour</label>
                        <input type="number" step="0.01" min="0" class="form-control" name="ot_rate_per_hour" id="ss_ot">
                    </div>
                    <div class="col-sm-4 form-group">
                        <label for="ss_sunday">Sunday work, per hour</label>
                        <input type="number" step="0.01" min="0" class="form-control" name="sunday_ot_rate_per_hour" id="ss_sunday">
                    </div>
                    <div class="col-sm-4 form-group">
                        <label for="ss_holiday">Holiday work, per hour</label>
                        <input type="number" step="0.01" min="0" class="form-control" name="holiday_ot_rate_per_hour" id="ss_holiday">
                    </div>
                </div>
                <p class="help-block">Leave a box empty to use the <span class="ss-next">default</span>. Enter 0 to switch it off. Late minutes are counted after the shift's grace minutes.</p>
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-primary">@lang('messages.save')</button>
                <button type="button" class="btn btn-default" data-dismiss="modal">@lang('messages.close')</button>
            </div>
            {!! Form::close() !!}
        </div>
    </div>
</div>
@endsection

@section('javascript')
<script type="text/javascript">
    $(document).ready(function () {
        $('#ss_table').DataTable({ paging: false, ordering: false, info: false, dom: 'frt' });

        var form = $('#ss_form');
        function noPayBox() {
            var on = $('#ss_no_pay_first').is(':checked');
            $('#ss_no_pay_days').prop('disabled', !on);
            $('#ss_joined').prop('required', on);
        }
        $('#ss_no_pay_first').on('change', noPayBox);

        $(document).on('click', '.ss-edit', function () {
            var row = JSON.parse($(this).attr('data-row'));
            var own = row.own;
            var person = row.id > 0;
            form.find('.modal-title').text(person ? 'Salary settings: ' + row.name : row.name);
            form.find('[name="user_id"]').val(row.id);
            form.find('.ss-person').toggle(person);
            form.find('.ss-person :input').prop('disabled', !person);
            form.find('.ss-next').text(person ? 'default, then the shift' : 'amount on the shift');
            $('#ss_salary_by .ss-inherit').text(person ? 'Same as default' : 'By attendance (standard)');
            $('#ss_off .ss-inherit, #ss_leave .ss-inherit').text(person ? 'Same as default' : 'Paid (standard)');
            ['salary_by', 'pay_off_days', 'pay_leave', 'late_rate_per_hour', 'early_rate_per_hour', 'half_day_amount',
                'ot_rate_per_hour', 'sunday_ot_rate_per_hour', 'holiday_ot_rate_per_hour'].forEach(function (name) {
                form.find('[name="' + name + '"]').val(own[name] === null ? '' : String(own[name]));
            });
            if (person) {
                $('#ss_salary').val(row.salary === null ? '' : row.salary);
                $('#ss_period').val(row.pay_period);
                $('#ss_joined').val(own.joined_on || '');
                $('#ss_no_pay_first').prop('checked', Number(own.no_pay_days) > 0);
                $('#ss_no_pay_days').val(Number(own.no_pay_days) > 0 ? own.no_pay_days : 15);
                noPayBox();
            }
            $('#ss_modal').modal('show');
        });
    });
</script>
@endsection
