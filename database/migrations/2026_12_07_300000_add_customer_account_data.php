<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('company_name')->nullable();
            $table->string('tax_id', 30)->nullable();
            $table->text('company_address')->nullable();
        });

        Schema::table('local_orders', function (Blueprint $table) {
            // Snapshot of who the order was bought for.
            $table->string('company_name')->nullable();
            $table->string('tax_id', 30)->nullable();
        });

        Schema::create('customer_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('label', 50);
            $table->string('recipient_name');
            $table->string('phone', 50);
            $table->text('address');
            $table->foreignId('shipping_zone_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        // Separate from the admins' table: both are keyed by email alone.
        Schema::create('customer_password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_password_reset_tokens');
        Schema::dropIfExists('customer_addresses');
        Schema::table('local_orders', function (Blueprint $table) {
            $table->dropColumn(['company_name', 'tax_id']);
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['company_name', 'tax_id', 'company_address']);
        });
    }
};
