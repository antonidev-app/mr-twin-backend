<?php

namespace App\Console\Commands;

use App\Jobs\SyncAccuratePriceCategoriesJob;
use App\Services\Accurate\AccurateClient;
use App\Services\Accurate\AccuratePriceCategoryMapper;
use Illuminate\Console\Command;

class SyncAccuratePriceCategories extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'accurate:sync-price-categories {--sync : Run inline instead of dispatching to the queue} {--dry-run : Fetch and print the first page only, write nothing}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sync price categories from Accurate price-category/list.do into the local synced_price_categories table';

    /**
     * Execute the console command.
     */
    public function handle(AccurateClient $client): int
    {
        if ($this->option('dry-run')) {
            return $this->dryRun($client);
        }

        if ($this->option('sync')) {
            (new SyncAccuratePriceCategoriesJob)->handle($client);
            $this->info('Sync completed inline.');

            return self::SUCCESS;
        }

        SyncAccuratePriceCategoriesJob::dispatch();
        $this->info('Sync job dispatched to the queue.');

        return self::SUCCESS;
    }

    protected function dryRun(AccurateClient $client): int
    {
        foreach ($client->paginate('price-category/list.do', AccuratePriceCategoryMapper::fields()) as $page) {
            $this->line('First page price category count: '.count($page));
            $this->line(json_encode($page[0] ?? null, JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->warn('No price categories returned.');

        return self::SUCCESS;
    }
}
