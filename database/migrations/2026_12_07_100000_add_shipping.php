<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipping_zones', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->decimal('rate', 15, 2);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('local_orders', function (Blueprint $table) {
            // Snapshots, not a foreign key: changing a rate must not rewrite old orders.
            $table->string('shipping_zone_name')->nullable();
            $table->decimal('shipping_cost', 15, 2)->default(0);
            $table->string('courier')->nullable();
            $table->string('tracking_number')->nullable();
            $table->timestamp('shipped_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('local_orders', function (Blueprint $table) {
            $table->dropColumn(['shipping_zone_name', 'shipping_cost', 'courier', 'tracking_number', 'shipped_at']);
        });
        Schema::dropIfExists('shipping_zones');
    }
};
