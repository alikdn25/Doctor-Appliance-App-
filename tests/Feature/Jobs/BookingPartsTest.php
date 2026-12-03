<?php

use App\Enums\UserRole;
use App\Models\Brand;
use App\Models\Company;
use App\Models\JobPart;
use App\Models\ServiceJob;
use App\Models\Supplier;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fakes\FakeAiTransport;

/**
 * December 3 task, section 10: "+ Add part" in the booking form; Quick booking and the assistant fill it.
 */
beforeEach(function () {
    $this->company = Company::factory()->create(['country' => 'CA', 'timezone' => 'America/Vancouver']);
    $this->owner = memberOf($this->company, UserRole::Owner);
    Brand::factory()->create(['company_id' => $this->company->id]);
    $this->actingAs($this->owner);
});

test('parts typed in the booking form are saved on the job and listed under Parts to order', function () {
    $supplier = inCompany($this->company, fn () => Supplier::create(['name' => 'Reliable Parts']));

    $this->post(route('jobs.store'), [
        'quick_booking' => true,
        'new_customer_mode' => true,
        'new_customer' => ['first_name' => 'Anna', 'phone' => '604 555 0102', 'property' => ['line1' => '1 Main St', 'city' => 'Surrey']],
        'parts' => [
            ['name' => 'Drain pump', 'part_number' => 'W10276397', 'supplier' => 'reliable parts'],
            ['name' => 'Door gasket', 'part_number' => '', 'supplier' => 'Marcone'],
            ['name' => '', 'part_number' => '', 'supplier' => ''],
        ],
    ])->assertSessionHasNoErrors();

    $job = inCompany($this->company, fn () => ServiceJob::sole());
    $parts = inCompany($this->company, fn () => JobPart::query()->orderBy('id')->get());
    expect($parts)->toHaveCount(2)
        ->and($parts[0])->service_job_id->toBe($job->id)->name->toBe('Drain pump')->part_number->toBe('W10276397')
        ->supplier_id->toBe($supplier->id)->status->toBe(JobPart::TO_ORDER)
        ->and($parts[1])->supplier_id->toBeNull()->supplier_name->toBe('Marcone');

    $this->get(route('parts.index'))->assertInertia(fn (Assert $page) => $page
        ->where('parts', fn ($rows) => collect($rows)->pluck('supplier')->contains('Marcone')));
});

test('Quick booking reads the named parts into the form', function () {
    config(['ai.models.booking' => 'claude-haiku-5-5', 'ai.daily_limit' => 50]);
    FakeAiTransport::install([
        'first_name' => 'Anna', 'last_name' => '', 'phone' => '', 'email' => '', 'address' => ['line1' => '', 'city' => '', 'region' => '', 'postal_code' => ''],
        'unit' => '', 'buzzer' => '', 'appliance_type' => 'washer', 'brand' => '', 'model' => '', 'serial_number' => '',
        'problem' => 'Washer not draining', 'date' => '', 'arrival_now' => false, 'arrival_start' => '', 'arrival_end' => '',
        'notes' => '', 'parts' => [['name' => 'Drain pump', 'part_number' => 'w10 276397', 'supplier' => 'Reliable Parts']],
        'uncertain_fields' => [],
    ]);

    $this->postJson(route('jobs.quick-booking.parse'), ['text' => 'Anna, washer not draining, need drain pump W10276397 from Reliable Parts'])
        ->assertOk()
        ->assertJsonPath('fields.parts.0.name', 'Drain pump')
        ->assertJsonPath('fields.parts.0.part_number', 'W10276397')
        ->assertJsonPath('fields.parts.0.supplier', 'Reliable Parts');
});
