<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * issued_cheques: cheques we gave that are not tied to a purchase in the system
 * (old supplier bills, rent, ...). Purchase cheques stay on inventory_purchase_payments,
 * which gets the columns needed to cancel a returned cheque.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('issued_cheques')) {
            Schema::create('issued_cheques', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('business_id');
                $table->unsignedInteger('contact_id')->nullable();
                $table->string('payee');
                $table->string('cheque_number', 60);
                $table->date('cheque_date');
                $table->date('issue_date');
                $table->decimal('amount', 22, 4);
                $table->unsignedInteger('account_id')->nullable()->comment('Payment account (bank) the cheque is drawn on');
                $table->string('purpose', 30)->comment('old_bill, supplier_balance, account');
                $table->unsignedInteger('debit_account_id')->comment('chart_of_accounts.id: what the cheque was for');
                $table->string('status', 20)->default('pending')->comment('pending, cleared, returned, settled, void');
                $table->date('settled_on')->nullable()->comment('Date the bank paid it, or it was paid another way');
                $table->string('settle_method', 20)->nullable();
                $table->unsignedInteger('settle_account_id')->nullable();
                $table->string('settle_reference', 80)->nullable();
                $table->date('returned_on')->nullable();
                $table->string('return_reason')->nullable();
                $table->string('issue_txn_no')->nullable();
                $table->string('settle_txn_no')->nullable();
                $table->string('note')->nullable();
                $table->unsignedInteger('created_by');
                $table->timestamps();

                $table->index(['business_id', 'status', 'cheque_date']);
                $table->index(['business_id', 'cheque_number']);
            });
        }

        if (Schema::hasTable('inventory_purchase_payments')) {
            Schema::table('inventory_purchase_payments', function (Blueprint $table) {
                if (! Schema::hasColumn('inventory_purchase_payments', 'cheque_cancelled_at')) {
                    $table->dateTime('cheque_cancelled_at')->nullable();
                }
                if (! Schema::hasColumn('inventory_purchase_payments', 'cheque_return_reason')) {
                    $table->string('cheque_return_reason')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('issued_cheques');

        if (Schema::hasTable('inventory_purchase_payments')) {
            Schema::table('inventory_purchase_payments', function (Blueprint $table) {
                foreach (['cheque_cancelled_at', 'cheque_return_reason'] as $column) {
                    if (Schema::hasColumn('inventory_purchase_payments', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
