<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('local_orders', function (Blueprint $table) {
            // Set once the company's team has entered this order into Accurate
            // by hand. From then on Accurate's own stock accounts for it.
            $table->timestamp('accurate_recorded_at')->nullable();
        });

        Schema::create('local_order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('local_order_id')->constrained()->cascadeOnDelete();
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->string('actor_type');
            $table->string('actor_name')->nullable();
            $table->text('note')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('local_order_status_histories');
        Schema::table('local_orders', function (Blueprint $table) {
            $table->dropColumn('accurate_recorded_at');
        });
    }
};
