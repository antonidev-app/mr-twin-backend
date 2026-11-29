<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SyncedCategory;
use Illuminate\Http\Request;

class CategorySuggestionController extends Controller
{
    /**
     * Autocomplete source for "Kategori Storefront": names of the synced Accurate
     * item categories matching ?q=. Returns nothing for an empty query so the
     * full list is never sent up front.
     */
    public function index(Request $request)
    {
        $validated = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $q = trim($validated['q'] ?? '');

        if ($q === '') {
            return response()->json(['data' => []]);
        }

        $escaped = addcslashes($q, '\%_');

        $names = SyncedCategory::query()
            ->whereNotNull('name')
            ->where('name', 'ilike', "%{$escaped}%")
            ->orderBy('name')
            ->pluck('name')
            ->unique(fn ($n) => mb_strtolower($n))
            ->take(10)
            ->values();

        return response()->json(['data' => $names]);
    }
}
