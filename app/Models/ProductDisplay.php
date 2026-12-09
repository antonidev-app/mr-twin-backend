<?php

namespace App\Models;

use Closure;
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
     * What this customer pays at a branch, for both the catalog and checkout.
     * Their tier's price, else the default tier's ("USER"), else the copy kept
     * on this record. `$priceBranchId` is the Accurate branch being sold from;
     * without one, or where it charges the same, the default branch's price.
     */
    public function priceFor(?Customer $customer, ?int $priceBranchId = null): ?float
    {
        if ($customer?->price_category_id) {
            $price = $this->syncedPrice(
                fn ($row) => $row->price_category_id === $customer->price_category_id,
                $priceBranchId,
            );

            if ($price !== null) {
                return $price;
            }
        }

        return $this->syncedPrice(fn ($row) => (bool) $row->priceCategory?->is_default, $priceBranchId)
            ?? $this->effective_price;
    }

    private function syncedPrice(Closure $matches, ?int $priceBranchId): ?float
    {
        $usable = fn ($row) => (float) $row->price > 0 && $matches($row);

        $row = ($priceBranchId
            ? $this->item?->branchPrices->where('accurate_branch_id', $priceBranchId)->first($usable)
            : null) ?? $this->item?->tierPrices->first($usable);

        return $row ? (float) $row->price : null;
    }
}
