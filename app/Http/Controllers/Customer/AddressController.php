<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerAddress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AddressController extends Controller
{
    protected const LIMIT = 10;

    public function index(Request $request)
    {
        return response()->json([
            'data' => $request->user()->addresses()->orderByDesc('is_default')->orderBy('id')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $customer = $request->user();
        $validated = $this->validated($request);

        abort_if($customer->addresses()->count() >= self::LIMIT, 422, 'Maksimal '.self::LIMIT.' alamat.');

        $address = DB::transaction(function () use ($customer, $validated) {
            $validated['is_default'] = ($validated['is_default'] ?? false) || ! $customer->addresses()->exists();
            $this->clearDefault($customer, $validated['is_default']);

            return $customer->addresses()->create($validated);
        });

        return response()->json(['data' => $address->refresh()], 201);
    }

    public function update(Request $request, CustomerAddress $address)
    {
        $this->authorizeOwner($request, $address);
        $validated = $this->validated($request);

        DB::transaction(function () use ($request, $address, $validated) {
            // The default moves only by choosing another one.
            $validated['is_default'] = $address->is_default || ($validated['is_default'] ?? false);
            $this->clearDefault($request->user(), $validated['is_default']);
            $address->update($validated);
        });

        return response()->json(['data' => $address->refresh()]);
    }

    public function destroy(Request $request, CustomerAddress $address)
    {
        $this->authorizeOwner($request, $address);

        DB::transaction(function () use ($request, $address) {
            $address->delete();

            if ($address->is_default) {
                $request->user()->addresses()->orderBy('id')->first()?->update(['is_default' => true]);
            }
        });

        return response()->noContent();
    }

    protected function validated(Request $request): array
    {
        return $request->validate([
            'label' => ['required', 'string', 'max:50'],
            'recipient_name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:50'],
            'address' => ['required', 'string', 'max:1000'],
            'shipping_zone_id' => ['nullable', 'integer', 'exists:shipping_zones,id'],
            'is_default' => ['sometimes', 'boolean'],
        ]);
    }

    protected function authorizeOwner(Request $request, CustomerAddress $address): void
    {
        abort_unless($address->customer_id === $request->user()->id, 404);
    }

    protected function clearDefault(Customer $customer, bool $replacing): void
    {
        if ($replacing) {
            $customer->addresses()->update(['is_default' => false]);
        }
    }
}
