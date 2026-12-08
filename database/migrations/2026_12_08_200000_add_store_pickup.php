<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('local_orders', function (Blueprint $table) {
            $table->string('fulfillment_method')->default('delivery');
            // Shown to the buyer only; the cashier types it in at handover.
            $table->string('pickup_code', 6)->nullable();
            $table->text('shipping_address')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('local_orders', function (Blueprint $table) {
            $table->dropColumn(['fulfillment_method', 'pickup_code']);
        });
    }
};
