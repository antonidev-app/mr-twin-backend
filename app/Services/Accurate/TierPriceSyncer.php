<?php

namespace App\Services\Accurate;

use App\Models\SyncedItemPrice;
use App\Models\SyncedPriceCategory;

class TierPriceSyncer
{
    /**
     * Persist every priced tier from an item/detail.do payload into the local
     * mirror tables. Local writes only — Accurate is never modified.
     */
    public function store(int $itemId, array $detail): void
    {
        foreach (AccurateItemMapper::toTierPriceRows($detail) as $row) {
            $category = SyncedPriceCategory::query()->updateOrCreate(
                ['accurate_id' => $row['accurate_id']],
                ['name' => $row['name'], 'is_default' => $row['is_default']],
            );

            SyncedItemPrice::query()->updateOrCreate(
                ['item_id' => $itemId, 'price_category_id' => $category->id],
                ['price' => $row['price']],
            );
        }
    }
}
