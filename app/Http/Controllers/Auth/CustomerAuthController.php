<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerResource;
use App\Models\Customer;
use App\Services\Auth\Contact;
use App\Services\Auth\LoginThrottle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class CustomerAuthController extends Controller
{
    public function register(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:customers,email'],
            'phone' => ['nullable', 'string', 'max:50'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $customer = Customer::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? null,
            'password' => $validated['password'],
        ]);

        return response()->json([
            'customer' => new CustomerResource($customer),
            'token' => $customer->createToken('customer-auth')->plainTextToken,
        ], 201);
    }

    public function login(Request $request, LoginThrottle $throttle)
    {
        $validated = $request->validate([
            // An email or a verified mobile number; `email` is the older field name.
            'identifier' => ['required_without:email', 'string', 'max:255'],
            'email' => ['required_without:identifier', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        $identifier = trim($validated['identifier'] ?? $validated['email']);
        $contact = Contact::parse($identifier);
        // "+62812..." and "0812..." share one attempt counter.
        $account = $contact?->value ?? $identifier;

        $throttle->attempt($request, 'customer', $account);

        $customer = match (true) {
            $contact === null => null,
            $contact->isEmail => Customer::where('email', $identifier)->first()
                ?? Customer::where('email', $contact->value)->first(),
            default => Customer::where('verified_phone', $contact->value)->first(),
        };

        if (! $customer || ! Hash::check($validated['password'], $customer->password)) {
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        $throttle->succeeded($request, 'customer', $account);

        return response()->json([
            'customer' => new CustomerResource($customer),
            'token' => $customer->createToken('customer-auth')->plainTextToken,
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out.']);
    }
}
