<?php

namespace App\Support\Jobs;

use App\Enums\EstimateStatus;
use App\Enums\InvoiceStatus;
use App\Http\Requests\Customers\CustomerRequest;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Support\Billing\BillTo;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Who booked a job and who pays for it (December 23 task), kept on the job:
 *
 * - customer_role: the customer is the owner / landlord, or a tenant living at the address. A tenant is also kept as
 *   the address's on-site contact; the customer record, its jobs and invoices stay the same when the role changes.
 * - bill_to_kind: "customer", "landlord", "company", "tenant" (the tenant pays) or null = not chosen. For an owner null
 *   means the customer (or their "Always bill" company); for a tenant it means "Landlord not added": nothing is sent
 *   until somebody is chosen.
 * - bill_to_customer_id: the landlord or company, a customer record of its own.
 * - billing_same_as_site: "Same as job site address". Off: the payer's own billing address. The two addresses never
 *   change each other.
 *
 * Must run in a tenant context.
 */
class JobPayer
{
    public const OWNER = 'owner';

    public const TENANT = 'tenant';

    public const KINDS = ['customer', 'landlord', 'company', 'tenant'];

    /**
     * Validation of "customer_role" and "bill_to" in the booking forms, Edit job and "Add landlord or company".
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'customer_role' => ['sometimes', 'nullable', Rule::in([self::OWNER, self::TENANT])],
            'bill_to' => ['sometimes', 'nullable', 'array'],
            'bill_to.kind' => ['nullable', Rule::in(self::KINDS)],
            'bill_to.customer_id' => ['nullable', 'integer'],
            'bill_to.company_name' => ['nullable', 'string', 'max:255'],
            'bill_to.manager' => ['nullable', 'string', 'max:200'],
            'bill_to.email' => ['nullable', 'email', 'max:254'],
            'bill_to.phone' => ['nullable', 'string', 'max:40'],
            'bill_to.same_as_site' => ['nullable', 'boolean'],
            'bill_to.always' => ['nullable', 'boolean'],
            ...CustomerRequest::billingRules('bill_to.billing.'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        return [
            'bill_to.email' => __('billing.bill_to.email'),
            'bill_to.phone' => __('billing.bill_to.phone'),
            'bill_to.billing.postal_code' => __('properties.fields.postal_code'),
        ];
    }

    /**
     * Saves the role and the payer, as the form sent them (null = unchanged). Documents of the job not sent yet follow
     * the new payer.
     *
     * @param  array<string, mixed>|null  $billTo
     */
    public static function save(ServiceJob $job, ?string $role, ?array $billTo): void
    {
        if ($role === null && $billTo === null) {
            return;
        }

        if (filled($billTo['phone'] ?? null) && in_array($billTo['kind'] ?? null, ['landlord', 'company'], true)
            && ! PhoneNumber::isPossible((string) $billTo['phone'], currentCompany()->country)) {
            throw ValidationException::withMessages(['bill_to.phone' => __('customers.invalid_phone')]);
        }

        DB::transaction(function () use ($job, $role, $billTo) {
            $before = self::payerId($job);
            $wasMissing = self::missing($job);

            if ($role !== null) {
                self::changeRole($job, $role);
            }
            if ($billTo !== null) {
                self::choose($job, $billTo);
            }
            // A person can only be billed as what they are: the tenant's "customer" is "tenant pays" and the reverse.
            if ($job->bill_to_kind === 'customer' && $job->bookedByTenant()) {
                $job->bill_to_kind = $billTo === null || ($billTo['kind'] ?? null) === null ? null : 'tenant';
            } elseif ($job->bill_to_kind === 'tenant' && ! $job->bookedByTenant()) {
                $job->bill_to_kind = 'customer';
            }

            $job->save();
            $job->unsetRelation('billToCustomer');
            self::moveDocuments($job, $before, $wasMissing);
        });
    }

    /**
     * Whether nobody is chosen to pay: a tenant booked and no landlord, company or "tenant pays" is set.
     */
    public static function missing(?ServiceJob $job): bool
    {
        if ($job === null || ! $job->bookedByTenant() || $job->bill_to_kind === 'tenant') {
            return false;
        }

        return $job->bill_to_customer_id === null;
    }

    /** Stops a document from being sent while nobody is chosen to pay. */
    public static function required(?ServiceJob $job): void
    {
        if (self::missing($job)) {
            throw ValidationException::withMessages(['payer' => __('jobs.payer.missing_send')]);
        }
    }

    /**
     * Who pays: the landlord or company, the "Always bill" company of a customer with nothing chosen on the job, or the
     * customer. While nobody is chosen (a tenant's job) it is the tenant, only to have a name on the draft.
     */
    public static function customer(ServiceJob $job): ?Customer
    {
        if (in_array($job->bill_to_kind, ['landlord', 'company'], true) && $job->billToCustomer !== null) {
            return $job->billToCustomer;
        }

        if ($job->bill_to_kind === null && ! $job->bookedByTenant() && $job->customer?->bill_to_customer_id !== null) {
            return Customer::query()->find($job->customer->bill_to_customer_id) ?? $job->customer;
        }

        return $job->customer;
    }

    /**
     * The billing address of a payer on this job: the job site when "Same as job site address" is on, otherwise the
     * payer's own; a customer without one gets the job site, a landlord or company nothing.
     */
    public static function address(?Customer $payer, ?ServiceJob $job, ?Property $site): ?string
    {
        if ($payer === null) {
            return null;
        }

        $own = $payer->hasOwnBillingAddress() ? $payer->billingAddress() : null;
        $isPayer = $job !== null && self::payerId($job) === $payer->id;
        $isCustomer = $job === null || $payer->id === $job->customer_id;

        if ($isPayer && $job->billing_same_as_site !== null) {
            return $job->billing_same_as_site ? ($site?->fullAddress() ?: null) : ($own ?? ($isCustomer ? ($site?->fullAddress() ?: null) : null));
        }

        return $own ?? ($isCustomer ? ($site?->fullAddress() ?: null) : $payer->billingAddress());
    }

    /**
     * The people of the job with their phones, in the order they are called: the tenant, then the landlord, or the
     * customer alone; the company that pays comes last where it is asked for.
     *
     * @return list<array{role: string, name: string|null, phone: string|null}>
     */
    public static function contacts(ServiceJob $job, bool $payer = false): array
    {
        $customer = $job->customer;
        $card = fn (string $role, ?Customer $person) => ['role' => $role, 'name' => $person?->hasName() ? $person->display_name : null, 'phone' => $person?->primaryPhone?->number];
        $rows = [];
        $tenant = self::tenant($job);

        if ($job->bookedByTenant()) {
            $rows[] = ['role' => 'tenant', ...$tenant];
        } elseif ($tenant !== null) {
            $rows[] = ['role' => 'tenant', ...$tenant];
            $rows[] = $card('landlord', $customer);
        } else {
            $rows[] = $card('customer', $customer);
        }

        if ($job->bill_to_kind === 'landlord' && $job->billToCustomer !== null) {
            $rows[] = $card('landlord', $job->billToCustomer);
        }

        if ($payer) {
            $company = self::customer($job);
            if ($company !== null && $company->id !== $job->customer_id && $job->bill_to_kind !== 'landlord') {
                $manager = trim("{$company->first_name} {$company->last_name}");
                $rows[] = [
                    'role' => 'company',
                    'name' => implode(', ', array_unique(array_filter([$company->display_name, $manager]))),
                    'phone' => $company->primaryPhone?->number,
                ];
            }
        }

        return array_values(array_filter($rows, fn (array $row) => filled($row['name']) || filled($row['phone'])));
    }

    /**
     * The tenant of the job: the customer when a tenant booked, else the on-site contact of the address.
     *
     * @return array{name: string|null, phone: string|null}|null
     */
    public static function tenant(ServiceJob $job): ?array
    {
        if ($job->bookedByTenant()) {
            return ['name' => $job->customer?->hasName() ? $job->customer->display_name : null, 'phone' => $job->customer?->primaryPhone?->number];
        }

        return $job->property?->tenantCard();
    }

    /**
     * The address and people fields of a job card (Property::cardFields with the job's own tenant and phones).
     *
     * @return array<string, mixed>
     */
    public static function cardFields(ServiceJob $job): array
    {
        return [
            ...Property::cardFields($job->property),
            'tenant' => self::tenant($job),
            'contacts' => self::contacts($job),
        ];
    }

    /**
     * "Bill to" of the job page and of the edit forms.
     *
     * @return array<string, mixed>
     */
    public static function present(ServiceJob $job): array
    {
        $payer = self::customer($job);
        $other = $payer !== null && $payer->id !== $job->customer_id;
        $kind = self::missing($job) ? null
            : ($job->bill_to_kind ?? ($other ? 'company' : ($job->bookedByTenant() ? 'tenant' : 'customer')));

        return [
            'role' => $job->customer_role,
            'missing' => self::missing($job),
            'kind' => $kind,
            'name' => self::missing($job) ? null : $payer?->display_name,
            'address' => self::missing($job) ? null : self::address($payer, $job, $job->property),
            'same_as_site' => $job->billing_same_as_site ?? ! ($other || $job->customer?->hasOwnBillingAddress()),
            'always' => $other && $job->customer?->bill_to_customer_id === $payer->id,
            'payer' => $other ? BillTo::payload($payer) : null,
            // The customer's own billing address, for "Customer" and "Tenant pays".
            'customer_billing' => $job->customer?->billingAddressParts(),
            'url' => route('jobs.payer', $job),
        ];
    }

    private static function payerId(ServiceJob $job): ?int
    {
        return in_array($job->bill_to_kind, ['landlord', 'company'], true) && $job->bill_to_customer_id !== null
            ? $job->bill_to_customer_id
            : (int) (self::customer($job)?->id ?? $job->customer_id);
    }

    private static function changeRole(ServiceJob $job, string $role): void
    {
        $job->customer_role = $role;
        $customer = $job->customer()->first();
        $property = $job->property()->first();

        if ($customer === null || $property === null) {
            return;
        }

        $name = $customer->hasName() ? $customer->display_name : null;
        $phone = $customer->primaryPhone()->value('number');
        $email = $customer->primaryEmail()->value('email');

        if ($role === self::TENANT) {
            // The caller is the tenant of the address; the customer record stays as it is.
            $property->fill(['site_contact_name' => $name, 'site_contact_phone' => $phone, 'site_contact_email' => $email])->save();
        } elseif ($property->hasTenant() && $property->site_contact_name === $name
            && ($property->site_contact_phone ?: null) === $phone && ($property->site_contact_email ?: null) === ($email === null ? null : mb_strtolower($email))) {
            // The owner after all: not their own tenant any more.
            $property->fill(['site_contact_name' => null, 'site_contact_phone' => null, 'site_contact_email' => null])->save();
        }
        $job->setRelation('property', $property);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function choose(ServiceJob $job, array $data): void
    {
        $kind = $data['kind'] ?? null;
        $same = array_key_exists('same_as_site', $data) && $data['same_as_site'] !== null
            ? (bool) $data['same_as_site']
            : in_array($kind, ['customer', 'tenant'], true);
        // "Same as job site": the payer's own saved address is left as it is.
        if ($same) {
            unset($data['billing']);
        }

        $job->billing_same_as_site = $kind === null ? null : $same;
        $job->bill_to_kind = $kind;
        $job->bill_to_customer_id = null;

        if ($kind === 'landlord' || $kind === 'company') {
            $id = BillTo::resolve($job, [...$data, 'kind' => $kind], $kind === 'company' ? (isset($data['always']) ? (bool) $data['always'] : null) : null);
            if ($id === (int) $job->customer_id) {
                // Nothing typed, or the customer picked as the payer.
                $picked = isset($data['customer_id']) && (int) $data['customer_id'] === $id;
                $job->bill_to_kind = $job->bookedByTenant() ? ($picked ? 'tenant' : null) : 'customer';
                $job->billing_same_as_site = $job->bill_to_kind === null ? null : true;
            } else {
                $job->bill_to_customer_id = $id;
            }

            return;
        }

        // "Always bill …" unticked by billing the customer again stays the customer's own setting (as on the invoice).
        if (($data['always'] ?? null) === false && $job->customer?->bill_to_customer_id !== null) {
            BillTo::forget($job);
        }
        if (! $same && $kind !== null && filled($data['billing']['line1'] ?? null)) {
            $job->customer()->first()?->fill(CustomerRequest::billingColumns($data['billing']))->save();
        }
    }

    /**
     * Documents not sent yet (and, when nobody was chosen before, every document of the tenant) go to the new payer.
     */
    private static function moveDocuments(ServiceJob $job, ?int $before, bool $wasMissing): void
    {
        $after = self::payerId($job);
        if ($before === null || $after === null || $before === $after) {
            return;
        }

        Invoice::query()->where('service_job_id', $job->id)->where('customer_id', $before)
            ->where('status', '!=', InvoiceStatus::Void->value)
            ->when(! $wasMissing, fn ($q) => $q->whereNull('sent_at')->where('amount_paid', 0))
            ->get()->each(fn (Invoice $invoice) => $invoice->forceFill(['customer_id' => $after])->save());
        Estimate::query()->where('service_job_id', $job->id)->where('customer_id', $before)
            ->when(! $wasMissing, fn ($q) => $q->whereNull('sent_at')->where('status', EstimateStatus::Draft->value))
            ->get()->each(fn (Estimate $estimate) => $estimate->forceFill(['customer_id' => $after])->save());
    }
}
