<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerAdminResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'price_category_id' => $this->price_category_id,
            'price_category' => $this->whenLoaded('priceCategory', fn () => $this->priceCategory ? [
                'id' => $this->priceCategory->id,
                'accurate_id' => $this->priceCategory->accurate_id,
                'name' => $this->priceCategory->name,
                'is_default' => $this->priceCategory->is_default,
            ] : null),
        ];
    }
}
