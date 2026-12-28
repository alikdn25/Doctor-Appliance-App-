<?php

namespace App\Support\Customers;

use App\Models\Customer;

/**
 * "Possible duplicate" (December 29 task): who else in the book has this customer's phone (or name and address). Shown
 * to the office on the customer and on their jobs until "Not a duplicate" is tapped or the other one is deleted.
 */
class PossibleDuplicate
{
    /**
     * @return array{name: string, url: string, dismiss_url: string}|null
     */
    public static function present(?Customer $customer): ?array
    {
        if ($customer === null || $customer->possible_duplicate_of_id === null) {
            return null;
        }
        $other = Customer::query()->find($customer->possible_duplicate_of_id);

        return $other === null ? null : [
            'name' => $other->display_name,
            'url' => route('customers.show', $other),
            'dismiss_url' => route('customers.not-duplicate', $customer),
        ];
    }
}
