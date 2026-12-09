<?php

namespace App\Services\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Limits password guessing against one account from one address. Spraying many
 * accounts is covered by the per-IP `login` limiter on the routes.
 */
class LoginThrottle
{
    public const MAX_ATTEMPTS = 5;

    /** Call before checking the password. Counts the attempt, or aborts with 429. */
    public function attempt(Request $request, string $scope, ?string $account = null): void
    {
        $key = $this->key($request, $scope, $account);

        // Count first: parallel requests can't all slip through before any is recorded.
        if (RateLimiter::hit($key) > self::MAX_ATTEMPTS) {
            $seconds = RateLimiter::availableIn($key);

            abort(429, "Terlalu banyak percobaan login. Coba lagi dalam {$seconds} detik.", [
                'Retry-After' => $seconds,
            ]);
        }
    }

    public function succeeded(Request $request, string $scope, ?string $account = null): void
    {
        RateLimiter::clear($this->key($request, $scope, $account));
    }

    private function key(Request $request, string $scope, ?string $account): string
    {
        return "login:{$scope}:".Str::lower($account ?? $request->input('email')).'|'.$request->ip();
    }
}
