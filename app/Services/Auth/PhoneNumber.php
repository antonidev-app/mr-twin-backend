<?php

namespace App\Services\Auth;

class PhoneNumber
{
    /**
     * An Indonesian mobile number as 08xxxxxxxxxx, or null when the input holds
     * none. Accurate fields are free text and may hold several numbers, so the
     * first usable one wins.
     */
    public static function normalize(?string $raw): ?string
    {
        foreach (preg_split('/[\/,;|]|\b(?:atau|dan)\b/i', (string) $raw) as $part) {
            $digits = preg_replace('/\D/', '', $part);
            $digits = preg_replace(['/^620?/', '/^8/'], ['0', '08'], $digits);

            // Seven repeats of one digit is a placeholder, not a number.
            if (preg_match('/^08\d{8,11}$/', $digits) && ! preg_match('/(\d)\1{6}/', $digits)) {
                return $digits;
            }
        }

        return null;
    }
}
