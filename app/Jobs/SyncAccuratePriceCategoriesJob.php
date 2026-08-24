<?php

namespace App\Jobs;

use App\Models\SyncedPriceCategory;
use App\Models\SyncLog;
use App\Services\Accurate\AccurateClient;
use App\Services\Accurate\AccuratePriceCategoryMapper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncAccuratePriceCategoriesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function middleware(): array
    {
        return [(new WithoutOverlapping('accurate-sync-price-categories'))->releaseAfter(600)];
    }

    public function handle(AccurateClient $client): void
    {
        $log = SyncLog::create(['type' => 'price_categories', 'status' => 'running', 'started_at' => now()]);
        $count = 0;

        try {
            foreach ($client->paginate('price-category/list.do', AccuratePriceCategoryMapper::fields()) as $page) {
                foreach ($page as $category) {
                    SyncedPriceCategory::query()->updateOrCreate(
                        ['accurate_id' => $category['id']],
                        AccuratePriceCategoryMapper::toSyncedPriceCategoryAttributes($category),
                    );
                    $count++;
                }
            }

            $log->update(['status' => 'success', 'synced_count' => $count, 'finished_at' => now()]);
        } catch (Throwable $e) {
            $log->update([
                'status' => 'failed',
                'synced_count' => $count,
                'error_message' => $e->getMessage(),
                'finished_at' => now(),
            ]);

            throw $e;
        }

        Log::info('accurate.sync_price_categories.completed', ['synced' => $count]);
    }
}
