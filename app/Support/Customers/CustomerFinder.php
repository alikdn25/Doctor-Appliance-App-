<?php

namespace App\Support\Customers;

use App\Models\Customer;
use App\Models\CustomerPhone;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;

/**
 * Finds a customer already in the book for a booking read from a text: by phone first, then by name together with
 * the street address. Tenant-scoped like every customer query, so only the current company's customers are found.
 */
class CustomerFinder
{
    /**
     * @return array{customer: Customer, by: 'phone'|'name_address'}|null
     */
    public function find(?string $phone, ?string $firstName, ?string $lastName, ?string $line1): ?array
    {
        if (filled($phone)) {
            $customer = CustomerPhone::query()
                ->where('number_normalized', PhoneNumber::key($phone))
                ->whereHas('customer')
                ->with('customer')
                ->orderBy('id')
                ->first()?->customer;

            if ($customer !== null) {
                return ['customer' => $customer, 'by' => 'phone'];
            }
        }

        $customer = $this->byNameAndAddress($firstName, $lastName, $line1);

        return $customer === null ? null : ['customer' => $customer, 'by' => 'name_address'];
    }

    public function byNameAndAddress(?string $firstName, ?string $lastName, ?string $line1): ?Customer
    {
        $first = mb_strtolower(trim((string) $firstName));
        $last = mb_strtolower(trim((string) $lastName));
        $street = mb_strtolower(trim((string) $line1));

        if ($first === '' || $street === '') {
            return null;
        }

        return Customer::query()
            ->whereRaw('LOWER(first_name) = ?', [$first])
            ->when($last !== '', fn (Builder $q) => $q->whereRaw('LOWER(last_name) = ?', [$last]))
            ->whereHas('properties', fn (Builder $q) => $q->whereRaw('LOWER(line1) = ?', [$street]))
            ->orderBy('id')
            ->first();
    }

    /**
     * The saved customer a "new" one really is: the same phone, typed in any format, and no other name. A person with
     * another name on the same phone (a tenant calling from the landlord's number) stays a customer of their own.
     *
     * @param  array<string, mixed>  $names  first_name, last_name, company_name
     */
    public static function same(?string $phone, array $names): ?Customer
    {
        $key = PhoneNumber::key($phone);

        // A few digits are not a number to know anybody by.
        return strlen(PhoneNumber::digits($key)) < 5 ? null : Customer::query()
            ->where('is_walk_in', false)
            ->whereHas('phones', fn (Builder $q) => $q->where('number_normalized', $key))
            ->orderBy('id')->get()
            ->first(fn (Customer $customer) => self::sameName($names, $customer));
    }

    /**
     * True when no name was given or it is the saved customer's (first name, full name or company).
     *
     * @param  array<string, mixed>  $fields
     */
    public static function sameName(array $fields, Customer $customer): bool
    {
        $clean = fn (?string $value) => trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower((string) $value)));
        $given = $clean(trim(($fields['first_name'] ?? '').' '.($fields['last_name'] ?? '')));
        $company = $clean($fields['company_name'] ?? null);

        if ($given === '' && $company === '') {
            return true;
        }

        $saved = array_filter([
            $clean(trim($customer->first_name.' '.$customer->last_name)),
            $clean($customer->company_name),
            $clean($customer->display_name),
        ]);
        $savedFirst = $clean($customer->first_name);

        foreach (array_filter([$given, $company]) as $name) {
            if (in_array($name, $saved, true) || blank($fields['last_name'] ?? null) && $name === $savedFirst) {
                return true;
            }
        }

        return false;
    }
}
