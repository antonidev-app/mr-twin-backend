<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SyncedPriceCategory;

class PriceCategoryController extends Controller
{
    public function index()
    {
        return response()->json(SyncedPriceCategory::query()->orderBy('name')->get());
    }
}
