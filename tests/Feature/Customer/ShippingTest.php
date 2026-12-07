<?php

namespace Tests\Feature\Customer;

use App\Mail\OrderStatusUpdatedMail;
use App\Models\Customer;
use App\Models\LocalOrder;
use App\Models\ShippingZone;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/** Zone rates at checkout, courier details, and receipt confirmation. */
class ShippingTest extends OrderTestCase
{
    private function paidOrder(): LocalOrder
    {
        $order = $this->order();
        $order->update(['payment_status' => 'paid', 'status' => 'processing']);

        return $order;
    }

    public function test_checkout_adds_the_zone_rate_to_the_total_and_to_midtrans(): void
    {
        $zone = ShippingZone::create(['name' => 'Jabodetabek', 'rate' => 20000]);

        $this->buy(1, ['shipping_zone_id' => $zone->id])
            ->assertCreated()
            ->assertJsonPath('data.shipping_cost', 20000)
            ->assertJsonPath('data.shipping_zone_name', 'Jabodetabek')
            ->assertJsonPath('data.total_amount', 120000);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'snap/v1')
            && $request['transaction_details']['gross_amount'] === 120000);
    }

    public function test_checkout_requires_an_active_zone_once_zones_exist(): void
    {
        $inactive = ShippingZone::create(['name' => 'Luar Jawa', 'rate' => 50000, 'is_active' => false]);
        ShippingZone::create(['name' => 'Jawa', 'rate' => 30000]);

        $this->buy(1)->assertStatus(422);
        $this->buy(1, ['shipping_zone_id' => $inactive->id])->assertStatus(422);
        $this->assertDatabaseCount('local_orders', 0);
    }

    public function test_public_list_shows_only_active_zones(): void
    {
        ShippingZone::create(['name' => 'Jawa', 'rate' => 30000]);
        ShippingZone::create(['name' => 'Papua', 'rate' => 90000, 'is_active' => false]);

        $this->getJson('/api/catalog/shipping-zones')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Jawa');
    }

    public function test_admin_manages_zones_and_customers_cannot(): void
    {
        $this->actingAs(Customer::factory()->create(), 'sanctum')
            ->postJson('/api/admin/shipping-zones', ['name' => 'X', 'rate' => 0])
            ->assertForbidden();

        $id = $this->asAdmin()->postJson('/api/admin/shipping-zones', ['name' => 'Bali', 'rate' => 40000])
            ->assertCreated()->json('data.id');
        $this->asAdmin()->putJson("/api/admin/shipping-zones/{$id}", ['name' => 'Bali', 'rate' => 45000])
            ->assertOk()->assertJsonPath('data.rate', 45000);
        $this->asAdmin()->deleteJson("/api/admin/shipping-zones/{$id}")->assertNoContent();
    }

    public function test_shipping_needs_a_courier_and_the_email_carries_the_tracking_number(): void
    {
        $order = $this->paidOrder();
        $url = "/api/admin/orders/{$order->id}";

        $this->asAdmin()->patchJson($url, ['status' => 'shipped'])->assertStatus(422);
        $this->asAdmin()->patchJson($url, ['status' => 'shipped', 'courier' => 'JNE', 'tracking_number' => 'JNE123'])
            ->assertOk()
            ->assertJsonPath('data.tracking_number', 'JNE123');

        $this->assertNotNull($order->fresh()->shipped_at);
        Mail::assertQueued(OrderStatusUpdatedMail::class, function ($mail) {
            if ($mail->order->status !== 'shipped') {
                return false;
            }
            $mail->assertSeeInHtml('JNE123');

            return true;
        });
    }

    public function test_tracking_number_can_be_corrected_after_shipping(): void
    {
        $order = $this->paidOrder();
        $url = "/api/admin/orders/{$order->id}";
        $this->asAdmin()->patchJson($url, ['status' => 'shipped', 'courier' => 'JNE']);

        $this->asAdmin()->patchJson($url, ['status' => 'shipped', 'courier' => 'JNE', 'tracking_number' => 'FIX999'])
            ->assertOk()
            ->assertJsonPath('data.tracking_number', 'FIX999');
    }

    public function test_customer_confirms_receipt_of_their_shipped_order_only(): void
    {
        $order = $this->paidOrder();
        $url = "/api/orders/{$order->id}/complete";

        $this->actingAs($order->customer, 'sanctum')->postJson($url)->assertStatus(422);
        $order->update(['status' => 'shipped']);
        $this->actingAs(Customer::factory()->create(), 'sanctum')->postJson($url)->assertNotFound();
        $this->actingAs($order->customer, 'sanctum')->postJson($url)
            ->assertOk()->assertJsonPath('data.status', 'completed');
    }
}
