<?php

use App\Enums\UserRole;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerPhone;
use App\Models\JobVisit;
use App\Models\Property;
use App\Models\ServiceJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * December 5 task: jobs waiting for parts stay in every list; search finds every status by name, last name, part of a
 * word and the phone on its 10 digits; booking suggests saved customers; Completed is ordered by the closing time.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00', 'America/Vancouver'));
    $this->company = Company::factory()->create(['timezone' => 'America/Vancouver', 'country' => 'CA']);
    $this->owner = memberOf($this->company, UserRole::Owner);
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id]);
    $this->actingAs($this->owner);
});

function partsJob(string $status, array $customer = [], array $job = []): ServiceJob
{
    $owner = Customer::factory()->for(test()->company)->create(['first_name' => 'Ann', 'last_name' => 'Lee', ...$customer]);

    return ServiceJob::factory()->for(Property::factory()->for($owner))
        ->create(['brand_id' => test()->brand->id, 'status' => $status, ...$job]);
}

function addPhone(int $customerId, string $number): CustomerPhone
{
    return inCompany(test()->company, function () use ($customerId, $number) {
        $phone = new CustomerPhone(['number' => $number, 'label' => 'mobile', 'is_primary' => true]);
        $phone->customer_id = $customerId;
        $phone->save();

        return $phone;
    });
}

function visitToday(ServiceJob $job, string $time = '13:00', string $status = 'scheduled'): JobVisit
{
    $start = CarbonImmutable::parse("2026-12-05 {$time}", 'America/Vancouver')->utc();

    return JobVisit::factory()->assignedTo(test()->owner)->create([
        'service_job_id' => $job->id, 'scheduled_start' => $start, 'scheduled_end' => $start->addHours(2), 'status' => $status,
    ]);
}

test('jobs that need or wait for parts stay in Jobs (open), on their day and in the counters', function () {
    $need = partsJob('need_to_order_parts', ['first_name' => 'Nora']);
    $wait = partsJob('waiting_for_parts', ['first_name' => 'Walt']);
    visitToday($need, '09:00', 'completed');
    visitToday($wait, '15:00');

    $this->get(route('jobs.index', ['tab' => 'open']))->assertInertia(fn (Assert $page) => $page
        ->where('jobs.data', fn ($rows) => collect($rows)->pluck('id')->intersect([$need->id, $wait->id])->count() === 2)
        ->where('unfinishedJobs.counts.need_to_order_parts', 1)
        ->where('unfinishedJobs.counts.waiting_for_parts', 1)
        ->where('unfinishedJobs.total', 2));

    $this->get(route('jobs.mine'))->assertInertia(fn (Assert $page) => $page
        ->where('visits', fn ($visits) => collect($visits)->pluck('job.id')->sort()->values()->all() === collect([$need->id, $wait->id])->sort()->values()->all()));
});

test('two "Need to order parts" jobs, one timed and one "No time", are both on the day', function () {
    $timed = partsJob('need_to_order_parts');
    visitToday($timed);
    $noTime = partsJob('need_to_order_parts', ['first_name' => 'Ben'], ['planned_date' => '2026-12-05']);

    $this->get(route('jobs.mine'))->assertInertia(fn (Assert $page) => $page
        ->where('visits.0.job.status', 'need_to_order_parts')
        ->where('noTime', fn ($cards) => collect($cards)->pluck('id')->all() === [$noTime->id]));
});

test('search finds a job in every status by name, last name, part of a word and the last 4 digits', function () {
    $statuses = ['new', 'scheduled', 'in_progress', 'need_to_order_parts', 'waiting_for_parts', 'awaiting_payment', 'paid', 'completed', 'cancelled'];
    $ids = [];
    foreach ($statuses as $i => $status) {
        $job = partsJob($status, ['first_name' => 'Zelda', 'last_name' => 'Okonkwo']);
        addPhone($job->customer_id, '+1604555'.(2000 + $i));
        $ids[$status] = $job->id;
    }
    // One in the trash too.
    $trashed = partsJob('scheduled', ['first_name' => 'Zelda', 'last_name' => 'Okonkwo']);
    inCompany($this->company, fn () => $trashed->delete());

    foreach (['Zelda', 'okonkwo', 'konk', 'Zelda Okonkwo'] as $term) {
        $this->get(route('jobs.index', ['tab' => 'open', 'search' => $term]))->assertInertia(fn (Assert $page) => $page
            ->where('jobs.data', fn ($rows) => collect($rows)->pluck('id')->intersect([...array_values($ids), $trashed->id])->count() === count($ids) + 1));
    }

    foreach ($statuses as $i => $status) {
        $this->get(route('jobs.index', ['tab' => 'open', 'search' => (string) (2000 + $i)]))->assertInertia(fn (Assert $page) => $page
            ->where('jobs.data', fn ($rows) => collect($rows)->pluck('id')->contains($ids[$status])));
    }
});

test('the phone is compared on its 10 digits, stored with or without +1, typed in any format', function () {
    $plus = partsJob('need_to_order_parts', ['first_name' => 'Pat']);
    addPhone($plus->customer_id, '+16045551234');
    // An old number saved without the country code.
    $bare = partsJob('paid', ['first_name' => 'Bo']);
    $phone = addPhone($bare->customer_id, '+16045559876');
    DB::table('customer_phones')->where('id', $phone->id)->update(['number' => '6045559876', 'number_normalized' => '6045559876']);

    foreach (['5551234', '(604) 555-1234', '604-555-1234', '+1 604 555 1234', '1 (604) 555-1234', '16045551234'] as $term) {
        $this->get(route('jobs.index', ['tab' => 'open', 'search' => $term]))->assertInertia(fn (Assert $page) => $page
            ->where('jobs.data', fn ($rows) => collect($rows)->pluck('id')->contains($plus->id)));
    }
    foreach (['+1 (604) 555-9876', '16045559876', '9876'] as $term) {
        $this->get(route('jobs.index', ['tab' => 'open', 'search' => $term]))->assertInertia(fn (Assert $page) => $page
            ->where('jobs.data', fn ($rows) => collect($rows)->pluck('id')->contains($bare->id)));
    }
});

test('booking suggests saved customers by name and by phone in any format', function () {
    $job = partsJob('completed', ['first_name' => 'Quincy', 'last_name' => 'Adams']);
    addPhone($job->customer_id, '+16045551234');

    expect($this->getJson(route('jobs.lookup', ['search' => 'Quin']))->json('customers.0.id'))->toBe($job->customer_id);
    expect($this->getJson(route('jobs.lookup', ['search' => 'Adams']))->json('customers.0.id'))->toBe($job->customer_id);
    expect($this->getJson(route('jobs.lookup', ['search' => '16045551234', 'by' => 'phone']))->json('customers.0.id'))->toBe($job->customer_id);
    expect($this->getJson(route('jobs.lookup', ['search' => '(604) 555-1234', 'by' => 'phone']))->json('customers.0.phone'))->toBe('+16045551234');
});

test('Completed is ordered by the closing time, the last one closed first', function () {
    $closed = [];
    foreach ([['08:00', '2026-12-05 09:30'], ['10:00', '2026-12-04 18:00'], ['12:00', '2026-12-05 11:45']] as $i => [$visit, $closedAt]) {
        $job = partsJob('paid', ['first_name' => "C{$i}"], ['closed_at' => CarbonImmutable::parse($closedAt, 'America/Vancouver')->utc()]);
        $v = visitToday($job, $visit, 'completed');
        inCompany($this->company, fn () => $v->forceFill(['scheduled_start' => CarbonImmutable::parse('2026-12-0'.(3 + $i).' '.$visit, 'America/Vancouver')->utc()])->save());
        $closed[$i] = $job->id;
    }

    $this->get(route('jobs.mine', ['tab' => 'completed']))->assertInertia(fn (Assert $page) => $page
        ->where('visits', fn ($visits) => collect($visits)->pluck('job.id')->all() === [$closed[2], $closed[0], $closed[1]]));

    $this->get(route('jobs.index', ['tab' => 'all', 'status' => 'paid']))->assertInertia(fn (Assert $page) => $page
        ->where('jobs.data', fn ($rows) => collect($rows)->pluck('id')->all() === [$closed[2], $closed[0], $closed[1]]));
});
