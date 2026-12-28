<?php

use App\Enums\UserRole;
use App\Enums\VisitStatus;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JobVisit;
use App\Models\Message;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\SmsAccount;
use App\Notifications\AppAlert;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * December 23 task, section 4: several people on one job.
 */
beforeEach(function () {
    $this->travelTo('2026-12-23 18:00:00'); // Wednesday, 10:00 in Vancouver.
    $this->company = Company::factory()->create(['country' => 'CA', 'currency' => 'CAD', 'timezone' => 'America/Vancouver', 'works_alone' => false]);
    $this->owner = memberOf($this->company, UserRole::Owner, ['name' => 'Olga Owner']);
    $this->alex = memberOf($this->company, UserRole::Technician, ['name' => 'Alex Tech']);
    $this->sam = memberOf($this->company, UserRole::Technician, ['name' => 'Sam Tech']);
    $this->brand = Brand::factory()->for($this->company)->create();
    $customer = Customer::factory()->for($this->company)->withPhone('604-555-0142')->create(['first_name' => 'Maria', 'last_name' => 'Garcia']);
    $this->job = ServiceJob::factory()->for(Property::factory()->for($customer))->create(['brand_id' => $this->brand->id]);
    $this->visit = JobVisit::factory()->for($this->job, 'job')->assignedTo($this->alex)->create([
        'scheduled_start' => '2026-12-23 20:00:00', 'scheduled_end' => '2026-12-23 22:00:00',
    ]);
    $this->actingAs($this->owner);
});

function crew(): array
{
    return inCompany(test()->company, fn () => test()->visit->fresh()->assignees->pluck('id')->sort()->values()->all());
}

function together(): void
{
    test()->put(route('jobs.technician', test()->job), ['user_ids' => [test()->alex->id, test()->sam->id]])->assertSessionHasNoErrors();
}

test('several people are ticked and each of them sees the same job everywhere', function () {
    together();
    expect(crew())->toBe([$this->alex->id, $this->sam->id]);

    foreach ([$this->alex, $this->sam] as $person) {
        $this->actingAs($person);
        $this->get(route('jobs.show', $this->job))->assertInertia(fn (Assert $page) => $page->has('job.visits.0.assignees', 2));
        $this->get(route('jobs.mine'))->assertOk()->assertSee('Maria Garcia');
        $this->get(route('today'))->assertOk()->assertSee('Maria Garcia');
        foreach (['day', 'week', 'map'] as $view) {
            $this->get(route('calendar', ['view' => $view]))->assertInertia(fn (Assert $page) => $page->has('visits', 1)->where('visits.0.id', $this->visit->id));
        }
        $this->get(route('map'))->assertOk()->assertSee('Maria Garcia');
    }

    expect(inCompany($this->company, fn () => JobVisit::query()->count()))->toBe(1);
});

test('the status one of them sets is the other\'s status', function () {
    together();
    $this->actingAs($this->alex)->post(route('visits.start', $this->visit))->assertSessionHasNoErrors();

    $this->actingAs($this->sam)->get(route('jobs.show', $this->job))
        ->assertInertia(fn (Assert $page) => $page->where('job.status', 'in_progress'));
});

test('New job and Edit job take several people', function () {
    $this->post(route('jobs.store'), [
        'quick_booking' => true, 'brand_id' => $this->brand->id, 'job_type' => 'repair',
        'customer_id' => $this->job->customer_id, 'property_id' => $this->job->property_id,
        'add_visit' => true, 'visit' => ['date' => '2026-12-28', 'start_time' => '09:00', 'end_time' => '11:00', 'assignee_ids' => [$this->alex->id, $this->sam->id]],
    ])->assertSessionHasNoErrors();
    $visit = inCompany($this->company, fn () => JobVisit::query()->with('assignees')->latest('id')->first());
    expect($visit->assignees)->toHaveCount(2);
});

test('Hand to technician: "Hand over" gives the job away, "Go together" adds the person', function () {
    $this->post(route('jobs.handoff.store', $this->job), ['to' => 'user:'.$this->sam->id, 'mode' => 'together', 'text_technician' => false, 'text_customer' => false])->assertSessionHasNoErrors();
    expect(crew())->toBe([$this->alex->id, $this->sam->id]);

    $this->post(route('jobs.handoff.store', $this->job), ['to' => 'user:'.$this->sam->id, 'mode' => 'hand_over', 'text_technician' => false, 'text_customer' => false])->assertSessionHasNoErrors();
    expect(crew())->toBe([$this->sam->id]);
});

test('Transfer changes only the chosen person', function () {
    together();
    $this->post(route('visits.transfer'), ['visit_ids' => [$this->visit->id], 'from_user_id' => $this->alex->id, 'to_user_id' => $this->owner->id])->assertSessionHasNoErrors();

    expect(crew())->toBe(collect([$this->owner->id, $this->sam->id])->sort()->values()->all());
});

test('each of them gets a push when put on the job, when it moves and when it is cancelled', function () {
    $sent = function (string $kind): array {
        return collect([$this->alex, $this->sam])->mapWithKeys(fn ($p) => [$p->name => Notification::sent($p, AppAlert::class, fn (AppAlert $a) => $a->kind === $kind)->count()])->all();
    };

    Notification::fake();
    $this->put(route('jobs.technician', $this->job), ['user_ids' => []])->assertSessionHasNoErrors();
    Notification::fake();
    together();
    expect($sent('job_assigned'))->toBe(['Alex Tech' => 1, 'Sam Tech' => 1]);

    Notification::fake();
    $this->put(route('visits.move', $this->visit), ['date' => '2026-12-24', 'start_time' => '09:00'])->assertSessionHasNoErrors();
    expect($sent('job_moved'))->toBe(['Alex Tech' => 1, 'Sam Tech' => 1]);

    Notification::fake();
    $this->put(route('jobs.status', $this->job), ['status' => 'cancelled', 'reason' => 'Customer changed their mind'])->assertSessionHasNoErrors();
    expect($sent('job_cancelled'))->toBe(['Alex Tech' => 1, 'Sam Tech' => 1]);
    Notification::assertNotSentTo($this->owner, AppAlert::class);
});

test('"On my way" texts the customer once', function () {
    config(['services.twilio' => ['account_sid' => 'ACmaster', 'auth_token' => 'x', 'base_url' => 'https://api.twilio.com', 'messaging_url' => 'https://messaging.twilio.com']]);
    Http::fake(['https://api.twilio.com/*' => Http::response(['sid' => 'SM1', 'status' => 'queued'], 201)]);
    $this->company->update(['sms_mode' => 'automatic']);
    inCompany($this->company, fn () => SmsAccount::create(['provider' => 'twilio', 'account_sid' => 'ACsub', 'auth_token' => 'sub', 'phone_number' => '+16045550100']));
    together();

    $this->actingAs($this->alex)->post(route('visits.on-my-way', $this->visit));
    $this->actingAs($this->sam)->post(route('visits.on-my-way', $this->visit));

    expect(inCompany($this->company, fn () => Message::query()->where('kind', 'on_my_way')->count()))->toBe(1);
});

test('the company\'s statistics count the job and its amount once', function () {
    together();
    inCompany($this->company, fn () => Invoice::factory()->create(['service_job_id' => $this->job->id, 'currency' => 'CAD', 'issued_on' => '2026-12-23', 'total' => 20000, 'tax_total' => 0]));

    $this->get(route('statistics.index', ['from' => '2026-12-01', 'to' => '2026-12-31']))->assertInertia(fn (Assert $page) => $page
        ->where('reports.business.totals.0.invoices', 1)
        ->where('reports.business.totals.0.revenue', 20000)
        ->where('reports.business.byTechnician', fn ($rows) => collect($rows)->sum('revenue') <= 20000 && collect($rows)->sum('invoices') <= 1));
});

test('payouts show the job to each of them with a share of their own', function () {
    together();
    inCompany($this->company, fn () => Invoice::factory()->create(['service_job_id' => $this->job->id, 'currency' => 'CAD', 'status' => 'paid'])
        ->forceFill(['subtotal' => 20000, 'tax_total' => 0, 'total' => 20000, 'amount_paid' => 20000, 'balance' => 0, 'paid_at' => now()])->save());

    foreach ([[$this->alex, 30, 6000], [$this->sam, 10, 2000]] as [$person, $percent, $share]) {
        $membership = $person->membershipFor($this->company);
        $this->put(route('team.payouts.share', [$membership, $this->job]), ['share_type' => 'percent', 'share_value' => $percent])->assertSessionHasNoErrors();
        $this->get(route('technicians.show', $membership))->assertInertia(fn (Assert $page) => $page->has('jobs', 1)->has('payables', 1)->where('payables.0.due', $share));
    }
});

test('people of another company cannot be put on a job', function () {
    $stranger = memberOf(Company::factory()->create(), UserRole::Technician);
    $this->put(route('jobs.technician', $this->job), ['user_ids' => [$this->alex->id, $stranger->id]]);

    expect(crew())->toBe([$this->alex->id]);
});

test('the migration turns "works alone" off for companies with more than one active person', function () {
    $solo = Company::factory()->create(['works_alone' => true]);
    memberOf($solo);
    DB::table('company_user')->insert(['company_id' => $solo->id, 'user_id' => $this->sam->id, 'role' => 'technician', 'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('companies')->where('id', $this->company->id)->update(['works_alone' => true]);

    $migration = require database_path('migrations/2026_12_23_000100_add_job_payer_and_fix_works_alone.php');
    $migration->down();
    $migration->up();

    expect($this->company->fresh()->works_alone)->toBeFalse()->and($solo->fresh()->works_alone)->toBeTrue();
});

test('the calendar puts me first, then the others by name, and a job done together is one visit for both', function () {
    together();
    $this->get(route('calendar'))->assertInertia(fn (Assert $page) => $page
        ->where('view', 'week')
        ->where('lanes', fn ($lanes) => collect($lanes)->pluck('name')->all() === ['Olga Owner', 'Alex Tech', 'Sam Tech', null] && $lanes[0]['me'])
        ->has('visits', 1)
        ->where('visits.0.assignee_ids', fn ($ids) => collect($ids)->sort()->values()->all() === [$this->alex->id, $this->sam->id])
        ->where('visits.0.job.contacts.0.phone', '+16045550142'));
    expect($this->visit->fresh()->status)->toBe(VisitStatus::Scheduled);
});
