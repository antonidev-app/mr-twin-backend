<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class ProductDisplay extends Model
{
    protected $table = 'product_display';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_published' => 'boolean',
            'images' => 'array',
            'sort_order' => 'integer',
            'price_override' => 'decimal:2',
        ];
    }

    public function item()
    {
        return $this->belongsTo(SyncedItem::class, 'item_id');
    }

    protected function effectiveName(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->display_name ?? $this->item?->name,
        );
    }

    protected function effectivePrice(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->price_override ?? $this->item?->unit_price,
        );
    }

    /**
     * Tier-aware price: a customer with a price_category_id sees that tier's
     * synced_item_prices row (if Accurate has one) instead of the general
     * effective_price. No tier, no matching row, or price <= 0 all fall back
     * to effective_price — same as guests get today.
     */
    public function priceFor(?Customer $customer): ?float
    {
        if ($customer?->price_category_id) {
            $tierPrice = $this->item?->tierPrices
                ->firstWhere('price_category_id', $customer->price_category_id);

            if ($tierPrice && (float) $tierPrice->price > 0) {
                return (float) $tierPrice->price;
            }
        }

        return $this->effective_price;
    }
}
