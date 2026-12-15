<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The cashbook itself has no table: it is read from payments and payment account entries.
 * This adds only what had no place before: which account is the petty cash box, which
 * invoice a production job is for, and advances given to staff.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('accounts', 'is_petty_cash')) {
            Schema::table('accounts', function (Blueprint $table) {
                $table->boolean('is_petty_cash')->default(false);
            });
        }

        if (! Schema::hasColumn('production_jobs', 'sale_id')) {
            Schema::table('production_jobs', function (Blueprint $table) {
                $table->unsignedInteger('sale_id')->nullable()->index(); // transactions.id of the invoice
            });
        }

        if (! Schema::hasTable('staff_advances')) {
            Schema::create('staff_advances', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('business_id');
                $table->unsignedInteger('user_id');
                $table->string('type', 20)->comment('given, returned (cash back), salary (taken from salary)');
                $table->date('date');
                $table->decimal('amount', 22, 4);
                $table->unsignedInteger('account_id')->nullable()->comment('Payment account; empty for salary');
                $table->string('note')->nullable();
                $table->string('transaction_number')->nullable()->comment('Journal');
                $table->unsignedInteger('created_by');
                $table->timestamps();

                $table->index(['business_id', 'date']);
                $table->index(['business_id', 'user_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_advances');

        if (Schema::hasColumn('production_jobs', 'sale_id')) {
            Schema::table('production_jobs', function (Blueprint $table) {
                $table->dropIndex(['sale_id']);
                $table->dropColumn('sale_id');
            });
        }
        if (Schema::hasColumn('accounts', 'is_petty_cash')) {
            Schema::table('accounts', function (Blueprint $table) {
                $table->dropColumn('is_petty_cash');
            });
        }
    }
};
