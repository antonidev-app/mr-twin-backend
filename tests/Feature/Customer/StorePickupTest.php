<?php

namespace Tests\Feature\Customer;

use App\Mail\OrderStatusUpdatedMail;
use App\Models\Branch;
use App\Models\LocalOrder;
use App\Models\ShippingZone;
use Illuminate\Support\Facades\Mail;

class StorePickupTest extends OrderTestCase
{
    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create([
            'accurate_warehouse_id' => 1,
            'warehouse_name' => 'TOKO',
            'name' => 'Toko Pusat',
            'address' => 'Jl. Toko 1',
            'is_active' => true,
            'stock_synced_at' => now(),
        ]);
        $this->branch->stocks()->create(['item_id' => $this->product->item_id, 'quantity' => 3]);
        $this->accurateItem['detailWarehouseData'] = [['id' => 1, 'balance' => 3]];
        ShippingZone::create(['name' => 'Kota', 'rate' => 20000]);
    }

    private function pickupOrder(array $attributes = []): LocalOrder
    {
        $this->buy(1, [
            'fulfillment_method' => 'pickup',
            'branch_id' => $this->branch->id,
            'shipping_address' => null,
        ])->assertCreated();

        $order = LocalOrder::latest('id')->firstOrFail();
        $order->forceFill($attributes)->save();

        return $order;
    }

    private function setStatus(LocalOrder $order, array $body)
    {
        return $this->asAdmin()->patchJson("/api/admin/orders/{$order->id}", $body);
    }

    private function viewAsBuyer(LocalOrder $order)
    {
        return $this->actingAs($order->customer, 'sanctum')->getJson("/api/orders/{$order->id}");
    }

    public function test_pickup_needs_no_address_and_costs_no_shipping(): void
    {
        $order = $this->pickupOrder();

        $this->assertSame('pickup', $order->fulfillment_method);
        $this->assertNull($order->shipping_address);
        $this->assertNull($order->shipping_zone_name);
        $this->assertEquals(100000, $order->total_amount);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $order->pickup_code);
    }

    public function test_delivery_still_needs_an_address_and_a_zone(): void
    {
        $this->buy(1, ['branch_id' => $this->branch->id, 'shipping_address' => null])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['shipping_address', 'shipping_zone_id']);
    }

    public function test_the_buyer_sees_the_code_once_paid_and_the_admin_never_does(): void
    {
        $order = $this->pickupOrder();
        $this->viewAsBuyer($order)->assertJsonPath('data.pickup_code', null);

        $order->forceFill(['payment_status' => 'paid', 'status' => 'processing'])->save();

        $this->viewAsBuyer($order)
            ->assertJsonPath('data.pickup_code', $order->pickup_code)
            ->assertJsonPath('data.branch.address', 'Jl. Toko 1');
        $this->asAdmin()->getJson("/api/admin/orders/{$order->id}")
            ->assertJsonPath('data.fulfillment_method', 'pickup')
            ->assertJsonMissingPath('data.pickup_code');
    }

    public function test_ready_for_pickup_needs_no_courier_and_emails_the_code(): void
    {
        $order = $this->pickupOrder(['payment_status' => 'paid', 'status' => 'processing']);

        $this->setStatus($order, ['status' => 'shipped'])->assertOk();

        $order->refresh();
        $this->assertNotNull($order->shipped_at);
        Mail::assertQueued(OrderStatusUpdatedMail::class, function (OrderStatusUpdatedMail $mail) use ($order) {
            $mail->assertSeeInHtml('Siap diambil');
            $mail->assertSeeInHtml($order->pickup_code);
            $mail->assertSeeInHtml('Jl. Toko 1');

            return true;
        });
    }

    public function test_handover_requires_the_buyers_code(): void
    {
        $order = $this->pickupOrder(['payment_status' => 'paid', 'status' => 'shipped']);
        $wrong = $order->pickup_code === '000000' ? '111111' : '000000';

        $this->setStatus($order, ['status' => 'completed'])->assertStatus(422);
        $this->setStatus($order, ['status' => 'completed', 'pickup_code' => $wrong])->assertStatus(422);
        $this->actingAs($order->customer, 'sanctum')->postJson("/api/orders/{$order->id}/complete")->assertStatus(422);
        $this->assertSame('shipped', $order->fresh()->status);

        $this->setStatus($order, ['status' => 'completed', 'pickup_code' => $order->pickup_code])->assertOk();
        $this->assertNotNull($order->fresh()->completed_at);
    }

    public function test_an_unclaimed_pickup_can_be_cancelled_and_frees_stock(): void
    {
        $order = $this->pickupOrder(['payment_status' => 'paid', 'status' => 'shipped']);
        $this->assertCatalogStock(2);

        $this->setStatus($order, ['status' => 'cancelled', 'note' => 'Tidak diambil.'])->assertOk();

        $this->assertCatalogStock(3);
    }

    public function test_a_parcel_on_its_way_still_cannot_be_cancelled(): void
    {
        $this->buy(1, ['branch_id' => $this->branch->id, 'shipping_zone_id' => ShippingZone::value('id')])
            ->assertCreated();
        $order = LocalOrder::latest('id')->firstOrFail();
        $order->forceFill(['payment_status' => 'paid', 'status' => 'shipped'])->save();

        $this->setStatus($order, ['status' => 'cancelled', 'note' => 'x'])->assertStatus(422);
    }
}
