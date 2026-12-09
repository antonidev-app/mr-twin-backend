<?php

namespace App\Services\Accurate;

use App\Models\SyncedItem;
use App\Models\SyncedItemBranchPrice;
use App\Models\SyncedItemPrice;
use App\Models\SyncedPriceCategory;
use Illuminate\Support\Facades\DB;

class TierPriceSyncer
{
    /**
     * Replace an item's local prices with those in an item/detail.do payload.
     * Local writes only — Accurate is never modified.
     */
    public function store(int $itemId, array $detail): void
    {
        // A payload without the list says nothing about prices.
        if (! isset($detail['detailSellingPrice'])) {
            return;
        }

        DB::transaction(function () use ($itemId, $detail) {
            // Two checkouts of one item must not both replace its rows at once.
            SyncedItem::whereKey($itemId)->lockForUpdate()->first(['id']);

            $categories = [];
            $base = [];
            $branches = [];

            foreach (AccurateItemMapper::toPriceRows($detail) as $row) {
                $categories[$row['accurate_id']] ??= SyncedPriceCategory::query()->updateOrCreate(
                    ['accurate_id' => $row['accurate_id']],
                    ['name' => $row['name'], 'is_default' => $row['is_default']],
                )->id;

                $attributes = [
                    'item_id' => $itemId,
                    'price_category_id' => $categories[$row['accurate_id']],
                    'price' => $row['price'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                if ($row['branch_id'] === null) {
                    $base[] = $attributes;
                } else {
                    $branches[] = $attributes + ['accurate_branch_id' => $row['branch_id']];
                }
            }

            SyncedItemPrice::where('item_id', $itemId)->delete();
            SyncedItemBranchPrice::where('item_id', $itemId)->delete();
            SyncedItemPrice::insert($base);
            SyncedItemBranchPrice::insert($branches);
        });
    }
}
