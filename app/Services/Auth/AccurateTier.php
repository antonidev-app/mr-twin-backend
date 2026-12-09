<?php

namespace App\Services\Auth;

use App\Models\Customer;
use App\Models\SyncedCustomer;

class AccurateTier
{
    /**
     * Give an activated account the tier Accurate holds for its proven contacts:
     * the single non-default tier among the matching active records. None, or
     * two different ones, means the general price until an admin decides.
     */
    public function apply(Customer $customer): void
    {
        $contacts = array_filter([
            'phone' => $customer->verified_phone,
            'email' => $customer->verified_email,
        ]);

        if ($customer->tier_set_by_admin || $contacts === []) {
            return;
        }

        $tiers = SyncedCustomer::query()
            ->where('suspended', false)
            ->where(function ($query) use ($contacts) {
                foreach ($contacts as $column => $value) {
                    $query->orWhere($column, $value);
                }
            })
            ->whereHas('priceCategory', fn ($query) => $query->where('is_default', false))
            ->distinct()
            ->pluck('price_category_id');

        $customer->update(['price_category_id' => $tiers->count() === 1 ? $tiers->first() : null]);
    }

    /** After a sync: tiers changed in Accurate reach their accounts. */
    public function applyToAll(): void
    {
        Customer::query()
            ->where('tier_set_by_admin', false)
            ->where(fn ($query) => $query->whereNotNull('verified_phone')->orWhereNotNull('verified_email'))
            ->eachById(fn (Customer $customer) => $this->apply($customer));
    }
}
