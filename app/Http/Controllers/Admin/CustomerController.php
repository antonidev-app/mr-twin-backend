<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\CustomerAdminResource;
use App\Models\Customer;
use App\Services\Auth\AccurateTier;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    public function index(Request $request)
    {
        $request->validate([
            'q' => ['nullable', 'string'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $customers = Customer::query()
            ->with('priceCategory')
            ->when($request->filled('q'), function ($query) use ($request) {
                $term = $request->string('q');
                $query->where(function ($query) use ($term) {
                    $query->where('name', 'ilike', "%{$term}%")->orWhere('email', 'ilike', "%{$term}%")
                        ->orWhere('company_name', 'ilike', "%{$term}%")
                        ->orWhere('phone', 'like', "%{$term}%")->orWhere('verified_phone', 'like', "%{$term}%");
                });
            })
            ->orderBy('name')
            ->paginate($request->integer('per_page', 20));

        return CustomerAdminResource::collection($customers);
    }

    public function show(Customer $customer)
    {
        return new CustomerAdminResource($customer->load('priceCategory'));
    }

    public function update(Request $request, Customer $customer, AccurateTier $tier)
    {
        $validated = $request->validate([
            'price_category_id' => ['nullable', 'exists:synced_price_categories,id'],
        ]);

        if (array_key_exists('price_category_id', $validated)) {
            // Choosing a tier pins it; clearing it hands the account back to Accurate.
            $customer->update($validated + ['tier_set_by_admin' => $validated['price_category_id'] !== null]);
            $tier->apply($customer);
        }

        return new CustomerAdminResource($customer->fresh('priceCategory'));
    }
}
