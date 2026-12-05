<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Separate hourly OT rates for Sundays and holidays (HRM → Holidays).
 * NULL means "same as the normal OT rate".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('essentials_shifts', function (Blueprint $table) {
            if (! Schema::hasColumn('essentials_shifts', 'sunday_ot_rate_per_hour')) {
                $table->decimal('sunday_ot_rate_per_hour', 22, 4)->nullable()->after('ot_rate_per_hour');
            }
            if (! Schema::hasColumn('essentials_shifts', 'holiday_ot_rate_per_hour')) {
                $table->decimal('holiday_ot_rate_per_hour', 22, 4)->nullable()->after('sunday_ot_rate_per_hour');
            }
        });
    }

    public function down(): void
    {
        Schema::table('essentials_shifts', function (Blueprint $table) {
            foreach (['holiday_ot_rate_per_hour', 'sunday_ot_rate_per_hour'] as $column) {
                if (Schema::hasColumn('essentials_shifts', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
