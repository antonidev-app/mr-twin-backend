<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\BannerAdminResource;
use App\Models\Banner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class BannerController extends Controller
{
    public function index(Request $request)
    {
        $request->validate([
            'q' => ['nullable', 'string'],
            'is_active' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $banners = Banner::query()
            ->when($request->filled('q'), fn ($query) => $query->where('title', 'ilike', '%'.$request->string('q').'%'))
            ->when($request->has('is_active'), fn ($query) => $query->where('is_active', $request->boolean('is_active')))
            ->orderBy('sort_order')
            ->paginate($request->integer('per_page', 20));

        return BannerAdminResource::collection($banners);
    }

    public function show(Banner $banner)
    {
        return new BannerAdminResource($banner);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'link_url' => ['nullable', 'string', 'max:2048'],
            'is_active' => ['required', 'boolean'],
            'sort_order' => ['nullable', 'integer'],
            'image' => ['required', 'image', 'max:4096'],
        ]);

        $banner = Banner::create(collect($validated)->except('image')->all());

        $path = $request->file('image')->store("banners/{$banner->id}", 'public');
        $banner->update(['image' => Storage::disk('public')->url($path)]);

        return new BannerAdminResource($banner->fresh());
    }

    public function update(Request $request, Banner $banner)
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'link_url' => ['nullable', 'string', 'max:2048'],
            'is_active' => ['required', 'boolean'],
            'sort_order' => ['nullable', 'integer'],
            'image' => ['nullable', 'image', 'max:4096'],
        ]);

        $banner->update(collect($validated)->except('image')->all());

        if ($request->hasFile('image')) {
            if ($banner->image) {
                Storage::disk('public')->delete(Str::after($banner->image, '/storage/'));
            }

            $path = $request->file('image')->store("banners/{$banner->id}", 'public');
            $banner->update(['image' => Storage::disk('public')->url($path)]);
        }

        return new BannerAdminResource($banner->fresh());
    }

    public function destroy(Banner $banner)
    {
        if ($banner->image) {
            Storage::disk('public')->delete(Str::after($banner->image, '/storage/'));
        }

        $banner->delete();

        return response()->noContent();
    }
}
