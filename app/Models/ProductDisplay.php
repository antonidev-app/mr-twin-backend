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

    protected static function booted(): void
    {
        // Every way of saving a product goes through the brand list.
        static::saving(function (ProductDisplay $product) {
            if ($product->isDirty('brand')) {
                $product->brand = Brand::canonical($product->brand);
            }
        });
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

        // Guests (and customers without a tier) get the default price category
        // ("USER"): the curated override first, then the synced default tier row.
        if ($this->price_override !== null) {
            return (float) $this->price_override;
        }

        $defaultTier = $this->item?->tierPrices
            ->first(fn ($tierPrice) => $tierPrice->priceCategory?->is_default && (float) $tierPrice->price > 0);

        return $defaultTier ? (float) $defaultTier->price : $this->effective_price;
    }
}
