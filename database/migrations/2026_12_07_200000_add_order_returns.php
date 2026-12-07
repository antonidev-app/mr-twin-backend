<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('local_orders', function (Blueprint $table) {
            // Start of the return window.
            $table->timestamp('completed_at')->nullable();
        });
        DB::table('local_orders')->where('status', 'completed')->update(['completed_at' => DB::raw('updated_at')]);

        Schema::table('local_order_items', function (Blueprint $table) {
            // Returned units that are sellable again, so no longer reserved.
            $table->decimal('restocked_quantity', 15, 2)->default(0);
        });

        Schema::create('order_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('local_order_id')->constrained()->cascadeOnDelete();
            $table->string('return_number')->unique();
            $table->string('status')->default('requested')->index();
            $table->string('reason');
            $table->text('description')->nullable();
            $table->json('photos');
            $table->text('admin_note')->nullable();
            $table->decimal('refund_amount', 15, 2);
            $table->timestamp('received_at')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();
        });

        Schema::create('order_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_return_id')->constrained()->cascadeOnDelete();
            $table->foreignId('local_order_item_id')->constrained()->cascadeOnDelete();
            $table->decimal('quantity', 15, 2);
            $table->boolean('restockable')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_return_items');
        Schema::dropIfExists('order_returns');
        Schema::table('local_order_items', function (Blueprint $table) {
            $table->dropColumn('restocked_quantity');
        });
        Schema::table('local_orders', function (Blueprint $table) {
            $table->dropColumn('completed_at');
        });
    }
};
