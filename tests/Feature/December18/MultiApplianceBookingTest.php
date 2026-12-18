<?php

use App\Enums\ApplianceCategory;
use App\Models\Appliance;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Services\AI\QuickBookingParser;
use App\Support\Jobs\JobAppliances;
use App\Support\Jobs\JobPresenter;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fakes\FakeAiTransport;

/**
 * December 18 task: several appliances in one booking, each with its own problem.
 */
beforeEach(function () {
    $this->company = Company::factory()->create(['country' => 'CA', 'timezone' => 'America/Vancouver']);
    $this->owner = memberOf($this->company);
    $this->brand = Brand::factory()->for($this->company)->create();
    $this->actingAs($this->owner);
});

function threeApplianceBooking(array $overrides = []): array
{
    // A list in the overrides replaces the whole list.
    return array_replace(array_replace_recursive([
        'quick_booking' => true,
        'brand_id' => test()->brand->id,
        'new_customer_mode' => true,
        'new_customer' => ['first_name' => 'Ann Lee', 'phone' => '+16045550111', 'property' => ['line1' => '1 Oak St', 'city' => 'Burnaby', 'country' => 'CA']],
        'notes' => 'Park in the back lane',
        'appliances' => [
            ['type' => 'dishwasher', 'manufacturer' => 'Bosch', 'model_number' => 'SHX878', 'problem' => 'Loose'],
            ['type' => 'dryer', 'problem' => ''],
            ['type' => 'garburator', 'problem' => 'Check'],
        ],
    ], $overrides), array_intersect_key($overrides, ['appliances' => true]));
}

test('a booking with three appliances keeps each appliance with its own problem, in the order picked', function () {
    $this->post(route('jobs.store'), threeApplianceBooking())->assertSessionHasNoErrors();

    $job = inCompany($this->company, fn () => ServiceJob::with('appliances')->sole());
    expect($job->appliances->map(fn (Appliance $a) => $a->type->value)->all())->toBe(['dishwasher', 'dryer', 'garburator'])
        ->and($job->appliances->map(fn (Appliance $a) => $a->pivot->problem)->all())->toBe(['Loose', null, 'Check'])
        ->and($job->appliances[0]->manufacturer)->toBe('Bosch')
        ->and($job->description)->toBe('Dishwasher: loose. Dryer. Garburator: check.')
        ->and($job->notes)->toBe('Park in the back lane')
        // Statistics: by the first appliance, as before.
        ->and($job->appliance_category)->toBe(ApplianceCategory::fromApplianceType($job->appliances[0]->type))
        ->and($job->appliance_brand)->toBe('Bosch')
        ->and(JobPresenter::cardProblem($job))->toBe('Loose');
});

test('two of the same appliance are two records; the Other appliance keeps its name', function () {
    $this->post(route('jobs.store'), threeApplianceBooking(['appliances' => [
        ['type' => 'washer', 'problem' => 'Leaks'],
        ['type' => 'washer', 'problem' => 'Noisy'],
        ['type' => 'other', 'name' => 'Ice maker', 'problem' => 'No ice'],
    ]]))->assertSessionHasNoErrors();

    $job = inCompany($this->company, fn () => ServiceJob::with('appliances')->sole());
    expect($job->appliances)->toHaveCount(3)
        ->and($job->appliances[2]->name)->toBe('Ice maker')
        ->and($job->description)->toBe('Washer: leaks. Washer: noisy. Ice maker: no ice.');
});

test('the job page shows one row per appliance and a row is edited on its own', function () {
    $this->post(route('jobs.store'), threeApplianceBooking())->assertSessionHasNoErrors();
    $job = inCompany($this->company, fn () => ServiceJob::with('appliances')->sole());
    $dryer = $job->appliances[1];

    $this->get(route('jobs.show', $job))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('job.appliances.0.problem', 'Loose')
        ->where('job.appliances.2.type_label', 'Garburator'));

    $this->put(route('jobs.appliances.update', [$job, $dryer]), ['problem' => 'Not heating'])->assertSessionHasNoErrors();
    expect($job->fresh()->description)->toBe('Dishwasher: loose. Dryer: not heating. Garburator: check.');
});

test('editing the job rewrites its appliances and keeps the ones it still has', function () {
    $this->post(route('jobs.store'), threeApplianceBooking())->assertSessionHasNoErrors();
    $job = inCompany($this->company, fn () => ServiceJob::with('appliances')->sole());
    $dishwasher = $job->appliances[0]->id;

    $this->get(route('jobs.edit', $job))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('job.appliances', 3)->where('job.appliances.0.appliance_id', $dishwasher));

    $this->put(route('jobs.update', $job), [
        'brand_id' => $this->brand->id, 'job_type' => 'repair', 'visit_type' => 'new_diagnosis',
        'customer_id' => $job->customer_id, 'property_id' => $job->property_id,
        'appliances' => [['appliance_id' => $dishwasher, 'type' => 'dishwasher', 'problem' => 'Fixed door']],
    ])->assertSessionHasNoErrors();

    $job->refresh()->load('appliances');
    expect($job->appliances->pluck('id')->all())->toBe([$dishwasher])
        ->and($job->appliances[0]->manufacturer)->toBe('Bosch')
        ->and($job->description)->toBe('Dishwasher: fixed door.')
        // The others stay at the address.
        ->and(inCompany($this->company, fn () => Appliance::count()))->toBe(3);
});

test('an appliance of another company cannot be linked to a booking', function () {
    $foreign = Company::factory()->create();
    $theirs = inCompany($foreign, fn () => Appliance::factory()->for(Property::factory()->for(Customer::factory()->for($foreign)))->create(['type' => 'dryer', 'model_number' => 'SECRET1']));

    $this->post(route('jobs.store'), threeApplianceBooking(['appliances' => [['appliance_id' => $theirs->id, 'type' => 'dryer', 'problem' => 'x']]]))
        ->assertSessionHasNoErrors();

    $job = inCompany($this->company, fn () => ServiceJob::with('appliances')->sole());
    expect($job->appliances)->toHaveCount(1)
        ->and($job->appliances[0]->id)->not->toBe($theirs->id)
        ->and($job->appliances[0]->model_number)->toBeNull()
        ->and(DB::table('job_appliance')->where('appliance_id', $theirs->id)->count())->toBe(0);
});

test('quick booking reads every appliance with its own problem and keeps them out of the notes', function () {
    config(['ai.models.booking' => 'claude-haiku-5-5', 'ai.daily_limit' => 50]);
    $fake = FakeAiTransport::install(['first_name' => '', 'last_name' => '', 'phone' => '', 'email' => '',
        'address' => ['line1' => '', 'city' => '', 'region' => '', 'postal_code' => ''], 'unit' => '', 'buzzer' => '',
        'appliance_type' => 'dishwasher', 'brand' => '', 'model' => '', 'serial_number' => '', 'problem' => 'Loose',
        'appliances' => [
            ['type' => 'dishwasher', 'brand' => '', 'model' => '', 'serial_number' => '', 'problem' => 'Loose'],
            ['type' => 'dryer', 'brand' => '', 'model' => '', 'serial_number' => '', 'problem' => ''],
            ['type' => 'garburator', 'brand' => '', 'model' => '', 'serial_number' => '', 'problem' => 'Check'],
        ],
        'date' => '', 'arrival_now' => false, 'arrival_start' => '', 'arrival_end' => '', 'notes' => '',
        'tenant_name' => '', 'tenant_phone' => '', 'tenant_email' => '', 'parts' => [], 'need_parts' => false, 'uncertain_fields' => []]);

    $fields = $this->postJson(route('jobs.quick-booking.parse'), ['text' => 'Dishwasher loose, also check dryer and garburator'])
        ->assertOk()->json('fields');

    expect($fields['appliances'])->toHaveCount(3)
        ->and(array_column($fields['appliances'], 'type'))->toBe(['dishwasher', 'dryer', 'garburator'])
        ->and(array_column($fields['appliances'], 'problem'))->toBe(['Loose', 'Check', 'Check'])
        ->and($fields['notes'])->toBeNull();

    // The prompt asks for the list and keeps appliances out of the notes; the schema has the list.
    $request = $fake->requests[0];
    expect(json_encode($request))->toContain('Appliances,')->toContain('garburator')
        ->and($request['output_config']['format']['schema']['properties'] ?? $request['schema']['properties'] ?? null)->not->toBeNull();
});

test('an older answer with one appliance becomes a list of one', function () {
    expect(QuickBookingParser::appliances(['appliance_type' => 'oven', 'brand' => 'LG', 'model' => 'yg 502 s', 'problem' => '']))
        ->toBe([['type' => 'oven', 'brand' => 'LG', 'model' => 'YG502S', 'serial_number' => null, 'problem' => 'Check']])
        ->and(QuickBookingParser::appliances(['appliance_type' => 'unknown']))->toBe([]);
});

test('edit by voice adds an appliance and keeps the ones already on the job', function () {
    $this->post(route('jobs.store'), threeApplianceBooking(['appliances' => [['type' => 'dishwasher', 'manufacturer' => 'Bosch', 'problem' => 'Loose']]]))
        ->assertSessionHasNoErrors();
    $job = inCompany($this->company, fn () => ServiceJob::with('appliances')->sole());
    $dishwasher = $job->appliances[0]->id;

    config(['ai.models.booking' => 'claude-haiku-5-5', 'ai.daily_limit' => 50]);
    FakeAiTransport::install(['changed_fields' => ['appliances'], 'date' => '', 'arrival_start' => '', 'arrival_end' => '',
        'arrival_now' => false, 'technician' => '', 'first_name' => '', 'last_name' => '', 'phone' => '', 'email' => '',
        'address' => '', 'problem' => '', 'notes' => '', 'need_parts' => false, 'part_name' => '', 'part_number' => '',
        'appliances' => [
            ['type' => 'dishwasher', 'brand' => '', 'model' => '', 'serial_number' => '', 'problem' => 'Loose'],
            ['type' => 'garburator', 'brand' => '', 'model' => '', 'serial_number' => '', 'problem' => ''],
        ]]);
    $changes = $this->postJson(route('jobs.quick-edit', $job), ['text' => 'also check the garburator', 'current' => ['appliances' => '[]']])
        ->assertOk()->json('changes');
    expect($changes['appliances'])->toHaveCount(2)->and($changes['appliances'][1]['problem'])->toBe('Check');

    $this->put(route('jobs.details', $job), ['appliances' => array_map(fn ($a) => [
        'type' => $a['type'], 'manufacturer' => $a['brand'], 'model_number' => $a['model'], 'problem' => $a['problem'],
    ], $changes['appliances'])])->assertSessionHasNoErrors();

    $job->refresh()->load('appliances');
    expect($job->appliances->pluck('id')->first())->toBe($dishwasher)
        ->and($job->appliances[0]->manufacturer)->toBe('Bosch')
        ->and($job->appliances->map(fn ($a) => $a->type->value)->all())->toBe(['dishwasher', 'garburator'])
        ->and($job->description)->toBe('Dishwasher: loose. Garburator: check.');
});

test('my jobs cards list every appliance with the first one\'s problem; old jobs show as before', function () {
    $this->post(route('jobs.store'), threeApplianceBooking(['add_visit' => true, 'visit' => [
        'date' => now('America/Vancouver')->toDateString(), 'start_time' => '09:00', 'end_time' => '11:00', 'assignee_ids' => [$this->owner->id],
    ]]))->assertSessionHasNoErrors();
    $job = inCompany($this->company, fn () => ServiceJob::with('appliances')->sole());
    $row = inCompany($this->company, fn () => JobPresenter::row($job->fresh(['appliances', 'customer', 'property', 'visits', 'assignees'])));
    expect($row['appliance_types']->all())->toBe(['Dishwasher', 'Dryer', 'Garburator'])->and($row['problem'])->toBe('Loose');

    $old = inCompany($this->company, fn () => ServiceJob::factory()->for($job->property)->create(['brand_id' => $this->brand->id, 'description' => 'Washer not draining']));
    expect(inCompany($this->company, fn () => JobPresenter::cardProblem($old->fresh('appliances'))))->toBe('Washer not draining')
        ->and(JobAppliances::description([]))->toBeNull();
});
