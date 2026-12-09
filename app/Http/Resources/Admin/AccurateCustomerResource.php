<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AccurateCustomerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'customer_no' => $this->customer_no,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'price_category' => $this->priceCategory?->name,
            'suspended' => $this->suspended,
            'tier_conflict' => $this->tier_conflict,
        ];
    }
}
