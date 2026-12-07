<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class OrderReturnResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'return_number' => $this->return_number,
            'status' => $this->status,
            'reason' => $this->reason,
            'description' => $this->description,
            // Buyers' photos are private: short-lived signed links only.
            'photos' => collect($this->photos)
                ->map(fn ($path) => Storage::disk('local')->temporaryUrl($path, now()->addMinutes(30))),
            'admin_note' => $this->admin_note,
            'refund_amount' => (float) $this->refund_amount,
            'received_at' => $this->received_at?->toIso8601String(),
            'refunded_at' => $this->refunded_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'items' => $this->items->map(fn ($line) => [
                'id' => $line->id,
                'item_name' => $line->orderItem->item_name,
                'sku' => $line->orderItem->sku,
                'quantity' => (float) $line->quantity,
                'restockable' => $line->restockable,
            ]),
            // Admin screens only (loaded there, never for buyers).
            'order' => $this->whenLoaded('order', fn () => [
                'id' => $this->order->id,
                'order_number' => $this->order->order_number,
                'customer_name' => $this->order->customer->name,
                'accurate_recorded_at' => $this->order->accurate_recorded_at?->toIso8601String(),
            ]),
        ];
    }
}
