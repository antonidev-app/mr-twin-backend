<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class SyncedItem extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'raw_json' => 'array',
            'suspended' => 'boolean',
            'unit_price' => 'decimal:2',
            'stock' => 'decimal:2',
            'last_synced_at' => 'datetime',
        ];
    }

    public function productDisplay()
    {
        return $this->hasOne(ProductDisplay::class, 'item_id');
    }

    /**
     * synced_items.category_id holds Accurate's category id, i.e.
     * synced_categories.accurate_id (not its primary key).
     */
    public function category()
    {
        return $this->belongsTo(SyncedCategory::class, 'category_id', 'accurate_id');
    }

    public function tierPrices()
    {
        return $this->hasMany(SyncedItemPrice::class, 'item_id');
    }

    public function orderItems()
    {
        return $this->hasMany(LocalOrderItem::class, 'item_id');
    }

    /** Adds `reserved_quantity`: units held by storefront orders. */
    public function scopeWithReservedQuantity($query): void
    {
        $query->withSum([
            'orderItems as reserved_quantity' => fn ($q) => $q->whereHas('order', fn ($o) => $o->holdingStock()),
        ], DB::raw('quantity - restocked_quantity'));
    }
}
