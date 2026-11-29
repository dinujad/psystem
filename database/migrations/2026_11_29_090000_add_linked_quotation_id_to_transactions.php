<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            if (! Schema::hasColumn('transactions', 'linked_quotation_id')) {
                $table->unsignedInteger('linked_quotation_id')->nullable()->after('quotation_ref_no');
                $table->index('linked_quotation_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            if (Schema::hasColumn('transactions', 'linked_quotation_id')) {
                $table->dropColumn('linked_quotation_id');
            }
        });
    }
};
