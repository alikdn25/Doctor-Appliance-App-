<?php

use App\Enums\UserRole;
use App\Models\Brand;
use App\Models\Company;
use App\Models\JobVisit;
use App\Models\ServiceJob;
use Carbon\CarbonImmutable;

/**
 * December 3 task, section 13: the booking time is an hour and minutes; the window ends two hours after the start
 * unless another end is chosen. The same in a new visit.
 */
beforeEach(function () {
    // A company whose first arrival window is three hours long: the default is still two hours.
    $this->company = Company::factory()->create(['country' => 'CA', 'timezone' => 'America/Vancouver']);
    $this->company->update(['arrival_windows' => [['start' => '08:00', 'end' => '11:00']]]);
    $this->owner = memberOf($this->company, UserRole::Owner);
    Brand::factory()->create(['company_id' => $this->company->id]);
    $this->actingAs($this->owner);
});

function windowOf(JobVisit $visit): array
{
    $tz = 'America/Vancouver';

    return [
        CarbonImmutable::parse($visit->scheduled_start)->setTimezone($tz)->format('H:i'),
        CarbonImmutable::parse($visit->scheduled_end)->setTimezone($tz)->format('H:i'),
    ];
}

test('a booking with a start time and no end ends two hours later', function () {
    $this->post(route('jobs.store'), [
        'quick_booking' => true,
        'new_customer_mode' => true,
        'new_customer' => ['first_name' => 'Anna', 'phone' => '604 555 0102'],
        'add_visit' => true,
        'visit' => ['date' => '2030-01-15', 'start_time' => '13:15', 'end_time' => null],
    ])->assertSessionHasNoErrors();

    $visit = inCompany($this->company, fn () => JobVisit::sole());
    expect(windowOf($visit))->toBe(['13:15', '15:15']);
});

test('a chosen end is kept, and a new visit without an end ends two hours after its start', function () {
    $this->post(route('jobs.store'), [
        'quick_booking' => true,
        'new_customer_mode' => true,
        'new_customer' => ['first_name' => 'Anna', 'phone' => '604 555 0102'],
        'add_visit' => true,
        'visit' => ['date' => '2030-01-15', 'start_time' => '09:00', 'end_time' => '09:45'],
    ])->assertSessionHasNoErrors();
    $job = inCompany($this->company, fn () => ServiceJob::sole());
    expect(windowOf(inCompany($this->company, fn () => JobVisit::sole())))->toBe(['09:00', '09:45']);

    $this->post(route('visits.store', $job), ['date' => '2030-01-20', 'start_time' => '21:30', 'end_time' => ''])->assertSessionHasNoErrors();
    $second = inCompany($this->company, fn () => JobVisit::query()->latest('id')->first());
    expect(windowOf($second))->toBe(['21:30', '23:30']);
});
