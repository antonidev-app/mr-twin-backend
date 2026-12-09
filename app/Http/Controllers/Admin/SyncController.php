<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\SyncAccurateCategoriesJob;
use App\Jobs\SyncAccurateCustomersJob;
use App\Jobs\SyncAccurateItemsJob;
use App\Jobs\SyncAccuratePriceCategoriesJob;
use App\Models\SyncedCategory;
use App\Models\SyncedCustomer;
use App\Models\SyncedItem;
use App\Models\SyncedPriceCategory;
use App\Models\SyncLog;
use Illuminate\Http\Request;

class SyncController extends Controller
{
    public function syncItems()
    {
        SyncAccurateItemsJob::dispatch();

        return response()->json(['message' => 'Sync item dijadwalkan.']);
    }

    public function syncCategories()
    {
        SyncAccurateCategoriesJob::dispatch();

        return response()->json(['message' => 'Sync kategori dijadwalkan.']);
    }

    public function syncPriceCategories()
    {
        SyncAccuratePriceCategoriesJob::dispatch();

        return response()->json(['message' => 'Sync price category dijadwalkan.']);
    }

    public function syncCustomers()
    {
        if (SyncAccurateCustomersJob::isRunning()) {
            return response()->json(['message' => 'Sync customer sedang berjalan.'], 409);
        }

        SyncAccurateCustomersJob::dispatch();

        return response()->json(['message' => 'Sync customer dijadwalkan.']);
    }

    public function logs(Request $request)
    {
        $request->validate([
            'type' => ['nullable', 'string', 'max:50'],
            'status' => ['nullable', 'string', 'max:20'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json(
            SyncLog::query()
                ->when($request->filled('type'), fn ($query) => $query->where('type', $request->string('type')))
                ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
                ->latest('started_at')
                ->paginate($request->integer('per_page', 10))
        );
    }

    public function status()
    {
        return response()->json([
            'items' => [
                'total' => SyncedItem::count(),
                'last_log' => SyncLog::where('type', 'items')->latest('started_at')->first(),
            ],
            'categories' => [
                'total' => SyncedCategory::count(),
                'last_log' => SyncLog::where('type', 'categories')->latest('started_at')->first(),
            ],
            'customers' => [
                'total' => SyncedCustomer::count(),
                'last_log' => SyncLog::where('type', 'customers')->latest('started_at')->first(),
            ],
            'price_categories' => [
                'total' => SyncedPriceCategory::count(),
                'last_log' => SyncLog::where('type', 'price_categories')->latest('started_at')->first(),
            ],
        ]);
    }
}
