<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SyncedItemBranchPrice extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'accurate_branch_id' => 'integer'];
    }

    public function priceCategory()
    {
        return $this->belongsTo(SyncedPriceCategory::class, 'price_category_id');
    }
}
