<?php

namespace App\Services\Accurate;

class AccuratePriceCategoryMapper
{
    /**
     * Fields requested from price-category/list.do. Corrected against the
     * real response shape once accurate:sync-price-categories --dry-run has
     * been run, same as AccurateItemMapper::fields().
     */
    public static function fields(): array
    {
        return ['id', 'name', 'defaultCategory'];
    }

    public static function toSyncedPriceCategoryAttributes(array $category): array
    {
        return [
            'accurate_id' => $category['id'],
            'name' => $category['name'] ?? null,
            'is_default' => (bool) ($category['defaultCategory'] ?? false),
            'raw_json' => $category,
            'last_synced_at' => now(),
        ];
    }
}
