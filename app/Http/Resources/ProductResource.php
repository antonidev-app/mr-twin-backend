<?php

namespace App\Http\Resources;

use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $customer = $request->user() instanceof Customer ? $request->user() : null;

        return [
            'id' => $this->id,
            'name' => $this->effective_name,
            'sku' => $this->item->sku,
            'price' => (float) $this->priceFor($customer),
            'stock' => max(0, (float) $this->item->stock - (float) $this->item->reserved_quantity),
            'description' => $this->description,
            'images' => $this->images ?? [],
            'display_category' => $this->display_category,
            'brand' => $this->brand,
        ];
    }
}
