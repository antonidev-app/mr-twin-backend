<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderReturn extends Model
{
    /** Days after the order is received in which a return can be filed. */
    public const WINDOW_DAYS = 7;

    public const REASONS = ['damaged', 'wrong_item', 'not_as_described'];

    protected $guarded = [];

    protected $attributes = ['status' => 'requested'];

    protected function casts(): array
    {
        return [
            'photos' => 'array',
            'refund_amount' => 'decimal:2',
            'received_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    public function order()
    {
        return $this->belongsTo(LocalOrder::class, 'local_order_id');
    }

    public function items()
    {
        return $this->hasMany(OrderReturnItem::class);
    }
}
