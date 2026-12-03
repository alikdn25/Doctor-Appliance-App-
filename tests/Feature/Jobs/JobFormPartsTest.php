<?php

use App\Enums\UserRole;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\JobPart;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\Supplier;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * December 3 follow-up: "+ Add part" on the New job / Edit job form. Parts are saved on the job, listed under
 * Parts → To order, and shown and changed when the job is edited.
 */
beforeEach(function () {
    $this->company = Company::factory()->create(['country' => 'CA', 'timezone' => 'America/Vancouver']);
    $this->owner = memberOf($this->company, UserRole::Owner);
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id]);
    $this->customer = Customer::factory()->for($this->company)->withPhone('+16045550101')->create(['first_name' => 'Anna']);
    $this->property = Property::factory()->for($this->customer)->create();
    $this->actingAs($this->owner);
});

function jobFormPayload(array $overrides = []): array
{
    return array_replace([
        'brand_id' => test()->brand->id,
        'job_type' => 'repair',
        'customer_id' => test()->customer->id,
        'property_id' => test()->property->id,
        'appliance_ids' => [],
        'description' => 'Washer not draining',
    ], $overrides);
}

test('New job saves its parts and they are listed under Parts to order', function () {
    $supplier = inCompany($this->company, fn () => Supplier::create(['name' => 'Reliable Parts']));

    $this->post(route('jobs.store'), jobFormPayload([
        'parts' => [
            ['name' => 'Drain pump', 'part_number' => 'W10276397', 'supplier' => 'Reliable Parts'],
            ['name' => 'Door gasket', 'part_number' => '', 'supplier' => 'Marcone'],
            ['name' => '', 'part_number' => '', 'supplier' => ''],
        ],
    ]))->assertSessionHasNoErrors();

    $job = inCompany($this->company, fn () => ServiceJob::sole());
    $parts = inCompany($this->company, fn () => JobPart::query()->orderBy('id')->get());
    expect($parts)->toHaveCount(2)
        ->and($parts[0])->service_job_id->toBe($job->id)->supplier_id->toBe($supplier->id)->status->toBe(JobPart::TO_ORDER)
        ->and($parts[1])->supplier_name->toBe('Marcone')->status->toBe(JobPart::TO_ORDER);

    $this->get(route('parts.index'))->assertInertia(fn (Assert $page) => $page
        ->where('tab', 'order')
        ->where('parts', fn ($rows) => collect($rows)->pluck('name')->sort()->values()->all() === ['Door gasket', 'Drain pump']
            && collect($rows)->every(fn ($row) => $row['job']['id'] === $job->id)));
});

test('Edit job shows the parts already on the job', function () {
    $this->post(route('jobs.store'), jobFormPayload([
        'parts' => [['name' => 'Drain pump', 'part_number' => 'W10276397', 'supplier' => 'Marcone']],
    ]))->assertSessionHasNoErrors();
    $job = inCompany($this->company, fn () => ServiceJob::sole());
    $part = inCompany($this->company, fn () => JobPart::sole());

    $this->get(route('jobs.edit', $job))->assertInertia(fn (Assert $page) => $page
        ->component('jobs/form')
        ->where('job.parts', [['id' => $part->id, 'name' => 'Drain pump', 'part_number' => 'W10276397', 'supplier' => 'Marcone']]));
});

test('Edit job changes, adds and removes parts', function () {
    $this->post(route('jobs.store'), jobFormPayload([
        'parts' => [
            ['name' => 'Drain pump', 'part_number' => 'W1', 'supplier' => ''],
            ['name' => 'Door gasket', 'part_number' => '', 'supplier' => ''],
        ],
    ]))->assertSessionHasNoErrors();
    $job = inCompany($this->company, fn () => ServiceJob::sole());
    [$pump, $gasket] = inCompany($this->company, fn () => JobPart::query()->orderBy('id')->get()->all());
    inCompany($this->company, fn () => $pump->forceFill(['status' => JobPart::ORDERED, 'ordered_on' => '2026-12-01'])->save());

    $this->put(route('jobs.update', $job), jobFormPayload([
        'parts' => [
            ['id' => $pump->id, 'name' => 'Drain pump assembly', 'part_number' => 'W10276397', 'supplier' => 'Marcone'],
            ['name' => 'Belt', 'part_number' => '', 'supplier' => ''],
        ],
    ]))->assertSessionHasNoErrors();

    $parts = inCompany($this->company, fn () => JobPart::query()->orderBy('id')->get());
    expect($parts)->toHaveCount(2)
        ->and($parts[0])->id->toBe($pump->id)->name->toBe('Drain pump assembly')->part_number->toBe('W10276397')
        ->supplier_name->toBe('Marcone')->status->toBe(JobPart::ORDERED)
        ->and($parts[1])->name->toBe('Belt')->status->toBe(JobPart::TO_ORDER)
        ->and(inCompany($this->company, fn () => JobPart::withTrashed()->find($gasket->id)->trashed()))->toBeTrue();
});

test('Edit job without a parts list leaves the parts as they are', function () {
    $this->post(route('jobs.store'), jobFormPayload([
        'parts' => [['name' => 'Drain pump', 'part_number' => '', 'supplier' => '']],
    ]))->assertSessionHasNoErrors();
    $job = inCompany($this->company, fn () => ServiceJob::sole());

    $this->put(route('jobs.update', $job), jobFormPayload())->assertSessionHasNoErrors();

    expect(inCompany($this->company, fn () => JobPart::count()))->toBe(1);
});

test('Edit job cannot touch a part of another company', function () {
    $other = Company::factory()->create();
    $otherOwner = memberOf($other, UserRole::Owner);
    $otherBrand = Brand::factory()->create(['company_id' => $other->id]);
    $otherCustomer = Customer::factory()->for($other)->create();
    $otherProperty = Property::factory()->for($otherCustomer)->create();
    $this->actingAs($otherOwner)->post(route('jobs.store'), [
        'brand_id' => $otherBrand->id, 'job_type' => 'repair', 'customer_id' => $otherCustomer->id,
        'property_id' => $otherProperty->id, 'appliance_ids' => [],
        'parts' => [['name' => 'Their part', 'part_number' => '', 'supplier' => '']],
    ])->assertSessionHasNoErrors();
    $theirs = inCompany($other, fn () => JobPart::sole());

    $this->actingAs($this->owner)->post(route('jobs.store'), jobFormPayload())->assertSessionHasNoErrors();
    $job = inCompany($this->company, fn () => ServiceJob::sole());

    $this->put(route('jobs.update', $job), jobFormPayload([
        'parts' => [['id' => $theirs->id, 'name' => 'Hijacked', 'part_number' => '', 'supplier' => '']],
    ]))->assertSessionHasNoErrors();

    expect(inCompany($other, fn () => JobPart::sole()->name))->toBe('Their part')
        ->and(inCompany($this->company, fn () => JobPart::sole()))->name->toBe('Hijacked')->service_job_id->toBe($job->id);
});
