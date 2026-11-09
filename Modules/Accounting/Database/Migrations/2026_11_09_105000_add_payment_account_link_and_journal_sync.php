<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        if (Schema::hasTable('chart_of_accounts') && ! Schema::hasColumn('chart_of_accounts', 'payment_account_id')) {
            Schema::table('chart_of_accounts', function (Blueprint $table) {
                $table->unsignedInteger('payment_account_id')->nullable()->after('payment_type_id');
                $table->index('payment_account_id');
            });
        }

        if (Schema::hasTable('account_transactions') && ! Schema::hasColumn('account_transactions', 'journal_entry_id')) {
            Schema::table('account_transactions', function (Blueprint $table) {
                $table->unsignedInteger('journal_entry_id')->nullable()->after('transfer_transaction_id');
                $table->unique('journal_entry_id');
            });
        }

        // Allow journal_manual_entry on payment-account ledger rows
        if (Schema::hasTable('account_transactions')) {
            try {
                DB::statement("ALTER TABLE account_transactions MODIFY COLUMN sub_type ENUM('opening_balance','fund_transfer','deposit','journal_manual_entry') NULL");
            } catch (\Throwable $e) {
                // SQLite / non-MySQL: ignore — sub_type may remain nullable string
            }
        }
    }

    public function down()
    {
        if (Schema::hasTable('account_transactions') && Schema::hasColumn('account_transactions', 'journal_entry_id')) {
            Schema::table('account_transactions', function (Blueprint $table) {
                $table->dropUnique(['journal_entry_id']);
                $table->dropColumn('journal_entry_id');
            });
        }

        if (Schema::hasTable('chart_of_accounts') && Schema::hasColumn('chart_of_accounts', 'payment_account_id')) {
            Schema::table('chart_of_accounts', function (Blueprint $table) {
                $table->dropIndex(['payment_account_id']);
                $table->dropColumn('payment_account_id');
            });
        }

        if (Schema::hasTable('account_transactions')) {
            try {
                DB::statement("ALTER TABLE account_transactions MODIFY COLUMN sub_type ENUM('opening_balance','fund_transfer','deposit') NULL");
            } catch (\Throwable $e) {
                // ignore
            }
        }
    }
};
