<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work left unfinished at the end of the day, OT approval, the log of sensitive actions, alerts sent,
 * help requests, skills, machines, material waste and the customer tracking link.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('work_leftovers')) {
            Schema::create('work_leftovers', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('business_id')->index();
                $table->unsignedInteger('user_id')->index();
                $table->date('day')->index(); // the day it was left
                $table->string('kind', 10); // job or todo
                $table->unsignedBigInteger('job_id')->nullable()->index();
                $table->string('stage', 40)->nullable();
                $table->unsignedBigInteger('item_id')->nullable()->index();
                $table->string('work', 300);
                $table->string('choice', 20); // continue, give, blocked, none (went without saying)
                $table->unsignedTinyInteger('percent')->nullable(); // how much is done
                $table->string('reason', 500)->nullable();
                $table->unsignedInteger('to_user_id')->nullable();
                $table->string('status', 20)->default('open')->index(); // open, done
                $table->string('outcome', 20)->nullable(); // continued, reassigned, kept, extended, finished
                $table->unsignedInteger('handled_by')->nullable();
                $table->dateTime('handled_at')->nullable();
                $table->string('note', 500)->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('ot_approvals')) {
            Schema::create('ot_approvals', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('business_id')->index();
                $table->unsignedInteger('user_id');
                $table->date('day');
                $table->string('status', 20); // approved or rejected
                $table->unsignedInteger('minutes')->nullable(); // approved minutes; empty = all of it
                $table->string('note', 500)->nullable();
                $table->unsignedInteger('by');
                $table->timestamps();
                $table->unique(['user_id', 'day']);
            });
        }
        if (! Schema::hasTable('sensitive_actions')) {
            Schema::create('sensitive_actions', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('business_id')->index();
                $table->unsignedInteger('user_id')->nullable()->index();
                $table->dateTime('at')->index();
                $table->string('kind', 30)->index(); // sale_delete, price, discount, stock, refund, payment_delete, delete, register, login
                $table->string('label', 300);
                $table->string('ref', 100)->nullable();
                $table->string('old_value', 191)->nullable();
                $table->string('new_value', 191)->nullable();
                $table->decimal('amount', 22, 4)->nullable();
                $table->string('ip', 64)->nullable();
                $table->string('url', 500)->nullable();
            });
        }
        if (! Schema::hasTable('work_alerts')) {
            Schema::create('work_alerts', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('business_id')->index();
                $table->unsignedInteger('user_id')->nullable()->index();
                $table->string('kind', 30)->index();
                $table->string('ref', 120)->unique(); // the same alert is sent once
                $table->string('text', 500);
                $table->dateTime('sent_at')->index();
            });
        }
        if (! Schema::hasTable('help_requests')) {
            Schema::create('help_requests', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('business_id')->index();
                $table->unsignedInteger('user_id')->index();
                $table->string('kind', 20); // help, material, machine
                $table->unsignedBigInteger('job_id')->nullable();
                $table->unsignedBigInteger('machine_id')->nullable();
                $table->string('note', 500)->nullable();
                $table->json('paused')->nullable(); // timers stopped by the request
                $table->string('status', 20)->default('open')->index(); // open, done
                $table->unsignedInteger('handled_by')->nullable();
                $table->dateTime('handled_at')->nullable();
                $table->string('answer', 500)->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('user_skills')) {
            Schema::create('user_skills', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('business_id')->index();
                $table->unsignedInteger('user_id');
                $table->string('skill', 100); // a section key, or machine:12
                $table->unsignedTinyInteger('level'); // 1 learning, 2 can do it, 3 expert
                $table->timestamps();
                $table->unique(['user_id', 'skill']);
            });
        }
        if (! Schema::hasTable('production_machines')) {
            Schema::create('production_machines', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('business_id')->index();
                $table->string('name', 150);
                $table->string('stage', 40)->nullable();
                $table->unsignedSmallInteger('service_days')->nullable(); // service every so many days
                $table->date('last_service')->nullable();
                $table->boolean('active')->default(1);
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('production_machine_downs')) {
            Schema::create('production_machine_downs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('machine_id')->index();
                $table->string('kind', 20)->default('broken'); // broken or service
                $table->dateTime('started_at');
                $table->dateTime('ended_at')->nullable();
                $table->string('reason', 500)->nullable();
                $table->decimal('cost', 22, 4)->default(0);
                $table->unsignedInteger('by');
                $table->unsignedInteger('ended_by')->nullable();
                $table->timestamps();
            });
        }
        if (Schema::hasTable('production_job_materials') && ! Schema::hasColumn('production_job_materials', 'waste_quantity')) {
            Schema::table('production_job_materials', function (Blueprint $table) {
                $table->decimal('waste_quantity', 14, 3)->default(0); // spoilt, part of the quantity
                $table->string('waste_reason', 300)->nullable();
            });
        }
        if (! Schema::hasColumn('production_jobs', 'track_token')) {
            Schema::table('production_jobs', function (Blueprint $table) {
                $table->string('track_token', 40)->nullable()->unique(); // the customer's tracking link
                $table->dateTime('delay_sent_at')->nullable(); // the customer was told it is late
            });
        }
    }

    public function down(): void
    {
        foreach (['work_leftovers', 'ot_approvals', 'sensitive_actions', 'work_alerts', 'help_requests', 'user_skills', 'production_machines', 'production_machine_downs'] as $table) {
            Schema::dropIfExists($table);
        }
        if (Schema::hasColumn('production_job_materials', 'waste_quantity')) {
            Schema::table('production_job_materials', fn (Blueprint $table) => $table->dropColumn(['waste_quantity', 'waste_reason']));
        }
        if (Schema::hasColumn('production_jobs', 'track_token')) {
            Schema::table('production_jobs', function (Blueprint $table) {
                $table->dropUnique(['track_token']);
                $table->dropColumn(['track_token', 'delay_sent_at']);
            });
        }
    }
};
