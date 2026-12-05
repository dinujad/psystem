<div class="pos-tab-content">
	<div class="row">
		<div class="col-xs-4">
            <div class="form-group">
                {!! Form::label('payroll_ref_no_prefix',  __('essentials::lang.payroll_ref_no_prefix') . ':') !!}
                {!! Form::text('payroll_ref_no_prefix', !empty($settings['payroll_ref_no_prefix']) ? $settings['payroll_ref_no_prefix'] : null, ['class' => 'form-control','placeholder' => __('essentials::lang.payroll_ref_no_prefix')]); !!}
            </div>
        </div>
		<div class="col-xs-4">
            <div class="form-group">
                {!! Form::label('deduction_days_per_month', 'Days per month for daily rate:') !!}
                {!! Form::number('deduction_days_per_month', !empty($settings['deduction_days_per_month']) ? $settings['deduction_days_per_month'] : 30, ['class' => 'form-control', 'min' => 1, 'max' => 31, 'step' => 1]); !!}
                <p class="help-block">Daily rate = monthly salary ÷ this number. Used for half-day and late / early-leave deductions (30 is common; use 26 for a 6-day week).</p>
            </div>
        </div>
	</div>
</div>