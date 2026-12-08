<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Null for orders placed before branches existed.
        Schema::table('local_orders', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->string('branch_name')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('local_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('branch_id');
            $table->dropColumn('branch_name');
        });
    }
};
