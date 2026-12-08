<?php

namespace Tests\Feature\Admin;

use App\Models\Customer;
use App\Models\LocalOrder;
use App\Models\SyncedItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private function item(): SyncedItem
    {
        return SyncedItem::firstOrCreate(['accurate_id' => 1], ['name' => 'Kamera', 'unit_price' => 1000, 'stock' => 2]);
    }

    private function order(array $attributes): LocalOrder
    {
        $order = LocalOrder::create($attributes + [
            'customer_id' => Customer::factory()->create()->id,
            'order_number' => 'ORD-'.fake()->unique()->numerify('######'),
            'status' => 'processing',
            'payment_status' => 'paid',
            'total_amount' => 1000,
            'shipping_name' => 'A',
            'shipping_phone' => '08',
            'shipping_address' => 'Jl.',
        ]);
        $order->items()->create([
            'item_id' => $this->item()->id,
            'item_name' => 'Kamera',
            'unit_price' => $order->total_amount,
            'quantity' => 1,
            'subtotal' => $order->total_amount,
        ]);

        return $order;
    }

    public function test_sales_count_paid_orders_on_the_jakarta_day(): void
    {
        Carbon::setTestNow('2026-12-09 05:00:00'); // 12:00 in Jakarta

        // 18:00 UTC on the 7th is already the 8th in Jakarta.
        $this->order(['paid_at' => '2026-12-07 18:00:00', 'total_amount' => 5000]);
        $this->order(['paid_at' => '2026-10-20 03:00:00', 'total_amount' => 700]); // the period before
        $this->order(['paid_at' => '2026-12-08 03:00:00', 'status' => 'cancelled']);
        $this->order(['payment_status' => 'unpaid', 'status' => 'pending']);

        $this->item()->productDisplay()->create(['is_published' => true]);

        $response = $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('data.sales.total', 5000)
            ->assertJsonPath('data.sales.previous_total', 700)
            ->assertJsonPath('data.sales.orders', 1)
            ->assertJsonCount(30, 'data.sales.daily')
            ->assertJsonPath('data.todo.to_process', 2)
            ->assertJsonPath('data.todo.unrecorded', 2)
            ->assertJsonPath('data.order_statuses.cancelled', 1)
            ->assertJsonPath('data.top_products.0.item_name', 'Kamera')
            ->assertJsonPath('data.top_products.0.quantity', 1)
            ->assertJsonPath('data.catalog.published', 1)
            ->assertJsonPath('data.catalog.without_image', 1)
            ->assertJsonPath('data.low_stock.0.stock', 2);

        $days = collect($response->json('data.sales.daily'))->keyBy('date');
        $this->assertSame(5000, $days['2026-12-08']['total']);
        $this->assertSame(0, $days['2026-12-07']['total']);

        // The dashboard's "not yet in Accurate" card opens this list.
        $this->getJson('/api/admin/orders?accurate=pending')->assertOk()->assertJsonCount(2, 'data');
    }
}
