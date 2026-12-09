<?php

namespace App\Services\Accurate;

class AccurateItemMapper
{
    /**
     * Fields requested from item/list.do. Corrected against the real
     * response shape once accurate:sync-items --dry-run has been run
     * (see plan Open Question #4).
     */
    public static function fields(): array
    {
        return [
            'id', 'no', 'name', 'unitPrice', 'availableToSell',
            'itemType', 'itemCategory', 'suspended',
        ];
    }

    public static function toSyncedItemAttributes(array $item): array
    {
        return [
            'accurate_id' => $item['id'],
            'sku' => $item['no'] ?? null,
            'name' => $item['name'] ?? null,
            'unit_price' => $item['unitPrice'] ?? null,
            'stock' => $item['availableToSell'] ?? null,
            'item_type' => $item['itemType'] ?? null,
            'category_id' => self::extractCategoryId($item),
            'suspended' => (bool) ($item['suspended'] ?? false),
            'raw_json' => $item,
            'last_synced_at' => now(),
        ];
    }

    protected static function extractCategoryId(array $item): ?int
    {
        if (isset($item['itemCategoryId'])) {
            return (int) $item['itemCategoryId'];
        }

        if (isset($item['itemCategory']['id'])) {
            return (int) $item['itemCategory']['id'];
        }

        return null;
    }

    /**
     * The general price from an item/detail.do payload.
     *
     * item/list.do's `unitPrice` (what synced_items.unit_price mirrors) is
     * often 0 or a wholesale/B2B tier price — this store prices per "price
     * category" instead (detailSellingPrice, detail.do-only). The category
     * flagged `defaultCategory` (named "USER" here) is the retail price, taken
     * at Accurate's default branch. Falls back to `unitPrice` rather than null.
     */
    public static function resolveRetailPrice(array $detail): ?float
    {
        foreach (self::toPriceRows($detail) as $row) {
            if ($row['branch_id'] === null && $row['is_default']) {
                return $row['price'];
            }
        }

        $fallback = (float) ($detail['unitPrice'] ?? 0);

        return $fallback > 0 ? $fallback : null;
    }

    /**
     * Positive prices from detailSellingPrice, which has one row per branch and
     * price category. `branch_id` null is the price at Accurate's default
     * branch; other branches are listed only where they charge something else.
     *
     * @return array<int, array{accurate_id: int, name: ?string, is_default: bool, price: float, branch_id: ?int}>
     */
    public static function toPriceRows(array $detail): array
    {
        $baseUnit = $detail['unit1Id'] ?? null;
        $base = [];
        $others = [];

        foreach ($detail['detailSellingPrice'] ?? [] as $row) {
            $category = $row['priceCategory'] ?? null;
            $price = (float) ($row['price'] ?? 0);
            $otherUnit = $baseUnit && isset($row['unit']['id']) && $row['unit']['id'] != $baseUnit;

            if (! isset($category['id']) || $price <= 0 || $otherUnit) {
                continue;
            }

            $branch = $row['branch'] ?? null;
            $isBase = ! $branch || ($branch['defaultBranch'] ?? false);

            $entry = [
                'accurate_id' => $category['id'],
                'name' => $category['name'] ?? null,
                'is_default' => (bool) ($category['defaultCategory'] ?? false),
                'price' => $price,
                'branch_id' => $isBase ? null : (int) $branch['id'],
            ];

            if ($isBase) {
                $base[$category['id']] = $entry;
            } else {
                $others[$branch['id'].'-'.$category['id']] = $entry;
            }
        }

        $differing = array_filter($others, fn ($entry) => $entry['price'] !== ($base[$entry['accurate_id']]['price'] ?? null));

        return [...array_values($base), ...array_values($differing)];
    }
}
