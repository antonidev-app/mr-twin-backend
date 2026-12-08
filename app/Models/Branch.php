<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Branch extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'warehouse_suspended' => 'boolean',
            'is_active' => 'boolean',
            'latitude' => 'float',
            'longitude' => 'float',
            'stock_synced_at' => 'datetime',
        ];
    }

    /** Offered to customers: switched on and with a stock copy to sell from. */
    public function scopeSellingOnline(Builder $query): void
    {
        $query->where('is_active', true)->whereNotNull('stock_synced_at');
    }

    public function stocks()
    {
        return $this->hasMany(BranchStock::class);
    }
}
