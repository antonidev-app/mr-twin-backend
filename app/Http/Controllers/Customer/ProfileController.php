<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class ProfileController extends Controller
{
    public function show(Request $request)
    {
        return new CustomerResource($request->user());
    }

    public function update(Request $request)
    {
        // The email and the price tier are deliberately not editable here.
        $request->user()->update($request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'tax_id' => ['nullable', 'string', 'max:30', 'regex:/^[0-9.\-]+$/'],
            'company_address' => ['nullable', 'string', 'max:1000'],
        ]));

        return new CustomerResource($request->user());
    }

    public function password(Request $request)
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);
        $customer = $request->user();

        if (! Hash::check($validated['current_password'], $customer->password)) {
            return response()->json(['message' => 'Password saat ini salah.'], 422);
        }

        $customer->update(['password' => $validated['password']]);
        $customer->tokens()->whereKeyNot($customer->currentAccessToken()->id)->delete();

        return response()->json(['message' => 'Password diperbarui.']);
    }
}
