<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('production_employee_ratings', 'is_final')) {
            Schema::table('production_employee_ratings', function (Blueprint $table) {
                $table->boolean('is_final')->default(0); // given for the finished job, not by the next section
            });
        }
        if (! Schema::hasColumn('employee_weekly_plan_items', 'check_status')) {
            Schema::table('employee_weekly_plan_items', function (Blueprint $table) {
                $table->text('finish_note')->nullable(); // written when a to-do is finished much faster than planned
                $table->string('check_status', 20)->nullable()->index(); // waiting, approved or rejected
                $table->text('check_note')->nullable();
                $table->unsignedInteger('checked_by')->nullable();
            });
        }
        if (! Schema::hasColumn('production_jobs', 'final_rated_at')) {
            Schema::table('production_jobs', function (Blueprint $table) {
                $table->dateTime('final_rated_at')->nullable();
                $table->unsignedInteger('final_rated_by')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('employee_weekly_plan_items', function (Blueprint $table) {
            $table->dropIndex(['check_status']);
            $table->dropColumn(['finish_note', 'check_status', 'check_note', 'checked_by']);
        });
        Schema::table('production_employee_ratings', fn (Blueprint $table) => $table->dropColumn('is_final'));
        Schema::table('production_jobs', fn (Blueprint $table) => $table->dropColumn(['final_rated_at', 'final_rated_by']));
    }
};
