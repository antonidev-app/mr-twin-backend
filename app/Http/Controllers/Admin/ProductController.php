<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\Ai\AiEnrichmentException;
use App\Exceptions\Images\ImageFetchException;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\ProductAdminResource;
use App\Models\ProductDisplay;
use App\Models\SyncedItem;
use App\Services\Accurate\AccurateClient;
use App\Services\Accurate\AccurateItemMapper;
use App\Services\Accurate\TierPriceSyncer;
use App\Services\Ai\OpenAiClient;
use App\Services\Images\ImageSuggester;
use App\Services\Images\SafeFetcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $request->validate([
            'q' => ['nullable', 'string'],
            'is_published' => ['nullable', 'boolean'],
            'suspended' => ['nullable', 'boolean'],
            'item_type' => ['nullable', 'string'],
            'category' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $items = SyncedItem::query()
            ->with('productDisplay', 'category', 'tierPrices.priceCategory')
            ->when($request->filled('q'), function ($query) use ($request) {
                $term = $request->string('q');
                $query->where(function ($query) use ($term) {
                    $query->where('name', 'ilike', "%{$term}%")->orWhere('sku', 'ilike', "%{$term}%");
                });
            })
            ->when($request->has('is_published'), function ($query) use ($request) {
                if ($request->boolean('is_published')) {
                    $query->whereHas('productDisplay', fn ($q) => $q->where('is_published', true));
                } else {
                    $query->where(function ($query) {
                        $query->whereDoesntHave('productDisplay')
                            ->orWhereHas('productDisplay', fn ($q) => $q->where('is_published', false));
                    });
                }
            })
            ->when($request->has('suspended'), fn ($query) => $query->where('suspended', $request->boolean('suspended')))
            ->when($request->filled('item_type'), fn ($query) => $query->where('item_type', $request->string('item_type')))
            ->when($request->filled('category'), function ($query) use ($request) {
                $name = mb_strtolower(trim($request->string('category')));
                // Include every descendant: items usually sit in leaf categories
                // (e.g. CCTV > KAMERA CCTV + DVR > CCTV HIKVISION), so filtering by a
                // parent category must match its whole subtree.
                $query->whereRaw(
                    'category_id in (
                        with recursive tree(accurate_id) as (
                            select accurate_id from synced_categories where lower(name) = ?
                            union
                            select c.accurate_id from synced_categories c
                            join tree t on c.parent_id = t.accurate_id
                        )
                        select accurate_id from tree
                    )',
                    [$name],
                );
            })
            ->orderBy('name')
            ->paginate($request->integer('per_page', 20));

        return ProductAdminResource::collection($items);
    }

    public function show(SyncedItem $item, AccurateClient $client, TierPriceSyncer $tierPrices)
    {
        $item->load('tierPrices');

        // Tier prices only exist in Accurate's item/detail.do, never in the list
        // sync. Fetch them once on first view (a read-only GET) and cache locally.
        if ($item->tierPrices->isEmpty()) {
            try {
                $detail = $client->request('GET', 'item/detail.do', ['id' => $item->accurate_id]);
                $tierPrices->store($item->id, $detail['d'] ?? []);
            } catch (\Throwable $e) {
                Log::warning('admin.product_tier_prices_failed', ['item_id' => $item->id, 'error' => $e->getMessage()]);
            }
        }

        return new ProductAdminResource($item->load('productDisplay', 'category', 'tierPrices.priceCategory'));
    }

    public function update(Request $request, SyncedItem $item)
    {
        $validated = $request->validate([
            'is_published' => ['required', 'boolean'],
            'display_name' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'display_category' => ['nullable', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:255'],
            'sort_order' => ['nullable', 'integer'],
        ]);

        ProductDisplay::query()->updateOrCreate(['item_id' => $item->id], $validated);

        return new ProductAdminResource($item->fresh('productDisplay'));
    }

    public function aiDraft(SyncedItem $item, OpenAiClient $client)
    {
        // The OpenAI call allows up to 60s, which would trip PHP's 30s default
        // and kill the (single-threaded) dev server mid-request.
        set_time_limit(90);

        try {
            $draft = $client->draftProduct($item);
        } catch (AiEnrichmentException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json($draft);
    }

    public function uploadImage(Request $request, SyncedItem $item)
    {
        $request->validate(['image' => ['required', 'image', 'max:4096']]);

        $path = $request->file('image')->store("products/{$item->id}", 'public');

        $this->appendImage($item, Storage::disk('public')->url($path));

        return new ProductAdminResource($item->fresh('productDisplay'));
    }

    /**
     * AI-assisted image search: the model proposes product pages on trusted
     * sites and every candidate is verified server-side before it's returned,
     * so the admin only ever sees links that really serve an image.
     */
    public function suggestImages(SyncedItem $item, ImageSuggester $suggester)
    {
        // Model call + up to six verified downloads can exceed PHP's default.
        set_time_limit(150);

        try {
            $suggestions = $suggester->suggest($item);
        } catch (AiEnrichmentException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json(['data' => $suggestions]);
    }

    /**
     * Download a remote image (an AI suggestion or a pasted link) and store it
     * on our own disk — we never keep the third-party URL, so the storefront
     * can't break when the source site changes or blocks hotlinking.
     */
    public function importImage(Request $request, SyncedItem $item, SafeFetcher $fetcher)
    {
        $validated = $request->validate([
            'url' => ['required', 'url:http,https', 'max:2048'],
            'source_url' => ['nullable', 'url:http,https', 'max:2048'],
        ]);

        try {
            $image = $fetcher->fetchImage($validated['url']);
        } catch (ImageFetchException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $path = "products/{$item->id}/".Str::uuid().".{$image->extension}";
        Storage::disk('public')->put($path, $image->body);

        $this->appendImage($item, Storage::disk('public')->url($path));

        // Provenance for audit: where the stored file originally came from.
        Log::info('product.image.imported', [
            'item_id' => $item->id,
            'user_id' => $request->user()?->id,
            'image_url' => $validated['url'],
            'source_url' => $validated['source_url'] ?? null,
            'stored_path' => $path,
        ]);

        return new ProductAdminResource($item->fresh('productDisplay'));
    }

    protected function appendImage(SyncedItem $item, string $url): void
    {
        $product = ProductDisplay::query()->firstOrCreate(['item_id' => $item->id]);

        $images = $product->images ?? [];
        $images[] = $url;
        $product->update(['images' => $images]);
    }

    public function deleteImage(Request $request, SyncedItem $item)
    {
        $validated = $request->validate(['url' => ['required', 'string']]);

        $product = $item->productDisplay;
        abort_if(! $product, 404);

        $images = array_values(array_filter(
            $product->images ?? [],
            fn ($url) => $url !== $validated['url'],
        ));
        $product->update(['images' => $images]);

        Storage::disk('public')->delete(Str::after($validated['url'], '/storage/'));

        return new ProductAdminResource($item->fresh('productDisplay'));
    }
}
