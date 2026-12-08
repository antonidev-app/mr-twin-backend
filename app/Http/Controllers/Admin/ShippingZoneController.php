<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ShippingZone;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ShippingZoneController extends Controller
{
    public function index()
    {
        return response()->json(['data' => ShippingZone::orderBy('name')->get()]);
    }

    public function show(ShippingZone $zone)
    {
        return response()->json(['data' => $zone]);
    }

    public function store(Request $request)
    {
        $zone = ShippingZone::create($this->validated($request));

        return response()->json(['data' => $zone->refresh()], 201);
    }

    public function update(Request $request, ShippingZone $zone)
    {
        $zone->update($this->validated($request, $zone));

        return response()->json(['data' => $zone]);
    }

    public function destroy(ShippingZone $zone)
    {
        $zone->delete();

        return response()->noContent();
    }

    protected function validated(Request $request, ?ShippingZone $zone = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('shipping_zones')->ignore($zone)],
            'rate' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }
}
