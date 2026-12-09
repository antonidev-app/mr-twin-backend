<?php

namespace Tests\Feature\Catalog;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\ProductDisplay;
use App\Models\SyncedItem;
use App\Models\SyncedPriceCategory;
use App\Services\Accurate\TierPriceSyncer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BranchPricingTest extends TestCase
{
    use RefreshDatabase;

    private function priceRow(int $branch, int $category, float $price): array
    {
        return [
            'price' => $price,
            'unit' => ['id' => 50],
            'branch' => ['id' => $branch, 'defaultBranch' => $branch === 1],
            'priceCategory' => ['id' => $category, 'name' => $category === 50 ? 'USER' : 'RESELLER', 'defaultCategory' => $category === 50],
        ];
    }

    private function product(): ProductDisplay
    {
        $item = SyncedItem::create(['accurate_id' => 1, 'sku' => 'SKU-1', 'name' => 'Produk']);

        app(TierPriceSyncer::class)->store($item->id, ['unit1Id' => 50, 'detailSellingPrice' => [
            // Branch 2 comes first: it must not become the general price.
            $this->priceRow(2, 50, 110_000),
            $this->priceRow(2, 2700, 90_000),
            $this->priceRow(1, 50, 100_000),
            $this->priceRow(1, 2700, 90_000),
            $this->priceRow(3, 50, 0),
            // A price per box, not per piece.
            ['unit' => ['id' => 99]] + $this->priceRow(1, 50, 900_000),
        ]]);

        // The old copy on the product no longer outranks the synced price.
        return ProductDisplay::create(['item_id' => $item->id, 'is_published' => true, 'price_override' => 100_000]);
    }

    private function branch(int $warehouse, ?int $priceBranch): Branch
    {
        return Branch::create([
            'accurate_warehouse_id' => $warehouse,
            'warehouse_name' => "W{$warehouse}",
            'name' => "Toko {$warehouse}",
            'is_active' => true,
            'price_branch_id' => $priceBranch,
        ]);
    }

    public function test_only_prices_that_differ_from_the_default_branch_are_stored(): void
    {
        $item = $this->product()->item;

        $this->assertSame(2, $item->tierPrices()->count());
        $this->assertSame([2], $item->branchPrices()->pluck('accurate_branch_id')->all());
    }

    public function test_the_price_follows_the_branch(): void
    {
        $product = $this->product();
        $dearer = $this->branch(10, 2);
        $same = $this->branch(11, 3);
        $unmapped = $this->branch(12, null);
        $url = "/api/catalog/products/{$product->id}";

        $this->getJson($url)->assertJsonPath('data.price', 100000);
        $this->getJson("{$url}?branch_id={$dearer->id}")->assertJsonPath('data.price', 110000);
        $this->getJson("{$url}?branch_id={$same->id}")->assertJsonPath('data.price', 100000);
        $this->getJson("{$url}?branch_id={$unmapped->id}")->assertJsonPath('data.price', 100000);
    }

    public function test_a_tier_price_wins_over_the_branch_retail_price(): void
    {
        $product = $this->product();
        $dearer = $this->branch(10, 2);
        $reseller = Customer::factory()->create([
            'price_category_id' => SyncedPriceCategory::firstWhere('accurate_id', 2700)->id,
        ]);

        $this->actingAs($reseller, 'sanctum')
            ->getJson("/api/catalog/products/{$product->id}?branch_id={$dearer->id}")
            ->assertJsonPath('data.price', 90000);
    }
}
