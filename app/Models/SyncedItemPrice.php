<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SyncedItemPrice extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
        ];
    }

    public function item()
    {
        return $this->belongsTo(SyncedItem::class, 'item_id');
    }

    public function priceCategory()
    {
        return $this->belongsTo(SyncedPriceCategory::class, 'price_category_id');
    }
}
