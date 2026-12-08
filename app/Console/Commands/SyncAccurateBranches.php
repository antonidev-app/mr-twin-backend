<?php

namespace App\Console\Commands;

use App\Jobs\SyncAccurateBranchStockJob;
use App\Jobs\SyncAccurateWarehousesJob;
use App\Models\Branch;
use App\Services\Accurate\AccurateClient;
use Illuminate\Console\Command;

class SyncAccurateBranches extends Command
{
    protected $signature = 'accurate:sync-branches {--sync : Run inline instead of dispatching to the queue}';

    protected $description = 'Copy Accurate warehouses into branches and refresh stock of the active ones';

    public function handle(AccurateClient $client): int
    {
        if (! $this->option('sync')) {
            SyncAccurateWarehousesJob::dispatch();
            $this->info('Sync job dispatched to the queue.');

            return self::SUCCESS;
        }

        (new SyncAccurateWarehousesJob(queueStock: false))->handle($client);
        $this->info('Warehouses copied: '.Branch::count());

        foreach (Branch::where('is_active', true)->orderBy('name')->get() as $branch) {
            $started = now()->startOfSecond();
            (new SyncAccurateBranchStockJob($branch->id))->handle($client);

            if ($branch->fresh()->stock_synced_at?->lt($started) ?? true) {
                $this->error("{$branch->name}: failed, see sync_logs");
            } else {
                $this->info("{$branch->name}: {$branch->stocks()->count()} items in stock");
            }
        }

        return self::SUCCESS;
    }
}
