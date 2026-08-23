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
        Schema::table('product_display', function (Blueprint $table) {
            // synced_items.unit_price mirrors Accurate's item/list.do `unitPrice`
            // field, which several sellers (including this store) leave blank
            // and price entirely through per-category selling prices instead
            // (item/detail.do `detailSellingPrice`, list.do doesn't return it).
            // This column holds the resolved retail-facing price (Accurate's
            // `defaultCategory` price tier) for curated products, so the
            // storefront never shows a wholesale/government/dealer tier price
            // or a blank Rp 0 — and it survives the next raw sync untouched,
            // same as display_name/description/etc.
            $table->decimal('price_override', 15, 2)->nullable()->after('brand');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('product_display', function (Blueprint $table) {
            $table->dropColumn('price_override');
        });
    }
};
