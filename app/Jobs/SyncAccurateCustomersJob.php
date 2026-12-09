<?php

namespace App\Jobs;

use App\Models\SyncedCustomer;
use App\Models\SyncedPriceCategory;
use App\Models\SyncLog;
use App\Services\Accurate\AccurateClient;
use App\Services\Accurate\AccurateCustomerMapper;
use App\Services\Auth\AccurateTier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Copies customer/list.do into synced_customers. Reads Accurate only.
 *
 * The full list takes about 15 minutes, so each job copies a slice and queues
 * the next one: other queued work (emails) runs in between, and no job outlives
 * the queue's retry_after.
 */
class SyncAccurateCustomersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const PAGES_PER_JOB = 60;

    // Accurate allows few parallel requests; stay well under that.
    private const CONCURRENCY = 4;

    // A run silent for this long has died and may be started again.
    private const STALE_MINUTES = 10;

    public int $tries = 3;

    public int $timeout = 80;

    public function __construct(public int $page = 1, public ?int $logId = null) {}

    public static function isRunning(): bool
    {
        return SyncLog::where('type', 'customers')
            ->where('status', 'running')
            ->where('updated_at', '>', now()->subMinutes(self::STALE_MINUTES))
            ->exists();
    }

    public function handle(AccurateClient $client): void
    {
        $next = $this->copySlice($client);

        if ($next) {
            self::dispatch($next, $this->logId);
        }
    }

    /**
     * @return int|null the page the next slice starts at, null when finished
     */
    public function copySlice(AccurateClient $client): ?int
    {
        if ($this->logId === null) {
            if (self::isRunning()) {
                return null;
            }

            $this->logId = SyncLog::create(['type' => 'customers', 'status' => 'running', 'started_at' => now()])->id;
        }

        $log = SyncLog::findOrFail($this->logId);

        // Sorted by id so customers added during the run land on the last page.
        $query = [
            'fields' => implode(',', AccurateCustomerMapper::fields()),
            'sp.pageSize' => 100,
            'sp.sort' => 'id|asc',
        ];

        $first = retry(3, fn () => $client->request('GET', 'customer/list.do', $query + ['sp.page' => $this->page]), 1000);
        $pageCount = (int) ($first['sp']['pageCount'] ?? $this->page);
        $last = min($this->page + self::PAGES_PER_JOB - 1, $pageCount);

        $count = $this->store($first['d'] ?? []);

        $remaining = $last > $this->page ? range($this->page + 1, $last) : [];

        foreach (array_chunk($remaining, self::CONCURRENCY) as $pages) {
            $pending = [];
            foreach ($pages as $page) {
                $pending[$page] = $query + ['sp.page' => $page];
            }

            for ($attempt = 1; $attempt <= 3 && $pending !== []; $attempt++) {
                foreach ($client->getMany('customer/list.do', $pending, 30) as $page => $rows) {
                    if ($rows !== null) {
                        $count += $this->store($rows);
                        unset($pending[$page]);
                    }
                }
            }

            if ($pending !== []) {
                throw new RuntimeException('Gagal mengambil halaman customer '.implode(', ', array_keys($pending)).'.');
            }
        }

        // Also bumps updated_at, which marks the run as alive.
        $log->update(['synced_count' => $log->synced_count + $count]);
        $log->touch();

        if ($last < $pageCount) {
            return $last + 1;
        }

        $this->finish($log);

        return null;
    }

    public function failed(?Throwable $e): void
    {
        SyncLog::where('id', $this->logId)->update([
            'status' => 'failed',
            'error_message' => $e?->getMessage(),
            'finished_at' => now(),
        ]);
    }

    private function store(array $rows): int
    {
        $tiers = [];
        $records = [];
        $unreachable = [];

        foreach ($rows as $row) {
            $attributes = AccurateCustomerMapper::toAttributes($row);

            // Nobody can log in as a suspended customer, or one without a phone or email.
            if ($attributes['suspended'] || (! $attributes['phone'] && ! $attributes['email'])) {
                $unreachable[] = $row['id'];

                continue;
            }

            $tier = $row['priceCategory'] ?? null;

            if (isset($tier['id'])) {
                $tiers[$tier['id']] ??= SyncedPriceCategory::firstOrCreate(
                    ['accurate_id' => $tier['id']],
                    ['name' => $tier['name'] ?? null, 'is_default' => (bool) ($tier['defaultCategory'] ?? false)],
                )->id;
            }

            // Keyed by id: one upsert may not touch the same row twice.
            $records[$row['id']] = $attributes + [
                'price_category_id' => isset($tier['id']) ? $tiers[$tier['id']] : null,
                'synced_at' => now(),
            ];
        }

        // At once, not after the two-day grace: a suspended customer or removed contact must stop receiving codes.
        if ($unreachable !== []) {
            SyncedCustomer::whereIn('accurate_id', $unreachable)->delete();
        }

        if ($records !== []) {
            SyncedCustomer::upsert(array_values($records), ['accurate_id'], [
                'customer_no', 'name', 'email', 'phone', 'suspended', 'price_category_id', 'synced_at', 'updated_at',
            ]);
        }

        return count($records);
    }

    private function finish(SyncLog $log): void
    {
        DB::transaction(function () use ($log) {
            // Gone from Accurate. The two-day grace covers a row skipped because
            // a deletion shifted the pages while a run was reading them.
            SyncedCustomer::where('synced_at', '<', $log->started_at->copy()->subDays(2))->delete();

            $this->flagTierConflicts();
        });

        app(AccurateTier::class)->applyToAll();

        $log->update(['status' => 'success', 'finished_at' => now()]);
    }

    private function flagTierConflicts(): void
    {
        SyncedCustomer::where('tier_conflict', true)->update(['tier_conflict' => false]);

        foreach (['phone', 'email'] as $contact) {
            $conflicting = SyncedCustomer::query()
                ->select($contact)
                ->whereNotNull($contact)
                ->where('suspended', false)
                ->groupBy($contact)
                ->havingRaw('count(distinct coalesce(price_category_id, 0)) > 1');

            SyncedCustomer::where('suspended', false)
                ->whereIn($contact, $conflicting)
                ->update(['tier_conflict' => true]);
        }
    }
}
