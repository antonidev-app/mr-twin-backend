<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\ProductDisplay;
use App\Models\ShippingZone;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    protected const RELATED_LIMIT = 8;

    public function index(Request $request)
    {
        $validated = $request->validate([
            'display_category' => ['nullable', 'string'],
            'brand' => ['nullable', 'string'],
            'min_price' => ['nullable', 'numeric', 'min:0'],
            'max_price' => ['nullable', 'numeric', 'min:0'],
            'q' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $products = ProductDisplay::query()
            ->with(self::productRelations(self::branch($request)))
            ->where('is_published', true)
            ->when($validated['display_category'] ?? null, fn ($q, $v) => $q->where('display_category', $v))
            ->when($validated['brand'] ?? null, fn ($q, $v) => $q->where('brand', $v))
            ->when($validated['q'] ?? null, fn ($q, $term) => $q->where(function ($q) use ($term) {
                // `<%` is pg_trgm's word-similarity operator: does `$term` fuzzy-match
                // some word-boundary substring of the column, not the whole string.
                // Plain `similarity()`/`%` compares the whole string and tanks on
                // these products' raw ERP names (100+ chars, spec-stuffed) even for
                // a one-letter typo — word_similarity is what actually works here.
                $q->where('display_name', 'ilike', "%{$term}%")
                    ->orWhereRaw('? <% display_name', [$term])
                    ->orWhereHas('item', fn ($q) => $q->where('name', 'ilike', "%{$term}%")
                        ->orWhereRaw('? <% name', [$term]));
            }))
            ->when($validated['min_price'] ?? null, fn ($q, $v) => self::wherePrice($q, '>=', $v))
            ->when($validated['max_price'] ?? null, fn ($q, $v) => self::wherePrice($q, '<=', $v))
            ->orderBy('sort_order')
            ->paginate($validated['per_page'] ?? 20);

        return ProductResource::collection($products);
    }

    public function show(Request $request, ProductDisplay $product)
    {
        abort_unless($product->is_published, 404);

        return new ProductResource($product->load(self::productRelations(self::branch($request))));
    }

    public function related(Request $request, ProductDisplay $product)
    {
        abort_unless($product->is_published, 404);

        if (! $product->display_category) {
            return ProductResource::collection(collect());
        }

        $related = ProductDisplay::query()
            ->with(self::productRelations(self::branch($request)))
            ->where('is_published', true)
            ->where('display_category', $product->display_category)
            ->where('id', '!=', $product->id)
            ->orderBy('sort_order')
            ->limit(self::RELATED_LIMIT)
            ->get();

        return ProductResource::collection($related);
    }

    public function branches()
    {
        $branches = Branch::sellingOnline()->orderBy('city')->orderBy('name')
            ->get(['id', 'name', 'address', 'city', 'phone', 'latitude', 'longitude']);

        return response()->json(['data' => $branches]);
    }

    public function shippingZones()
    {
        $zones = ShippingZone::where('is_active', true)->orderBy('name')->get(['id', 'name', 'rate']);

        return response()->json(['data' => $zones]);
    }

    /** The branch the visitor shops at, if any: it decides stock and price. */
    protected static function branch(Request $request): ?Branch
    {
        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('is_active', true)],
        ]);

        $branch = Branch::find($validated['branch_id'] ?? null);

        // Read by ProductResource.
        $request->attributes->set('price_branch_id', $branch?->price_branch_id);

        return $branch;
    }

    protected static function productRelations(?Branch $branch = null): array
    {
        return [
            'item' => fn ($q) => $q->withReservedQuantity()
                ->when($branch, fn ($q) => $q->withBranchStock($branch->id)),
            'item.tierPrices.priceCategory',
            'item.branchPrices' => fn ($q) => $q->where('accurate_branch_id', $branch?->price_branch_id ?? 0),
            'item.branchPrices.priceCategory',
        ];
    }

    /**
     * Filter by `effective_price` (price_override, falling back to the raw
     * synced unit_price) rather than the raw column alone — otherwise
     * min/max price filtering would disagree with the price ProductResource
     * actually displays for curated products.
     */
    protected static function wherePrice($query, string $operator, float $value)
    {
        return $query->where(function ($q) use ($operator, $value) {
            $q->where(function ($q) use ($operator, $value) {
                $q->whereNotNull('price_override')->where('price_override', $operator, $value);
            })->orWhere(function ($q) use ($operator, $value) {
                $q->whereNull('price_override')->whereHas('item', fn ($q) => $q->where('unit_price', $operator, $value));
            });
        });
    }

    /** Brands a shopper can actually filter by. */
    public function brands()
    {
        $published = fn ($query) => $query->where('is_published', true);

        return response()->json([
            'data' => Brand::query()
                ->whereHas('products', $published)
                ->withCount(['products' => $published])
                ->orderBy('name')
                ->get()
                ->map(fn (Brand $brand) => $brand->only('id', 'name', 'logo', 'products_count')),
        ]);
    }

    public function categories()
    {
        $categories = ProductDisplay::where('is_published', true)
            ->whereNotNull('display_category')
            ->distinct()
            ->orderBy('display_category')
            ->pluck('display_category');

        return response()->json(['data' => $categories]);
    }
}
