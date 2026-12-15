@extends('layouts.app')
@section('title', __('essentials::lang.attendance'))

@section('content')
@include('essentials::layouts.nav_hrm')
<section class="content-header">
    <h1>@lang('essentials::lang.attendance')
    </h1>
</section>
<!-- Main content -->
<section class="content">
    <div class="box box-primary">
        <div class="box-header with-border">
            <h3 class="box-title">Today attendance <small id="today_date_label"></small></h3>
        </div>
        <div class="box-body" id="today_board">
            <p class="text-muted">Loading today's attendance...</p>
        </div>
    </div>

    @if(!empty($can_enter))
    <div class="modal fade" id="manual_attendance_modal" tabindex="-1" role="dialog" aria-labelledby="manual_attendance_title">
        <div class="modal-dialog" role="document">
            <form class="modal-content" id="manual_attendance_form">
                <div class="modal-header">
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span>&times;</span></button>
                    <h4 class="modal-title" id="manual_attendance_title">Manual attendance</h4>
                </div>
                <div class="modal-body">
                    <div class="form-group">
                        <label for="ma_employee">Employee</label>
                        {!! Form::select('employee_id', $employees, null, ['class' => 'form-control', 'id' => 'ma_employee', 'style' => 'width:100%', 'required', 'placeholder' => __('messages.please_select')]); !!}
                    </div>
                    <div class="row">
                        <div class="col-sm-4 form-group">
                            <label for="ma_date">Date</label>
                            <input type="date" class="form-control" name="date" id="ma_date" max="{{ date('Y-m-d') }}" data-today="{{ date('Y-m-d') }}" required>
                        </div>
                        <div class="col-sm-4 form-group">
                            <label for="ma_in">In time</label>
                            <input type="time" class="form-control" name="in" id="ma_in">
                        </div>
                        <div class="col-sm-4 form-group">
                            <label for="ma_out">Out time</label>
                            <input type="time" class="form-control" name="out" id="ma_out">
                        </div>
                    </div>
                    <p class="help-block">If the employee is still working today, leave the out time empty. If this day is already marked, a time left empty stays as it was.</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="ma_save">Save attendance</button>
                </div>
            </form>
        </div>
    </div>
    @endif

    <div class="modal fade" id="end_day_modal" tabindex="-1" role="dialog">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
                    <h4 class="modal-title">Today finished</h4>
                </div>
                <div class="modal-body" id="end_day_summary"></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-primary" data-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>
    @if (session('notification') || !empty($notification))
        <div class="row">
            <div class="col-sm-12">
                <div class="alert alert-danger alert-dismissible">
                    <button type="button" class="close" data-dismiss="alert" aria-hidden="true">×</button>
                    @if(!empty($notification['msg']))
                        {{$notification['msg']}}
                    @elseif(session('notification.msg'))
                        {{ session('notification.msg') }}
                    @endif
                </div>
            </div>  
        </div>     
    @endif
    <div class="row">
        <div class="col-md-12">
            <div class="nav-tabs-custom">
                <ul class="nav nav-tabs">
                    @can('essentials.crud_all_attendance')
                        <li class="active">
                            <a href="#shifts_tab" data-toggle="tab" aria-expanded="true">
                                <i class="fas fa-user-clock" aria-hidden="true"></i>
                                @lang('essentials::lang.shifts')
                                @show_tooltip(__('essentials::lang.shift_datatable_tooltip'))
                            </a>
                        </li>
                    @endcan
                    <li @if(!auth()->user()->can('essentials.crud_all_attendance')) class="active" @endif>
                        <a href="#attendance_tab" data-toggle="tab" aria-expanded="true"><i class="fas fa-check-square" aria-hidden="true"></i> @if(auth()->user()->can('essentials.crud_all_attendance')) @lang( 'essentials::lang.all_attendance' ) @else My attendance @endif</a>
                    </li>
                    @can('essentials.crud_all_attendance')
                    <li>
                        <a href="#ot_tab" data-toggle="tab" aria-expanded="true"><i class="fas fa-business-time" aria-hidden="true"></i> OT</a>
                    </li>
                    <li>
                        <a href="#deduction_tab" data-toggle="tab" aria-expanded="true"><i class="fas fa-user-clock" aria-hidden="true"></i> Half day / Late</a>
                    </li>
                    <li>
                        <a href="#attendance_by_shift_tab" data-toggle="tab" aria-expanded="true"><i class="fas fa-user-check" aria-hidden="true"></i> @lang('essentials::lang.attendance_by_shift')</a>
                    </li>
                    <li>
                        <a href="#attendance_by_date_tab" data-toggle="tab" aria-expanded="true"><i class="fas fa-calendar" aria-hidden="true"></i> @lang('essentials::lang.attendance_by_date')</a>
                    </li>
                    <li>
                        <a href="#import_attendance_tab" data-toggle="tab" aria-expanded="true"><i class="fas fa-download" aria-hidden="true"></i> @lang('essentials::lang.import_attendance')</a>
                    </li>
                    @endcan
                </ul>
                <div class="tab-content">
                    @can('essentials.crud_all_attendance')
                        <div class="tab-pane active" id="shifts_tab">
                            <button type="button" class="btn btn-primary pull-right"  data-toggle="modal" data-target="#shift_modal"> <i class="fa fa-plus"></i> @lang( 'messages.add' )</button>
                            <br>
                            <br>
                            <br>
                            <div class="table-responsive">
                                <table class="table table-bordered table-striped" id="shift_table">
                                    <thead>
                                        <tr>
                                            <th>@lang( 'lang_v1.name' )</th>
                                            <th>@lang( 'essentials::lang.shift_type' )</th>
                                            <th>@lang( 'restaurant.start_time' )</th>
                                            <th>@lang( 'restaurant.end_time' )</th>
                                            <th>OT / hour</th>
                                            <th>Working days</th>
                                            <th>@lang( 'essentials::lang.holiday' )</th>
                                            <th>@lang( 'messages.action' )</th>
                                        </tr>
                                    </thead>
                                </table>
                            </div>
                        </div>
                    @endcan
                    <div class="tab-pane @if(!auth()->user()->can('essentials.crud_all_attendance')) active @endif" id="attendance_tab">
                        <div class="row">
                            @can('essentials.crud_all_attendance')
                                <div class="col-md-3">
                                    <div class="form-group">
                                        {!! Form::label('employee_id', __('essentials::lang.employee') . ':') !!}
                                        {!! Form::select('employee_id', $employees, null, ['class' => 'form-control select2', 'style' => 'width:100%', 'placeholder' => __('lang_v1.all')]); !!}
                                    </div>
                                </div>
                            @endcan
                            <div class="col-md-3">
                                <div class="form-group">
                                    {!! Form::label('date_range', __('report.date_range') . ':') !!}
                                    {!! Form::text('date_range', null, ['placeholder' => __('lang_v1.select_a_date_range'), 'class' => 'form-control', 'readonly']); !!}
                                </div>
                            </div>
                            @can('essentials.crud_all_attendance')
                            <div class="col-md-6 spacer">
                                <button type="button" class="btn btn-primary btn-modal pull-right" data-href="{{action([\Modules\Essentials\Http\Controllers\AttendanceController::class, 'create'])}}" data-container="#attendance_modal">
                                    <i class="fa fa-plus"></i>
                                    @lang( 'essentials::lang.add_latest_attendance' )
                                </button>
                            </div>
                            @endcan
                        </div>
                        <div id="user_attendance_summary" class="hide">
                            <h3>
                                <strong>@lang('essentials::lang.total_work_hours'):</strong>
                                <span id="total_work_hours"></span>
                            </h3>
                        </div>
                        <br><br>
                        <div class="table-responsive">
                            <table class="table table-bordered table-striped" id="attendance_table" style="width: 100%;">
                                <thead>
                                    <tr>
                                        <th>@lang( 'lang_v1.date' )</th>
                                        <th>@lang('essentials::lang.employee')</th>
                                        <th>@lang('essentials::lang.clock_in')</th>
                                        <th>@lang('essentials::lang.clock_out')</th>
                                        <th>@lang('essentials::lang.work_duration')</th>
                                        <th>@lang('essentials::lang.ip_address')</th>
                                        <th>@lang('essentials::lang.shift')</th>
                                        @can('essentials.crud_all_attendance')
                                            <th>@lang( 'messages.action' )</th>
                                        @endcan
                                    </tr>
                                </thead>
                            </table>
                        </div>
                    </div>
                    
                    @can('essentials.crud_all_attendance')
                    <div class="tab-pane" id="ot_tab">
                        <div class="row">
                            <div class="col-md-3">
                                <div class="form-group">
                                    {!! Form::label('ot_date_range', __('report.date_range') . ':') !!}
                                    {!! Form::text('ot_date_range', null, ['placeholder' => __('lang_v1.select_a_date_range'), 'class' => 'form-control', 'readonly', 'id' => 'ot_date_range']); !!}
                                </div>
                            </div>
                            <div class="col-md-3" style="padding-top:25px;">
                                <button type="button" class="btn btn-primary" id="ot_reload_btn">
                                    <i class="fas fa-sync"></i> Load OT
                                </button>
                            </div>
                        </div>
                        <div id="ot_board_wrap">
                            <p class="text-muted">Loading OT…</p>
                        </div>
                    </div>
                    @endcan
                    @can('essentials.crud_all_attendance')
                    <div class="tab-pane" id="deduction_tab">
                        <div class="row">
                            <div class="col-md-3">
                                <div class="form-group">
                                    {!! Form::label('ded_date_range', __('report.date_range') . ':') !!}
                                    {!! Form::text('ded_date_range', null, ['placeholder' => __('lang_v1.select_a_date_range'), 'class' => 'form-control', 'readonly', 'id' => 'ded_date_range']); !!}
                                </div>
                            </div>
                            <div class="col-md-3" style="padding-top:25px;">
                                <button type="button" class="btn btn-primary" id="ded_reload_btn">
                                    <i class="fas fa-sync"></i> Load deductions
                                </button>
                            </div>
                        </div>
                        <div id="deduction_board_wrap">
                            <p class="text-muted">Loading…</p>
                        </div>
                    </div>
                    @endcan
                    <div class="tab-pane" id="attendance_by_shift_tab">
                        @include('essentials::attendance.attendance_by_shift')
                    </div>
                    <div class="tab-pane" id="attendance_by_date_tab">
                        @include('essentials::attendance.attendance_by_date')
                    </div>
                    @can('essentials.crud_all_attendance')
                        <div class="tab-pane" id="import_attendance_tab">
                            @include('essentials::attendance.import_attendance')
                        </div>
                    @endcan
                </div>
            </div>
        </div>
    </div>
    
</section>
<!-- /.content -->
<div class="modal fade" id="attendance_modal" tabindex="-1" role="dialog" 
        aria-labelledby="gridSystemModalLabel"></div>
<div class="modal fade" id="edit_attendance_modal" tabindex="-1" role="dialog" 
        aria-labelledby="gridSystemModalLabel"></div>
<div class="modal fade" id="user_shift_modal" tabindex="-1" role="dialog" 
        aria-labelledby="gridSystemModalLabel"></div>
<div class="modal fade" id="edit_shift_modal" tabindex="-1" role="dialog" 
        aria-labelledby="gridSystemModalLabel"></div>
<div class="modal fade" id="shift_modal" tabindex="-1" role="dialog" 
        aria-labelledby="gridSystemModalLabel">
    @include('essentials::attendance.shift_modal')
</div>

@endsection

@section('javascript')
    <script type="text/javascript">
        $(document).ready(function() {
            function pad(n) { return n < 10 ? '0' + n : '' + n; }
            function formatDuration(seconds) {
                if (seconds < 0) { seconds = 0; }
                var h = Math.floor(seconds / 3600);
                var m = Math.floor((seconds % 3600) / 60);
                var s = seconds % 60;
                return pad(h) + ':' + pad(m) + ':' + pad(s);
            }
            function tickTodayTimers() {
                $('.today-timer').each(function () {
                    var started = $(this).data('started');
                    if (!started) { return; }
                    var start = new Date(String(started).replace(' ', 'T'));
                    var endRaw = $(this).data('ended');
                    var end = endRaw ? new Date(String(endRaw).replace(' ', 'T')) : new Date();
                    var seconds = Math.floor((end.getTime() - start.getTime()) / 1000);
                    $(this).text(formatDuration(seconds));
                });
            }
            function loadTodayBoard() {
                $.get("{{ url('hrm/attendance/today-board') }}", function (html) {
                    $('#today_board').html(html);
                    tickTodayTimers();
                });
            }
            loadTodayBoard();
            setInterval(tickTodayTimers, 1000);

            function postTodayMark(url, userId, btn) {
                function send(extra) {
                    $.post(url, $.extend({
                        user_id: userId,
                        _token: '{{ csrf_token() }}'
                    }, extra), function (result) {
                        if (result.success) {
                            toastr.success(result.msg);
                            loadTodayBoard();
                        } else {
                            toastr.error(result.msg);
                            btn.prop('disabled', false);
                        }
                    }).fail(function () {
                        toastr.error('Could not mark attendance.');
                        btn.prop('disabled', false);
                    });
                }
                // Own attendance always needs the location; admin and HR marking others do not.
                var requireLocation = String($('#today_location_rule').data('require')) === '1'
                    || String(userId) === '{{ auth()->user()->id }}';
                if (!requireLocation) {
                    send({});
                    return;
                }
                if (!navigator.geolocation) {
                    toastr.error('This browser cannot read your location.');
                    btn.prop('disabled', false);
                    return;
                }
                navigator.geolocation.getCurrentPosition(function (position) {
                    send({
                        latitude: position.coords.latitude,
                        longitude: position.coords.longitude
                    });
                }, function () {
                    toastr.error('Allow location. You can mark attendance only within 100m of the office.');
                    btn.prop('disabled', false);
                }, { enableHighAccuracy: true, timeout: 12000, maximumAge: 0 });
            }

            $(document).on('click', '.today-arrive', function () {
                var btn = $(this);
                btn.prop('disabled', true);
                postTodayMark("{{ url('hrm/attendance/today-arrive') }}", btn.data('user'), btn);
            });
            $(document).on('click', '.today-out', function () {
                var btn = $(this);
                btn.prop('disabled', true);
                postTodayMark("{{ url('hrm/attendance/today-out') }}", btn.data('user'), btn);
            });
            $(document).on('click', '.manual-attendance', function () {
                var btn = $(this);
                $('#ma_employee').val(String(btn.data('user') || ''));
                $('#ma_date').val($('#ma_date').attr('data-today'));
                $('#ma_in').val(btn.attr('data-in') || '');
                $('#ma_out').val(btn.attr('data-out') || '');
                $('#manual_attendance_modal').modal('show');
            });
            $('#manual_attendance_modal').on('shown.bs.modal', function () {
                $('#ma_employee').select2({ dropdownParent: $('#manual_attendance_modal') });
            });
            $('#manual_attendance_form').on('submit', function (e) {
                e.preventDefault();
                var save = $('#ma_save').prop('disabled', true);
                $.post("{{ url('hrm/attendance-sheet/one-day') }}", $(this).serialize() + '&_token={{ csrf_token() }}', function (result) {
                    save.prop('disabled', false);
                    if (!result.success) {
                        toastr.error(result.msg);
                        return;
                    }
                    toastr.success(result.msg);
                    $('#manual_attendance_modal').modal('hide');
                    loadTodayBoard();
                    attendance_table.ajax.reload();
                }).fail(function () {
                    save.prop('disabled', false);
                    toastr.error('Could not save attendance.');
                });
            });
            $(document).on('click', '#end_day_btn', function () {
                if (!confirm('Finish today for everyone still working?')) { return; }
                $.post("{{ url('hrm/attendance/end-day') }}", { _token: '{{ csrf_token() }}' }, function (result) {
                    if (!result.success) {
                        toastr.error(result.msg || 'Could not finish the day');
                        return;
                    }
                    var html = '<p><strong>Present:</strong> ' + result.present + '</p>'
                        + '<p><strong>Absent:</strong> ' + result.absent + '</p>'
                        + '<p><strong>Late:</strong> ' + result.late + '</p>';
                    var i;
                    html += '<ul>';
                    for (i = 0; i < result.rows.length; i++) {
                        var row = result.rows[i];
                        if (!row.expected && row.status === 'absent') { continue; }
                        html += '<li>' + row.name + ' — ' + row.status;
                        if (row.late_minutes > 0) { html += ' (late ' + row.late_minutes + ' min)'; }
                        html += '</li>';
                    }
                    html += '</ul>';
                    $('#end_day_summary').html(html);
                    $('#end_day_modal').modal('show');
                    loadTodayBoard();
                });
            });

            attendance_table = $('#attendance_table').DataTable({
                processing: true,
                serverSide: true,
                pageLength: 25,
                ajax: {
                    "url": "{{action([\Modules\Essentials\Http\Controllers\AttendanceController::class, 'index'])}}",
                    "data" : function(d) {
                        if ($('#employee_id').length) {
                            d.employee_id = $('#employee_id').val();
                        }
                        if($('#date_range').val()) {
                            var start = $('#date_range').data('daterangepicker').startDate.format('YYYY-MM-DD');
                            var end = $('#date_range').data('daterangepicker').endDate.format('YYYY-MM-DD');
                            d.start_date = start;
                            d.end_date = end;
                        }
                    }
                },
                columns: [
                    { data: 'date', name: 'clock_in_time' },
                    { data: 'user', name: 'user' },
                    { data: 'clock_in', name: 'clock_in', orderable: false, searchable: false},
                    { data: 'clock_out', name: 'clock_out', orderable: false, searchable: false},
                    { data: 'work_duration', name: 'work_duration', orderable: false, searchable: false},
                    { data: 'ip_address', name: 'ip_address'},
                    { data: 'shift_name', name: 'es.name'},
                    @can('essentials.crud_all_attendance')
                        { data: 'action', name: 'action', orderable: false, searchable: false},
                    @endcan
                ],
            });

            $('#date_range').daterangepicker(
                dateRangeSettings,
                function (start, end) {
                    $('#date_range').val(start.format(moment_date_format) + ' ~ ' + end.format(moment_date_format));
                }
            );
            $('#date_range').on('cancel.daterangepicker', function(ev, picker) {
                $('#date_range').val('');
                attendance_table.ajax.reload();
            });

            $(document).on('change', '#employee_id, #date_range', function() {
                attendance_table.ajax.reload();
            });

            $(document).on('submit', 'form#attendance_form', function(e) {
                e.preventDefault();
                if($(this).valid()) {
                    $(this).find('button[type="submit"]').attr('disabled', true);
                    var data = $(this).serialize();
                    $.ajax({
                        method: $(this).attr('method'),
                        url: $(this).attr('action'),
                        dataType: 'json',
                        data: data,
                        success: function(result) {
                            if (result.success == true) {
                                $('div#attendance_modal').modal('hide');
                                $('div#edit_attendance_modal').modal('hide');
                                toastr.success(result.msg);
                                attendance_table.ajax.reload();
                            } else {
                                toastr.error(result.msg);
                            }
                        },
                    });
                }
            });

            $(document).on( 'change', '#employee_id, #date_range', function() {
                get_attendance_summary();
            });

            @if(!auth()->user()->can('essentials.crud_all_attendance'))
                get_attendance_summary();
            @endif

            shift_table = $('#shift_table').DataTable({
                processing: true,
                serverSide: true,
                ajax: {
                    "url": "{{action([\Modules\Essentials\Http\Controllers\ShiftController::class, 'index'])}}",
                },
                columnDefs: [
                    {
                        targets: [5, 6, 7],
                        orderable: false,
                        searchable: false,
                    },
                ],
                columns: [
                    { data: 'name', name: 'name' },
                    { data: 'type', name: 'type' },
                    { data: 'start_time', name: 'start_time'},
                    { data: 'end_time', name: 'end_time' },
                    { data: 'ot_rate_per_hour', name: 'ot_rate_per_hour' },
                    { data: 'working_days', name: 'working_days' },
                    { data: 'holidays', name: 'holidays'},
                    { data: 'action', name: 'action' },
                ],
            });

            $('#shift_modal, #edit_shift_modal').on('shown.bs.modal', function(e) {
                $('form#add_shift_form').validate();
                $('#shift_modal #start_time, #shift_modal #end_time, #edit_shift_modal #start_time, #edit_shift_modal #end_time').datetimepicker({
                    format: moment_time_format,
                    ignoreReadonly: true,
                });
                $('#shift_modal #half_day_time, #edit_shift_modal #half_day_time').datetimepicker({
                    format: moment_time_format,
                    stepping: 15,
                    useCurrent: false,
                });
                $('#shift_modal .select2, #edit_shift_modal .select2').select2();

                if ($('select#shift_type').val() == 'fixed_shift') {
                    $('div.time_div').show();
                } else if ($('select#shift_type').val() == 'flexible_shift') {
                    $('div.time_div').hide();
                }

                $('select#shift_type').change(function() {
                    var shift_type = $(this).val();
                    if (shift_type == 'fixed_shift') {
                        $('div.time_div').fadeIn();
                    } else if (shift_type == 'flexible_shift') {
                        $('div.time_div').fadeOut();
                    }
                });

                //toggle auto clockout
                if($('#is_allowed_auto_clockout').is(':checked')) {
                    $("div.enable_auto_clock_out_time").show();
                } else {
                    $("div.enable_auto_clock_out_time").hide(); 
                }

                $('#is_allowed_auto_clockout').on('change', function(){
                    if ($(this).is(':checked')) {
                        $("div.enable_auto_clock_out_time").show();
                    } else {
                       $("div.enable_auto_clock_out_time").hide(); 
                    }
                });
                
                $('#shift_modal #auto_clockout_time, #edit_shift_modal #auto_clockout_time').datetimepicker({
                    format: moment_time_format,
                    stepping: 30,
                    ignoreReadonly: true,
                });
            });
            $('#shift_modal, #edit_shift_modal').on('hidden.bs.modal', function(e) {
                $('#shift_modal #start_time').data("DateTimePicker").destroy();
                $('#shift_modal #end_time').data("DateTimePicker").destroy();
                if ($('#shift_modal #half_day_time').data("DateTimePicker")) {
                    $('#shift_modal #half_day_time').data("DateTimePicker").destroy();
                }
                $('#add_shift_form')[0].reset();
                $('#add_shift_form').find('button[type="submit"]').attr('disabled', false);

                $('#is_allowed_auto_clockout').attr('checked', false);
                $('#auto_clockout_time').data("DateTimePicker").destroy();
                $("div.enable_auto_clock_out_time").hide(); 
            });
            $('#user_shift_modal').on('shown.bs.modal', function(e) {
                $('#user_shift_modal').find('.date_picker').each( function(){
                    $(this).datetimepicker({
                        format: moment_date_format,
                        ignoreReadonly: true,
                    });
                });
            });

            @can('essentials.crud_all_attendance')
                get_attendance_by_shift();
                $('#attendance_by_shift_date_filter').datetimepicker({
                    format: moment_date_format,
                    ignoreReadonly: true,
                });
                var attendanceDateRangeSettings = dateRangeSettings;
                attendanceDateRangeSettings.startDate = moment().subtract(6, 'days');
                attendanceDateRangeSettings.endDate = moment();
                $('#attendance_by_date_filter').daterangepicker(
                    dateRangeSettings,
                    function (start, end) {
                        $('#attendance_by_date_filter').val(start.format(moment_date_format) + ' ~ ' + end.format(moment_date_format));
                    }
                );
                get_attendance_by_date();
                $(document).on('change', '#attendance_by_date_filter', function(){
                    get_attendance_by_date();
                });
            @endcan

            $('a[href="#attendance_tab"]').click(function(){
                attendance_table.ajax.reload();
            });
            $('a[href="#attendance_by_shift_tab"]').click(function(){
                get_attendance_by_shift();
            });
            $('a[href="#attendance_by_date_tab"]').click(function(){
                get_attendance_by_date();
            });
        });

        $(document).on('click', 'button.delete-attendance', function() {
            swal({
                title: LANG.sure,
                icon: 'warning',
                buttons: true,
                dangerMode: true,
            }).then(willDelete => {
                if (willDelete) {
                    var href = $(this).data('href');
                    var data = $(this).serialize();
                    $.ajax({
                        method: 'DELETE',
                        url: href,
                        dataType: 'json',
                        data: data,
                        success: function(result) {
                            if (result.success == true) {
                                toastr.success(result.msg);
                                attendance_table.ajax.reload();
                            } else {
                                toastr.error(result.msg);
                            }
                        },
                    });
                }
            });
        });
        $('#edit_attendance_modal').on('hidden.bs.modal', function(e) {
            $('#edit_attendance_modal #clock_in_time').data("DateTimePicker").destroy();
            $('#edit_attendance_modal #clock_out_time').data("DateTimePicker").destroy();
        });

        $('#attendance_modal').on('shown.bs.modal', function(e) {
            $('#attendance_modal .select2').select2();
        });
        $('#edit_attendance_modal').on('shown.bs.modal', function(e) {
            $('#edit_attendance_modal .select2').select2();
            $('#edit_attendance_modal #clock_in_time, #edit_attendance_modal #clock_out_time').datetimepicker({
                format: moment_date_format + ' ' + moment_time_format,
                ignoreReadonly: true,
            });

            validate_clockin_clock_out = {
                url: '/hrm/validate-clock-in-clock-out',
                type: 'post',
                data: {
                    user_ids: function() {
                        return $('#employees').val();
                    },
                    clock_in_time: function() {
                        return $('#clock_in_time').val();
                    },
                    clock_out_time: function() {
                        return $('#clock_out_time').val();
                    },
                    attendance_id: function() {
                        if($('form#attendance_form #attendance_id').length) {
                           return $('form#attendance_form #attendance_id').val();
                        } else {
                            return '';
                        }
                    },
                },
            };

            $('form#attendance_form').validate({
                rules: {
                    clock_in_time: {
                        remote: validate_clockin_clock_out,
                    },
                    clock_out_time: {
                        remote: validate_clockin_clock_out,
                    },
                },
                messages: {
                    clock_in_time: {
                        remote: "{{__('essentials::lang.clock_in_clock_out_validation_msg')}}",
                    },
                    clock_out_time: {
                        remote: "{{__('essentials::lang.clock_in_clock_out_validation_msg')}}",
                    },
                },
            });
        });

        function get_attendance_summary() {
            $('#user_attendance_summary').addClass('hide');
            var user_id = $('#employee_id').length ? $('#employee_id').val() : '';
            
            var start = $('#date_range').data('daterangepicker').startDate.format('YYYY-MM-DD');
            var end = $('#date_range').data('daterangepicker').endDate.format('YYYY-MM-DD');
            $.ajax({
                url: '{{action([\Modules\Essentials\Http\Controllers\AttendanceController::class, 'getUserAttendanceSummary'])}}?user_id=' + user_id + '&start_date=' + start + '&end_date=' + end ,
                dataType: 'html',
                success: function(response) {
                    $('#total_work_hours').html(response);
                    $('#user_attendance_summary').removeClass('hide');
                },
            });
        }

    //Set mindate for clockout time greater than clockin time
    $('#attendance_modal').on('dp.change', '#clock_in_time', function(){
        if ($('#clock_out_time').data("DateTimePicker")) {
            $('#clock_out_time').data("DateTimePicker").options({minDate: $(this).data("DateTimePicker").date()});
            $('#clock_out_time').data("DateTimePicker").clear();
        }
    });

    $(document).on('submit', 'form#add_shift_form', function(e) {
        e.preventDefault();
        $(this).find('button[type="submit"]').attr('disabled', true);
        var data = $(this).serialize();

        $.ajax({
            method: $(this).attr('method'),
            url: $(this).attr('action'),
            dataType: 'json',
            data: data,
            success: function(result) {
                if (result.success == true) {
                    if ($('div#edit_shift_modal').hasClass('in')) {
                        $('div#edit_shift_modal').modal("hide");
                    } else if ($('div#shift_modal').hasClass('in')) {
                        $('div#shift_modal').modal('hide');    
                    }
                    toastr.success(result.msg);
                    shift_table.ajax.reload();
                } else {
                    toastr.error(result.msg);
                }
            },
        });
    });

    $(document).on('submit', 'form#add_user_shift_form', function(e) {
        e.preventDefault();
        $(this).find('button[type="submit"]').attr('disabled', true);
        var data = $(this).serialize();

        $.ajax({
            method: $(this).attr('method'),
            url: $(this).attr('action'),
            dataType: 'json',
            data: data,
            success: function(result) {
                if (result.success == true) {
                    $('div#user_shift_modal').modal('hide');
                    toastr.success(result.msg);
                } else {
                    toastr.error(result.msg);
                }
                $('form#add_user_shift_form').find('button[type="submit"]').attr('disabled', false);
            },
        });
    });

    function get_attendance_by_shift() {
        data = {date: $('#attendance_by_shift_date_filter').val()};
        $.ajax({
            url: "{{action([\Modules\Essentials\Http\Controllers\AttendanceController::class, 'getAttendanceByShift'])}}",
            data: data,
            dataType: 'html',
            success: function(result) {
                $('table#attendance_by_shift_table tbody').html(result);
            },
        });
    }
    function get_attendance_by_date() {
        data = {
                start_date: $('#attendance_by_date_filter').data('daterangepicker').startDate.format('YYYY-MM-DD'),
                end_date: $('#attendance_by_date_filter').data('daterangepicker').endDate.format('YYYY-MM-DD')
            };
        $.ajax({
            url: "{{action([\Modules\Essentials\Http\Controllers\AttendanceController::class, 'getAttendanceByDate'])}}",
            data: data,
            dataType: 'html',
            success: function(result) {
                $('table#attendance_by_date_table tbody').html(result);
            },
        });
    }
    $(document).on('dp.change', '#attendance_by_shift_date_filter', function(){
        get_attendance_by_shift();
    });
    $(document).on('change', '#select_employee', function(e) {
        var user_id = $(this).val();
        var count = 0;
        $('table#employee_attendance_table tbody').find('tr').each( function(){
            if ($(this).data('user_id') == user_id) {
                count++;
            }
        });
        
        if (user_id && count == 0) {
            $.ajax({
                url: "/hrm/get-attendance-row/" + user_id,
                dataType: 'html',
                success: function(result) {
                    $('table#employee_attendance_table tbody').append(result);
                    var tr = $('table#employee_attendance_table tbody tr:last');

                    tr.find('.date_time_picker').each( function(){
                        $(this).datetimepicker({
                            format: moment_date_format + ' ' + moment_time_format,
                            ignoreReadonly: true,
                            maxDate: moment(),
                            widgetPositioning: {
                                horizontal: 'auto',
                                vertical: 'bottom'
                             }
                        });
                        $(this).val('');
                    });
                    $('#select_employee').val('').change();
                },
            });
        }
    });
    $(document).on('click', 'button.remove_attendance_row', function(e) {
        $(this).closest('tr').remove();
    });

    @can('essentials.crud_all_attendance')
    var ot_board_loaded = false;
    function loadOtBoard() {
        var start = null;
        var end = null;
        if ($('#ot_date_range').data('daterangepicker')) {
            start = $('#ot_date_range').data('daterangepicker').startDate.format('YYYY-MM-DD');
            end = $('#ot_date_range').data('daterangepicker').endDate.format('YYYY-MM-DD');
        }
        $('#ot_board_wrap').html('<p class="text-muted">Loading OT…</p>');
        $.ajax({
            url: "{{ action([\Modules\Essentials\Http\Controllers\AttendanceController::class, 'otBoard']) }}",
            data: { start_date: start, end_date: end },
            dataType: 'html',
            success: function(html) {
                $('#ot_board_wrap').html(html);
                ot_board_loaded = true;
            },
            error: function() {
                $('#ot_board_wrap').html('<p class="text-danger">Could not load OT board.</p>');
            }
        });
    }

    if ($('#ot_date_range').length) {
        var otStart = moment().startOf('month');
        var otEnd = moment();
        $('#ot_date_range').daterangepicker(
            $.extend({}, dateRangeSettings, {
                startDate: otStart,
                endDate: otEnd
            }),
            function (start, end) {
                $('#ot_date_range').val(start.format(moment_date_format) + ' ~ ' + end.format(moment_date_format));
            }
        );
        $('#ot_date_range').val(otStart.format(moment_date_format) + ' ~ ' + otEnd.format(moment_date_format));
    }

    $('a[href="#ot_tab"]').on('shown.bs.tab', function () {
        if (!ot_board_loaded) {
            loadOtBoard();
        }
    });
    $(document).on('click', '#ot_reload_btn', function () {
        loadOtBoard();
    });
    $(document).on('click', '.ot-day-toggle', function () {
        var target = $(this).data('target');
        $(target).toggle();
    });

    var deduction_board_loaded = false;
    function loadDeductionBoard() {
        var start = null;
        var end = null;
        if ($('#ded_date_range').data('daterangepicker')) {
            start = $('#ded_date_range').data('daterangepicker').startDate.format('YYYY-MM-DD');
            end = $('#ded_date_range').data('daterangepicker').endDate.format('YYYY-MM-DD');
        }
        $('#deduction_board_wrap').html('<p class="text-muted">Loading…</p>');
        $.ajax({
            url: "{{ action([\Modules\Essentials\Http\Controllers\AttendanceController::class, 'deductionBoard']) }}",
            data: { start_date: start, end_date: end },
            dataType: 'html',
            success: function(html) {
                $('#deduction_board_wrap').html(html);
                deduction_board_loaded = true;
            },
            error: function() {
                $('#deduction_board_wrap').html('<p class="text-danger">Could not load deductions.</p>');
            }
        });
    }

    if ($('#ded_date_range').length) {
        var dedStart = moment().startOf('month');
        var dedEnd = moment();
        $('#ded_date_range').daterangepicker(
            $.extend({}, dateRangeSettings, {
                startDate: dedStart,
                endDate: dedEnd
            }),
            function (start, end) {
                $('#ded_date_range').val(start.format(moment_date_format) + ' ~ ' + end.format(moment_date_format));
            }
        );
        $('#ded_date_range').val(dedStart.format(moment_date_format) + ' ~ ' + dedEnd.format(moment_date_format));
    }

    $('a[href="#deduction_tab"]').on('shown.bs.tab', function () {
        if (!deduction_board_loaded) {
            loadDeductionBoard();
        }
    });
    $(document).on('click', '#ded_reload_btn', function () {
        loadDeductionBoard();
    });
    $(document).on('click', '.ded-day-toggle', function () {
        $($(this).data('target')).toggle();
    });
    @endcan

</script>
@endsection
