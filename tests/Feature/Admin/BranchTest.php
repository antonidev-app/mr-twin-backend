<?php

namespace Tests\Feature\Admin;

use App\Jobs\SyncAccurateBranchStockJob;
use App\Jobs\SyncAccurateWarehousesJob;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\SyncedItem;
use App\Models\SyncLog;
use App\Models\User;
use App\Services\Accurate\AccurateClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class BranchTest extends TestCase
{
    use RefreshDatabase;

    private function branch(array $attributes = []): Branch
    {
        return Branch::create($attributes + [
            'accurate_warehouse_id' => 1,
            'warehouse_name' => 'TOKO A',
            'name' => 'Toko A',
        ]);
    }

    private function item(int $accurateId): SyncedItem
    {
        return SyncedItem::create(['accurate_id' => $accurateId, 'name' => "Item {$accurateId}"]);
    }

    private function warehousesClient(array $warehouses): AccurateClient
    {
        $client = Mockery::mock(AccurateClient::class);
        // Address lookup, only for warehouses seen for the first time.
        $client->shouldReceive('request')->once()
            ->with('GET', 'warehouse/detail.do', ['id' => 2])
            ->andReturn(['d' => ['street' => '', 'city' => 'Banjarbaru']]);
        $client->shouldReceive('paginate')->andReturnUsing(function () use ($warehouses) {
            yield $warehouses;
        });

        return $client;
    }

    public function test_warehouses_become_inactive_branches_and_keep_admin_edits(): void
    {
        Bus::fake();
        $edited = $this->branch(['name' => 'Nama Admin', 'address' => 'Jl. Admin', 'is_active' => true]);
        $removed = $this->branch(['accurate_warehouse_id' => 9, 'warehouse_name' => 'LAMA', 'name' => 'Lama', 'is_active' => true]);

        (new SyncAccurateWarehousesJob)->handle($this->warehousesClient([
            ['id' => 1, 'name' => 'TOKO A BARU', 'suspended' => false],
            ['id' => 2, 'name' => 'TOKO B', 'suspended' => false],
            ['id' => 3, 'name' => 'BARANG RUSAK', 'scrapWarehouse' => true],
        ]));

        $edited->refresh();
        $this->assertSame(['Nama Admin', 'Jl. Admin', 'TOKO A BARU', true], [
            $edited->name, $edited->address, $edited->warehouse_name, $edited->is_active,
        ]);
        $this->assertFalse(Branch::firstWhere('accurate_warehouse_id', 2)->is_active);
        $this->assertSame('Banjarbaru', Branch::firstWhere('accurate_warehouse_id', 2)->city);
        $this->assertNull(Branch::firstWhere('accurate_warehouse_id', 3));
        $this->assertFalse($removed->fresh()->is_active);

        Bus::assertChained([new SyncAccurateBranchStockJob($edited->id)]);
    }

    public function test_stock_sync_is_chained_stalest_first(): void
    {
        Bus::fake();
        $recent = $this->branch(['is_active' => true, 'stock_synced_at' => now()]);
        $never = $this->branch(['accurate_warehouse_id' => 2, 'is_active' => true]);

        $client = Mockery::mock(AccurateClient::class);
        $client->shouldReceive('paginate')->andReturnUsing(function () {
            yield [['id' => 1, 'name' => 'TOKO A'], ['id' => 2, 'name' => 'TOKO A']];
        });

        (new SyncAccurateWarehousesJob)->handle($client);

        Bus::assertChained([
            new SyncAccurateBranchStockJob($never->id),
            new SyncAccurateBranchStockJob($recent->id),
        ]);
    }

    public function test_stock_sync_replaces_branch_stock_from_every_page(): void
    {
        $branch = $this->branch();
        [$first, $second, $sold] = [$this->item(11), $this->item(12), $this->item(13)];
        $branch->stocks()->create(['item_id' => $sold->id, 'quantity' => 4]);

        $client = Mockery::mock(AccurateClient::class);
        $client->shouldReceive('request')
            ->with('GET', 'item/list-stock.do', Mockery::on(fn ($q) => $q['warehouseName'] === 'TOKO A'))
            ->andReturn(['sp' => ['pageCount' => 2], 'd' => [
                ['id' => 11, 'quantity' => 3],
                ['id' => 13, 'quantity' => 0],
                ['id' => 999, 'quantity' => 5], // not copied locally yet
            ]]);
        // The second page fails once and is retried.
        $client->shouldReceive('getMany')->twice()
            ->andReturn([2 => null], [2 => [['id' => 12, 'quantity' => 7]]]);

        (new SyncAccurateBranchStockJob($branch->id))->handle($client);

        $this->assertEquals(
            [$first->id => 3.0, $second->id => 7.0],
            $branch->stocks()->pluck('quantity', 'item_id')->all(),
        );
        $this->assertNotNull($branch->fresh()->stock_synced_at);
    }

    public function test_failed_page_keeps_the_previous_stock(): void
    {
        $branch = $this->branch();
        $item = $this->item(11);
        $branch->stocks()->create(['item_id' => $item->id, 'quantity' => 4]);

        $client = Mockery::mock(AccurateClient::class);
        $client->shouldReceive('request')->andReturn(['sp' => ['pageCount' => 2], 'd' => []]);
        $client->shouldReceive('getMany')->andReturn([2 => null]);

        // Must not throw, or the branches chained after this one would be dropped.
        (new SyncAccurateBranchStockJob($branch->id))->handle($client);

        $this->assertEquals(4.0, $branch->stocks()->value('quantity'));
        $this->assertSame('failed', SyncLog::where('type', 'branch_stock')->value('status'));
    }

    public function test_admin_activates_a_branch_and_its_stock_is_queued(): void
    {
        Queue::fake();
        Sanctum::actingAs(User::factory()->create());
        $branch = $this->branch();

        $input = ['name' => 'Toko A', 'city' => 'Banjarbaru', 'latitude' => -3.44, 'longitude' => 114.83, 'is_active' => true];

        $this->putJson("/api/admin/branches/{$branch->id}", $input)->assertOk()
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.stocked_items', 0);
        // Saving again without a change of state must not queue another run.
        $this->putJson("/api/admin/branches/{$branch->id}", $input)->assertOk();

        Queue::assertPushed(SyncAccurateBranchStockJob::class, 1);
        $this->getJson('/api/admin/branches')->assertOk()->assertJsonPath('data.0.city', 'Banjarbaru');
    }

    public function test_suspended_warehouse_cannot_be_activated(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $branch = $this->branch(['warehouse_suspended' => true]);

        $this->putJson("/api/admin/branches/{$branch->id}", ['name' => 'Toko A', 'is_active' => true])
            ->assertStatus(422)->assertJsonValidationErrors('is_active');
    }

    public function test_customers_cannot_manage_branches(): void
    {
        Sanctum::actingAs(Customer::create(['name' => 'C', 'email' => 'c@example.com', 'password' => 'secret123']));

        $this->getJson('/api/admin/branches')->assertForbidden();
    }
}
