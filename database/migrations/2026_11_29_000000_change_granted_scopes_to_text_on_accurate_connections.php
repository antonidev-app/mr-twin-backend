<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The full scope list requested from Accurate can exceed 255 characters.
     */
    public function up(): void
    {
        Schema::table('accurate_connections', function (Blueprint $table) {
            $table->text('granted_scopes')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('accurate_connections', function (Blueprint $table) {
            $table->string('granted_scopes')->nullable()->change();
        });
    }
};
