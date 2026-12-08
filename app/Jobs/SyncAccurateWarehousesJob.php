<?php

namespace App\Jobs;

use App\Models\Branch;
use App\Models\SyncLog;
use App\Services\Accurate\AccurateClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Bus;
use Throwable;

/**
 * Copies Accurate's warehouses into branches (new ones start inactive), then
 * queues a stock refresh for every active branch. Reads Accurate only.
 */
class SyncAccurateWarehousesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public bool $queueStock = true) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping('accurate-sync-warehouses'))->releaseAfter(600)];
    }

    public function handle(AccurateClient $client): void
    {
        $log = SyncLog::create(['type' => 'warehouses', 'status' => 'running', 'started_at' => now()]);
        $seen = [];

        try {
            $fields = ['id', 'name', 'suspended', 'scrapWarehouse'];

            foreach ($client->paginate('warehouse/list.do', $fields) as $page) {
                foreach ($page as $warehouse) {
                    // Scrap warehouses hold damaged goods, never sellable.
                    if (! empty($warehouse['scrapWarehouse'])) {
                        continue;
                    }

                    $this->store($client, $warehouse);
                    $seen[] = $warehouse['id'];
                }
            }

            // Warehouses that are gone (or became scrap) stop selling. An empty
            // answer is treated as a glitch rather than "everything was removed".
            if ($seen !== []) {
                Branch::whereNotIn('accurate_warehouse_id', $seen)
                    ->update(['warehouse_suspended' => true, 'is_active' => false]);
            }

            $log->update(['status' => 'success', 'synced_count' => count($seen), 'finished_at' => now()]);
        } catch (Throwable $e) {
            $log->update([
                'status' => 'failed',
                'synced_count' => count($seen),
                'error_message' => $e->getMessage(),
                'finished_at' => now(),
            ]);

            throw $e;
        }

        if ($this->queueStock) {
            $this->queueStockSync();
        }
    }

    /**
     * Chained, not queued all at once: a branch takes about a minute, and order
     * and password emails share this queue. The next branch joins the back of
     * the queue only when the previous one is done. Stalest first.
     */
    protected function queueStockSync(): void
    {
        $jobs = Branch::where('is_active', true)
            ->orderByRaw('stock_synced_at asc nulls first')
            ->pluck('id')
            ->map(fn (int $id) => new SyncAccurateBranchStockJob($id));

        if ($jobs->isNotEmpty()) {
            Bus::chain($jobs->all())->dispatch();
        }
    }

    protected function store(AccurateClient $client, array $warehouse): void
    {
        $branch = Branch::firstOrNew(['accurate_warehouse_id' => $warehouse['id']]);

        // Name, address and city are the admin's to edit after the first copy.
        if (! $branch->exists) {
            $branch->name = $warehouse['name'];

            // The list has no address fields; a failed lookup just leaves them empty.
            if (empty($warehouse['suspended'])) {
                $detail = rescue(fn () => $client->request('GET', 'warehouse/detail.do', ['id' => $warehouse['id']])['d']);
                $branch->address = ($detail['street'] ?? null) ?: null;
                $branch->city = ($detail['city'] ?? null) ?: null;
            }
        }

        $branch->warehouse_name = $warehouse['name'];
        $branch->warehouse_suspended = (bool) ($warehouse['suspended'] ?? false);

        if ($branch->warehouse_suspended) {
            $branch->is_active = false;
        }

        $branch->save();
    }
}
