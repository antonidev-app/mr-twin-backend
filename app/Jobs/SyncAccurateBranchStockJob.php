<?php

namespace App\Jobs;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\SyncedItem;
use App\Models\SyncLog;
use App\Services\Accurate\AccurateClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Replaces one branch's local stock with what item/list-stock.do reports for
 * its warehouse (physical quantity on hand). Reads Accurate only.
 */
class SyncAccurateBranchStockJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // Accurate allows few parallel requests; stay well under that.
    private const CONCURRENCY = 4;

    // Only used up while waiting for another run of the same branch.
    public int $tries = 3;

    // A warehouse lists every item, a few hundred pages.
    public int $timeout = 900;

    public function __construct(public int $branchId) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping("accurate-sync-branch-stock-{$this->branchId}"))->releaseAfter(900)];
    }

    public function handle(AccurateClient $client): void
    {
        $branch = Branch::find($this->branchId);

        if (! $branch) {
            return;
        }

        $log = SyncLog::create(['type' => 'branch_stock', 'status' => 'running', 'started_at' => now()]);

        try {
            $count = $this->replaceStock($branch, $this->fetch($client, $branch->warehouse_name));

            $log->update(['status' => 'success', 'synced_count' => $count, 'finished_at' => now()]);
        } catch (Throwable $e) {
            $log->update([
                'status' => 'failed',
                'error_message' => "{$branch->warehouse_name}: {$e->getMessage()}",
                'finished_at' => now(),
            ]);

            // Not rethrown: that would drop every branch chained after this one.
            // The old stock stays and the next hourly run tries again.
            report($e);
        }
    }

    /**
     * Every page is fetched before anything is written, so a failure halfway
     * leaves the previous stock in place.
     *
     * @return array<int, float> quantity on hand keyed by Accurate item id
     */
    protected function fetch(AccurateClient $client, string $warehouse): array
    {
        $query = ['warehouseName' => $warehouse, 'sp.pageSize' => 100];

        $first = retry(3, fn () => $client->request('GET', 'item/list-stock.do', $query + ['sp.page' => 1]), 1000);
        $pageCount = (int) ($first['sp']['pageCount'] ?? 1);
        $rows = $first['d'] ?? [];

        $remaining = $pageCount > 1 ? range(2, $pageCount) : [];

        foreach (array_chunk($remaining, self::CONCURRENCY) as $pages) {
            $pending = [];
            foreach ($pages as $page) {
                $pending[$page] = $query + ['sp.page' => $page];
            }

            for ($attempt = 1; $attempt <= 3 && $pending !== []; $attempt++) {
                foreach ($client->getMany('item/list-stock.do', $pending) as $page => $result) {
                    if ($result !== null) {
                        array_push($rows, ...$result);
                        unset($pending[$page]);
                    }
                }
            }

            if ($pending !== []) {
                throw new RuntimeException('Gagal mengambil halaman stok '.implode(', ', array_keys($pending)).'.');
            }
        }

        $quantities = [];
        foreach ($rows as $row) {
            if (($row['quantity'] ?? 0) > 0) {
                $quantities[$row['id']] = (float) $row['quantity'];
            }
        }

        return $quantities;
    }

    protected function replaceStock(Branch $branch, array $quantities): int
    {
        // Items not copied yet are picked up by the next run, after the item sync.
        $itemIds = SyncedItem::whereIn('accurate_id', array_keys($quantities))->pluck('id', 'accurate_id');

        $rows = [];
        foreach ($itemIds as $accurateId => $itemId) {
            $rows[] = ['branch_id' => $branch->id, 'item_id' => $itemId, 'quantity' => $quantities[$accurateId]];
        }

        DB::transaction(function () use ($branch, $rows) {
            $branch->stocks()->delete();

            foreach (array_chunk($rows, 500) as $chunk) {
                BranchStock::insert($chunk);
            }

            $branch->update(['stock_synced_at' => now()]);
        });

        return count($rows);
    }
}
