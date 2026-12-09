<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            // Accounts activated by WhatsApp have no email.
            $table->string('email')->nullable()->change();
            // Contacts proven by a one-time code: they log in and decide the tier.
            // The editable `phone` column proves nothing.
            $table->string('verified_phone', 20)->nullable()->unique();
            $table->string('verified_email')->nullable()->unique();
            // A tier chosen by an admin is not replaced by the Accurate sync.
            $table->boolean('tier_set_by_admin')->default(false);
        });

        // Every tier assigned so far was assigned by hand.
        DB::table('customers')->whereNotNull('price_category_id')->update(['tier_set_by_admin' => true]);
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['verified_phone', 'verified_email', 'tier_set_by_admin']);
        });
    }
};
