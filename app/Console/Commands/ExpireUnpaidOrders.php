<?php

namespace App\Console\Commands;

use App\Models\LocalOrder;
use App\Services\Orders\OrderWorkflow;
use Illuminate\Console\Command;

class ExpireUnpaidOrders extends Command
{
    protected $signature = 'orders:expire';

    protected $description = 'Cancel unpaid orders that are past their payment deadline';

    public function handle(OrderWorkflow $workflow): int
    {
        $count = 0;

        LocalOrder::query()
            ->where('status', 'pending')
            ->where('payment_status', '!=', 'paid')
            ->where('expires_at', '<=', now())
            ->eachById(function (LocalOrder $order) use ($workflow, &$count) {
                if ($workflow->expire($order)->status === 'cancelled') {
                    $count++;
                }
            });

        $this->info("Expired {$count} order(s).");

        return self::SUCCESS;
    }
}
