<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A branch is an Accurate warehouse plus what the storefront needs to
        // know about it. Accurate's own "branch" also covers marketplace
        // channels, so stock is tied to the warehouse instead.
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('accurate_warehouse_id')->unique();
            $table->string('warehouse_name');
            $table->boolean('warehouse_suspended')->default(false);
            $table->string('name');
            $table->string('address', 500)->nullable();
            $table->string('city')->nullable();
            $table->string('phone', 30)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->boolean('is_active')->default(false);
            $table->timestamp('stock_synced_at')->nullable();
            $table->timestamps();
        });

        // Only items the branch actually has: no row means no stock.
        Schema::create('branch_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('synced_items')->cascadeOnDelete();
            $table->decimal('quantity', 15, 2);
            $table->unique(['branch_id', 'item_id']);
            $table->index('item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_stocks');
        Schema::dropIfExists('branches');
    }
};
