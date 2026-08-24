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
     * Resolve the retail-facing price from an item/detail.do payload.
     *
     * item/list.do's `unitPrice` (what synced_items.unit_price mirrors) is
     * often 0 or a wholesale/B2B tier price — this store prices per
     * "price category" instead (detailSellingPrice, detail.do-only). The
     * category flagged `defaultCategory: true` (named "USER" in this
     * company's Accurate setup) is Accurate's own designation for the
     * general/retail price, so that's what a public storefront should show.
     * Falls back to the plain `unitPrice` field if no default-category price
     * (or no positive price at all) is found, rather than surfacing null.
     */
    public static function resolveRetailPrice(array $detail): ?float
    {
        foreach ($detail['detailSellingPrice'] ?? [] as $row) {
            $isDefault = (bool) ($row['priceCategory']['defaultCategory'] ?? false);
            $price = (float) ($row['price'] ?? 0);

            if ($isDefault && $price > 0) {
                return $price;
            }
        }

        $fallback = (float) ($detail['unitPrice'] ?? 0);

        return $fallback > 0 ? $fallback : null;
    }

    /**
     * Every priced tier from an item/detail.do payload's detailSellingPrice
     * (unlike resolveRetailPrice(), which only picks the default-category
     * row) — one row per Accurate price category this store has configured
     * a positive price for.
     *
     * @return array<int, array{accurate_id: int, name: ?string, is_default: bool, price: float}>
     */
    public static function toTierPriceRows(array $detail): array
    {
        $rows = [];

        foreach ($detail['detailSellingPrice'] ?? [] as $row) {
            $category = $row['priceCategory'] ?? null;
            $price = (float) ($row['price'] ?? 0);

            if (! $category || ! isset($category['id']) || $price <= 0) {
                continue;
            }

            $rows[] = [
                'accurate_id' => $category['id'],
                'name' => $category['name'] ?? null,
                'is_default' => (bool) ($category['defaultCategory'] ?? false),
                'price' => $price,
            ];
        }

        return $rows;
    }
}
