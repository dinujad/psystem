@extends('layouts.app')
@section('title', 'Attendance sheet')

@section('css')
<style>
    .as-card { background:#fff; border:1px solid #e5e7eb; border-radius:10px; padding:16px 18px; margin-bottom:16px; }
    .as-top { display:flex; flex-wrap:wrap; gap:12px; align-items:flex-end; }
    .as-top .form-group { margin:0; min-width:200px; }
    #as_table td { vertical-align:middle; }
    #as_table input[type="time"] { width:130px; }
    #as_table tr.as-off { background:#f3f4f6; }
    #as_table tr.as-future { color:#9ca3af; }
    #as_table tr.as-changed td:first-child { box-shadow:inset 4px 0 0 #2563eb; }
    .as-save { position:sticky; bottom:0; background:#fff; padding:12px 0 0; border-top:1px solid #e5e7eb; display:flex; gap:14px; align-items:center; flex-wrap:wrap; }
</style>
@endsection

@section('content')
@include('essentials::layouts.nav_hrm')
<section class="content-header">
    <h1>Attendance sheet</h1>
</section>

<section class="content">
    <div class="as-card">
        <form method="get" action="{{ action([\Modules\Essentials\Http\Controllers\AttendanceSheetController::class, 'index']) }}" id="as_pick" class="as-top">
            <div class="form-group" style="min-width:260px;">
                <label for="as_employee">Employee</label>
                {!! Form::select('employee_id', $employees, $employee->id ?? null, ['class' => 'form-control select2', 'id' => 'as_employee', 'style' => 'width:100%', 'placeholder' => __('messages.please_select')]); !!}
            </div>
            <div class="form-group">
                <label for="as_month">Month</label>
                <input type="month" class="form-control" name="month" id="as_month" value="{{ $month }}" max="{{ date('Y-m') }}">
            </div>
            <button type="submit" class="btn btn-default">Show</button>
        </form>
        <p class="text-muted" style="margin:10px 0 0;">Mark in and out times for an employee who has no login yet, or for days that were missed.</p>
    </div>

    @if($employee)
        @if($payroll_made)
            <div class="alert alert-warning">Payroll is already made for this month. Changes here do not change that payslip.</div>
        @endif
        <div class="as-card">
            <form method="post" action="{{ action([\Modules\Essentials\Http\Controllers\AttendanceSheetController::class, 'store']) }}" id="as_form">
                @csrf
                <input type="hidden" name="employee_id" value="{{ $employee->id }}">
                <input type="hidden" name="month" value="{{ $month }}">
                <div style="display:flex;flex-wrap:wrap;gap:8px 14px;align-items:center;margin-bottom:12px;">
                    <b style="font-size:16px;">{{ $employee->user_full_name }}</b>
                    <span class="text-muted">{{ date('F Y', strtotime($month.'-01')) }}</span>
                    @if(!empty($rules['joined_on']))
                        <span class="text-muted">Joined {{ @format_date($rules['joined_on']) }}@if($rules['no_pay_days'] > 0), pay starts {{ @format_date($rules['pay_from']) }}@endif</span>
                    @endif
                    <button type="button" class="btn btn-default btn-sm" id="as_fill">Fill empty working days with shift times</button>
                </div>
                <div class="table-responsive">
                    <table class="table table-bordered" id="as_table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>In</th>
                                <th>Out</th>
                                <th>Shift</th>
                                <th>Note</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($days as $day)
                                <tr class="{{ $day['off'] ? 'as-off' : '' }} {{ $day['future'] ? 'as-future' : '' }}"
                                    data-fill="{{ !$day['off'] && !$day['future'] && !$day['many'] && $day['shift_in'] && $day['shift_out'] && $day['note'] !== 'Before the join date' ? 1 : 0 }}"
                                    data-in="{{ $day['shift_in'] }}" data-out="{{ $day['shift_out'] }}">
                                    <td style="white-space:nowrap;"><b>{{ date('d M', strtotime($day['date'])) }}</b> {{ date('l', strtotime($day['date'])) }}</td>
                                    @if($day['future'])
                                        <td colspan="2">Not reached yet</td>
                                    @elseif($day['many'])
                                        <td colspan="2">{{ $day['in'] }} – {{ $day['out'] ?: 'still in' }} · {{ $day['many'] }} clock-ins. <a href="{{ action([\Modules\Essentials\Http\Controllers\AttendanceController::class, 'index']) }}">Edit in All attendance</a></td>
                                    @else
                                        <td>
                                            <input type="time" class="form-control input-sm as-in" name="days[{{ $day['date'] }}][in]" value="{{ $day['in'] }}" data-was="{{ $day['in'] }}" aria-label="In time {{ $day['date'] }}">
                                            <input type="hidden" name="days[{{ $day['date'] }}][had]" value="{{ $day['in'] !== '' ? 1 : 0 }}">
                                        </td>
                                        <td><input type="time" class="form-control input-sm as-out" name="days[{{ $day['date'] }}][out]" value="{{ $day['out'] }}" data-was="{{ $day['out'] }}" aria-label="Out time {{ $day['date'] }}"></td>
                                    @endif
                                    <td>{{ $day['shift'] ?: 'No shift' }}</td>
                                    <td>
                                        {{ $day['off'] }}
                                        @if($day['note'])
                                            <span class="label label-warning">{{ $day['note'] }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="as-save">
                    <button type="submit" class="btn btn-primary" id="as_submit" disabled>Save attendance</button>
                    <span class="text-muted" id="as_state">No changes yet</span>
                </div>
            </form>
        </div>
    @endif
</section>
@endsection

@section('javascript')
<script type="text/javascript">
    $(document).ready(function () {
        $('#as_employee').on('change', function () { if ($(this).val()) { $('#as_pick').submit(); } });
        $('#as_month').on('change', function () { if ($('#as_employee').val() && $(this).val()) { $('#as_pick').submit(); } });

        function state() {
            var changed = 0, removed = 0;
            $('#as_table tbody tr').each(function () {
                var inBox = $(this).find('.as-in'), outBox = $(this).find('.as-out');
                if (!inBox.length) { return; }
                var dirty = inBox.val() !== inBox.attr('data-was') || outBox.val() !== outBox.attr('data-was');
                $(this).toggleClass('as-changed', dirty);
                changed += dirty ? 1 : 0;
                removed += dirty && inBox.attr('data-was') !== '' && inBox.val() === '' && outBox.val() === '' ? 1 : 0;
            });
            $('#as_submit').prop('disabled', changed === 0);
            $('#as_state').text(changed ? changed + ' day(s) changed' + (removed ? ', ' + removed + ' will be removed' : '') : 'No changes yet');
            return removed;
        }
        $('#as_table').on('input change', 'input[type="time"]', state);

        $('#as_fill').on('click', function () {
            $('#as_table tr[data-fill="1"]').each(function () {
                var inBox = $(this).find('.as-in'), outBox = $(this).find('.as-out');
                if (inBox.val() === '' && outBox.val() === '') {
                    inBox.val($(this).attr('data-in'));
                    outBox.val($(this).attr('data-out'));
                }
            });
            state();
        });

        $('#as_form').on('submit', function (e) {
            var removed = state();
            if (removed && !confirm(removed + ' marked day(s) will be removed. Continue?')) {
                e.preventDefault();
                return;
            }
            $('#as_submit').prop('disabled', true);
        });
    });
</script>
@endsection
