<?php

namespace App\Services\Accurate;

use App\Services\Auth\PhoneNumber;

class AccurateCustomerMapper
{
    public static function fields(): array
    {
        return ['id', 'customerNo', 'name', 'email', 'mobilePhone', 'workPhone', 'priceCategory', 'suspended'];
    }

    /**
     * A customer/list.do row as synced_customers columns, minus the price
     * category, which needs its local id.
     */
    public static function toAttributes(array $row): array
    {
        $email = strtolower(trim((string) ($row['email'] ?? '')));

        return [
            'accurate_id' => $row['id'],
            'customer_no' => $row['customerNo'] ?? null,
            'name' => $row['name'] ?? null,
            'email' => filter_var($email, FILTER_VALIDATE_EMAIL) && strlen($email) <= 255 ? $email : null,
            'phone' => PhoneNumber::normalize($row['mobilePhone'] ?? null)
                ?? PhoneNumber::normalize($row['workPhone'] ?? null),
            'suspended' => (bool) ($row['suspended'] ?? false),
        ];
    }
}
