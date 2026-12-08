<?php

namespace Tests\Feature\Customer;

use App\Models\Branch;
use App\Models\LocalOrder;

class BranchCheckoutTest extends OrderTestCase
{
    private Branch $near;

    private Branch $far;

    protected function setUp(): void
    {
        parent::setUp();

        // 3 units in total: 2 in the near branch, 1 in the far one.
        $this->near = $this->branch(1, 'Cabang Dekat', 2);
        $this->far = $this->branch(2, 'Cabang Jauh', 1);
        $this->accurateItem = ['availableToSell' => 3, 'detailWarehouseData' => [
            ['id' => 1, 'balance' => 2],
            ['id' => 2, 'balance' => 1],
        ]];
    }

    private function branch(int $warehouseId, string $name, float $stock): Branch
    {
        $branch = Branch::create([
            'accurate_warehouse_id' => $warehouseId,
            'warehouse_name' => $name,
            'name' => $name,
            'is_active' => true,
            'stock_synced_at' => now(),
        ]);
        $branch->stocks()->create(['item_id' => $this->product->item_id, 'quantity' => $stock]);

        return $branch;
    }

    private function stockAt(?Branch $branch): float
    {
        $this->app['auth']->forgetGuards();
        $query = $branch ? "?branch_id={$branch->id}" : '';
        $stock = $this->getJson("/api/catalog/products/{$this->product->id}{$query}")->assertOk()->json('data.stock');
        $this->assertEquals($stock, $this->getJson("/api/catalog/products{$query}")->json('data.0.stock'));

        return $stock;
    }

    public function test_catalog_shows_the_stock_of_the_chosen_branch(): void
    {
        $this->assertEquals(2, $this->stockAt($this->near));
        $this->assertEquals(1, $this->stockAt($this->far));
        $this->assertEquals(3, $this->stockAt(null));
    }

    public function test_an_order_reserves_stock_in_its_branch_only(): void
    {
        $this->buy(2, ['branch_id' => $this->near->id])->assertCreated()
            ->assertJsonPath('data.branch_name', 'Cabang Dekat');

        $this->assertEquals(0, $this->stockAt($this->near));
        $this->assertEquals(1, $this->stockAt($this->far));
        $this->assertEquals(1, $this->stockAt(null));
        $this->buy(1, ['branch_id' => $this->near->id])->assertStatus(422)->assertJsonPath('available', 0);
        $this->buy(1, ['branch_id' => $this->far->id])->assertCreated();
    }

    public function test_a_branch_cannot_sell_more_than_it_holds(): void
    {
        $this->buy(2, ['branch_id' => $this->far->id])
            ->assertStatus(422)
            ->assertJsonPath('available', 1)
            ->assertJsonPath('message', 'Stok Produk 10 di Cabang Jauh tidak cukup.');
        $this->assertSame(0, LocalOrder::count());
    }

    public function test_live_branch_stock_overrides_the_hourly_copy(): void
    {
        // Sold over the counter since the last sync.
        $this->accurateItem['detailWarehouseData'][0]['balance'] = 0;

        $this->buy(1, ['branch_id' => $this->near->id])->assertStatus(422)->assertJsonPath('available', 0);
    }

    public function test_total_stock_still_caps_a_branch(): void
    {
        // Accurate's own orders already claim all but one unit.
        $this->accurateItem['availableToSell'] = 1;

        $this->buy(2, ['branch_id' => $this->near->id])->assertStatus(422)->assertJsonPath('available', 1);
    }

    public function test_a_branch_must_be_chosen_and_selling_online(): void
    {
        $this->buy(1)->assertStatus(422)->assertJsonValidationErrors('branch_id');

        $this->far->update(['is_active' => false]);
        $this->buy(1, ['branch_id' => $this->far->id])->assertStatus(422)->assertJsonValidationErrors('branch_id');
    }

    public function test_only_branches_selling_online_are_listed(): void
    {
        $this->far->update(['stock_synced_at' => null]);

        $this->getJson('/api/catalog/branches')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Cabang Dekat');
    }

    public function test_admin_filters_orders_by_branch_and_sees_the_sender(): void
    {
        $this->near->update(['address' => 'Jl. Cabang 1']);
        $this->buy(1, ['branch_id' => $this->near->id])->assertCreated();
        $order = LocalOrder::firstOrFail();

        $this->asAdmin()->getJson("/api/admin/orders?branch_id={$this->far->id}")->assertOk()->assertJsonCount(0, 'data');
        $this->asAdmin()->getJson("/api/admin/orders?branch_id={$this->near->id}")->assertJsonCount(1, 'data');
        $this->asAdmin()->getJson("/api/admin/orders/{$order->id}")->assertJsonPath('data.branch.address', 'Jl. Cabang 1');
    }
}
