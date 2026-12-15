@component('components.widget', ['title' => __('essentials::lang.hrm_details')])
<div class="row">
	<div class="col-md-6">
		<div class="form-group">
              {!! Form::label('essentials_department_id', __('essentials::lang.department') . ':') !!}
              <div class="form-group">
                  {!! Form::select('essentials_department_id', $departments, !empty($user->essentials_department_id) ? $user->essentials_department_id : null, ['class' => 'form-control select2', 'style' => 'width: 100%;', 'placeholder' => __('messages.please_select') ]); !!}
              </div>
          </div>
	</div>
	<div class="col-md-6">
		<div class="form-group">
            {!! Form::label('essentials_designation_id', __('essentials::lang.designation') . ':') !!}
            <div class="form-group">
                {!! Form::select('essentials_designation_id', $designations, !empty($user->essentials_designation_id) ? $user->essentials_designation_id : null, ['class' => 'form-control select2', 'style' => 'width: 100%;', 'placeholder' => __('messages.please_select') ]); !!}
            </div>
        </div>
	</div>
</div>
@endcomponent
@component('components.widget', ['title' => __('essentials::lang.payroll')])
<div class="row">
    <div class="col-md-4">
        {!! Form::label('location_id', __('lang_v1.primary_work_location') . ':') !!}
        {!! Form::select('location_id', $locations, !empty($user->location_id) ? $user->location_id : null, ['class' => 'form-control select2', 'placeholder' => __('messages.please_select')]); !!}
    </div>
    <div class="col-md-4">
        <div class="form-group">
            <div class="multi-input">
                {!! Form::label('essentials_salary', __('essentials::lang.salary') . ':') !!}
                <br/>
                {!! Form::number('essentials_salary', !empty($user->essentials_salary) ? $user->essentials_salary : null, ['class' => 'form-control width-40 pull-left', 'placeholder' => __('essentials::lang.salary')]); !!}

                {!! Form::select('essentials_pay_period', ['month' => __('essentials::lang.per'). ' '.__('lang_v1.month'), 'week' => __('essentials::lang.per'). ' '.__('essentials::lang.week'), 'day' => __('essentials::lang.per'). ' '.__('lang_v1.day')], !empty($user->essentials_pay_period) ? $user->essentials_pay_period : null, ['class' => 'form-control width-60 pull-left']); !!}
            </div>
        </div>
    </div>
    <div class="form-group col-md-4">
        {!! Form::label('pay_components', __('essentials::lang.pay_components') . ':') !!}
        {!! Form::select('pay_components[]', $pay_comoponenets, !empty($allowance_deduction_ids) ? $allowance_deduction_ids : [], ['class' => 'form-control select2', 'multiple' ]); !!}
    </div>
</div>
@if(!empty($salary_ready))
@php
    $joined_on = !empty($salary_rules->joined_on) ? substr($salary_rules->joined_on, 0, 10) : (empty($user) ? date('Y-m-d') : '');
    $no_pay_days = (int) ($salary_rules->no_pay_days ?? 0);
@endphp
<div class="row">
    <input type="hidden" name="has_join_fields" value="1">
    <div class="col-md-4">
        <div class="form-group">
            <label for="salary_joined_on">Join date:</label>
            <input type="date" class="form-control" name="salary_joined_on" id="salary_joined_on" value="{{ $joined_on }}" onchange="if (!this.value) { document.getElementById('salary_no_pay_first').checked = false; }">
            <p class="help-block">Salary is counted from this day: monthly salary ÷ days in the month × paid days.</p>
        </div>
    </div>
    <div class="col-md-4">
        <div class="form-group">
            <label for="salary_no_pay_first">
                <input type="checkbox" name="salary_no_pay_first" id="salary_no_pay_first" value="1" @if($no_pay_days > 0) checked @endif onchange="document.getElementById('salary_joined_on').required = this.checked;">
                First days without pay
            </label>
            <div class="input-group">
                <input type="number" class="form-control" name="salary_no_pay_days" min="1" max="92" step="1" value="{{ $no_pay_days > 0 ? $no_pay_days : 15 }}" aria-label="Number of first days without pay">
                <span class="input-group-addon">days from the join date</span>
            </div>
            <p class="help-block">Not ticked = paid from the first day worked. Until this person has a login, mark their days in HRM → Attendance sheet.</p>
        </div>
    </div>
</div>
@endif
@endcomponent