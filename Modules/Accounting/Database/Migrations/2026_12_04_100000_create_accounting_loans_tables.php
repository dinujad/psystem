<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business loans (money the business borrows).
 *
 * The loan tables hold the loan's terms and repayment history only.
 * Money is always recorded in journal_entries: each loan gets its own
 * liability account in chart_of_accounts, and its outstanding balance is
 * read from that account, so the Balance Sheet, Trial Balance and Ledger
 * stay correct without any extra reporting code.
 */
return new class extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('accounting_loans')) {
            Schema::create('accounting_loans', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('business_id')->index();
                $table->unsignedInteger('location_id')->nullable();
                $table->string('loan_no', 50);
                $table->string('lender_name');
                $table->string('lender_type', 30)->default('bank');
                $table->string('facility_ref')->nullable();

                // For a new loan: amount received. For a loan that already existed
                // before it was added here: the balance still owed on start_date.
                $table->decimal('principal_amount', 22, 4);
                $table->decimal('original_amount', 22, 4)->nullable();
                $table->boolean('is_existing_loan')->default(0);

                $table->decimal('interest_rate', 8, 4)->default(0);
                $table->string('interest_method', 20)->default('reducing');
                $table->unsignedSmallInteger('term_months')->nullable();
                $table->date('start_date');
                $table->date('first_installment_date')->nullable();

                $table->unsignedBigInteger('liability_account_id');
                $table->unsignedBigInteger('interest_account_id')->nullable();
                $table->unsignedBigInteger('charges_account_id')->nullable();
                $table->unsignedBigInteger('received_account_id');
                $table->string('disbursement_txn_no')->nullable();

                $table->string('status', 20)->default('active');
                $table->date('closed_at')->nullable();
                $table->text('notes')->nullable();
                $table->unsignedInteger('created_by')->nullable();
                $table->timestamps();

                $table->unique(['business_id', 'loan_no']);
                $table->index('liability_account_id');
            });
        }

        if (! Schema::hasTable('accounting_loan_payments')) {
            Schema::create('accounting_loan_payments', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('loan_id')->index();
                $table->unsignedInteger('business_id')->index();
                $table->date('payment_date');
                $table->decimal('principal_amount', 22, 4)->default(0);
                $table->decimal('interest_amount', 22, 4)->default(0);
                $table->decimal('charges_amount', 22, 4)->default(0);
                $table->decimal('total_amount', 22, 4)->default(0);
                $table->unsignedBigInteger('paid_from_account_id');
                $table->string('reference')->nullable();
                $table->text('notes')->nullable();
                $table->string('journal_txn_no')->nullable();
                $table->unsignedInteger('created_by')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('accounting_loan_payments');
        Schema::dropIfExists('accounting_loans');
    }
};
