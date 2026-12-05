<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Half-day and short-time (late arrival / early leave) rules per shift.
 *
 *  half_day_time        Half-day mark. Leaving before it, or arriving at/after it,
 *                       makes the day a half day (50% of the daily rate is deducted).
 *                       NULL = half days are not tracked for this shift.
 *  short_time_deduction 1 = also deduct the minutes missed (late arrival / early leave)
 *                       at the employee's hourly rate.
 *  late_grace_minutes   Lateness or early leave up to this many minutes is not deducted.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('essentials_shifts', function (Blueprint $table) {
            if (! Schema::hasColumn('essentials_shifts', 'half_day_time')) {
                $table->time('half_day_time')->nullable()->after('end_time');
            }
            if (! Schema::hasColumn('essentials_shifts', 'short_time_deduction')) {
                $table->boolean('short_time_deduction')->default(0)->after('half_day_time');
            }
            if (! Schema::hasColumn('essentials_shifts', 'late_grace_minutes')) {
                $table->unsignedSmallInteger('late_grace_minutes')->default(0)->after('short_time_deduction');
            }
        });
    }

    public function down()
    {
        Schema::table('essentials_shifts', function (Blueprint $table) {
            foreach (['half_day_time', 'short_time_deduction', 'late_grace_minutes'] as $column) {
                if (Schema::hasColumn('essentials_shifts', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
