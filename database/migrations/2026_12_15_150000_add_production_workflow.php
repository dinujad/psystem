<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->addColumns('production_jobs', [
            'route' => fn (Blueprint $t) => $t->json('route')->nullable(), // sections this job goes through; null = all
            'status' => fn (Blueprint $t) => $t->string('status', 20)->default('active')->index(), // active, hold, cancelled
            'hold_reason' => fn (Blueprint $t) => $t->string('hold_reason', 60)->nullable(),
            'status_note' => fn (Blueprint $t) => $t->text('status_note')->nullable(),
            'status_at' => fn (Blueprint $t) => $t->dateTime('status_at')->nullable(),
            'parent_job_id' => fn (Blueprint $t) => $t->unsignedBigInteger('parent_job_id')->nullable()->index(), // part of this job
            'customer_ready_at' => fn (Blueprint $t) => $t->dateTime('customer_ready_at')->nullable(),
            'customer_out_at' => fn (Blueprint $t) => $t->dateTime('customer_out_at')->nullable(),
            'no_auto_link' => fn (Blueprint $t) => $t->boolean('no_auto_link')->default(0), // somebody unlinked the invoice by hand
        ]);
        $this->addColumns('production_job_stages', [
            'is_rework' => fn (Blueprint $t) => $t->boolean('is_rework')->default(0),
        ]);
        $this->addColumns('production_stage_approvals', [
            'type' => fn (Blueprint $t) => $t->string('type', 20)->default('move'), // move, skip, return, cancel
        ]);
        $this->addColumns('production_material_requests', [
            'stage' => fn (Blueprint $t) => $t->string('stage', 40)->default('production'),
        ]);
        $this->addColumns('delivery_parcels', [
            'production_job_id' => fn (Blueprint $t) => $t->unsignedBigInteger('production_job_id')->nullable()->index(),
        ]);

        if (! Schema::hasTable('production_work_sessions')) {
            Schema::create('production_work_sessions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('job_id')->index();
                $table->unsignedBigInteger('stage_id')->index(); // production_job_stages.id
                $table->unsignedInteger('user_id');
                $table->dateTime('started_at');
                $table->dateTime('ended_at')->nullable();
                $table->boolean('auto_ended')->default(0); // closed by the system, not by the person
                $table->index(['user_id', 'ended_at']);
            });
        }
        if (! Schema::hasTable('production_job_items')) {
            Schema::create('production_job_items', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('job_id')->index();
                $table->string('name', 200);
                $table->decimal('quantity', 22, 4)->default(1);
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('production_reworks')) {
            Schema::create('production_reworks', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('job_id')->index();
                $table->string('from_stage', 40);
                $table->string('to_stage', 40);
                $table->text('reason');
                $table->string('fault_stage', 40)->nullable();
                $table->unsignedInteger('fault_user_id')->nullable();
                $table->decimal('loss_amount', 22, 4)->default(0);
                $table->unsignedInteger('created_by');
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('production_job_events')) {
            Schema::create('production_job_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('job_id')->index();
                $table->string('text', 500);
                $table->unsignedInteger('user_id')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        foreach (['production_work_sessions', 'production_job_items', 'production_reworks', 'production_job_events'] as $table) {
            Schema::dropIfExists($table);
        }
        $columns = [
            'production_jobs' => ['route', 'status', 'hold_reason', 'status_note', 'status_at', 'parent_job_id', 'customer_ready_at', 'customer_out_at', 'no_auto_link'],
            'production_job_stages' => ['is_rework'],
            'production_stage_approvals' => ['type'],
            'production_material_requests' => ['stage'],
            'delivery_parcels' => ['production_job_id'],
        ];
        foreach ($columns as $table => $names) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn($names));
        }
    }

    private function addColumns(string $table, array $columns): void
    {
        foreach ($columns as $name => $add) {
            if (! Schema::hasColumn($table, $name)) {
                Schema::table($table, fn (Blueprint $t) => $add($t));
            }
        }
    }
};
