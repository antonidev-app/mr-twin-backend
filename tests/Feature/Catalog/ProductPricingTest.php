<?php

namespace Tests\Feature\Catalog;

use App\Models\Customer;
use App\Models\ProductDisplay;
use App\Models\SyncedItem;
use App\Models\SyncedItemPrice;
use App\Models\SyncedPriceCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductPricingTest extends TestCase
{
    use RefreshDatabase;

    protected function makeProduct(float $generalPrice): ProductDisplay
    {
        $item = SyncedItem::create([
            'accurate_id' => 1,
            'sku' => 'SKU-1',
            'name' => 'Produk Tier',
        ]);

        return ProductDisplay::create([
            'item_id' => $item->id,
            'is_published' => true,
            'price_override' => $generalPrice,
        ]);
    }

    public function test_guest_sees_the_general_price(): void
    {
        $product = $this->makeProduct(100_000);

        $response = $this->getJson("/api/catalog/products/{$product->id}");

        $response->assertOk()->assertJsonPath('data.price', 100000);
    }

    public function test_customer_with_a_tier_sees_the_tier_price(): void
    {
        $product = $this->makeProduct(100_000);
        $category = SyncedPriceCategory::create(['accurate_id' => 5, 'name' => 'Dealer']);

        SyncedItemPrice::create([
            'item_id' => $product->item_id,
            'price_category_id' => $category->id,
            'price' => 80_000,
        ]);

        $customer = Customer::create([
            'name' => 'Dealer A',
            'email' => 'dealer@example.com',
            'password' => 'secret',
            'price_category_id' => $category->id,
        ]);

        $response = $this->actingAs($customer, 'sanctum')
            ->getJson("/api/catalog/products/{$product->id}");

        $response->assertOk()->assertJsonPath('data.price', 80000);
    }

    public function test_customer_without_a_tier_still_sees_the_general_price(): void
    {
        $product = $this->makeProduct(100_000);

        $customer = Customer::create([
            'name' => 'Retail A',
            'email' => 'retail@example.com',
            'password' => 'secret',
        ]);

        $response = $this->actingAs($customer, 'sanctum')
            ->getJson("/api/catalog/products/{$product->id}");

        $response->assertOk()->assertJsonPath('data.price', 100000);
    }

    public function test_customer_with_a_tier_but_no_matching_price_row_falls_back(): void
    {
        $product = $this->makeProduct(100_000);
        $category = SyncedPriceCategory::create(['accurate_id' => 9, 'name' => 'Wholesale']);

        $customer = Customer::create([
            'name' => 'Wholesale A',
            'email' => 'wholesale@example.com',
            'password' => 'secret',
            'price_category_id' => $category->id,
        ]);

        $response = $this->actingAs($customer, 'sanctum')
            ->getJson("/api/catalog/products/{$product->id}");

        $response->assertOk()->assertJsonPath('data.price', 100000);
    }
}
