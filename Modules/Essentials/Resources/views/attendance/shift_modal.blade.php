<div class="modal-dialog" role="document">
  	<div class="modal-content">
  		{!! Form::open(['url' => empty($shift) ? action([\Modules\Essentials\Http\Controllers\ShiftController::class, 'store']) : action([\Modules\Essentials\Http\Controllers\ShiftController::class, 'update'], [$shift->id]), 'method' => empty($shift) ? 'post' : 'put', 'id' => 'add_shift_form' ]) !!}
  		<div class="modal-header">
	      	<button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
	      	<h4 class="modal-title">@lang( 'essentials::lang.add_shift' )</h4>
	    </div>
	    <div class="modal-body">
	    	<div class="form-group">
	        	{!! Form::label('name', __( 'user.name' ) . ':*') !!}
	        	{!! Form::text('name', !empty($shift->name) ? $shift->name : null, ['class' => 'form-control', 'placeholder' => __( 'user.name'), 'required']); !!}
	      	</div>
	      	<div class="form-group">
	        	{!! Form::label('type', __('essentials::lang.shift_type') . ':*') !!} @show_tooltip(__('essentials::lang.shift_type_tooltip'))
	        	{!! Form::select('type', ['fixed_shift' => __('essentials::lang.fixed_shift'), 'flexible_shift' => __('essentials::lang.flexible_shift')],  !empty($shift->type) ? $shift->type : null, ['class' => 'form-control select2', 'required', 'id' => 'shift_type']); !!}
	      	</div>
	      	<div class="form-group time_div">
	        	{!! Form::label('start_time', __( 'restaurant.start_time' ) . ':*') !!}
	        	<div class="input-group date">
	        		{!! Form::text('start_time', !empty($shift->start_time) ? @format_time($shift->start_time) : null, ['class' => 'form-control', 'placeholder' => __( 'restaurant.start_time' ), 'readonly', 'required' ]); !!}
	        		<span class="input-group-addon"><i class="fas fa-clock"></i></span>
	        	</div>
	      	</div>
	      	<div class="form-group time_div">
	        	{!! Form::label('end_time', __( 'restaurant.end_time' ) . ':*') !!}
	        	<div class="input-group date">
	        		{!! Form::text('end_time', !empty($shift->end_time) ? @format_time($shift->end_time) : null, ['class' => 'form-control', 'placeholder' => __( 'restaurant.end_time' ), 'readonly', 'required']); !!}
	        		<span class="input-group-addon"><i class="fas fa-clock"></i></span>
	        	</div>
	      	</div>
	      	<div class="form-group time_div">
	        	{!! Form::label('ot_rate_per_hour', 'OT rate per hour:') !!}
	        	{!! Form::number('ot_rate_per_hour', !empty($shift->ot_rate_per_hour) ? $shift->ot_rate_per_hour : 0, ['class' => 'form-control', 'placeholder' => '0.00', 'step' => '0.01', 'min' => '0']); !!}
	        	<p class="help-block">Pay for each hour worked before this shift starts or after it ends.</p>
	      	</div>
	      	<div class="row time_div">
	      		<div class="col-sm-6">
	      			<div class="form-group">
	        			{!! Form::label('sunday_ot_rate_per_hour', 'Sunday OT rate per hour:') !!}
	        			{!! Form::number('sunday_ot_rate_per_hour', isset($shift->sunday_ot_rate_per_hour) ? $shift->sunday_ot_rate_per_hour : null, ['class' => 'form-control', 'placeholder' => 'Same as OT rate', 'step' => '0.01', 'min' => '0']); !!}
	      			</div>
	      		</div>
	      		<div class="col-sm-6">
	      			<div class="form-group">
	        			{!! Form::label('holiday_ot_rate_per_hour', 'Holiday OT rate per hour:') !!}
	        			{!! Form::number('holiday_ot_rate_per_hour', isset($shift->holiday_ot_rate_per_hour) ? $shift->holiday_ot_rate_per_hour : null, ['class' => 'form-control', 'placeholder' => 'Same as OT rate', 'step' => '0.01', 'min' => '0']); !!}
	      			</div>
	      		</div>
	      		<div class="col-sm-12">
	      			<p class="help-block" style="margin-top:-8px;">On Sundays and on holidays added in HRM → Holidays, every hour worked counts as OT. Leave blank to pay the normal OT rate.</p>
	      		</div>
	      	</div>
	      	<div class="time_div" style="border:1px solid #eee;border-radius:4px;padding:10px 12px;margin-bottom:15px;">
	      		<strong>Half day &amp; short time deductions</strong>
	      		<div class="row" style="margin-top:8px;">
	      			<div class="col-sm-6">
	      				<div class="form-group">
	      					{!! Form::label('half_day_time', 'Half-day mark (time):') !!}
	      					<div class="input-group date">
	      						{!! Form::text('half_day_time', !empty($shift->half_day_time) ? @format_time($shift->half_day_time) : null, ['class' => 'form-control', 'placeholder' => 'e.g. 12:30 PM — blank = off', 'autocomplete' => 'off']); !!}
	      						<span class="input-group-addon"><i class="fas fa-clock"></i></span>
	      					</div>
	      				</div>
	      			</div>
	      			<div class="col-sm-6">
	      				<div class="form-group">
	      					{!! Form::label('late_grace_minutes', 'Grace minutes:') !!}
	      					{!! Form::number('late_grace_minutes', isset($shift->late_grace_minutes) ? $shift->late_grace_minutes : 0, ['class' => 'form-control', 'min' => 0, 'max' => 240, 'step' => 1]); !!}
	      				</div>
	      			</div>
	      			<div class="col-sm-12">
	      				<div class="checkbox" style="margin-top:0;">
	      					<label>
	      						{!! Form::checkbox('short_time_deduction', 1, !empty($shift->short_time_deduction)); !!}
	      						Also deduct late arrival / early leave minutes (at the hourly rate)
	      					</label>
	      				</div>
	      				<p class="help-block" style="margin-bottom:0;">
	      					<b>Half day:</b> leaving before the half-day mark, or arriving at/after it, deducts 50% of the daily rate.<br>
	      					<b>Short time:</b> minutes missed (late + early leave) × hourly rate. Up to the grace minutes is not counted.<br>
	      					Daily rate = monthly salary ÷ days per month (HRM → Settings → Payroll). Hourly rate = daily rate ÷ shift hours.
	      					No deduction on holidays, Sundays off, or approved leave days.
	      				</p>
	      			</div>
	      		</div>
	      	</div>
	      	<div class="form-group">
	        	{!! Form::label('working_days', 'Working days:') !!}
	        	{!! Form::select('working_days[]', $days, !empty($shift->working_days) ? $shift->working_days : null, ['class' => 'form-control select2', 'multiple']); !!}
	        	<p class="help-block">Leave empty to use this shift every day. For Saturday only, select Saturday. Assign both shifts to the same employees.</p>
	      	</div>
	      	<div class="form-group">
	        	{!! Form::label('holidays', __( 'essentials::lang.holiday' ) . ':') !!}
	        	{!! Form::select('holidays[]', $days,  !empty($shift->holidays) ? $shift->holidays : null, ['class' => 'form-control select2', 'multiple' ]); !!}
	      	</div>
            <div class="form-group">
                <label>
                	{!! Form::checkbox('is_allowed_auto_clockout', 1, !empty($shift->is_allowed_auto_clockout) ? 1 : 0, ['id' => 'is_allowed_auto_clockout']); !!}
                	@lang('essentials::lang.allow_auto_clockout')
                </label>
                @show_tooltip(__('essentials::lang.allow_auto_clockout_tooltip'))
            </div>
    		<div class="form-group enable_auto_clock_out_time" style="display: none;">
    			{!! Form::label('auto_clockout_time', __( 'essentials::lang.auto_clockout_time' ) . ':*') !!}
	        	<div class="input-group date">
	        		{!! Form::text('auto_clockout_time', !empty($shift->auto_clockout_time) ? @format_time($shift->auto_clockout_time) : null, ['class' => 'form-control', 'placeholder' => __( 'essentials::lang.auto_clockout_time' ), 'readonly', 'required']); !!}
	        		<span class="input-group-addon"><i class="fas fa-clock"></i></span>
	        	</div>
    		</div>
	    </div>
	    <div class="modal-footer">
	      	<button type="submit" class="btn btn-primary">@lang( 'messages.submit' )</button>
	      	<button type="button" class="btn btn-default" data-dismiss="modal">@lang( 'messages.close' )</button>
	    </div>
	    {!! Form::close() !!}
  	</div>
</div>