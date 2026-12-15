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
                {!! Form::label('salary_days_basis', 'One day of salary:') !!}
                {!! Form::select('salary_days_basis', ['month' => 'Monthly salary ÷ days in that month (28–31)', 'fixed' => 'Monthly salary ÷ a fixed number of days'], $settings['salary_days_basis'] ?? 'month', ['class' => 'form-control', 'onchange' => "$('#fixed_days_box').toggle(this.value === 'fixed')"]); !!}
                <p class="help-block">Used for days without pay, half days and late / early-leave deductions.</p>
            </div>
            <div class="form-group" id="fixed_days_box" @if(($settings['salary_days_basis'] ?? 'month') !== 'fixed') style="display:none;" @endif>
                {!! Form::label('deduction_days_per_month', 'Fixed number of days:') !!}
                {!! Form::number('deduction_days_per_month', !empty($settings['deduction_days_per_month']) ? $settings['deduction_days_per_month'] : 30, ['class' => 'form-control', 'min' => 1, 'max' => 31, 'step' => 1]); !!}
                <p class="help-block">30 is common. With 26, only working days without pay are taken off.</p>
            </div>
        </div>
	</div>
</div>