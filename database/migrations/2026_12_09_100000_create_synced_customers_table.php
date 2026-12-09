<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Copy of Accurate's customers. These are not login accounts (those live in
     * `customers`); only what is needed to match a person and price their orders.
     */
    public function up(): void
    {
        Schema::create('synced_customers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('accurate_id')->unique();
            $table->string('customer_no')->nullable();
            $table->text('name')->nullable()->index();
            // Normalised; null when Accurate's value is not usable for login.
            $table->string('email')->nullable()->index();
            $table->string('phone', 20)->nullable()->index();
            $table->foreignId('price_category_id')->nullable()->index()
                ->constrained('synced_price_categories')->nullOnDelete();
            $table->boolean('suspended')->default(false);
            // Another active customer has the same phone or email but another tier.
            $table->boolean('tier_conflict')->default(false)->index();
            $table->timestamp('synced_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('synced_customers');
    }
};
