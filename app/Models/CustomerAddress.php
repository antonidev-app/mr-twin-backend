<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerAddress extends Model
{
    protected $guarded = [];

    protected $hidden = ['customer_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
        ];
    }
}
