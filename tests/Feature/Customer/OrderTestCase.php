<?php

namespace Tests\Feature\Customer;

use App\Models\AccurateConnection;
use App\Models\Customer;
use App\Models\LocalOrder;
use App\Models\ProductDisplay;
use App\Models\SyncedItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

abstract class OrderTestCase extends TestCase
{
    use RefreshDatabase;

    protected ProductDisplay $product;

    /** What the faked item/detail.do answers; change it per test. */
    protected array $accurateItem = ['availableToSell' => 3];

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config(['services.midtrans.server_key' => 'test-server-key']);

        AccurateConnection::create([
            'id' => 1,
            'access_token' => 'test-token',
            'refresh_token' => 'test-refresh',
            'token_expires_at' => now()->addHour(),
            'id_db' => '1',
            'db_alias' => 'Test DB',
            'session_id' => 'test-session',
            'session_host' => 'https://sandbox-db.accurate.id',
            'session_created_at' => now(),
        ]);

        Http::preventStrayRequests();
        Http::fake([
            '*/accurate/api/item/detail.do*' => fn () => Http::response(['s' => true, 'd' => $this->accurateItem]),
            '*/snap/v1/transactions' => Http::response(['token' => 'snap-token']),
        ]);

        $item = SyncedItem::create([
            'accurate_id' => 10,
            'sku' => 'SKU-10',
            'name' => 'Produk 10',
            'unit_price' => 100000,
            'stock' => 3,
        ]);
        $this->product = ProductDisplay::create(['item_id' => $item->id, 'is_published' => true]);
    }

    protected function buy(float $quantity, array $extra = [])
    {
        return $this->actingAs(Customer::factory()->create(), 'sanctum')->postJson('/api/orders', [
            'items' => [['product_id' => $this->product->id, 'quantity' => $quantity]],
            'shipping_name' => 'Pembeli',
            'shipping_phone' => '081234567890',
            'shipping_address' => 'Jl. Contoh No. 1',
            ...$extra,
        ]);
    }

    protected function order(float $quantity = 1, array $attributes = []): LocalOrder
    {
        $this->buy($quantity)->assertCreated();
        $order = LocalOrder::latest('id')->firstOrFail();
        $order->forceFill($attributes)->save();

        return $order;
    }

    protected function asAdmin()
    {
        return $this->actingAs(User::factory()->create(), 'sanctum');
    }

    protected function notify(LocalOrder $order, string $status, ?string $fraud = null): void
    {
        $gross = (string) $order->total_amount;

        $this->postJson('/api/webhooks/midtrans', [
            'order_id' => $order->midtrans_order_id,
            'status_code' => '200',
            'gross_amount' => $gross,
            'transaction_status' => $status,
            'fraud_status' => $fraud,
            'signature_key' => hash('sha512', $order->midtrans_order_id.'200'.$gross.'test-server-key'),
        ])->assertOk();
    }

    protected function assertCatalogStock(float $expected): void
    {
        $this->app['auth']->forgetGuards();

        $this->assertEquals($expected, $this->getJson("/api/catalog/products/{$this->product->id}")->json('data.stock'));
        $this->assertEquals($expected, $this->getJson('/api/catalog/products')->json('data.0.stock'));
    }
}
