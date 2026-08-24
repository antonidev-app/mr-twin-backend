<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SyncedPriceCategory extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'raw_json' => 'array',
            'is_default' => 'boolean',
            'last_synced_at' => 'datetime',
        ];
    }

    public function itemPrices()
    {
        return $this->hasMany(SyncedItemPrice::class, 'price_category_id');
    }
}
