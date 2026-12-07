<?php

namespace App\Services\Orders;

use App\Models\LocalOrder;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The one place an order's status changes: it enforces which moves are legal
 * and writes the history row.
 */
class OrderWorkflow
{
    /**
     * Run $callback on a freshly row-locked copy of the order, so a webhook,
     * the expiry command and a click can't act on the same stale state.
     */
    public function locked(LocalOrder $order, Closure $callback): LocalOrder
    {
        return DB::transaction(function () use ($order, $callback) {
            $fresh = LocalOrder::query()->lockForUpdate()->findOrFail($order->getKey());
            $callback($fresh);

            return $fresh;
        });
    }

    /**
     * Must be called inside locked(). $attributes are saved with the status.
     */
    public function transition(
        LocalOrder $order,
        string $to,
        string $actorType,
        ?string $actorName = null,
        ?string $note = null,
        array $attributes = [],
    ): void {
        $from = $order->status;
        $order->fill($attributes);

        abort_unless(
            in_array($to, $order->allowedNextStatuses(), true),
            422,
            "Status pesanan tidak bisa diubah dari {$from} ke {$to}."
        );

        $order->status = $to;

        if ($to === 'completed') {
            $order->completed_at = now();
        }

        $order->save();

        $this->record($order, $from, $actorType, $actorName, $note);
    }

    public function record(
        LocalOrder $order,
        ?string $from,
        string $actorType,
        ?string $actorName = null,
        ?string $note = null,
    ): void {
        $order->statusHistories()->create([
            'from_status' => $from,
            'to_status' => $order->status,
            'actor_type' => $actorType,
            'actor_name' => $actorName,
            'note' => $note,
        ]);
    }

    /** Close an unpaid order whose payment window has passed. */
    public function expire(LocalOrder $order): LocalOrder
    {
        return $this->locked($order, function (LocalOrder $fresh) {
            if ($fresh->status !== 'pending' || $fresh->payment_status === 'paid') {
                return;
            }

            $this->transition($fresh, 'cancelled', 'system', note: 'Batas waktu pembayaran lewat.', attributes: [
                'payment_status' => 'expired',
            ]);
        });
    }
}
