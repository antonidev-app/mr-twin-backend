<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderReturnResource;
use App\Models\LocalOrder;
use App\Models\OrderReturn;
use App\Services\Orders\OrderWorkflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class OrderReturnController extends Controller
{
    public function store(Request $request, LocalOrder $order, OrderWorkflow $workflow)
    {
        abort_unless($order->customer_id === $request->user()->id, 404);

        $validated = $request->validate([
            'reason' => ['required', Rule::in(OrderReturn::REASONS)],
            'description' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.order_item_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'photos' => ['required', 'array', 'min:1', 'max:3'],
            'photos.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $photos = [];

        try {
            $return = null;

            $workflow->locked($order, function (LocalOrder $fresh) use ($request, $validated, $workflow, &$photos, &$return) {
                abort_unless($fresh->isReturnable(), 422, 'Pesanan ini tidak bisa diretur.');

                $returnable = $fresh->returnableQuantities();
                $orderItems = $fresh->items->keyBy('id');
                $refund = 0;

                foreach ($validated['items'] as $line) {
                    $id = $line['order_item_id'];
                    abort_unless(
                        isset($returnable[$id]) && $line['quantity'] <= $returnable[$id],
                        422,
                        'Jumlah retur melebihi barang yang bisa diretur.'
                    );
                    $refund += $orderItems[$id]->unit_price * $line['quantity'];
                }

                foreach ($request->file('photos') as $photo) {
                    $photos[] = $photo->store('returns', 'local');
                }

                $return = $fresh->returns()->create([
                    'return_number' => 'RET-'.Str::ulid(),
                    'reason' => $validated['reason'],
                    'description' => $validated['description'] ?? null,
                    'photos' => $photos,
                    'refund_amount' => $refund,
                ]);

                foreach ($validated['items'] as $line) {
                    $return->items()->create([
                        'local_order_item_id' => $line['order_item_id'],
                        'quantity' => $line['quantity'],
                    ]);
                }

                $workflow->record($fresh, $fresh->status, 'customer', $request->user()->name, "Retur {$return->return_number} diajukan.");
            });
        } catch (\Throwable $e) {
            // The rows rolled back; don't leave their files behind.
            Storage::disk('local')->delete($photos);

            throw $e;
        }

        return (new OrderReturnResource($return->load('items.orderItem')))
            ->response()
            ->setStatusCode(201);
    }
}
