<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('work_breaks')) {
            Schema::create('work_breaks', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('business_id')->index();
                $table->unsignedInteger('user_id');
                $table->string('kind', 20); // tea, lunch or other
                $table->dateTime('started_at')->index();
                $table->dateTime('ended_at')->nullable();
                $table->boolean('auto_ended')->default(0); // closed by the system, not by the person
                $table->json('paused')->nullable(); // the timers to go on with after the break
                $table->index(['user_id', 'ended_at']);
            });
        }
        if (! Schema::hasTable('employee_todo_sessions')) {
            Schema::create('employee_todo_sessions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('item_id')->index();
                $table->unsignedInteger('user_id');
                $table->dateTime('started_at')->index();
                $table->dateTime('ended_at')->nullable();
                $table->boolean('auto_ended')->default(0);
                $table->index(['user_id', 'ended_at']);
            });
            // To-dos had only one Start and one End until now.
            DB::statement('INSERT INTO employee_todo_sessions (item_id, user_id, started_at, ended_at)
                SELECT i.id, p.employee_id, i.started_at, i.ended_at
                FROM employee_weekly_plan_items i JOIN employee_weekly_plans p ON p.id = i.employee_weekly_plan_id
                WHERE i.started_at IS NOT NULL AND (i.ended_at IS NOT NULL OR i.is_completed = 0)');
        }
        if (! Schema::hasTable('employee_todo_repeats')) {
            Schema::create('employee_todo_repeats', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('business_id')->index();
                $table->unsignedInteger('employee_id')->index();
                $table->unsignedBigInteger('template_id')->nullable(); // a whole template, or the one to-do below
                $table->unsignedBigInteger('category_id')->nullable();
                $table->string('title', 200)->nullable();
                $table->text('description')->nullable();
                $table->string('task_time', 10)->nullable();
                $table->unsignedInteger('allocated_minutes')->default(60);
                $table->boolean('needs_check')->default(0);
                $table->json('days')->nullable(); // 1 = Monday
                $table->date('starts_on');
                $table->date('last_week')->nullable(); // the last week it was put into
                $table->unsignedInteger('created_by');
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('work_handovers')) {
            Schema::create('work_handovers', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('business_id')->index();
                $table->unsignedBigInteger('job_id')->nullable()->index();
                $table->string('stage', 40)->nullable();
                $table->unsignedBigInteger('item_id')->nullable()->index();
                $table->string('work', 300); // name of the job or to-do
                $table->unsignedInteger('from_user_id');
                $table->unsignedInteger('to_user_id');
                $table->string('reason', 500);
                $table->string('status', 20)->default('pending')->index(); // pending, approved, rejected
                $table->unsignedInteger('requested_by');
                $table->unsignedInteger('reviewed_by')->nullable();
                $table->dateTime('reviewed_at')->nullable();
                $table->string('review_note', 500)->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('work_time_fixes')) {
            Schema::create('work_time_fixes', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('business_id')->index();
                $table->string('kind', 10); // job, todo or break
                $table->unsignedBigInteger('row_id');
                $table->unsignedInteger('user_id')->index();
                $table->string('work', 300);
                $table->dateTime('old_start');
                $table->dateTime('old_end')->nullable();
                $table->dateTime('new_start')->nullable(); // empty = removed
                $table->dateTime('new_end')->nullable();
                $table->string('reason', 500);
                $table->unsignedInteger('fixed_by');
                $table->timestamps();
            });
        }
        if (! Schema::hasColumn('employee_weekly_plan_items', 'needs_check')) {
            Schema::table('employee_weekly_plan_items', function (Blueprint $table) {
                $table->boolean('needs_check')->default(0); // finished only with a note or photo and an approval
                $table->string('proof_file')->nullable();
                $table->date('carried_due')->nullable(); // its real day, when it came from an earlier week
                $table->unsignedInteger('assigned_by')->nullable();
                $table->dateTime('near_sent_at')->nullable();
                $table->dateTime('start_sent_at')->nullable();
                $table->dateTime('late_sent_at')->nullable();
            });
        }
        if (! Schema::hasColumn('production_reworks', 'is_complaint')) {
            Schema::table('production_reworks', fn (Blueprint $table) => $table->boolean('is_complaint')->default(0));
        }
    }

    public function down(): void
    {
        foreach (['work_breaks', 'employee_todo_sessions', 'employee_todo_repeats', 'work_handovers', 'work_time_fixes'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('employee_weekly_plan_items', fn (Blueprint $table) => $table->dropColumn([
            'needs_check', 'proof_file', 'carried_due', 'assigned_by', 'near_sent_at', 'start_sent_at', 'late_sent_at',
        ]));
        Schema::table('production_reworks', fn (Blueprint $table) => $table->dropColumn('is_complaint'));
    }
};
