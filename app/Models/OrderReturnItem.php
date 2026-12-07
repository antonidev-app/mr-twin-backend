<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderReturnItem extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'restockable' => 'boolean',
        ];
    }

    public function orderItem()
    {
        return $this->belongsTo(LocalOrderItem::class, 'local_order_item_id');
    }
}
