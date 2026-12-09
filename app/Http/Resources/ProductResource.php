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
            'price' => (float) $this->priceFor($customer, $request->attributes->get('price_branch_id')),
            'stock' => $this->item->sellable(
                (float) $this->item->stock,
                // Only present when the request named a branch.
                array_key_exists('branch_quantity', $this->item->getAttributes())
                    ? (float) $this->item->branch_quantity
                    : null,
            ),
            'description' => $this->description,
            'images' => $this->images ?? [],
            'display_category' => $this->display_category,
            'brand' => $this->brand,
        ];
    }
}
