<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\SyncAccurateBranchStockJob;
use App\Jobs\SyncAccurateWarehousesJob;
use App\Models\Branch;
use App\Services\Accurate\AccurateClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class BranchController extends Controller
{
    public function index()
    {
        return response()->json([
            'data' => Branch::where('warehouse_suspended', false)
                ->withCount('stocks as stocked_items')
                ->orderByDesc('is_active')->orderBy('name')->get(),
        ]);
    }

    /** Accurate branches a warehouse can take its prices from. */
    public function priceBranches(AccurateClient $client)
    {
        $branches = Cache::remember('accurate.price_branches', now()->addDay(), fn () => collect(
            $client->request('GET', 'branch/list.do', ['fields' => 'id,name,suspended', 'sp.pageSize' => 100])['d'] ?? []
        )->reject(fn ($b) => $b['suspended'] ?? false)
            ->map(fn ($b) => ['id' => $b['id'], 'name' => $b['name']])
            ->sortBy('name')->values()->all());

        return response()->json(['data' => $branches]);
    }

    public function show(Branch $branch)
    {
        return response()->json(['data' => $branch->loadCount('stocks as stocked_items')]);
    }

    public function update(Request $request, Branch $branch)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:30'],
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
            'is_active' => ['required', 'boolean'],
            'price_branch_id' => ['sometimes', 'nullable', 'integer'],
            'price_branch_name' => ['sometimes', 'nullable', 'string', 'max:150'],
        ]);

        if ($data['is_active'] && $branch->warehouse_suspended) {
            throw ValidationException::withMessages([
                'is_active' => 'Gudang ini sudah tidak aktif di Accurate.',
            ]);
        }

        $branch->update($data);

        // A newly activated branch would otherwise show no stock until the next run.
        if ($branch->wasChanged('is_active') && $branch->is_active) {
            SyncAccurateBranchStockJob::dispatch($branch->id);
        }

        return response()->json(['data' => $branch->loadCount('stocks as stocked_items')]);
    }

    public function sync()
    {
        SyncAccurateWarehousesJob::dispatch();

        return response()->json(['message' => 'Sync cabang dan stok dijadwalkan.']);
    }
}
