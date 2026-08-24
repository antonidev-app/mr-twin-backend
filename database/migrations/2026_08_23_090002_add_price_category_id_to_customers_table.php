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
        Schema::table('customers', function (Blueprint $table) {
            // Null means "no tier assigned" — customer sees the same default
            // price as an anonymous visitor (ProductDisplay::priceFor()).
            $table->foreignId('price_category_id')->nullable()->after('phone')
                ->constrained('synced_price_categories')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('price_category_id');
        });
    }
};
