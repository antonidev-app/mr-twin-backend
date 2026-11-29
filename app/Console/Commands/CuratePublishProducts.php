<?php

namespace App\Console\Commands;

use App\Models\ProductDisplay;
use App\Models\SyncedCategory;
use App\Models\SyncedItem;
use App\Services\Accurate\AccurateClient;
use App\Services\Accurate\AccurateItemMapper;
use App\Services\Accurate\TierPriceSyncer;
use App\Services\Ai\OpenAiClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CuratePublishProducts extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'products:curate-publish
        {--limit=60 : Maximum number of products to publish in this run}
        {--no-ai : Publish without calling OpenAI — display_name/description/brand stay empty}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Publish a category-balanced batch of finished-product IT items from synced_items, drafting name/description/category/brand via OpenAiClient';

    /**
     * Finished-product category keywords — deliberately excludes spare-part
     * categories ("SPARE PART", "SPAREPART") since those aren't presentable
     * standalone storefront items.
     */
    protected const CATEGORY_KEYWORDS = [
        'laptop', 'komputer', 'printer', 'scan', 'audio', 'speaker', 'headset',
        'aksesoris', 'mouse', 'keyboard', 'network', 'router', 'cctv', 'kamera',
        'camera', 'monitor', 'ssd', 'flashdisk',
    ];

    public function handle(OpenAiClient $client, AccurateClient $accurateClient): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $useAi = ! $this->option('no-ai');

        $itemsByCategory = $this->eligibleItemsByCategory();

        if ($itemsByCategory->isEmpty()) {
            $this->warn('No eligible unpublished items found in the target categories.');

            return self::SUCCESS;
        }

        $selected = $this->roundRobinSelect($itemsByCategory, $limit);

        $this->info("Selected {$selected->count()} items across {$itemsByCategory->count()} categories.");

        $published = 0;
        $failed = 0;

        $bar = $this->output->createProgressBar($selected->count());
        $bar->start();

        foreach ($selected as $item) {
            $attributes = ['is_published' => true];

            if ($useAi) {
                try {
                    $draft = $client->draftProduct($item);
                    $attributes['display_name'] = $draft['display_name'];
                    $attributes['description'] = $draft['description'];
                    $attributes['display_category'] = $draft['display_category'];
                    $attributes['brand'] = $draft['brand'];
                } catch (\Throwable $e) {
                    // Deliberately broad — a transient network timeout calling
                    // OpenAI (ConnectionException, not an AiEnrichmentException)
                    // must not abort the whole batch either.
                    Log::warning('products:curate-publish ai draft failed', [
                        'item_id' => $item->id,
                        'error' => $e->getMessage(),
                    ]);
                    $failed++;
                    $bar->advance();

                    continue;
                }
            }

            // synced_items.unit_price (item/list.do) is frequently 0 or a
            // wholesale/B2B tier for this store — resolve the retail-facing
            // price from item/detail.do instead. Best-effort: a failure here
            // shouldn't discard an otherwise-good AI draft, it just leaves
            // price_override null and effective_price falls back to the raw
            // (possibly wrong) unit_price until this item is retried.
            try {
                $detail = $accurateClient->request('GET', 'item/detail.do', ['id' => $item->accurate_id]);
                $price = AccurateItemMapper::resolveRetailPrice($detail['d'] ?? []);

                // Keep every price tier locally too, so the storefront can show
                // each customer the price for their own price category.
                app(TierPriceSyncer::class)->store($item->id, $detail['d'] ?? []);

                if ($price !== null) {
                    $attributes['price_override'] = $price;
                }
            } catch (\Throwable $e) {
                Log::warning('products:curate-publish price resolve failed', [
                    'item_id' => $item->id,
                    'error' => $e->getMessage(),
                ]);
            }

            ProductDisplay::query()->updateOrCreate(['item_id' => $item->id], $attributes);
            $published++;
            $bar->advance();

            // Courtesy pause before the next item's Accurate detail.do call —
            // see RefreshProductPrices for why (sustained back-to-back calls
            // seem to make Accurate's API increasingly likely to stall).
            usleep(250_000);
        }

        $bar->finish();
        $this->newLine(2);

        $summary = "Published {$published} products.";
        if ($failed > 0) {
            $summary .= " {$failed} failed AI draft and were skipped (re-run the command to retry them).";
        }
        $this->info($summary);

        return self::SUCCESS;
    }

    /**
     * @return \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<int, SyncedItem>>
     */
    protected function eligibleItemsByCategory()
    {
        $categories = SyncedCategory::query()->get()->filter(function ($category) {
            $name = strtolower($category->name);

            if (str_contains($name, 'sparepart') || str_contains($name, 'spare part')) {
                return false;
            }

            foreach (self::CATEGORY_KEYWORDS as $keyword) {
                if (str_contains($name, $keyword)) {
                    return true;
                }
            }

            return false;
        });

        return $categories
            ->mapWithKeys(function ($category) {
                $items = SyncedItem::query()
                    ->where('category_id', $category->accurate_id)
                    ->where('suspended', false)
                    ->where('item_type', 'INVENTORY')
                    ->where('stock', '>', 0)
                    ->whereDoesntHave('productDisplay')
                    ->orderByDesc('stock')
                    ->get();

                return [$category->id => $items];
            })
            ->filter(fn ($items) => $items->isNotEmpty());
    }

    /**
     * Round-robins across categories so the batch isn't dominated by
     * whichever category happens to have the most eligible stock.
     */
    protected function roundRobinSelect($itemsByCategory, int $limit)
    {
        $selected = collect();
        $pointers = $itemsByCategory->map(fn () => 0);

        while ($selected->count() < $limit) {
            $progressed = false;

            foreach ($itemsByCategory as $categoryId => $items) {
                if ($selected->count() >= $limit) {
                    break;
                }

                $pointer = $pointers[$categoryId];

                if ($pointer >= $items->count()) {
                    continue;
                }

                $selected->push($items[$pointer]);
                $pointers[$categoryId] = $pointer + 1;
                $progressed = true;
            }

            if (! $progressed) {
                break;
            }
        }

        return $selected;
    }
}
