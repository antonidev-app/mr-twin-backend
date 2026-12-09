<?php

namespace App\Console\Commands;

use App\Jobs\SyncAccurateItemPricesJob;
use App\Services\Accurate\AccurateClient;
use App\Services\Accurate\TierPriceSyncer;
use Illuminate\Console\Command;

class SyncAccurateItemPrices extends Command
{
    protected $signature = 'accurate:sync-item-prices
        {--sync : Run one batch inline instead of dispatching to the queue}
        {--limit=400 : Items per batch}
        {--all : Include suspended items too}
        {--in-stock : Only items with stock > 0}
        {--timeout=60 : Per-request timeout in seconds (slow items need 120-240)}';

    protected $description = 'Pull per-price-category selling prices (item/detail.do) for synced items, published and in-stock first';

    public function handle(AccurateClient $client, TierPriceSyncer $tierPrices): int
    {
        $job = new SyncAccurateItemPricesJob(
            limit: (int) $this->option('limit'),
            includeSuspended: (bool) $this->option('all'),
            continue: ! $this->option('sync'),
            inStockOnly: (bool) $this->option('in-stock'),
            requestTimeout: (int) $this->option('timeout'),
        );

        $pending = $job->pending()->count();
        $this->info("{$pending} item(s) pending price sync.");

        if ($this->option('sync')) {
            $job->handle($client, $tierPrices);
            $this->info('Batch completed inline; '.$job->pending()->count().' still pending.');

            return self::SUCCESS;
        }

        SyncAccurateItemPricesJob::dispatch($job->limit, $job->includeSuspended, true, $job->inStockOnly, $job->requestTimeout);
        $this->info('Price sync dispatched to the queue; it keeps going until the backlog is drained.');

        return self::SUCCESS;
    }
}
