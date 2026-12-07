<?php

namespace Tests\Feature\Customer;

use App\Models\Customer;
use App\Models\LocalOrder;
use App\Models\SyncedItem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class OrderReturnTest extends OrderTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    private function completedOrder(float $quantity = 2): LocalOrder
    {
        $order = $this->order($quantity);
        $order->update(['payment_status' => 'paid', 'status' => 'shipped']);
        $this->actingAs($order->customer, 'sanctum')->postJson("/api/orders/{$order->id}/complete")->assertOk();

        return $order->refresh();
    }

    private function fileReturn(LocalOrder $order, float $quantity = 1, array $extra = [], ?Customer $as = null)
    {
        return $this->actingAs($as ?? $order->customer, 'sanctum')->post("/api/orders/{$order->id}/returns", [
            'reason' => 'damaged',
            'items' => [['order_item_id' => $order->items()->value('id'), 'quantity' => $quantity]],
            'photos' => [UploadedFile::fake()->image('rusak.jpg')],
            ...$extra,
        ], ['Accept' => 'application/json']);
    }

    private function receive(int $returnId, bool $restockable): void
    {
        $url = "/api/admin/returns/{$returnId}";
        $lineId = $this->asAdmin()->patchJson($url, ['status' => 'approved'])->assertOk()->json('data.items.0.id');
        $this->asAdmin()->patchJson($url, [
            'status' => 'received',
            'items' => [['id' => $lineId, 'restockable' => $restockable]],
        ])->assertOk();
    }

    private function reserved(): float
    {
        return (float) SyncedItem::withReservedQuantity()->firstOrFail()->reserved_quantity;
    }

    public function test_buyer_files_a_return_with_photos_within_seven_days(): void
    {
        $order = $this->completedOrder();
        $this->travel(6)->days();

        $response = $this->fileReturn($order)
            ->assertCreated()
            ->assertJsonPath('data.status', 'requested')
            ->assertJsonPath('data.refund_amount', 100000);

        $this->assertCount(1, $response->json('data.photos'));
        $this->assertCount(1, Storage::disk('local')->files('returns'));
    }

    public function test_return_is_refused_after_seven_days_or_before_receipt(): void
    {
        $unreceived = $this->order();
        $this->fileReturn($unreceived)->assertStatus(422);

        $order = $this->completedOrder(1);
        $this->travel(8)->days();
        $this->fileReturn($order)->assertStatus(422);

        $this->assertDatabaseCount('order_returns', 0);
        $this->assertSame([], Storage::disk('local')->files('returns'));
    }

    public function test_photo_and_a_known_reason_are_required_and_only_the_owner_may_file(): void
    {
        $order = $this->completedOrder();

        $this->fileReturn($order, extra: ['photos' => []])->assertStatus(422);
        $this->fileReturn($order, extra: ['reason' => 'changed_mind'])->assertStatus(422);
        $this->fileReturn($order, as: Customer::factory()->create())->assertNotFound();
    }

    public function test_quantity_is_capped_across_returns_but_a_rejected_one_frees_it(): void
    {
        $order = $this->completedOrder(2);
        $id = $this->fileReturn($order, 2)->assertCreated()->json('data.id');
        $this->fileReturn($order, 1)->assertStatus(422);

        $this->asAdmin()->patchJson("/api/admin/returns/{$id}", ['status' => 'rejected'])->assertStatus(422);
        $this->asAdmin()->patchJson("/api/admin/returns/{$id}", ['status' => 'rejected', 'admin_note' => 'Segel rusak'])
            ->assertOk();

        $this->fileReturn($order, 1)->assertCreated();
    }

    public function test_sellable_goods_leave_the_reservation_and_damaged_ones_stay(): void
    {
        $order = $this->completedOrder(2);

        $this->receive($this->fileReturn($order)->json('data.id'), restockable: false);
        $this->assertSame(2.0, $this->reserved());

        $this->receive($this->fileReturn($order)->json('data.id'), restockable: true);
        $this->assertSame(1.0, $this->reserved());
    }

    public function test_refund_can_only_be_marked_once_the_goods_are_back(): void
    {
        $order = $this->completedOrder();
        $id = $this->fileReturn($order)->json('data.id');
        $url = "/api/admin/returns/{$id}/refund";

        $this->asAdmin()->putJson($url, ['refunded' => true])->assertStatus(422);
        $this->receive($id, restockable: true);
        $this->asAdmin()->putJson($url, ['refunded' => true])->assertOk();

        $this->assertNotNull($this->asAdmin()->getJson("/api/admin/returns/{$id}")->json('data.refunded_at'));
    }

    public function test_order_detail_tells_the_buyer_what_can_still_be_returned(): void
    {
        $order = $this->completedOrder(2);
        $this->fileReturn($order);

        $this->actingAs($order->customer, 'sanctum')->getJson("/api/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.can_return', true)
            ->assertJsonPath('data.items.0.returnable_quantity', 1)
            ->assertJsonCount(1, 'data.returns');
    }
}
