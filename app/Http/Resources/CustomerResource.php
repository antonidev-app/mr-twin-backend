<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'verified_phone' => $this->verified_phone,
            'company_name' => $this->company_name,
            'tax_id' => $this->tax_id,
            'company_address' => $this->company_address,
        ];
    }
}
