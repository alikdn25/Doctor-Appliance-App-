<?php

namespace App\Actions\Jobs;

use App\Actions\Customers\SaveCustomer;
use App\Actions\Customers\SaveProperty;
use App\Enums\JobStatus;
use App\Models\Appliance;
use App\Models\Company;
use App\Models\Customer;
use App\Models\JobBringItem;
use App\Models\Membership;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\Jobs\JobAppliances;
use App\Support\Jobs\JobPayer;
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
    ): ServiceJob {
        return DB::transaction(function () use ($customer, $attributes, $applianceIds, $newAppliances, $newCustomer, $visit, $user, $bringItems, $newProperty, $occupant, $billing, $draft, $appliances, $role, $billTo) {
            if ($newCustomer !== null) {
                $customer = $this->saveCustomer->handle(
                    null,
                    $newCustomer['customer'],
                    $newCustomer['phones'],
                    $newCustomer['emails'],
                    $newCustomer['property'],
                );
                $attributes['property_id'] = $customer->primaryProperty()->value('id');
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
     * @param  array<string, mixed>  $attributes
     * @param  list<int>  $applianceIds
     * @param  list<array<string, mixed>>  $newAppliances
     */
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
