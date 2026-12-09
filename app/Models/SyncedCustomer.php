<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SyncedCustomer extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'suspended' => 'boolean',
            'tier_conflict' => 'boolean',
            'synced_at' => 'datetime',
        ];
    }

    public function priceCategory()
    {
        return $this->belongsTo(SyncedPriceCategory::class, 'price_category_id');
    }
}
