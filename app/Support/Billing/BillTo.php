<?php

namespace App\Support\Billing;

use App\Enums\CustomerType;
use App\Enums\EmailLabel;
use App\Enums\PhoneLabel;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\ServiceJob;
use App\Support\Customers\CustomerFinder;
use App\Support\Customers\PhoneMatches;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;

/**
 * "Bill to" of an estimate or invoice (December 18 task): the job's customer by default, or a company (a property
 * manager, strata, a commercial customer) with its manager, email, phone and billing address. The company is a customer
 * of type Property manager / Commercial, picked again on any invoice. The document's customer_id is who it is billed
 * to: its debt, Awaiting payment, payment reminders, receipt and review request go to them; the job keeps its own
 * customer and address (the service address). "Always bill {company} for this customer" is kept on the job's customer.
 * Must run in a tenant context.
 */
class BillTo
{
    /** Customer types offered as companies to bill. */
    public const TYPES = [CustomerType::PropertyManager, CustomerType::Commercial, CustomerType::Strata];

    /**
     * The company as the form edits it; null for a residential customer (= the job's customer).
     *
     * "kind" says a landlord (a person) from a company: a landlord is a residential customer.
     *
     * @return array{customer_id: int, kind: string, company_name: string, manager: string, email: string, phone: string, billing: array<string, string>}|null
     */
    public static function payload(?Customer $customer): ?array
    {
        if ($customer === null) {
            return null;
        }

        $customer->loadMissing(['primaryPhone', 'primaryEmail']);
        $country = currentCompany()->country;

        return [
            'customer_id' => $customer->id,
            'kind' => in_array($customer->type, self::TYPES, true) ? 'company' : 'landlord',
            'company_name' => $customer->hasName() ? (string) ($customer->company_name ?: $customer->display_name) : '',
            // A landlord's name is the name itself.
            'manager' => in_array($customer->type, self::TYPES, true) ? trim("{$customer->first_name} {$customer->last_name}") : '',
            'email' => (string) $customer->primaryEmail?->email,
            'phone' => PhoneNumber::display($customer->primaryPhone?->number, $country) ?: '',
            'billing' => collect(Customer::BILLING_FIELDS)
                ->mapWithKeys(fn (string $field) => [$field => (string) ($customer->{"billing_{$field}"} ?? ($field === 'country' ? $country : ''))])
                ->all(),
        ];
    }

    /**
     * Saved companies for "Change" (searched on the phone): name, manager and email.
     *
     * @return list<array<string, mixed>>
     */
    public static function options(): array
    {
        return Customer::query()
            ->whereIn('type', array_map(fn (CustomerType $type) => $type->value, self::TYPES))
            ->where('is_walk_in', false)
            ->with(['primaryPhone', 'primaryEmail'])
            ->orderBy('display_name')
            ->limit(500)
            ->get()
            ->map(fn (Customer $customer) => self::payload($customer))
            ->values()
            ->all();
    }

    /**
     * Who a new document of the job is billed to: the approved estimate's company, the company the customer is always
     * billed to, or the customer (null).
     *
     * @return array{bill_to: array<string, mixed>|null, always: bool}
     */
    public static function forNew(ServiceJob $job, ?Estimate $from = null): array
    {
        $customer = $job->customer()->withTrashed()->first();
        // Chosen when the job was booked (December 23 task): the landlord, the company or the customer.
        if ($job->bill_to_kind !== null && ($from === null || $from->customer_id === $job->customer_id)) {
            $payer = in_array($job->bill_to_kind, ['landlord', 'company'], true) ? $job->billToCustomer : null;

            return ['bill_to' => self::payload($payer), 'always' => $payer !== null && $customer?->bill_to_customer_id === $payer->id];
        }

        $always = $customer?->bill_to_customer_id !== null ? Customer::query()->find($customer->bill_to_customer_id) : null;
        $company = $from !== null && $from->customer_id !== $job->customer_id
            ? Customer::query()->withTrashed()->find($from->customer_id)
            : $always;

        return ['bill_to' => self::payload($company), 'always' => $always !== null && $company?->id === $always->id];
    }

    /**
     * @return array{bill_to: array<string, mixed>|null, always: bool}
     */
    public static function forDocument(Estimate|Invoice $document): array
    {
        $job = $document->job()->first();
        $company = $job !== null && $document->customer_id !== $job->customer_id
            ? Customer::query()->withTrashed()->find($document->customer_id)
            : null;
        $customer = $job?->customer()->withTrashed()->first();

        return ['bill_to' => self::payload($company), 'always' => $company !== null && $customer?->bill_to_customer_id === $company->id];
    }

    /**
     * The customer id the document is billed to. Null data = the job's customer; otherwise the company picked (its
     * fields as typed) or a new one. $always ticks or unticks "Always bill … for this customer" (null = unchanged).
     *
     * @param  array<string, mixed>|null  $data
     */
    public static function resolve(ServiceJob $job, ?array $data, ?bool $always = null): int
    {
        if ($data === null || ! self::hasContent($data)) {
            return (int) $job->customer_id;
        }

        return DB::transaction(function () use ($job, $data, $always) {
            $company = isset($data['customer_id']) ? Customer::query()->find((int) $data['customer_id']) : null;

            // Typed as new, but already saved with this phone and name.
            $company ??= self::saved($data);

            // The job's own customer picked as the company: the document is simply billed to the customer.
            if ($company !== null && $company->id === $job->customer_id) {
                return (int) $job->customer_id;
            }

            $landlord = ($data['kind'] ?? 'company') === 'landlord';
            $company ??= new Customer(['type' => ($landlord ? CustomerType::Residential : CustomerType::PropertyManager)->value]);
            $new = ! $company->exists;
            self::fill($company, $data);
            if ($new) {
                // A payer typed with somebody's phone and another name: kept, and marked for the Owner.
                PhoneMatches::flag($company, (string) ($data['phone'] ?? ''));
            }

            $customer = $job->customer()->withTrashed()->first();
            if ($customer !== null && $always !== null) {
                $customer->forceFill(['bill_to_customer_id' => $always ? $company->id : ($customer->bill_to_customer_id === $company->id ? null : $customer->bill_to_customer_id)])->saveQuietly();
            }

            return $company->id;
        });
    }

    /**
     * Unticking "Always bill …" while the document goes back to the customer.
     */
    public static function forget(ServiceJob $job): void
    {
        $job->customer()->withTrashed()->first()?->forceFill(['bill_to_customer_id' => null])->saveQuietly();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function hasContent(array $data): bool
    {
        return isset($data['customer_id']) || filled($data['company_name'] ?? null) || filled($data['manager'] ?? null)
            || filled($data['phone'] ?? null) || filled($data['email'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function saved(array $data): ?Customer
    {
        $name = trim((string) ($data['company_name'] ?? ''));
        if ($name === '') {
            return null;
        }
        $parts = preg_split('/\s+/u', $name, 2) ?: [];

        return CustomerFinder::same((string) ($data['phone'] ?? ''), ($data['kind'] ?? 'company') === 'landlord'
            ? ['first_name' => $parts[0] ?? '', 'last_name' => $parts[1] ?? '']
            : ['company_name' => $name]);
    }

    /**
     * Name, manager, billing address, the primary phone and email of the company, as typed (any field may change).
     *
     * @param  array<string, mixed>  $data
     */
    private static function fill(Customer $company, array $data): void
    {
        $country = currentCompany()->country;
        $landlord = ($data['kind'] ?? 'company') === 'landlord' && ! in_array($company->type, self::TYPES, true);
        $manager = preg_split('/\s+/u', trim((string) ($data[$landlord ? 'company_name' : 'manager'] ?? '')), 2) ?: [];
        $billing = is_array($data['billing'] ?? null) ? $data['billing'] : [];

        if ($landlord) {
            // A person: the one name field is their first and last name.
            if (filled($manager[0] ?? null)) {
                $company->first_name = $manager[0];
                $company->last_name = filled($manager[1] ?? null) ? $manager[1] : null;
            }
        } else {
            if (! in_array($company->type, self::TYPES, true)) {
                $company->type = CustomerType::PropertyManager;
            }
            $company->company_name = filled($data['company_name'] ?? null) ? trim((string) $data['company_name']) : $company->company_name;
            $company->first_name = filled($manager[0] ?? null) ? $manager[0] : null;
            $company->last_name = filled($manager[1] ?? null) ? $manager[1] : null;
        }
        foreach (Customer::BILLING_FIELDS as $field) {
            if (array_key_exists($field, $billing)) {
                $value = trim((string) $billing[$field]);
                $company->{"billing_{$field}"} = $value === '' ? null : ($field === 'country' ? strtoupper($value) : $value);
            }
        }
        if (filled($company->billing_line1) && blank($company->billing_country)) {
            $company->billing_country = $country;
        }
        $company->save();

        $email = mb_strtolower(trim((string) ($data['email'] ?? '')));
        if ($email !== '') {
            $row = $company->emails()->whereRaw('LOWER(email) = ?', [$email])->first()
                ?? $company->emails()->make(['email' => $email, 'label' => EmailLabel::Work->value]);
            $company->emails()->whereKeyNot($row->id ?? 0)->update(['is_primary' => false]);
            $row->forceFill(['is_primary' => true, 'customer_id' => $company->id])->save();
        }

        // A number that cannot be read is kept as typed.
        $number = PhoneNumber::normalize((string) ($data['phone'] ?? ''), $country);
        if ($number !== '') {
            $row = $company->phones()->where('number_normalized', PhoneNumber::key($number))->first()
                ?? $company->phones()->make(['number' => $number, 'label' => PhoneLabel::Work->value]);
            $company->phones()->whereKeyNot($row->id ?? 0)->update(['is_primary' => false]);
            $row->forceFill(['is_primary' => true, 'customer_id' => $company->id])->save();
        }
    }
}
