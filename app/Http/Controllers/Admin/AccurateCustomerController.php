<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\AccurateCustomerResource;
use App\Models\SyncedCustomer;
use App\Services\Auth\PhoneNumber;
use Illuminate\Http\Request;

class AccurateCustomerController extends Controller
{
    public function index(Request $request)
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'price_category_id' => ['nullable', 'integer'],
            'conflict' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $customers = SyncedCustomer::query()
            ->with('priceCategory')
            ->when($request->filled('q'), function ($query) use ($request) {
                $term = (string) $request->string('q');
                // So "+62 812..." finds the stored "0812...".
                $phone = PhoneNumber::normalize($term) ?? $term;

                $query->where(fn ($query) => $query
                    ->where('name', 'ilike', "%{$term}%")
                    ->orWhere('customer_no', 'ilike', "%{$term}%")
                    ->orWhere('email', 'ilike', "%{$term}%")
                    ->orWhere('phone', 'like', "%{$phone}%"));
            })
            ->when($request->filled('price_category_id'), fn ($query) => $query->where('price_category_id', $request->integer('price_category_id')))
            // Conflicts are listed with the records that share a contact side by side.
            ->when($request->boolean('conflict'), fn ($query) => $query->where('tier_conflict', true)->orderBy('phone')->orderBy('email'))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($request->integer('per_page', 20));

        return AccurateCustomerResource::collection($customers);
    }
}
