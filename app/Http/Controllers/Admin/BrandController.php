<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\Images\ImageFetchException;
use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\ProductDisplay;
use App\Services\Images\FetchedImage;
use App\Services\Images\SafeFetcher;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BrandController extends Controller
{
    private const MAX_LOGO_KB = 2048;

    /** Logos are often wide and short, so far below the product photo minimum. */
    private const MIN_LOGO_SIDE = 32;

    public function __construct(private SafeFetcher $fetcher) {}

    public function index(Request $request)
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json(
            Brand::query()
                ->withCount('products')
                ->when($request->filled('q'), fn ($query) => $query->where('name', 'ilike', '%'.$request->string('q').'%'))
                ->orderBy('name')
                ->paginate($request->integer('per_page', 20))
        );
    }

    /** Every name, for the suggestions on the product form. */
    public function names()
    {
        return response()->json(['data' => Brand::orderBy('name')->pluck('name')]);
    }

    public function show(Brand $brand)
    {
        return response()->json(['data' => $brand->loadCount('products')]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        // Downloaded first, so a bad link leaves nothing half-saved.
        $linked = $this->linkedLogo($request);

        $brand = Brand::create(['name' => $data['name']]);
        $this->replaceLogo($request, $brand, $linked);

        return response()->json(['data' => $brand->loadCount('products')], 201);
    }

    public function update(Request $request, Brand $brand)
    {
        $data = $this->validated($request, $brand);
        $linked = $this->linkedLogo($request);

        // Products carry the name itself, so a rename has to follow them.
        DB::transaction(function () use ($brand, $data) {
            ProductDisplay::where('brand', $brand->name)->update(['brand' => $data['name']]);
            $brand->update(['name' => $data['name']]);
        });

        $this->replaceLogo($request, $brand, $linked);

        return response()->json(['data' => $brand->loadCount('products')]);
    }

    public function destroy(Brand $brand)
    {
        $used = $brand->products()->count();

        abort_if($used > 0, 422, "Brand masih dipakai {$used} produk. Ganti brand produknya dulu.");

        $this->deleteLogo($brand);
        $brand->delete();

        return response()->noContent();
    }

    protected function validated(Request $request, ?Brand $brand = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', function (string $attribute, mixed $value, Closure $fail) use ($brand) {
                if (Brand::named(trim((string) $value))->whereKeyNot($brand?->id ?? 0)->exists()) {
                    $fail('Brand dengan nama ini sudah ada.');
                }
            }],
            // No SVG: it can carry scripts and is served from our own domain.
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.self::MAX_LOGO_KB],
            'logo_url' => ['nullable', 'url:http,https', 'max:2048'],
            'remove_logo' => ['nullable', 'boolean'],
        ]);

        $data['name'] = trim((string) preg_replace('/\s+/', ' ', $data['name']));

        return $data;
    }

    /** The image behind a pasted link, held to the same limits as an upload. */
    protected function linkedLogo(Request $request): ?FetchedImage
    {
        if ($request->hasFile('logo') || ! $request->filled('logo_url')) {
            return null;
        }

        try {
            $image = $this->fetcher->fetchImage($request->string('logo_url'), self::MIN_LOGO_SIDE);
        } catch (ImageFetchException $e) {
            throw ValidationException::withMessages(['logo_url' => $e->getMessage()]);
        }

        if ($image->extension === 'gif' || $image->bytes() > self::MAX_LOGO_KB * 1024) {
            throw ValidationException::withMessages(['logo_url' => 'Logo harus JPG, PNG, atau WebP, maksimal 2 MB.']);
        }

        return $image;
    }

    protected function replaceLogo(Request $request, Brand $brand, ?FetchedImage $linked): void
    {
        if ($request->hasFile('logo') || $linked) {
            $this->deleteLogo($brand);

            if ($linked) {
                // Kept on our server, so the storefront never depends on the source site.
                $path = "brands/{$brand->id}/".Str::uuid().".{$linked->extension}";
                Storage::disk('public')->put($path, $linked->body);
            } else {
                $path = $request->file('logo')->store("brands/{$brand->id}", 'public');
            }

            $brand->update(['logo' => Storage::disk('public')->url($path)]);
        } elseif ($request->boolean('remove_logo')) {
            $this->deleteLogo($brand);
            $brand->update(['logo' => null]);
        }
    }

    protected function deleteLogo(Brand $brand): void
    {
        if ($brand->logo) {
            Storage::disk('public')->delete(Str::after($brand->logo, '/storage/'));
        }
    }
}
