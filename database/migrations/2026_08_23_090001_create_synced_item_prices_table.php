<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('synced_item_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained('synced_items')->cascadeOnDelete();
            $table->foreignId('price_category_id')->constrained('synced_price_categories')->cascadeOnDelete();
            $table->decimal('price', 15, 2);
            $table->timestamps();

            $table->unique(['item_id', 'price_category_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('synced_item_prices');
    }
};
