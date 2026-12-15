<?php

use App\DeliveryParcel;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('delivery_settings')) {
            Schema::create('delivery_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('business_id')->unique();
                $table->json('data');
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('delivery_parcels', 'state')) {
            Schema::table('delivery_parcels', function (Blueprint $table) {
                $table->string('state', 20)->default('pending')->index(); // pending, transit, delivered, failed
                $table->string('brand', 32)->nullable();
                $table->string('zone', 20)->nullable();
                $table->decimal('length_cm', 8, 2)->nullable();
                $table->decimal('width_cm', 8, 2)->nullable();
                $table->decimal('height_cm', 8, 2)->nullable();
                $table->unsignedInteger('billed_weight')->nullable();
                $table->decimal('courier_fee', 22, 4)->nullable();      // what Fardar charges us
                $table->decimal('cod_commission', 22, 4)->nullable();
                $table->decimal('customer_charge', 22, 4)->nullable();  // what the customer pays for delivery
                $table->string('charge_payer', 20)->nullable();         // customer, us, included
            });
        }

        foreach (DB::table('delivery_parcels')->distinct()->pluck('current_status') as $status) {
            DB::table('delivery_parcels')
                ->when($status === null, function ($q) {
                    $q->whereNull('current_status');
                }, function ($q) use ($status) {
                    $q->where('current_status', $status);
                })
                ->update(['state' => DeliveryParcel::stateOf($status)]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_settings');
        Schema::table('delivery_parcels', function (Blueprint $table) {
            $table->dropColumn([
                'state', 'brand', 'zone', 'length_cm', 'width_cm', 'height_cm', 'billed_weight',
                'courier_fee', 'cod_commission', 'customer_charge', 'charge_payer',
            ]);
        });
    }
};
