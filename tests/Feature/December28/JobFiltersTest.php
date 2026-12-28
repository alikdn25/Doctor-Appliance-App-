<?php

use App\Enums\UserRole;
use App\Models\Appliance;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * "Filters" of every job search (December 28 task): each one, several at once, with the text and without it, and only
 * over the jobs the person may open.
 */

beforeEach(function () {
    $this->travelTo('2026-12-10 20:00:00');
    $this->company = Company::factory()->create(['timezone' => 'America/Vancouver', 'works_alone' => false]);
    $this->owner = memberOf($this->company, UserRole::Owner, ['name' => 'Olga']);
    $this->anton = memberOf($this->company, UserRole::Technician, ['name' => 'Anton']);
    $this->sam = memberOf($this->company, UserRole::Technician, ['name' => 'Sam']);
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id]);

    $this->blomberg = filterJob('Shez', 'Surrey', 'dryer', 'Blomberg', $this->anton, '2026-12-01 18:00:00');
    $this->lg = filterJob('Mia', 'Surrey', 'washer', 'LG', $this->sam, '2026-12-05 18:00:00', 'paid');
    $this->bosch = filterJob('Omar', 'Burnaby', 'dishwasher', 'Bosch', $this->anton, '2026-12-20 18:00:00');

    // Another company's job is never found or listed.
    $other = Company::factory()->create();
    inCompany($other, function () use ($other) {
        $home = Property::factory()->for(Customer::factory()->for($other)->create(['first_name' => 'Zed']))->create(['city' => 'Toronto']);
        ServiceJob::factory()->for($home)->withAppliances([Appliance::factory()->for($home)->create(['type' => 'oven', 'manufacturer' => 'Blomberg'])])->create(['brand_id' => Brand::factory()->create(['company_id' => $other->id])->id]);
    });
    $this->actingAs($this->owner);
});

function filterJob(string $name, string $city, string $type, string $brand, ?User $person, ?string $at, string $status = 'scheduled'): ServiceJob
{
    $home = Property::factory()->for(Customer::factory()->for(test()->company)->create(['first_name' => $name, 'last_name' => null]))->create(['city' => $city, 'line1' => "1 {$name} Rd"]);
    $job = ServiceJob::factory()->for($home)->withAppliances([Appliance::factory()->for($home)->create(['type' => $type, 'manufacturer' => $brand])]);
    if ($person !== null) {
        $job = $job->withVisit($person, ['scheduled_start' => $at, 'scheduled_end' => str_replace('18:00', '20:00', $at)]);
    }

    return $job->create(['brand_id' => test()->brand->id, 'status' => $status]);
}

/** Numbers found, in order, on Jobs, My Jobs and the calendar alike. */
function found(array $query): array
{
    $lists = [];
    foreach ([['jobs.index', 'jobs'], ['jobs.mine', 'searchResults'], ['calendar', 'searchResults']] as [$route, $prop]) {
        test()->get(route($route, $query))->assertOk()->assertInertia(function (Assert $page) use ($prop, &$lists) {
            $props = $page->toArray()['props'];
            expect($props[$prop]['total'])->toBe(count($props[$prop]['data']));
            $lists[] = array_column($props[$prop]['data'], 'id');
        });
    }
    expect($lists[1])->toBe($lists[0])->and($lists[2])->toBe($lists[0]);

    return $lists[0];
}

test('each filter alone, without any text', function (array $query, array $names) {
    $ids = array_map(fn (string $name) => $this->{$name}->id, $names);
    expect(found($query))->toEqualCanonicalizing($ids);
})->with([
    'open' => [['f_status' => 'open'], ['blomberg', 'bosch']],
    'closed' => [['f_status' => 'closed'], ['lg']],
    'city, any letter case' => [['f_city' => 'surrey'], ['blomberg', 'lg']],
    'brand' => [['f_brand' => 'Bosch'], ['bosch']],
    'appliance type' => [['f_appliance' => 'washer'], ['lg']],
    'period' => [['f_from' => '2026-12-02', 'f_to' => '2026-12-20'], ['lg', 'bosch']],
    'from only' => [['f_from' => '2026-12-20'], ['bosch']],
    'to only' => [['f_to' => '2026-12-01'], ['blomberg']],
]);

test('by technician', function () {
    expect(found(['f_technician' => $this->anton->id]))->toEqualCanonicalizing([$this->blomberg->id, $this->bosch->id]);
});

test('several filters work together, with the text too', function () {
    expect(found(['f_city' => 'Surrey', 'f_status' => 'open']))->toBe([$this->blomberg->id])
        ->and(found(['f_city' => 'Surrey', 'f_status' => 'open', 'f_technician' => $this->sam->id]))->toBe([])
        ->and(found(['f_city' => 'Surrey', 'search' => 'Mia']))->toBe([$this->lg->id])
        ->and(found(['f_city' => 'Burnaby', 'search' => 'Mia']))->toBe([])
        // Without filters the text looks through every job, as before.
        ->and(found(['search' => 'Mia']))->toBe([$this->lg->id]);
});

test('a misspelt brand is found, exact matches first', function () {
    expect(found(['search' => 'Bloomberg']))->toBe([$this->blomberg->id])
        ->and(found(['f_brand' => 'Bloomberg']))->toBe([$this->blomberg->id]);

    // Closed long ago, but spelled as typed: above the open Blomberg.
    $exact = filterJob('Kim', 'Delta', 'dryer', 'Bloomberg', $this->sam, '2026-01-05 18:00:00', 'paid');
    expect(found(['search' => 'Bloomberg']))->toBe([$exact->id, $this->blomberg->id])
        ->and(found(['f_brand' => 'Blomberg']))->toBe([$this->blomberg->id, $exact->id]);
});

test('a technician finds and is offered only their jobs, and has no Technician filter', function () {
    $this->actingAs($this->anton);
    $ids = fn (array $query) => $this->get(route('jobs.mine', $query))->assertOk()->viewData('page')['props'];

    expect(array_column($ids(['f_city' => 'Surrey'])['searchResults']['data'], 'id'))->toBe([$this->blomberg->id])
        // Sent by hand it changes nothing.
        ->and($ids(['f_technician' => $this->sam->id])['searchResults'] ?? null)->toBeNull()
        ->and($ids([])['jobFilters']['by_technician'])->toBeFalse();
    $this->getJson(route('jobs.filter-options'))->assertOk()
        ->assertJsonPath('city.*.value', ['Burnaby', 'Surrey'])->assertJsonPath('city.1.count', 1)
        ->assertJsonPath('brand.*.value', ['Blomberg', 'Bosch'])
        ->assertJsonPath('appliance.*.value', ['dishwasher', 'dryer'])
        ->assertJsonPath('technician', []);
});

test('the lists come from the company\'s jobs only, and the chips name what is on', function () {
    $this->getJson(route('jobs.filter-options'))->assertOk()
        ->assertJsonPath('city.*.value', ['Burnaby', 'Surrey'])
        ->assertJsonPath('brand.*.value', ['Blomberg', 'Bosch', 'LG'])
        ->assertJsonPath('technician.*.label', ['Anton', 'Sam']);

    $this->get(route('jobs.index', ['f_status' => 'open', 'f_technician' => $this->anton->id, 'f_from' => 'nonsense', 'f_city' => 'Surrey']))->assertInertia(fn (Assert $page) => $page
        ->where('jobFilters.chips', fn ($chips) => collect($chips)->pluck('label')->all() === ['Open', 'Surrey', 'Anton'])
        ->where('jobFilters.values.from', ''));
});

test('without filters and text the screens are as before', function () {
    $this->get(route('jobs.mine'))->assertInertia(fn (Assert $page) => $page->missing('searchResults')->where('jobFilters.chips', []));
    $this->get(route('calendar'))->assertInertia(fn (Assert $page) => $page->where('searchResults', null));
});

test('jobs without a visit are found by their day or the day they were created', function () {
    $planned = filterJob('Ana', 'Delta', 'oven', 'Miele', null, null);
    $planned->forceFill(['planned_date' => '2026-11-15'])->save();
    $created = filterJob('Bo', 'Delta', 'oven', 'Miele', null, null);

    expect(found(['f_from' => '2026-11-15', 'f_to' => '2026-11-15']))->toBe([$planned->id])
        ->and(found(['f_from' => '2026-12-10', 'f_to' => '2026-12-10']))->toBe([$created->id]);
});
