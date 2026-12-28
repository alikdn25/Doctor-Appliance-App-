<?php

namespace App\Support\Customers;

use App\Enums\UserRole;
use App\Http\Controllers\Jobs\JobController;
use App\Models\Appliance;
use App\Models\Customer;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\Jobs\JobPresenter;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * "Already a customer" (December 29 task): everybody in the book with a phone typed on a booking, a charge, an invoice or
 * the new customer form. All phones of the customers are looked at, in any format, and the tenants' phones kept on the
 * addresses ("Tenant at {address}", the landlord is the customer). Nobody is merged or changed here. Tenant-scoped like
 * every customer query, so another company's customers are never found.
 */
class PhoneMatches
{
    /** The fewest digits of a number that cannot be read (a local number without its area code) that is still compared. */
    private const MIN_DIGITS = 7;

    /** The most people shown for one phone. */
    private const LIMIT = 10;

    /** Whether the whole number is typed: a part of one never finds anybody for a technician. */
    public static function complete(?string $phone): bool
    {
        return PhoneNumber::isPossible($phone);
    }

    /**
     * @return list<array{customer: Customer, tenant_at: Property|null}>
     */
    public static function find(?string $phone, ?int $except = null): array
    {
        $key = PhoneNumber::key($phone);
        $digits = PhoneNumber::digits($key);
        if (strlen($digits) < self::MIN_DIGITS) {
            return [];
        }

        $matches = Customer::query()
            ->where('is_walk_in', false)
            ->when($except !== null, fn (Builder $q) => $q->whereKeyNot($except))
            ->whereHas('phones', fn (Builder $q) => $q->where('number_normalized', $key))
            ->orderBy('id')->limit(self::LIMIT)->get()
            ->map(fn (Customer $customer) => ['customer' => $customer, 'tenant_at' => null])->all();

        // A tenant's phone is kept as typed: its last digits first, then the same rule as every other number.
        $tenants = Property::query()
            ->whereRaw("regexp_replace(coalesce(site_contact_phone, ''), '\\D', '', 'g') like ?", ['%'.substr($digits, -self::MIN_DIGITS)])
            ->whereHas('customer', fn (Builder $q) => $q->where('is_walk_in', false)->when($except !== null, fn (Builder $c) => $c->whereKeyNot($except)))
            ->with('customer')->orderBy('id')->limit(50)->get()
            ->filter(fn (Property $property) => PhoneNumber::key($property->site_contact_phone) === $key);
        $known = array_map(fn (array $match) => $match['customer']->id, $matches);

        foreach ($tenants as $property) {
            // The landlord's own number written as the on-site contact is the landlord.
            if (! in_array($property->customer_id, $known, true)) {
                $matches[] = ['customer' => $property->customer, 'tenant_at' => $property];
            }
        }

        return array_slice($matches, 0, self::LIMIT);
    }

    /** Whether this customer is one of those the phone finds (what a technician must know to book for them). */
    public static function includes(?string $phone, int $customerId): bool
    {
        return self::complete($phone)
            && in_array($customerId, array_map(fn (array $match) => $match['customer']->id, self::find($phone)), true);
    }

    /**
     * Whether saving a new customer with this phone needs an answer first. The only customer on the number with the
     * same name, or with no name typed, is that customer: no question, and no second record (CustomerFinder::same).
     *
     * @param  array<string, mixed>  $names  first_name, last_name, company_name
     */
    public static function asks(?string $phone, array $names, ?int $except = null): bool
    {
        $matches = self::find($phone, $except);

        return $matches !== []
            && ! (count($matches) === 1 && $matches[0]['tenant_at'] === null && CustomerFinder::sameName($names, $matches[0]['customer']));
    }

    /**
     * The customer the phone and the name stand for without a question; null = nobody, or the person must choose.
     *
     * @param  array<string, mixed>  $names
     */
    public static function certain(?string $phone, array $names): ?Customer
    {
        $matches = self::find($phone);

        return count($matches) === 1 && $matches[0]['tenant_at'] === null && CustomerFinder::sameName($names, $matches[0]['customer'])
            ? $matches[0]['customer'] : null;
    }

    /**
     * Who a text read by the AI is about. The phone wins: the one customer it stands for, else nobody and the form
     * shows the card. Without a phone match the office gets the customer with this name and address; a technician is
     * told nothing about them.
     *
     * @param  array<string, mixed>  $fields
     * @return array{customer: Customer, by: 'phone'|'name_address'}|null
     */
    public static function read(array $fields, ?string $line1, User $user): ?array
    {
        $technician = ! $user->can('create', ServiceJob::class);
        $phone = $fields['phone'] ?? null;

        if (self::find($phone) !== []) {
            $customer = $technician && ! self::complete($phone) ? null : self::certain($phone, $fields);

            return $customer === null ? null : ['customer' => $customer, 'by' => 'phone'];
        }

        return $technician ? null : app(CustomerFinder::class)->find(null, $fields['first_name'] ?? null, $fields['last_name'] ?? null, $line1);
    }

    /**
     * "Already a customer" was not answered: the name of the error the forms open their window by.
     *
     * @param  array<string, mixed>|null  $names  Null: whatever the name (a form that only makes a new customer)
     */
    public static function ask(?string $phone, ?array $names): void
    {
        if ($names === null ? self::find($phone) !== [] : self::asks($phone, $names)) {
            throw ValidationException::withMessages(['customer_match' => __('customers.match.question')]);
        }
    }

    /**
     * The customer picked on the card: any for the office, only one the whole phone finds for a technician.
     */
    public static function picked(int $customerId, ?string $phone, User $user): Customer
    {
        $customer = Customer::query()->where('is_walk_in', false)->find($customerId);
        if ($customer === null || ($user->hasRole(UserRole::Technician) && ! self::includes($phone, $customerId))) {
            throw ValidationException::withMessages(['customer_id' => __('jobs.errors.invalid_customer')]);
        }

        return $customer;
    }

    /**
     * "Possible duplicate" for the Owner: a customer saved where nobody could be asked (the website, the customer's own
     * link, a text, the assistant), or found by name and address on a technician's booking.
     */
    public static function flag(Customer $customer, ?string $phone, ?Customer $also = null): void
    {
        $other = self::find($phone, $customer->id)[0]['customer'] ?? $also;
        if ($other !== null && $other->id !== $customer->id) {
            $customer->forceFill(['possible_duplicate_of_id' => $other->id])->saveQuietly();
        }
    }

    /**
     * The card: name, addresses, how many jobs and the last one (day, appliance, problem), and everything "Use this
     * customer" fills in.
     *
     * @param  list<array{customer: Customer, tenant_at: Property|null}>  $matches
     * @return list<array<string, mixed>>
     */
    public static function present(array $matches, User $user): array
    {
        return array_map(function (array $match) use ($user) {
            $customer = $match['customer'];
            $jobs = ServiceJob::query()->where('customer_id', $customer->id);
            $last = (clone $jobs)->with(['appliances', 'visits'])->orderByDesc('id')->first();

            return [
                'id' => $customer->id,
                'display_name' => $customer->display_name,
                // What a booking form fills in: only for those who book.
                ...($user->can('book', ServiceJob::class) ? ['option' => JobController::customerOption($customer, $user)] : []),
                'properties' => $customer->properties->filter(fn (Property $p) => $p->hasAddress())->sortByDesc('is_primary')
                    ->map(fn (Property $p) => ['id' => $p->id, 'full_address' => $p->fullAddress(), 'line1' => (string) $p->line1, 'unit' => (string) $p->unit])->values()->all(),
                'jobs_count' => (clone $jobs)->count(),
                'last_job' => $last === null ? null : [
                    'date' => PreviousJobs::day($last),
                    'appliance' => $last->appliances->map(fn (Appliance $a) => $a->label())->implode(', ') ?: null,
                    'problem' => PreviousJobs::text(JobPresenter::cardProblem($last), $user),
                ],
                'tenant_at' => $match['tenant_at'] === null ? null : [
                    'property_id' => $match['tenant_at']->id,
                    'address' => $match['tenant_at']->fullAddress(),
                    'name' => $match['tenant_at']->site_contact_name,
                ],
            ];
        }, $matches);
    }
}
