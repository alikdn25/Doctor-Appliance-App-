<?php

namespace App\Actions\Jobs;

use App\Actions\Customers\SaveCustomer;
use App\Actions\Customers\SaveProperty;
use App\Enums\JobStatus;
use App\Enums\UserRole;
use App\Models\Appliance;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerEmail;
use App\Models\JobBringItem;
use App\Models\Membership;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\Customers\CustomerFinder;
use App\Support\Customers\PhoneMatches;
use App\Support\Jobs\JobAppliances;
use App\Support\Jobs\JobPayer;
use App\Support\Locale\UnitAddress;
use App\Support\Statistics\ApplianceGuess;
use Illuminate\Support\Facades\DB;

/**
 * Creates a job (optionally with a new customer typed in on the phone and a first visit)
 * or updates a job's details. Must run in a tenant context; input is validated by JobRequest.
 */
class SaveJob
{
    public function __construct(
        private readonly SaveCustomer $saveCustomer,
        private readonly SaveProperty $saveProperty,
        private readonly SaveVisit $saveVisit,
        private readonly ChangeJobStatus $changeStatus,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes  Job fields (brand_id, property_id, job_type, ...).
     * @param  list<int>  $applianceIds  Existing appliances at the property.
     * @param  list<array<string, mixed>>  $newAppliances  Appliances to add at the property.
     * @param  array{customer: array<string, mixed>, phones: list<array<string, mixed>>, emails: list<array<string, mixed>>, property: array<string, mixed>|null}|null  $newCustomer
     * @param  array{attributes: array<string, mixed>, assignee_ids: list<int>}|null  $visit
     * @param  list<array{description: string, quantity: string}>|null  $bringItems
     * @param  array<string, mixed>|null  $newProperty  Address typed for an existing customer.
     * @param  array<string, string|null>|null  $occupant  Occupant of the job's address (saved on the address).
     * @param  array<string, string|null>|null  $billing  Billing address columns of the customer.
     * @param  bool  $draft  "Save as draft": the booking stays a draft until "Finish booking".
     * @param  list<array<string, mixed>>|null  $appliances  Appliances with their problems (JobAppliances); replaces the ids and new appliances.
     * @param  string|null  $role  Who booked: "owner" (owner / landlord) or "tenant" (JobPayer).
     * @param  array<string, mixed>|null  $billTo  Who pays (JobPayer).
     * @param  bool  $differentPerson  "Different person, same phone" was chosen: a customer of their own.
     * @param  string|null  $bookingToken  The form's own key: one job for it, however often it is sent.
     */
    public function create(
        ?Customer $customer,
        array $attributes,
        array $applianceIds,
        array $newAppliances,
        ?array $newCustomer,
        ?array $visit,
        User $user,
        ?array $bringItems = null,
        ?array $newProperty = null,
        ?array $occupant = null,
        ?array $billing = null,
        bool $draft = false,
        ?array $appliances = null,
        ?string $role = null,
        ?array $billTo = null,
        bool $differentPerson = false,
        ?string $bookingToken = null,
    ): ServiceJob {
        return DB::transaction(function () use ($customer, $attributes, $applianceIds, $newAppliances, $newCustomer, $visit, $user, $bringItems, $newProperty, $occupant, $billing, $draft, $appliances, $role, $billTo, $differentPerson, $bookingToken) {
            $saved = $newCustomer === null || $differentPerson ? null : CustomerFinder::same((string) ($newCustomer['phones'][0]['number'] ?? ''), $newCustomer['customer']);
            if ($newCustomer !== null && $saved !== null) {
                // Typed as new, but already saved with this phone (in any format) and name: no second customer.
                $customer = $saved;
                $attributes['property_id'] = $this->intoSaved($saved, $newCustomer, $user);
                // Fields left empty on the form never clear what the customer already has.
                $billing = filled($billing['billing_line1'] ?? null) ? $billing : null;
                $occupant = array_filter($occupant ?? [], fn ($value) => filled($value)) ?: null;
            } elseif ($newCustomer !== null) {
                $customer = $this->saveCustomer->handle(
                    null,
                    $newCustomer['customer'],
                    $newCustomer['phones'],
                    $newCustomer['emails'],
                    $newCustomer['property'],
                );
                $attributes['property_id'] = $customer->primaryProperty()->value('id');
                // Nobody was asked (the website, the customer's link, a text, the assistant): the Owner sees it.
                if (! $differentPerson) {
                    PhoneMatches::flag($customer, $newCustomer['phones'][0]['number'] ?? null, $this->sameNameAndAddress($newCustomer, $user));
                }
            } elseif ($newProperty !== null && $customer !== null) {
                // An existing customer's new (or first) address, typed while booking.
                $attributes['property_id'] = $this->saveProperty->handle($customer, null, $newProperty)->id;
            }

            /** @var Customer $customer */
            // Booked without an address: the customer's empty address until one is added (the job shows "No address").
            if (blank($attributes['property_id'] ?? null)) {
                $attributes['property_id'] = $this->saveProperty->empty($customer)->id;
            }

            if ($billing !== null) {
                $customer->fill($billing)->save();
            }

            // The occupant stays with the address and is filled in by itself next time.
            if ($occupant !== null && isset($attributes['property_id'])) {
                $property = Property::query()->where('customer_id', $customer->id)->find($attributes['property_id']);
                $property?->fill($occupant)->save();
            }

            $job = new ServiceJob;
            $job->fill($attributes);
            $job->customer()->associate($customer);
            $job->number = $this->nextNumber();
            $job->created_by = $user->id;
            $job->booking_token = $bookingToken;
            $job->status = $draft ? JobStatus::Draft : JobStatus::New;
            $job->save();
            JobPayer::save($job, $role, $billTo);

            if ($appliances !== null) {
                JobAppliances::sync($job, $appliances);
            } else {
                $this->syncAppliances($job, $applianceIds, $newAppliances);
            }
            // No appliance type or brand from an appliance: read them from the problem when the words are clear.
            $job->refresh();
            $job->appliance_category ??= ApplianceGuess::type($job->description);
            $job->appliance_brand ??= ApplianceGuess::brand($job->description);
            if ($job->isDirty(['appliance_category', 'appliance_brand'])) {
                $job->save();
            }
            $this->syncBringItems($job, $bringItems);
            $this->changeStatus->created($job, $user);

            if ($visit !== null) {
                $this->saveVisit->handle($job, null, $visit['attributes'], $visit['assignee_ids'] ?: $this->onlyMember(), $user);
            }

            return $job;
        });
    }

    /**
     * A technician is not told about a customer found by name and address (December 29 task): the booking is saved and
     * marked "Possible duplicate" for the Owner.
     *
     * @param  array<string, mixed>  $typed
     */
    private function sameNameAndAddress(array $typed, User $user): ?Customer
    {
        return $user->hasRole(UserRole::Technician)
            ? app(CustomerFinder::class)->byNameAndAddress($typed['customer']['first_name'] ?? null, $typed['customer']['last_name'] ?? null, $typed['property']['line1'] ?? null)
            : null;
    }

    /**
     * A booking typed as a new customer goes to the saved one: a new email and address are added, the rest is kept.
     *
     * @param  array{customer: array<string, mixed>, phones: list<array<string, mixed>>, emails: list<array<string, mixed>>, property: array<string, mixed>|null}  $typed
     * @return int|null The address of the job: the one typed, else the customer's main one.
     */
    private function intoSaved(Customer $customer, array $typed, User $user): ?int
    {
        foreach ($typed['emails'] as $email) {
            if (! $customer->emails()->whereRaw('LOWER(email) = ?', [mb_strtolower((string) $email['email'])])->exists()) {
                $row = new CustomerEmail([...$email, 'is_primary' => ! $customer->emails()->exists()]);
                $row->customer()->associate($customer);
                $row->save();
            }
        }
        // A salesperson sees the customers they booked.
        if ($user->hasRole(UserRole::Sales)) {
            DB::table('sales_customer_links')->insertOrIgnore([
                'company_id' => $customer->company_id, 'customer_id' => $customer->id, 'user_id' => $user->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $address = $typed['property'];
        if (blank($address['line1'] ?? null)) {
            return $customer->primaryProperty()->value('id');
        }

        $line = fn (?string $line1, ?string $unit) => mb_strtolower(trim((string) $line1)).'|'.mb_strtolower(trim((string) $unit));
        $split = UnitAddress::split((string) $address['line1']);
        $wanted = $line($split['street'], $split['unit'] ?? ($address['unit'] ?? null));
        $known = $customer->properties()->get()->first(fn (Property $p) => $line($p->line1, $p->unit) === $wanted
            && (blank($address['city'] ?? null) || blank($p->city) || mb_strtolower($p->city) === mb_strtolower((string) $address['city'])));

        return ($known ?? $this->saveProperty->handle($customer, null, [...$address, 'is_primary' => false]))->id;
    }

    /**
     * @param  list<array{description: string, quantity: string}>|null  $bringItems
     */
    public function update(ServiceJob $job, array $attributes, array $applianceIds, array $newAppliances, ?array $bringItems = null, ?array $appliances = null): ServiceJob
    {
        return DB::transaction(function () use ($job, $attributes, $applianceIds, $newAppliances, $bringItems, $appliances) {
            $job->fill($attributes);
            $job->save();
            if ($appliances !== null) {
                JobAppliances::sync($job, $appliances);
            } else {
                $this->syncAppliances($job, $applianceIds, $newAppliances);
            }
            $this->syncBringItems($job, $bringItems);

            return $job;
        });
    }

    /**
     * Adds an appliance at the job's property and links it to the job.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function addAppliance(ServiceJob $job, array $attributes): Appliance
    {
        $appliance = new Appliance($attributes);
        $appliance->property()->associate($job->property_id);
        $appliance->save();

        $job->appliances()->syncWithoutDetaching([$appliance->id]);

        return $appliance;
    }

    /**
     * @param  list<int>  $applianceIds
     * @param  list<array<string, mixed>>  $newAppliances
     */
    private function syncAppliances(ServiceJob $job, array $applianceIds, array $newAppliances): void
    {
        // Only appliances at the job's property can be linked (Appliance is tenant-scoped).
        $ids = Appliance::query()
            ->where('property_id', $job->property_id)
            ->whereKey($applianceIds)
            ->pluck('id')
            ->all();

        $job->appliances()->sync($ids);

        foreach ($newAppliances as $attributes) {
            $this->addAppliance($job, $attributes);
        }
    }

    /**
     * A company of one person: an unassigned visit goes to them.
     *
     * @return list<int>
     */
    private function onlyMember(): array
    {
        $members = Membership::query()->where('is_active', true)->limit(2)->get();

        return $members->count() === 1 && Membership::query()->assignable()->whereKey($members->first()->id)->exists()
            ? [(int) $members->first()->user_id]
            : [];
    }

    /**
     * Next job number of the current company (row lock keeps numbers unique under concurrency).
     */
    private function nextNumber(): int
    {
        $company = Company::query()->lockForUpdate()->findOrFail(currentCompany()->id);
        $number = $company->job_next_number;
        $company->increment('job_next_number');

        return $number;
    }

    /**
     * Replaces the "Bring with you" list; items already ticked stay ticked when they are kept.
     *
     * @param  list<array{description: string, quantity: string}>|null  $items
     */
    private function syncBringItems(ServiceJob $job, ?array $items): void
    {
        if ($items === null) {
            return;
        }

        $existing = $job->bringItems()->get()->keyBy(fn (JobBringItem $item) => mb_strtolower($item->description));
        $kept = [];

        foreach (array_values($items) as $position => $data) {
            $item = $existing->pull(mb_strtolower($data['description'])) ?? new JobBringItem;
            $item->fill([...$data, 'position' => $position]);
            $item->service_job_id = $job->id;
            $item->save();
            $kept[] = $item->id;
        }

        $job->bringItems()->whereKeyNot($kept)->delete();
    }
}
