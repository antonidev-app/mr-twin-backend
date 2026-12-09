<?php

namespace App\Jobs;

use App\Models\SyncedItem;
use App\Services\Accurate\AccurateClient;
use App\Services\Accurate\TierPriceSyncer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;

/**
 * Pulls each item's price tiers (item/detail.do → detailSellingPrice), which
 * item/list.do never returns — the reason a fresh item sync shows Rp 0 everywhere.
 *
 * detail.do is slow (~10s) and only works per item, so this works through the
 * backlog in batches: published items first, then items with stock, a few
 * requests at a time. Read-only against Accurate; writes local tables only.
 */
class SyncAccurateItemPricesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    /** Concurrent detail.do requests per batch — kept small to stay polite to Accurate. */
    public const CONCURRENCY = 4;

    /** Items whose prices are older than this are refreshed once nothing is pending. */
    public const STALE_AFTER_DAYS = 7;

    public function __construct(
        public int $limit = 400,
        public bool $includeSuspended = false,
        public bool $continue = true,
        public bool $inStockOnly = false,
        public int $requestTimeout = 60,
    ) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping('accurate-sync-item-prices'))->releaseAfter(3600)];
    }

    public function handle(AccurateClient $client, TierPriceSyncer $tierPrices): void
    {
        $items = $this->pending()->limit($this->limit)->get(['synced_items.id', 'synced_items.accurate_id']);

        if ($items->isEmpty()) {
            return;
        }

        $done = 0;
        $failed = 0;

        foreach ($items->chunk(self::CONCURRENCY) as $chunk) {
            $queries = $chunk->mapWithKeys(fn ($item) => [$item->id => ['id' => $item->accurate_id]])->all();

            try {
                $details = $client->getMany('item/detail.do', $queries, $this->requestTimeout);
            } catch (\Throwable $e) {
                Log::warning('accurate.sync_item_prices.batch_failed', ['error' => $e->getMessage()]);
                $failed += $chunk->count();

                continue;
            }

            foreach ($chunk as $item) {
                $detail = $details[$item->id] ?? null;

                if ($detail === null) {
                    $failed++; // stays pending, retried on a later run

                    continue;
                }

                $tierPrices->store($item->id, $detail);
                SyncedItem::query()->whereKey($item->id)->update(['prices_synced_at' => now()]);
                $done++;
            }
        }

        Log::info('accurate.sync_item_prices.batch', ['done' => $done, 'failed' => $failed]);

        // Keep draining the backlog, but never spin when nothing succeeded
        // (e.g. Accurate is down) — the schedule will try again later.
        if ($this->continue && $done > 0 && $this->pending()->exists()) {
            static::dispatch($this->limit, $this->includeSuspended, true, $this->inStockOnly, $this->requestTimeout)->delay(now()->addSeconds(5));
        }
    }

    /**
     * Never-synced items first (published, then highest stock), then the stalest.
     */
    public function pending()
    {
        return SyncedItem::query()
            ->leftJoin('product_display', 'product_display.item_id', '=', 'synced_items.id')
            ->when(! $this->includeSuspended, fn ($q) => $q->where('synced_items.suspended', false))
            ->when($this->inStockOnly, fn ($q) => $q->where('synced_items.stock', '>', 0))
            ->where(function ($q) {
                $q->whereNull('synced_items.prices_synced_at')
                    ->orWhere('synced_items.prices_synced_at', '<', now()->subDays(self::STALE_AFTER_DAYS));
            })
            ->orderByRaw('synced_items.prices_synced_at is not null')
            ->orderByRaw('coalesce(product_display.is_published, false) desc')
            ->orderByRaw('(coalesce(synced_items.stock, 0) > 0) desc')
            ->orderByDesc('synced_items.stock')
            ->orderBy('synced_items.id');
    }
}
