<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class LocalOrder extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'total_amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'expires_at' => 'datetime',
            'accurate_recorded_at' => 'datetime',
            'shipping_cost' => 'decimal:2',
            'shipped_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** For these, `shipped` means "ready at the branch". */
    public function isPickup(): bool
    {
        return $this->fulfillment_method === 'pickup';
    }

    /** @return list<string> */
    public function allowedNextStatuses(): array
    {
        $paid = $this->payment_status === 'paid';

        return match ($this->status) {
            'pending' => $paid ? ['processing', 'cancelled'] : ['cancelled'],
            'processing' => $paid ? ['shipped', 'cancelled'] : ['cancelled'],
            // A parcel on its way can't be called back; one waiting on the shelf can.
            'shipped' => $this->isPickup() ? ['completed', 'cancelled'] : ['completed'],
            // Only for a payment that arrived after the order was closed.
            'cancelled' => $paid ? ['processing'] : [],
            default => [],
        };
    }

    /**
     * Orders that are spoken for but that Accurate's stock doesn't reflect yet:
     * not cancelled, not already entered into Accurate, and not an unpaid order
     * past its deadline.
     */
    public function scopeHoldingStock(Builder $query): void
    {
        $query->where('status', '!=', 'cancelled')
            ->whereNull('accurate_recorded_at')
            ->where(fn (Builder $q) => $q
                ->where('status', '!=', 'pending')
                ->orWhere('payment_status', 'paid')
                ->orWhereNull('expires_at')
                ->orWhere('expires_at', '>', now()));
    }

    public function returnDeadline(): ?Carbon
    {
        return $this->completed_at?->copy()->addDays(OrderReturn::WINDOW_DAYS);
    }

    public function isReturnable(): bool
    {
        return $this->status === 'completed' && (bool) $this->returnDeadline()?->isFuture();
    }

    /**
     * Units per order item not already in a return (rejected ones don't count).
     *
     * @return array<int, float>
     */
    public function returnableQuantities(): array
    {
        $claimed = OrderReturnItem::query()
            ->join('order_returns', 'order_returns.id', '=', 'order_return_items.order_return_id')
            ->where('order_returns.local_order_id', $this->id)
            ->where('order_returns.status', '!=', 'rejected')
            ->groupBy('local_order_item_id')
            ->selectRaw('local_order_item_id, sum(quantity) as total')
            ->pluck('total', 'local_order_item_id');

        return $this->items
            ->mapWithKeys(fn ($item) => [$item->id => (float) $item->quantity - (float) ($claimed[$item->id] ?? 0)])
            ->all();
    }

    public function returns()
    {
        return $this->hasMany(OrderReturn::class)->orderBy('id');
    }

    public function statusHistories()
    {
        return $this->hasMany(LocalOrderStatusHistory::class)->orderBy('id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function items()
    {
        return $this->hasMany(LocalOrderItem::class);
    }
}
