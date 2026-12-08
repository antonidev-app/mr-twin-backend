<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Products point at a brand by its name (product_display.brand). */
class Brand extends Model
{
    protected $guarded = [];

    /**
     * The registered spelling of a brand typed on a product, registering it on
     * first use. Null for a blank name.
     */
    public static function canonical(?string $name): ?string
    {
        $name = trim((string) preg_replace('/\s+/', ' ', (string) $name));

        if ($name === '') {
            return null;
        }

        return (static::named($name)->first() ?? static::create(['name' => $name]))->name;
    }

    public function scopeNamed($query, string $name): void
    {
        $query->whereRaw('lower(name) = lower(?)', [$name]);
    }

    public function products()
    {
        return $this->hasMany(ProductDisplay::class, 'brand', 'name');
    }
}
