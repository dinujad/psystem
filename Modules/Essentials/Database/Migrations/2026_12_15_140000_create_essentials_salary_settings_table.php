<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Salary settings per employee (user_id 0 = the default for everyone), the months whose
 * holidays were confirmed, and the day-by-day working kept with each payslip.
 */
return new class extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('essentials_salary_settings')) {
            Schema::create('essentials_salary_settings', function (Blueprint $table) {
                $table->increments('id');
                $table->integer('business_id');
                $table->integer('user_id')->default(0);
                $table->date('joined_on')->nullable();
                $table->unsignedSmallInteger('no_pay_days')->default(0);
                // NULL = not set here: use the default row, then the shift, then the system default.
                $table->string('salary_by', 20)->nullable();
                $table->boolean('pay_off_days')->nullable();
                $table->boolean('pay_leave')->nullable();
                $table->decimal('late_rate_per_hour', 22, 4)->nullable();
                $table->decimal('early_rate_per_hour', 22, 4)->nullable();
                $table->decimal('half_day_amount', 22, 4)->nullable();
                $table->decimal('ot_rate_per_hour', 22, 4)->nullable();
                $table->decimal('sunday_ot_rate_per_hour', 22, 4)->nullable();
                $table->decimal('holiday_ot_rate_per_hour', 22, 4)->nullable();
                $table->integer('updated_by')->nullable();
                $table->timestamps();
                $table->unique(['business_id', 'user_id'], 'ess_salary_settings_user_unique');
            });
        }

        if (! Schema::hasTable('essentials_holiday_months')) {
            Schema::create('essentials_holiday_months', function (Blueprint $table) {
                $table->increments('id');
                $table->integer('business_id');
                $table->string('month', 7);
                $table->integer('confirmed_by')->nullable();
                $table->timestamps();
                $table->unique(['business_id', 'month'], 'ess_holiday_months_unique');
            });
        }

        if (! Schema::hasTable('essentials_payroll_details')) {
            Schema::create('essentials_payroll_details', function (Blueprint $table) {
                $table->increments('id');
                $table->integer('transaction_id')->unique('ess_payroll_details_transaction_unique');
                $table->longText('details');
                $table->timestamps();
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('essentials_payroll_details');
        Schema::dropIfExists('essentials_holiday_months');
        Schema::dropIfExists('essentials_salary_settings');
    }
};
