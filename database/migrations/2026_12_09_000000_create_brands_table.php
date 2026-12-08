<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brands', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('logo', 2048)->nullable();
            $table->timestamps();
        });

        // "ASUS" and "Asus" are one brand.
        DB::statement('create unique index brands_name_lower_unique on brands (lower(name))');

        // Brands already typed on products, merging spellings that differ only in case.
        $used = DB::table('product_display')->whereNotNull('brand')->orderBy('id')->pluck('brand');

        foreach ($used->map(fn ($name) => trim($name))->filter()->unique(fn ($name) => mb_strtolower($name)) as $name) {
            DB::table('brands')->insert(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('product_display')->whereRaw('lower(trim(brand)) = lower(?)', [$name])->update(['brand' => $name]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('brands');
    }
};
