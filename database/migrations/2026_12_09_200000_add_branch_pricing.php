<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Accurate prices each tier per branch. synced_item_prices holds the price of
     * Accurate's default branch; only branches that charge something else get a
     * row in synced_item_branch_prices.
     */
    public function up(): void
    {
        Schema::create('synced_item_branch_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained('synced_items')->cascadeOnDelete();
            $table->foreignId('price_category_id')->constrained('synced_price_categories')->cascadeOnDelete();
            $table->unsignedBigInteger('accurate_branch_id');
            $table->decimal('price', 15, 2);
            $table->timestamps();
            $table->unique(['item_id', 'accurate_branch_id', 'price_category_id'], 'item_branch_price_unique');
        });

        Schema::table('branches', function (Blueprint $table) {
            // The Accurate branch whose prices this warehouse sells at.
            $table->unsignedBigInteger('price_branch_id')->nullable();
            $table->string('price_branch_name')->nullable();
        });

        // Stored prices came from whichever branch was read last: fetch them again.
        DB::table('synced_items')->update(['prices_synced_at' => null]);
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn(['price_branch_id', 'price_branch_name']);
        });
        Schema::dropIfExists('synced_item_branch_prices');
    }
};
