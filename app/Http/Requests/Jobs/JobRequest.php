<?php

namespace App\Http\Requests\Jobs;

use App\Enums\ApplianceType;
use App\Enums\JobType;
use App\Enums\LeadSource;
use App\Enums\VisitType;
use App\Http\Requests\Customers\CustomerRequest;
use App\Http\Requests\Customers\PropertyRequest;
use App\Models\Appliance;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\Supplier;
use App\Support\Customers\PhoneMatches;
use App\Support\Jobs\BookingPhotos;
use App\Support\Jobs\JobAppliances;
use App\Support\Jobs\JobPayer;
use App\Support\PhoneNumber;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Creating a job (existing customer, or a new one typed in during the call) and editing its details.
 */
class JobRequest extends FormRequest
{
    /** Address parts the job form may change on the job's place. */
    private const ADDRESS_FIELDS = ['line1', 'unit', 'gate_code', 'city', 'region', 'postal_code', 'country', 'google_place_id', 'latitude', 'longitude'];

    private ?Customer $resolvedCustomer = null;

    /** Somebody else was named as the technician of a technician's own booking. */
    private bool $foreignAssignee = false;

    public function authorize(): bool
    {
        /** @var ServiceJob|null $job */
        $job = $this->route('job');

        return $job
            ? $this->user()->can('update', $job)
            : $this->user()->can('book', ServiceJob::class);
    }

    /** A technician with "Can book jobs" (December 29 task): the booking is theirs whatever the form sent. */
    private function ownBooking(): bool
    {
        return $this->creating() && ! $this->user()->can('create', ServiceJob::class);
    }

    /** The key of this opening of the form: sent twice, it still saves one job. */
    public function bookingToken(): ?string
    {
        return $this->creating() && filled($this->validated('booking_token')) ? (string) $this->validated('booking_token') : null;
    }

    /**
     * The parts typed in the job form (rows without a name are left out). A supplier typed with the name of one in
     * the list is that supplier; any other name is kept as typed. On an edit, a row with an id is a part already on
     * the job.
     *
     * @return list<array{id: ?int, name: string, part_number: ?string, supplier_id: ?int, supplier_name: ?string}>
     */
    public function bookingParts(): array
    {
        return collect((array) $this->validated('parts', []))
            ->filter(fn ($row) => is_array($row) && filled($row['name'] ?? null))
            ->map(function (array $row) {
                $supplier = trim((string) ($row['supplier'] ?? ''));
                $known = $supplier === '' ? null : Supplier::query()->whereRaw('lower(name) = ?', [mb_strtolower($supplier)])->value('id');

                return [
                    'id' => $this->creating() || blank($row['id'] ?? null) ? null : (int) $row['id'],
                    'name' => trim((string) $row['name']),
                    'part_number' => filled($row['part_number'] ?? null) ? trim((string) $row['part_number']) : null,
                    'supplier_id' => $known,
                    'supplier_name' => $known === null && $supplier !== '' ? $supplier : null,
                ];
            })->values()->all();
    }

    /** "Need to order parts" in the booking form: true, false (taken off) or null (not sent). */
    public function needParts(): ?bool
    {
        return $this->has('need_parts') && $this->input('need_parts') !== null ? $this->boolean('need_parts') : null;
    }

    /** The edit form sent its parts list (an older form without it leaves the parts as they are). */
    public function sendsParts(): bool
    {
        return $this->has('parts');
    }

    /**
     * Photo ids from Quick booking or the assistant to attach to the new job (each checked again on attach).
     *
     * @return list<string>
     */
    public function bookingPhotos(): array
    {
        return $this->creating()
            ? array_values(array_filter((array) $this->validated('booking_photos', []), fn ($id) => is_string($id) && BookingPhotos::valid($id)))
            : [];
    }

    protected function prepareForValidation(): void
    {
        // No field is required anywhere (owner's task of November 25): no customer chosen means a new one (maybe
        // with no name or phone), and the brand and job type fall back to the company's first ones.
        if ($this->creating()) {
            if (! $this->boolean('new_customer_mode') && blank($this->input('customer_id'))) {
                $this->merge(['new_customer_mode' => true]);
            }
            if (blank($this->input('brand_id'))) {
                $this->merge(['brand_id' => $this->defaultBrandId()]);
            }
            if (blank($this->input('job_type'))) {
                $types = $this->allowedJobTypes();
                $this->merge(['job_type' => in_array('repair', $types, true) ? 'repair' : ($types[0] ?? null)]);
            }
        }

        // A technician's booking: Book customer, always for themselves.
        if ($this->ownBooking()) {
            $own = $this->user()->id;
            $visit = (array) $this->input('visit', []);
            $this->foreignAssignee = array_diff(array_map('intval', (array) ($visit['assignee_ids'] ?? [])), [$own]) !== [];
            $this->merge(['quick_booking' => true, 'open_invoice' => false, 'visit' => [...$visit, 'assignee_ids' => [$own]]]);
        }

        // Editing: an emptied brand, job type or address keeps the job's own.
        $job = $this->route('job');
        if ($job instanceof ServiceJob) {
            foreach (['brand_id' => $job->brand_id, 'job_type' => $job->job_type->value, 'property_id' => $job->property_id] as $field => $value) {
                if (blank($this->input($field))) {
                    $this->merge([$field => $value]);
                }
            }
            if (is_array($this->input('address_edit')) && blank($this->input('address_edit.country'))) {
                $this->merge(['address_edit' => [...$this->input('address_edit'), 'country' => currentCompany()->country]]);
            }
        }

        $this->merge([
            'new_customer_mode' => $this->creating() && $this->boolean('new_customer_mode'),
            'add_visit' => $this->creating() && $this->boolean('add_visit'),
            'quick_booking' => $this->creating() && $this->boolean('quick_booking'),
            'open_invoice' => $this->creating() && $this->boolean('open_invoice'),
            'appliance_ids' => array_values(array_filter((array) $this->input('appliance_ids', []), 'is_numeric')),
            'new_appliances' => array_values(array_filter((array) $this->input('new_appliances', []), 'is_array')),
        ]);

        if (is_array($this->input('new_property'))) {
            $this->merge(['new_property' => [
                ...$this->input('new_property'),
                'country' => strtoupper((string) ($this->input('new_property.country') ?: currentCompany()->country)),
            ]]);
        }

        if ($this->boolean('new_customer_mode')) {
            $property = (array) $this->input('new_customer.property', []);
            $property['country'] = strtoupper((string) ($property['country'] ?? currentCompany()->country));
            $this->merge(['new_customer' => [...(array) $this->input('new_customer', []), 'property' => $property]]);
        }
    }

    /**
     * The first active brand the user may book for.
     */
    private function defaultBrandId(): ?int
    {
        $limited = $this->user()?->limitedBrandIds() ?? [];

        return Brand::query()
            ->where('is_active', true)
            ->when($limited !== [], fn ($q) => $q->whereKey($limited))
            ->orderBy('id')
            ->value('id');
    }

    /**
     * Job types of the company's vertical; an existing job may keep a type outside it.
     *
     * @return list<string>
     */
    private function allowedJobTypes(): array
    {
        $types = array_map(fn (JobType $type) => $type->value, currentCompany()->vertical->jobTypes());
        $job = $this->route('job');

        if ($job instanceof ServiceJob) {
            $types[] = $job->job_type->value;
        }

        return array_values(array_unique($types));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = [
            'brand_id' => ['nullable', 'integer'],
            'job_type' => ['nullable', Rule::in($this->allowedJobTypes())],
            // A day picked without a time ("No time"): the job shows on that day until a visit gets a time.
            'planned_date' => ['nullable', 'date_format:Y-m-d'],
            'lead_source' => ['nullable', Rule::enum(LeadSource::class)],
            'description' => ['nullable', 'string', 'max:5000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'appliance_ids' => ['array', 'max:20'],
            'appliance_ids.*' => ['integer', 'distinct'],
            'new_appliances' => ['array', 'max:10'],
            'new_appliances.*.type' => ['nullable', Rule::enum(ApplianceType::class)],
            'new_appliances.*.manufacturer' => ['nullable', 'string', 'max:100'],
            'new_appliances.*.model_number' => ['nullable', 'string', 'max:100'],
            'new_appliances.*.serial_number' => ['nullable', 'string', 'max:100'],
            // Several appliances in one booking (December 18 task), each with its own problem, in the order picked.
            'appliances' => ['sometimes', 'array', 'max:20'],
            'appliances.*.appliance_id' => ['nullable', 'integer'],
            'appliances.*.type' => ['nullable', Rule::enum(ApplianceType::class)],
            'appliances.*.name' => ['nullable', 'string', 'max:100'],
            'appliances.*.manufacturer' => ['nullable', 'string', 'max:100'],
            'appliances.*.model_number' => ['nullable', 'string', 'max:100'],
            'appliances.*.serial_number' => ['nullable', 'string', 'max:100'],
            'appliances.*.problem' => ['nullable', 'string', 'max:2000'],
            'visit_type' => ['sometimes', Rule::enum(VisitType::class)],
            'previous_job_id' => ['nullable', 'integer'],
            'bring_items' => ['array', 'max:50'],
            'bring_items.*.description' => ['nullable', 'string', 'max:255'],
            'bring_items.*.quantity' => ['nullable', 'numeric', 'gt:0', 'max:99999'],
            // "+ Add part" on the job form and Book customer (December 3 task): straight to Parts → To order; on an
            // edit, a row with an id is a part already on the job.
            'parts' => ['nullable', 'array', 'max:20'],
            // "Part needed" chip of the booking forms (December 8 task): true = Need to order parts, false = taken off.
            'need_parts' => ['nullable', 'boolean'],
            'parts.*.id' => ['nullable', 'integer'],
            'parts.*.name' => ['nullable', 'string', 'max:255'],
            'parts.*.part_number' => ['nullable', 'string', 'max:100'],
            'parts.*.supplier' => ['nullable', 'string', 'max:255'],
            // Owner / Landlord or Tenant, and "Bill to" (December 23 task).
            ...JobPayer::rules(),
        ];

        if (! $this->creating()) {
            return [
                ...$rules,
                'property_id' => ['nullable', 'integer'],
                'technician_ids' => ['sometimes', 'array', 'max:10'],
                'technician_ids.*' => ['integer', 'distinct'],
                // Name and main phone of the job's customer, corrected from the job form.
                ...(is_array($this->input('customer_edit')) ? [
                    'customer_edit' => ['array'],
                    'customer_edit.first_name' => ['nullable', 'string', 'max:100'],
                    'customer_edit.last_name' => ['nullable', 'string', 'max:100'],
                    'customer_edit.company_name' => ['nullable', 'string', 'max:255'],
                    'customer_edit.phone' => ['nullable', 'string', 'max:32'],
                ] : []),
                ...(is_array($this->input('address_edit')) ? [
                    'address_edit' => ['array'],
                    ...collect(PropertyRequest::addressRules('address_edit.', 'nullable'))
                        ->only(array_map(fn (string $f) => "address_edit.{$f}", self::ADDRESS_FIELDS))
                        ->all(),
                ] : []),
            ];
        }

        $newCustomer = $this->boolean('new_customer_mode');
        // Every form saves with any data (owner's task of November 25).
        $address = 'nullable';

        return [
            ...$rules,
            'new_customer_mode' => ['boolean'],
            'quick_booking' => ['boolean'],
            'open_invoice' => ['boolean'],
            'booking_token' => ['nullable', 'string', 'max:64'],
            // "Already a customer" (December 29 task): "Different person, same phone" was tapped; the number a
            // technician found the customer by; and a form opened from a text or the assistant, which is not asked.
            'different_person' => ['boolean'],
            'customer_phone' => ['nullable', 'string', 'max:32'],
            'unasked' => ['boolean'],
            // "Save as draft" on Book customer: no confirmation goes yet.
            'draft' => ['boolean'],
            // Photos the booking was read from (Quick booking / assistant), attached to the new job.
            'booking_photos' => ['nullable', 'array', 'max:'.BookingPhotos::MAX],
            'booking_photos.*' => ['string', 'max:64'],
            // Every field is optional (owner's update, November 16): a job without an address keeps an empty one and
            // shows "No address"; a customer may have no name or phone yet.
            'customer_id' => ['nullable', 'integer'],
            'property_id' => ['nullable', 'integer'],
            ...($newCustomer ? [
                'new_customer.first_name' => ['nullable', 'string', 'max:100'],
                'new_customer.last_name' => ['nullable', 'string', 'max:100'],
                'new_customer.company_name' => ['nullable', 'string', 'max:255'],
                'new_customer.phone' => ['nullable', 'string', 'max:32'],
                'new_customer.email' => ['nullable', 'email', 'max:255'],
                'new_customer.notes' => ['nullable', 'string', 'max:10000'],
                ...PropertyRequest::addressRules('new_customer.property.', $address),
            ] : []),
            // An existing customer without an address gets one while booking.
            ...(! $newCustomer && is_array($this->input('new_property')) ? [
                'new_property' => ['array'],
                ...PropertyRequest::addressRules('new_property.', $address),
            ] : []),
            // "Tenant / On-site contact" (December 7 task): the tenant of the job's address, kept with the address.
            'occupant' => ['nullable', 'array'],
            'occupant.enabled' => ['boolean'],
            'occupant.name' => ['nullable', 'string', 'max:255'],
            'occupant.phone' => ['nullable', 'string', 'max:32'],
            'occupant.email' => ['nullable', 'string', 'email', 'max:255'],
            'occupant.access_notes' => ['nullable', 'string', 'max:2000'],
            // The payer's billing address (empty = the same as the primary address).
            ...(is_array($this->input('billing')) ? CustomerRequest::billingRules('billing.') : []),
            'add_visit' => ['boolean'],
            ...VisitRequest::visitRules('visit.'),
        ];
    }

    /**
     * @return array<\Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $this->validateBrand($validator);
            $this->validateCustomerAndProperty($validator);
            $this->validatePreviousJob($validator);

            $this->validateCustomerEdit($validator);
            $this->validateOwnBooking($validator);
            $this->askAboutPhone($validator);

            if ($this->boolean('add_visit')) {
                VisitRequest::validateAssignees($validator, (array) $this->input('visit.assignee_ids', []), 'visit.');
            }
        }];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'brand_id' => __('jobs.fields.brand'),
            'customer_id' => __('jobs.fields.customer'),
            'property_id' => __('jobs.fields.property'),
            'job_type' => __('jobs.fields.job_type'),
            'visit_type' => __('jobs.fields.visit_type'),
            'previous_job_id' => __('jobs.fields.previous_job_id'),
            'bring_items.*.description' => __('jobs.bring.item'),
            'customer_edit.first_name' => __('customers.fields.first_name'),
            'customer_edit.phone' => __('customers.fields.phone'),
            ...PropertyRequest::addressAttributes('address_edit.'),
            'new_customer.first_name' => __('customers.fields.first_name'),
            'new_customer.phone' => __('customers.fields.phone'),
            'new_customer.email' => __('customers.fields.email'),
            'new_appliances.*.type' => __('appliances.fields.type'),
            'occupant.phone' => __('properties.fields.occupant_phone'),
            'occupant.email' => __('properties.fields.occupant_email'),
            'billing.line1' => __('customers.fields.billing_address'),
            'billing.city' => __('properties.fields.city'),
            ...JobPayer::attributes(),
            ...PropertyRequest::addressAttributes('new_customer.property.'),
            ...VisitRequest::visitAttributes('visit.'),
        ];
    }

    public function creating(): bool
    {
        return $this->route('job') === null;
    }

    public function customer(): ?Customer
    {
        return $this->resolvedCustomer;
    }

    /**
     * @return array<string, mixed>
     */
    public function jobAttributes(): array
    {
        $attributes = collect($this->validated())
            ->only(['brand_id', 'property_id', 'job_type', 'lead_source', 'description', 'notes', 'visit_type', 'previous_job_id'])
            ->when(
                fn ($attributes) => isset($attributes['visit_type']) && ! VisitType::from($attributes['visit_type'])->needsPreviousJob(),
                fn ($attributes) => $attributes->put('previous_job_id', null),
            )
            ->all();

        // Appliances picked with their problems: the description holds them all ("Dishwasher: loose. Dryer: check.").
        $appliances = $this->bookedAppliances();
        if ($appliances !== null && $appliances !== []) {
            $attributes['description'] = JobAppliances::description($appliances);
        }

        // The day of a booking taken without a time ("No time"); a visit with a time takes its place.
        if ($this->has('planned_date')) {
            $attributes['planned_date'] = $this->validated('planned_date');
        }
        if ($this->creating()) {
            $visit = $this->boolean('add_visit') ? (array) $this->validated('visit', []) : [];
            if (filled($visit['date'] ?? null) && blank($visit['start_time'] ?? null)) {
                $attributes['planned_date'] = $visit['date'];
            }
            if ($this->visit() !== null) {
                $attributes['planned_date'] = null;
            }
        }

        return $attributes;
    }

    /**
     * Parts and materials to bring (return visits); null when the form did not send the list.
     *
     * @return list<array{description: string, quantity: string}>|null
     */
    public function bringItems(): ?array
    {
        if (! $this->has('bring_items')) {
            return null;
        }

        return array_values(array_map(fn (array $item) => [
            'description' => trim((string) $item['description']),
            'quantity' => (string) ($item['quantity'] ?? 1),
        ], array_filter($this->validated('bring_items', []), fn (array $item) => filled($item['description'] ?? null))));
    }

    /**
     * The appliances of the booking with their problems (December 18 task); null when the form did not send them.
     *
     * @return list<array<string, mixed>>|null
     */
    public function bookedAppliances(): ?array
    {
        if (! $this->has('appliances')) {
            return null;
        }

        return JobAppliances::clean((array) $this->validated('appliances', []));
    }

    /**
     * @return list<int>
     */
    public function applianceIds(): array
    {
        return array_map('intval', $this->validated('appliance_ids', []));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function newAppliances(): array
    {
        return array_values(array_map(
            fn (array $appliance) => [...$appliance, 'type' => filled($appliance['type'] ?? null) ? $appliance['type'] : ApplianceType::Other->value],
            $this->validated('new_appliances', []),
        ));
    }

    /**
     * @return array{customer: array<string, mixed>, phones: list<array<string, mixed>>, emails: list<array<string, mixed>>, property: array<string, mixed>|null}|null
     */
    public function newCustomer(): ?array
    {
        if (! $this->boolean('new_customer_mode')) {
            return null;
        }

        $data = $this->validated('new_customer');

        // Quick booking has one name field: "Anna Kim" is stored as first name Anna, last name Kim.
        if ($this->boolean('quick_booking') && blank($data['last_name'] ?? null) && filled($data['first_name'] ?? null)) {
            $parts = preg_split('/\s+/u', trim($data['first_name']), 2);
            $data['first_name'] = $parts[0];
            $data['last_name'] = $parts[1] ?? null;
        }

        return [
            'customer' => [
                'type' => filled($data['company_name'] ?? null) && blank($data['first_name'] ?? null) && blank($data['last_name'] ?? null)
                    ? 'commercial'
                    : 'residential',
                'first_name' => $data['first_name'] ?? null,
                'last_name' => $data['last_name'] ?? null,
                'company_name' => $data['company_name'] ?? null,
                'notes' => $data['notes'] ?? null,
                'lead_source' => $this->validated('lead_source'),
            ],
            'phones' => PhoneNumber::digits($data['phone'] ?? null) !== '' ? [['label' => 'mobile', 'number' => $data['phone'], 'is_primary' => true]] : [],
            'emails' => filled($data['email'] ?? null)
                ? [['label' => 'personal', 'email' => mb_strtolower($data['email']), 'is_primary' => true]]
                : [],
            // No street: the job gets an empty address (SaveJob) and shows "No address".
            'property' => filled($data['property']['line1'] ?? null) ? [
                ...$data['property'],
                'line1' => trim($data['property']['line1']),
                'city' => filled($data['property']['city'] ?? null) ? trim($data['property']['city']) : null,
                'is_primary' => true,
            ] : null,
        ];
    }

    /**
     * Tenant fields for the job's address (new job and edit): filled when the tenant block is open, cleared when it was
     * removed, null when the form did not send it.
     *
     * @return array{site_contact_name: ?string, site_contact_phone: ?string, site_contact_email: ?string, access_notes?: ?string}|null
     */
    public function occupant(): ?array
    {
        if (! is_array($this->validated('occupant'))) {
            return null;
        }

        $data = $this->validated('occupant');
        $clean = fn (?string $value) => filled($value) ? trim($value) : null;

        if (! ($data['enabled'] ?? false)) {
            return ['site_contact_name' => null, 'site_contact_phone' => null, 'site_contact_email' => null];
        }

        return [
            'site_contact_name' => $clean($data['name'] ?? null),
            'site_contact_phone' => $clean($data['phone'] ?? null),
            'site_contact_email' => $clean($data['email'] ?? null),
            'access_notes' => $clean($data['access_notes'] ?? null),
        ];
    }

    /**
     * "Bill to" as the form sent it; null when it did not.
     *
     * @return array<string, mixed>|null
     */
    public function billTo(): ?array
    {
        return is_array($this->input('bill_to')) ? (array) $this->validated('bill_to') : null;
    }

    /**
     * The people ticked on Edit job; null when the form did not send them.
     *
     * @return list<int>|null
     */
    public function technicianIds(): ?array
    {
        return ! $this->creating() && $this->has('technician_ids') ? array_map('intval', (array) $this->validated('technician_ids', [])) : null;
    }

    /**
     * Billing address columns of the customer; null when the form did not send one.
     *
     * @return array<string, string|null>|null
     */
    public function billing(): ?array
    {
        if (! $this->creating() || ! is_array($this->input('billing'))) {
            return null;
        }

        return CustomerRequest::billingColumns($this->validated('billing'));
    }

    /**
     * Address typed for an existing customer while booking; null when none was sent.
     *
     * @return array<string, mixed>|null
     */
    public function newProperty(): ?array
    {
        if (! $this->creating() || $this->boolean('new_customer_mode') || ! is_array($this->validated('new_property'))
            || blank($this->validated('new_property.line1'))) {
            return null;
        }

        return collect($this->validated('new_property'))
            ->only(self::ADDRESS_FIELDS)
            ->map(fn ($value, $key) => in_array($key, ['line1', 'country'], true) ? trim((string) $value) : (filled($value) ? $value : null))
            ->all();
    }

    /**
     * Corrected name and main phone of the job's customer; null when the form did not send them.
     *
     * @return array{first_name: ?string, last_name: ?string, company_name: ?string, phone: ?string}|null
     */
    public function customerEdit(): ?array
    {
        if ($this->creating() || ! is_array($this->validated('customer_edit'))) {
            return null;
        }

        $data = $this->validated('customer_edit');

        return [
            'first_name' => filled($data['first_name'] ?? null) ? trim($data['first_name']) : null,
            'last_name' => filled($data['last_name'] ?? null) ? trim($data['last_name']) : null,
            'company_name' => filled($data['company_name'] ?? null) ? trim($data['company_name']) : null,
            'phone' => filled($data['phone'] ?? null) ? (string) $data['phone'] : null,
        ];
    }

    /**
     * New address of the job's place; null when the form did not send one.
     *
     * @return array<string, mixed>|null
     */
    public function addressEdit(): ?array
    {
        if ($this->creating() || ! is_array($this->validated('address_edit'))) {
            return null;
        }

        $data = $this->validated('address_edit');
        $address = [];
        foreach (self::ADDRESS_FIELDS as $field) {
            // The buzzer (gate code) is kept when the form did not send it.
            if ($field === 'gate_code' && ! array_key_exists('gate_code', $data)) {
                continue;
            }
            $value = $data[$field] ?? null;
            $address[$field] = filled($value) ? (is_string($value) ? trim($value) : $value) : null;
        }
        $address['country'] = strtoupper((string) ($address['country'] ?? currentCompany()->country));

        return $address;
    }

    /**
     * @return array{attributes: array<string, mixed>, assignee_ids: list<int>}|null
     */
    public function visit(): ?array
    {
        return $this->boolean('add_visit') ? VisitRequest::toVisit((array) $this->validated('visit', [])) : null;
    }

    /**
     * A return visit or callback follows up an earlier job of the same customer.
     */
    private function validatePreviousJob(Validator $validator): void
    {
        $type = VisitType::tryFrom((string) $this->input('visit_type', VisitType::NewDiagnosis->value));

        if ($type === null || ! $type->needsPreviousJob()) {
            return;
        }

        // Nothing is required: a return visit may be saved before the earlier job is picked.
        if (! $this->filled('previous_job_id')) {
            return;
        }

        /** @var ServiceJob|null $job */
        $job = $this->route('job');
        $customerId = $job?->customer_id ?? $this->resolvedCustomer?->id;
        $previous = $customerId === null ? null : ServiceJob::query()
            ->where('customer_id', $customerId)
            ->whereKeyNot($job?->id ?? 0)
            ->find((int) $this->input('previous_job_id'));

        if ($previous === null) {
            $validator->errors()->add('previous_job_id', __('jobs.errors.invalid_previous_job'));
        }
    }

    /**
     * A technician books only for themselves, and only for a customer they found by the whole phone number.
     */
    private function validateOwnBooking(Validator $validator): void
    {
        if (! $this->ownBooking()) {
            return;
        }
        if ($this->foreignAssignee) {
            $validator->errors()->add('visit.assignee_ids', __('jobs.errors.own_booking_only'));
        }
        if ($this->resolvedCustomer !== null && ! PhoneMatches::includes($this->input('customer_phone'), $this->resolvedCustomer->id)) {
            $validator->errors()->add('customer_id', __('jobs.errors.invalid_customer'));
        }
        // The list of companies is the office's: a payer from it is taken only when it is this customer's own.
        $payer = (int) $this->input('bill_to.customer_id');
        if ($payer !== 0 && $payer !== (int) $this->resolvedCustomer?->bill_to_customer_id) {
            $validator->errors()->add('bill_to.customer_id', __('jobs.errors.invalid_customer'));
        }
    }

    /**
     * The phone is somebody's in the book and nothing was chosen: the form asks "Use this customer" or "Different
     * person, same phone" (December 29 task). No second customer is saved without that answer.
     */
    private function askAboutPhone(Validator $validator): void
    {
        if (! $this->creating() || ! $this->boolean('new_customer_mode') || $this->boolean('different_person')
            || ($this->boolean('unasked') && ! $this->ownBooking())) {
            return;
        }
        $phone = $this->input('new_customer.phone');
        // A technician learns nothing from a part of a number: such a booking is saved and marked for the Owner.
        if ($this->ownBooking() && ! PhoneMatches::complete($phone)) {
            return;
        }
        if (PhoneMatches::asks($phone, (array) $this->input('new_customer', []))) {
            $validator->errors()->add('customer_match', __('customers.match.question'));
        }
    }

    private function validateCustomerEdit(Validator $validator): void
    {
        /** @var ServiceJob|null $job */
        $job = $this->route('job');

        if ($job === null || ! is_array($this->input('customer_edit'))) {
            return;
        }

        if ($job->customer === null || ! $this->user()->can('update', $job->customer)) {
            $validator->errors()->add('customer_edit', __('jobs.errors.invalid_customer'));
        }
    }

    private function validateBrand(Validator $validator): void
    {
        /** @var ServiceJob|null $job */
        $job = $this->route('job');
        $brandId = (int) $this->input('brand_id');
        $limited = $this->user()->limitedBrandIds();

        // An existing job may keep a brand that has since been deactivated.
        $brand = Brand::query()
            ->whereKey($brandId)
            ->when($job?->brand_id !== $brandId, fn ($q) => $q->where('is_active', true))
            ->first();

        if ($brand === null || ($limited !== [] && ! in_array($brand->id, $limited, true))) {
            $validator->errors()->add('brand_id', __('jobs.errors.invalid_brand'));
        }
    }

    private function validateCustomerAndProperty(Validator $validator): void
    {
        /** @var ServiceJob|null $job */
        $job = $this->route('job');

        if ($this->boolean('new_customer_mode')) {
            if ($this->input('appliance_ids', []) !== []) {
                $validator->errors()->add('appliance_ids', __('jobs.errors.invalid_appliance'));
            }

            return;
        }

        // Customer and Property are tenant-scoped: another company's IDs are simply not found.
        $customerId = $job?->customer_id ?? (int) $this->input('customer_id');
        $this->resolvedCustomer = Customer::query()->find($customerId);

        if ($this->resolvedCustomer === null) {
            $validator->errors()->add('customer_id', __('jobs.errors.invalid_customer'));

            return;
        }

        // A new address typed for the customer, or none at all (an empty one is used): nothing at an address to check.
        if ($job === null && (is_array($this->input('new_property')) || blank($this->input('property_id')))) {
            if ($this->input('appliance_ids', []) !== []) {
                $validator->errors()->add('appliance_ids', __('jobs.errors.invalid_appliance'));
            }

            return;
        }

        $propertyId = (int) $this->input('property_id');
        $property = Property::query()->where('customer_id', $customerId)->find($propertyId);

        if ($property === null) {
            $validator->errors()->add('property_id', __('jobs.errors.invalid_property'));

            return;
        }

        $ids = array_map('intval', (array) $this->input('appliance_ids', []));
        $found = Appliance::query()->where('property_id', $property->id)->whereKey($ids)->count();

        if ($found !== count(array_unique($ids))) {
            $validator->errors()->add('appliance_ids', __('jobs.errors.invalid_appliance'));
        }
    }
}
