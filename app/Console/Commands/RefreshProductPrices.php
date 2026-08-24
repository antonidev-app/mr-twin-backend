<?php

namespace App\Console\Commands;

use App\Models\ProductDisplay;
use App\Models\SyncedItemPrice;
use App\Models\SyncedPriceCategory;
use App\Services\Accurate\AccurateClient;
use App\Services\Accurate\AccurateItemMapper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class RefreshProductPrices extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'products:refresh-prices
        {--all : Refresh unpublished curated products too, not just published ones}
        {--missing-only : Only fetch products that don\'t have a price_override yet, skipping already-resolved ones}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Re-resolve price_override for curated products from Accurate item/detail.do — fixes stale/blank prices without waiting for a full re-curation';

    public function handle(AccurateClient $client): int
    {
        $products = ProductDisplay::query()
            ->with('item')
            ->when(! $this->option('all'), fn ($q) => $q->where('is_published', true))
            ->when($this->option('missing-only'), fn ($q) => $q->whereNull('price_override'))
            ->get();

        if ($products->isEmpty()) {
            $this->warn('No curated products found.');

            return self::SUCCESS;
        }

        $this->info("Refreshing prices for {$products->count()} product(s).");

        $updated = 0;
        $unchanged = 0;
        $failed = 0;

        $bar = $this->output->createProgressBar($products->count());
        $bar->start();

        foreach ($products as $product) {
            try {
                $detail = $client->request('GET', 'item/detail.do', ['id' => $product->item->accurate_id]);
                $price = AccurateItemMapper::resolveRetailPrice($detail['d'] ?? []);

                $this->storeTierPrices($product->item_id, $detail['d'] ?? []);

                if ($price === null) {
                    $unchanged++;
                } elseif ((float) $product->price_override === $price) {
                    $unchanged++;
                } else {
                    $product->update(['price_override' => $price]);
                    $updated++;
                }
            } catch (\Throwable $e) {
                // Deliberately broad — a transient network timeout calling
                // Accurate (ConnectionException, not an AccurateException
                // subclass) must not abort the whole batch either. This is a
                // best-effort refresh: log and move on, re-run to retry.
                Log::warning('products:refresh-prices failed', [
                    'item_id' => $product->item_id,
                    'error' => $e->getMessage(),
                ]);
                $failed++;
            }

            $bar->advance();

            // A brief courtesy pause — hammering item/detail.do back-to-back
            // for dozens of items in a row seems to make Accurate's API
            // increasingly likely to stall until the client-side timeout
            // (observed: failure rate climbed across consecutive full runs).
            usleep(250_000);
        }

        $bar->finish();
        $this->newLine(2);

        $summary = "Updated {$updated}, unchanged {$unchanged}.";
        if ($failed > 0) {
            $summary .= " {$failed} failed (re-run to retry).";
        }
        $this->info($summary);

        return self::SUCCESS;
    }

    /**
     * Persist every priced tier from this item/detail.do payload — reuses
     * the request already made for resolveRetailPrice() above rather than
     * calling Accurate again just for tier prices.
     */
    protected function storeTierPrices(int $itemId, array $detail): void
    {
        foreach (AccurateItemMapper::toTierPriceRows($detail) as $row) {
            $category = SyncedPriceCategory::query()->updateOrCreate(
                ['accurate_id' => $row['accurate_id']],
                ['name' => $row['name'], 'is_default' => $row['is_default']],
            );

            SyncedItemPrice::query()->updateOrCreate(
                ['item_id' => $itemId, 'price_category_id' => $category->id],
                ['price' => $row['price']],
            );
        }
    }
}
