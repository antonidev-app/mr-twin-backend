<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;

class CustomerPasswordController extends Controller
{
    public function forgot(Request $request)
    {
        Password::broker('customers')->sendResetLink($request->validate(['email' => ['required', 'email']]));

        // Same answer for unknown addresses: don't reveal who has an account.
        return response()->json(['message' => 'Kalau email itu terdaftar, tautan atur ulang password sudah dikirim.']);
    }

    public function reset(Request $request)
    {
        $credentials = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $status = Password::broker('customers')->reset($credentials, function (Customer $customer, string $password) {
            $customer->update(['password' => $password]);
            // Sign out every device, including whoever may have taken the account.
            $customer->tokens()->delete();
        });

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json(['message' => 'Tautan tidak valid atau sudah kedaluwarsa.'], 422);
        }

        return response()->json(['message' => 'Password diperbarui. Silakan login.']);
    }
}
