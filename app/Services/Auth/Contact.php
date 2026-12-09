<?php

namespace App\Services\Auth;

/** What a person typed to identify themselves: a mobile number or an email. */
class Contact
{
    private function __construct(public readonly string $value, public readonly bool $isEmail) {}

    public static function parse(string $input): ?self
    {
        $input = trim($input);

        if (str_contains($input, '@')) {
            $email = strtolower($input);

            return filter_var($email, FILTER_VALIDATE_EMAIL) ? new self($email, true) : null;
        }

        $phone = PhoneNumber::normalize($input);

        return $phone ? new self($phone, false) : null;
    }

    /** The customers column that holds this contact once proven. */
    public function verifiedColumn(): string
    {
        return $this->isEmail ? 'verified_email' : 'verified_phone';
    }

    public function syncedColumn(): string
    {
        return $this->isEmail ? 'email' : 'phone';
    }
}
