<?php

namespace App\Services\Auth;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/** Short-lived six-digit codes, one live code per contact. */
class OtpCodes
{
    public const TTL_MINUTES = 5;

    private const MAX_GUESSES = 5;

    /** [requests allowed, per seconds] for one contact. */
    private const SEND_LIMITS = [[1, 60], [5, 3600], [10, 86400]];

    /** Counts a request for a code, or aborts with 429. */
    public function throttle(string $contact): void
    {
        foreach (self::SEND_LIMITS as [$max, $seconds]) {
            $key = "otp-send:{$seconds}:".sha1($contact);

            if (RateLimiter::hit($key, $seconds) > $max) {
                $wait = RateLimiter::availableIn($key);

                abort(429, "Kode baru bisa diminta lagi dalam {$wait} detik.", ['Retry-After' => $wait]);
            }
        }
    }

    public function issue(string $contact): string
    {
        $code = sprintf('%06d', random_int(0, 999999));

        Cache::put($this->key($contact), [
            'hash' => Hash::make($code),
            'guesses' => 0,
            'expires_at' => now()->addMinutes(self::TTL_MINUTES)->timestamp,
        ], now()->addMinutes(self::TTL_MINUTES));

        return $code;
    }

    /** True once for the right code. Wrong guesses are counted and then end it. */
    public function redeem(string $contact, string $code): bool
    {
        $key = $this->key($contact);

        return Cache::lock("{$key}:lock", 10)->block(5, function () use ($key, $code) {
            $entry = Cache::get($key);

            if (! $entry || $entry['expires_at'] <= now()->timestamp) {
                return false;
            }

            if (Hash::check($code, $entry['hash'])) {
                Cache::forget($key);

                return true;
            }

            if (++$entry['guesses'] >= self::MAX_GUESSES) {
                Cache::forget($key);
            } else {
                Cache::put($key, $entry, $entry['expires_at'] - now()->timestamp);
            }

            return false;
        });
    }

    private function key(string $contact): string
    {
        return 'otp:'.sha1($contact);
    }
}
