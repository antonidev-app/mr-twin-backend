<?php

namespace Tests\Feature\Customer;

use App\Models\Customer;

/** Stock reservation, expiry, cancellation and status rules. */
class OrderWorkflowTest extends OrderTestCase
{
    public function test_open_orders_reserve_stock(): void
    {
        $this->order(2);

        $this->buy(2)->assertStatus(422)->assertJsonPath('available', 1);
        $this->assertDatabaseCount('local_orders', 1);
        $this->assertCatalogStock(1);
        $this->buy(1)->assertCreated();
    }

    public function test_overdue_unpaid_order_frees_stock_and_is_expired_by_the_command(): void
    {
        $order = $this->order(3, ['expires_at' => now()->subMinute()]);
        $this->assertCatalogStock(3);

        $this->artisan('orders:expire')->assertSuccessful();

        $order->refresh();
        $this->assertSame(['cancelled', 'expired'], [$order->status, $order->payment_status]);
        $this->assertSame('system', $order->statusHistories()->get()->last()->actor_type);
    }

    public function test_command_leaves_paid_and_not_yet_due_orders_alone(): void
    {
        $this->order(1);
        $this->order(1, ['payment_status' => 'paid', 'status' => 'processing', 'expires_at' => now()->subDay()]);

        $this->artisan('orders:expire')->assertSuccessful();

        $this->assertDatabaseMissing('local_orders', ['status' => 'cancelled']);
        $this->assertCatalogStock(1);
    }

    public function test_recording_in_accurate_releases_the_reservation_and_can_be_undone(): void
    {
        $order = $this->order(2, ['payment_status' => 'paid', 'status' => 'processing']);
        $url = "/api/admin/orders/{$order->id}/accurate-recorded";

        $this->asAdmin()->putJson($url, ['recorded' => true])->assertOk();
        $this->assertCatalogStock(3);

        $this->asAdmin()->putJson($url, ['recorded' => false])->assertOk();
        $this->assertCatalogStock(1);
    }

    public function test_unpaid_order_cannot_be_recorded_in_accurate(): void
    {
        $order = $this->order();

        $this->asAdmin()->putJson("/api/admin/orders/{$order->id}/accurate-recorded", ['recorded' => true])
            ->assertStatus(422);
    }

    public function test_admin_cannot_ship_an_unpaid_order(): void
    {
        $order = $this->order();

        $this->asAdmin()->patchJson("/api/admin/orders/{$order->id}", ['status' => 'shipped', 'courier' => 'JNE'])->assertStatus(422);
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_admin_cancel_needs_a_reason_and_is_written_to_history(): void
    {
        $order = $this->order(3);
        $url = "/api/admin/orders/{$order->id}";

        $this->asAdmin()->patchJson($url, ['status' => 'cancelled'])->assertStatus(422);
        $this->asAdmin()->patchJson($url, ['status' => 'cancelled', 'note' => 'Barang rusak'])
            ->assertOk()
            ->assertJsonPath('data.history.1.note', 'Barang rusak')
            ->assertJsonPath('data.allowed_statuses', []);
        $this->assertCatalogStock(3);
    }

    public function test_customer_can_cancel_only_their_own_unpaid_order(): void
    {
        $order = $this->order();
        $url = "/api/orders/{$order->id}/cancel";

        $this->actingAs(Customer::factory()->create(), 'sanctum')->postJson($url)->assertNotFound();
        $this->actingAs($order->customer, 'sanctum')->postJson($url)
            ->assertOk()->assertJsonPath('data.status', 'cancelled');

        $paid = $this->order(1, ['payment_status' => 'paid', 'status' => 'processing']);
        $this->actingAs($paid->customer, 'sanctum')->postJson("/api/orders/{$paid->id}/cancel")->assertStatus(422);
    }

    public function test_order_detail_names_the_seller_for_the_invoice(): void
    {
        config(['store.name' => 'CV Contoh']);
        $order = $this->order();

        $this->actingAs($order->customer, 'sanctum')->getJson("/api/orders/{$order->id}")
            ->assertOk()->assertJsonPath('data.seller.name', 'CV Contoh');
        $this->asAdmin()->getJson("/api/admin/orders/{$order->id}")
            ->assertOk()->assertJsonPath('data.seller.name', 'CV Contoh');
    }

    public function test_cancelled_order_cannot_be_paid(): void
    {
        $order = $this->order(1, ['status' => 'cancelled']);

        $this->actingAs($order->customer, 'sanctum')->postJson("/api/orders/{$order->id}/pay")->assertStatus(422);
    }

    public function test_late_settlement_does_not_move_a_shipped_order_back(): void
    {
        $order = $this->order();
        $this->notify($order, 'capture', 'accept');
        $order->refresh()->update(['status' => 'shipped']);

        $this->notify($order, 'settlement');

        $this->assertSame('shipped', $order->fresh()->status);
    }

    public function test_payment_after_cancellation_is_flagged_and_can_be_reactivated(): void
    {
        $order = $this->order(1, ['status' => 'cancelled']);

        $this->notify($order, 'settlement');

        $order->refresh();
        $this->assertSame(['cancelled', 'paid'], [$order->status, $order->payment_status]);
        $this->asAdmin()->patchJson("/api/admin/orders/{$order->id}", ['status' => 'processing'])->assertOk();
    }

    public function test_payment_through_an_older_session_is_still_recognised(): void
    {
        $order = $this->order();
        $first = clone $order;
        $this->actingAs($order->customer, 'sanctum')->postJson("/api/orders/{$order->id}/pay")->assertOk();
        $this->assertNotSame($first->midtrans_order_id, $order->fresh()->midtrans_order_id);

        $this->notify($first, 'settlement');

        $order->refresh();
        $this->assertSame(['processing', 'paid'], [$order->status, $order->payment_status]);
        $this->assertSame($first->midtrans_order_id, $order->midtrans_order_id);
    }

    public function test_an_older_session_expiring_does_not_close_the_order(): void
    {
        $order = $this->order();
        $first = clone $order;
        $this->actingAs($order->customer, 'sanctum')->postJson("/api/orders/{$order->id}/pay")->assertOk();

        $this->notify($first, 'expire');
        $this->notify($first, 'cancel');

        $order->refresh();
        $this->assertSame(['pending', 'unpaid'], [$order->status, $order->payment_status]);
    }

    public function test_a_second_payment_for_the_same_order_is_flagged(): void
    {
        $order = $this->order();
        $first = clone $order;
        $this->actingAs($order->customer, 'sanctum')->postJson("/api/orders/{$order->id}/pay")->assertOk();
        $this->notify($order->fresh(), 'settlement');

        $this->notify($first, 'settlement');

        $this->assertStringContainsString('Pembayaran ganda', $order->statusHistories()->get()->last()->note);
        $this->assertSame('processing', $order->fresh()->status);
    }

    public function test_midtrans_expiry_cancels_the_order(): void
    {
        $order = $this->order();

        $this->notify($order, 'expire');

        $this->assertSame('cancelled', $order->fresh()->status);
    }
}
