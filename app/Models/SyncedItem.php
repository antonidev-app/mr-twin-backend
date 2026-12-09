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

    public function branchPrices()
    {
        return $this->hasMany(SyncedItemBranchPrice::class, 'item_id');
    }

    public function tierPrices()
    {
        return $this->hasMany(SyncedItemPrice::class, 'item_id');
    }

    public function orderItems()
    {
        return $this->hasMany(LocalOrderItem::class, 'item_id');
    }

    public function branchStocks()
    {
        return $this->hasMany(BranchStock::class, 'item_id');
    }

    /** Adds `reserved_quantity`: units held by storefront orders. */
    public function scopeWithReservedQuantity($query): void
    {
        $query->withSum([
            'orderItems as reserved_quantity' => fn ($q) => $q->whereHas('order', fn ($o) => $o->holdingStock()),
        ], DB::raw('quantity - restocked_quantity'));
    }

    /** Adds `branch_quantity` and `branch_reserved_quantity` for one branch. */
    public function scopeWithBranchStock($query, int $branchId): void
    {
        $query->withSum([
            'branchStocks as branch_quantity' => fn ($q) => $q->where('branch_id', $branchId),
        ], 'quantity')->withSum([
            'orderItems as branch_reserved_quantity' => fn ($q) => $q->whereHas(
                'order',
                fn ($o) => $o->holdingStock()->where('branch_id', $branchId),
            ),
        ], DB::raw('quantity - restocked_quantity'));
    }

    /**
     * What can still be sold given Accurate's all-warehouse figure `$total`
     * and, when buying from a branch, what is physically in it. The total is
     * kept as a ceiling because it also accounts for Accurate's own orders.
     * Needs the attributes added by the scopes above.
     */
    public function sellable(float $total, ?float $inBranch = null): float
    {
        $free = $total - (float) $this->reserved_quantity;

        if ($inBranch !== null) {
            $free = min($free, $inBranch - (float) $this->branch_reserved_quantity);
        }

        return max(0, $free);
    }
}
