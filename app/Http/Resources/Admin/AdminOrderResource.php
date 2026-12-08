<?php

namespace App\Http\Resources\Admin;

use App\Http\Resources\CustomerResource;
use App\Http\Resources\OrderItemResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminOrderResource extends JsonResource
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
            'total_amount' => (float) $this->total_amount,
            'shipping_name' => $this->shipping_name,
            'shipping_phone' => $this->shipping_phone,
            'shipping_address' => $this->shipping_address,
            'fulfillment_method' => $this->fulfillment_method,
            'branch_name' => $this->branch_name,
            // Sender details for the delivery note.
            'branch' => $this->whenLoaded('branch', fn () => $this->branch?->only(['id', 'name', 'address', 'city', 'phone'])),
            'seller' => config('store'),
            'company_name' => $this->company_name,
            'tax_id' => $this->tax_id,
            'shipping_zone_name' => $this->shipping_zone_name,
            'shipping_cost' => (float) $this->shipping_cost,
            'courier' => $this->courier,
            'tracking_number' => $this->tracking_number,
            'shipped_at' => $this->shipped_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'accurate_recorded_at' => $this->accurate_recorded_at?->toIso8601String(),
            'allowed_statuses' => $this->allowedNextStatuses(),
            'history' => $this->whenLoaded('statusHistories', fn () => $this->statusHistories->map(fn ($h) => [
                'id' => $h->id,
                'from_status' => $h->from_status,
                'to_status' => $h->to_status,
                'actor_type' => $h->actor_type,
                'actor_name' => $h->actor_name,
                'note' => $h->note,
                'created_at' => $h->created_at?->toIso8601String(),
            ])),
            'customer' => new CustomerResource($this->whenLoaded('customer')),
            'items' => OrderItemResource::collection($this->whenLoaded('items')),
        ];
    }
}
