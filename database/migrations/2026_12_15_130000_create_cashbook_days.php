<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Starting and ending the cashbook day: what was counted, what should have been there. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('accounts', 'is_cash_in_hand')) {
            Schema::table('accounts', function (Blueprint $table) {
                $table->boolean('is_cash_in_hand')->default(false); // counted by hand every day
            });
        }

        if (! Schema::hasTable('cashbook_days')) {
            Schema::create('cashbook_days', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('business_id');
                $table->date('date');
                $table->string('status', 10)->default('open')->comment('open, closed');
                $table->unsignedInteger('opened_by');
                $table->dateTime('opened_at');
                $table->string('opening_note')->nullable();
                $table->unsignedInteger('closed_by')->nullable();
                $table->dateTime('closed_at')->nullable();
                $table->string('closing_note')->nullable();
                $table->text('history')->nullable()->comment('JSON: each time the day was reopened, by whom and why');
                $table->timestamps();

                $table->unique(['business_id', 'date']);
            });
        }

        if (! Schema::hasTable('cashbook_day_lines')) {
            Schema::create('cashbook_day_lines', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('day_id');
                $table->unsignedInteger('account_id');
                $table->string('name');
                $table->boolean('is_cash')->default(false);
                $table->decimal('opening_expected', 22, 4)->default(0);
                $table->decimal('opening', 22, 4)->default(0)->comment('Counted for cash, system balance for banks');
                $table->decimal('money_in', 22, 4)->nullable()->comment('Saved when the day is closed');
                $table->decimal('money_out', 22, 4)->nullable();
                $table->decimal('closing_expected', 22, 4)->nullable();
                $table->decimal('closing', 22, 4)->nullable()->comment('Counted cash, or the bank balance if it was checked');
                $table->string('reason')->nullable()->comment('Why closing differs from closing_expected');
                $table->text('notes_count')->nullable()->comment('JSON: how many of each note');
                $table->string('opening_txn')->nullable()->comment('Journal that corrected the account at the start');
                $table->string('closing_txn')->nullable()->comment('Journal that corrected the account at the end');

                $table->unique(['day_id', 'account_id']);
                $table->foreign('day_id')->references('id')->on('cashbook_days')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cashbook_day_lines');
        Schema::dropIfExists('cashbook_days');

        if (Schema::hasColumn('accounts', 'is_cash_in_hand')) {
            Schema::table('accounts', function (Blueprint $table) {
                $table->dropColumn('is_cash_in_hand');
            });
        }
    }
};
