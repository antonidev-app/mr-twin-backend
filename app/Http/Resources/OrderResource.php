<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'status' => $this->status,
            'payment_status' => $this->payment_status,
            'payment_method' => $this->payment_method,
            'paid_at' => $this->paid_at?->toIso8601String(),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'snap_token' => $this->snap_token,
            'total_amount' => (float) $this->total_amount,
            'shipping_name' => $this->shipping_name,
            'shipping_phone' => $this->shipping_phone,
            'shipping_address' => $this->shipping_address,
            'fulfillment_method' => $this->fulfillment_method,
            'pickup_code' => $this->payment_status === 'paid' && in_array($this->status, ['pending', 'processing', 'shipped'], true)
                ? $this->pickup_code
                : null,
            'branch_name' => $this->branch_name,
            'branch' => $this->whenLoaded('branch', fn () => $this->branch?->only(['name', 'address', 'city', 'phone'])),
            'seller' => config('store'),
            'company_name' => $this->company_name,
            'tax_id' => $this->tax_id,
            'shipping_zone_name' => $this->shipping_zone_name,
            'shipping_cost' => (float) $this->shipping_cost,
            'courier' => $this->courier,
            'tracking_number' => $this->tracking_number,
            'shipped_at' => $this->shipped_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'items' => OrderItemResource::collection($this->whenLoaded('items')),
            'returns' => OrderReturnResource::collection($this->whenLoaded('returns')),
            'can_return' => $this->isReturnable(),
            'return_deadline' => $this->returnDeadline()?->toIso8601String(),
        ];
    }
}
