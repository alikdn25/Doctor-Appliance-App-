<?php

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Customer;
use App\Models\JobVisit;
use App\Models\Property;
use App\Models\ServiceJob;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * December 3 task, section 9: Unit and Buzzer are fields of their own, shown next to the address, and never passed to
 * Navigate, the day route, the map or trips.
 */
beforeEach(function () {
    $this->company = Company::factory()->create(['country' => 'CA', 'timezone' => 'America/Vancouver']);
    $this->owner = memberOf($this->company, UserRole::Owner);
    $customer = Customer::factory()->for($this->company)->create(['first_name' => 'Jane']);
    $this->property = Property::factory()->for($customer)->create([
        'line1' => '123 Main St', 'unit' => '204', 'gate_code' => '7788', 'city' => 'Surrey', 'region' => 'BC',
        'postal_code' => 'V3T 1A1', 'country' => 'CA',
    ]);
    $this->job = ServiceJob::factory()->for($this->property)->create(['status' => 'scheduled']);
    $this->actingAs($this->owner);
});

test('Navigate gets only the house number, street, city and region: no unit or buzzer', function () {
    inCompany($this->company, function () {
        expect($this->property->navAddress())->toBe('123 Main St, Surrey, BC')
            // In Canada the unit is written into the address ("204-123 Main St"): only the buzzer beside it.
            ->and($this->property->accessLine())->toBe('Buzzer 7788')
            ->and($this->property->fullAddress())->toBe('204-123 Main St, Surrey, BC V3T 1A1')
            ->and($this->property->streetAddress())->not->toContain('204');
    });

    $this->get(route('jobs.show', $this->job))->assertInertia(fn (Assert $page) => $page
        ->where('job.property.nav_address', '123 Main St, Surrey, BC')
        ->where('job.property.gate_code', '7788')
        ->where('job.property.unit', '204'));
});

test('My Jobs and Today show the address as "204-123 Main St" with the buzzer next to it, and map links without the unit', function () {
    $start = CarbonImmutable::now('America/Vancouver')->setTime(10, 0);
    inCompany($this->company, function () use ($start) {
        $visit = JobVisit::factory()->for($this->job, 'job')->create([
            'scheduled_start' => $start->utc(), 'scheduled_end' => $start->addHours(2)->utc(), 'status' => 'scheduled',
        ]);
        $visit->assignees()->attach($this->owner->id);
    });

    $this->get(route('jobs.mine'))->assertInertia(fn (Assert $page) => $page
        ->where('visits.0.job.access', 'Buzzer 7788')
        ->where('visits.0.job.nav_address', '123 Main St, Surrey, BC')
        ->where('visits.0.job.address', '204-123 Main St, Surrey, BC V3T 1A1'));

    $this->get(route('today'))->assertInertia(fn (Assert $page) => $page
        ->where('summary.jobs.0.access', 'Buzzer 7788')
        ->where('summary.jobs.0.nav_address', '123 Main St, Surrey, BC'));
});
