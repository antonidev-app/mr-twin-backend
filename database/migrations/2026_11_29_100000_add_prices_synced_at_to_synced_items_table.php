<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tracks when an item's price tiers were last pulled from item/detail.do, so
     * the background price sync knows what is still pending (and doesn't retry
     * items that legitimately have no priced tier forever).
     */
    public function up(): void
    {
        Schema::table('synced_items', function (Blueprint $table) {
            $table->timestamp('prices_synced_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('synced_items', function (Blueprint $table) {
            $table->dropColumn('prices_synced_at');
        });
    }
};
