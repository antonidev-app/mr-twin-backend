<?php

namespace App\Console\Commands;

use App\Jobs\SyncAccurateCustomersJob;
use App\Services\Accurate\AccurateClient;
use Illuminate\Console\Command;
use Throwable;

class SyncAccurateCustomers extends Command
{
    protected $signature = 'accurate:sync-customers {--sync : Run inline instead of dispatching to the queue}';

    protected $description = 'Copy Accurate customers (contact and price category) into synced_customers';

    public function handle(AccurateClient $client): int
    {
        if (SyncAccurateCustomersJob::isRunning()) {
            $this->warn('A customer sync is already running.');

            return self::FAILURE;
        }

        if (! $this->option('sync')) {
            SyncAccurateCustomersJob::dispatch();
            $this->info('Sync job dispatched to the queue.');

            return self::SUCCESS;
        }

        $job = new SyncAccurateCustomersJob;

        try {
            while ($next = $job->copySlice($client)) {
                $this->line("Next page: {$next}");
                $job->page = $next;
            }
        } catch (Throwable $e) {
            $job->failed($e);

            throw $e;
        }

        $this->info('Sync completed inline.');

        return self::SUCCESS;
    }
}
