<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where each person is in the system now. One row per person.
        if (! Schema::hasTable('user_presences')) {
            Schema::create('user_presences', function (Blueprint $table) {
                $table->unsignedInteger('user_id')->primary();
                $table->unsignedInteger('business_id')->index();
                $table->string('page', 200)->nullable();
                $table->string('url', 500)->nullable();
                $table->dateTime('page_at')->nullable(); // when this page was opened
                $table->string('last_action', 200)->nullable();
                $table->dateTime('last_action_at')->nullable();
                $table->dateTime('last_seen_at')->nullable(); // the browser is open
                $table->dateTime('last_input_at')->nullable(); // mouse, keys or a click
            });
        }
        // Pages opened and things saved, for the timeline of a day.
        if (! Schema::hasTable('user_activity_logs')) {
            Schema::create('user_activity_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('business_id');
                $table->unsignedInteger('user_id');
                $table->dateTime('at');
                $table->string('kind', 10); // page or action
                $table->string('label', 200);
                $table->string('url', 500)->nullable();
                $table->index(['user_id', 'at']);
                $table->index(['business_id', 'at']);
            });
        }
        // Time somebody was really using the system: mouse or keys at least once a minute.
        if (! Schema::hasTable('user_activity_spans')) {
            Schema::create('user_activity_spans', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('business_id');
                $table->unsignedInteger('user_id');
                $table->dateTime('started_at');
                $table->dateTime('ended_at');
                $table->index(['user_id', 'ended_at']);
                $table->index(['business_id', 'started_at']);
            });
        }
    }

    public function down(): void
    {
        foreach (['user_presences', 'user_activity_logs', 'user_activity_spans'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
