<?php

use App\Enums\JobStatus;
use App\Enums\UserRole;
use App\Models\Appliance;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Message;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\SmsAccount;
use App\Models\User;
use App\Support\Tenancy\CurrentCompany;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fakes\FakeAiTransport;

/*
 * "Can book jobs" (December 29 task): off for everybody, set by Owner and Admin; a technician with it books for
 * themselves only, finds a customer by the whole phone number and sees earlier jobs without money.
 */

beforeEach(function () {
    config([
        'ai.models.booking' => 'claude-haiku-5-5', 'ai.daily_limit' => 50,
        'services.twilio' => ['account_sid' => 'ACmaster', 'auth_token' => 'x', 'base_url' => 'https://api.twilio.com', 'messaging_url' => 'https://messaging.twilio.com'],
    ]);
    Http::fake(['https://api.twilio.com/*' => fn () => Http::response(['sid' => 'SM'.uniqid(), 'status' => 'queued'], 201)]);
    Mail::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-28 09:00', 'America/Vancouver'));

    $this->company = Company::factory()->create(['country' => 'CA', 'currency' => 'CAD', 'locale' => 'en-US', 'timezone' => 'America/Vancouver', 'sms_mode' => 'automatic', 'business_hours' => Company::defaultBusinessHours()]);
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id]);
    $this->owner = memberOf($this->company, UserRole::Owner, ['name' => 'Alex Owner']);
    $this->admin = memberOf($this->company, UserRole::Admin);
    $this->tech = memberOf($this->company, UserRole::Technician, ['name' => 'Anton']);
    $this->other = memberOf($this->company, UserRole::Technician, ['name' => 'Boris']);
    inCompany($this->company, fn () => SmsAccount::create(['provider' => 'twilio', 'account_sid' => 'ACsub', 'auth_token' => 'sub', 'phone_number' => '+16045550100']));
});

function canBook(User $user, bool $on = true): void
{
    $user->membershipFor(test()->company)->forceFill(['can_book_jobs' => $on])->save();
}

function membershipId(User $user): int
{
    return $user->membershipFor(test()->company)->id;
}

/** What Book customer sends. */
function techBooking(array $overrides = [], array $customer = []): array
{
    return array_replace([
        'quick_booking' => true, 'new_customer_mode' => true,
        'new_customer' => [
            'first_name' => 'Shez', 'phone' => '604-555-0142',
            'property' => ['line1' => '12 Main St', 'city' => 'Surrey'], ...$customer,
        ],
        'description' => 'No heat',
        'add_visit' => true,
        'visit' => ['date' => '2026-12-29', 'start_time' => '10:00', 'end_time' => '12:00', 'assignee_ids' => [test()->tech->id]],
    ], $overrides);
}

function newestJob(): ServiceJob
{
    return inCompany(test()->company, fn () => ServiceJob::query()->with(['customer', 'property', 'visits.assignees'])->latest('id')->firstOrFail());
}

/** @return list<string> */
function ownerNotes(): array
{
    return test()->owner->notifications()->get()->where('data.kind', 'job_booked')->pluck('data.title')->values()->all();
}

test('the right is off for everybody and new technicians; Owner and Admin switch it, nobody else', function () {
    expect($this->tech->membershipFor($this->company)->can_book_jobs)->toBeFalse();

    foreach ([$this->owner, $this->admin] as $i => $boss) {
        $this->actingAs($boss)->put(route('team.book-jobs', membershipId($this->tech)), ['can_book_jobs' => $i === 0])->assertSessionHasNoErrors();
        expect($this->tech->fresh()->membershipFor($this->company)->can_book_jobs)->toBe($i === 0);
    }

    $sales = memberOf($this->company, UserRole::Sales);
    foreach ([$this->tech, $this->other, $sales] as $person) {
        $this->actingAs($person)->put(route('team.book-jobs', membershipId($this->tech)), ['can_book_jobs' => true])->assertForbidden();
    }
    // Another company's owner does not reach the technician at all.
    app(CurrentCompany::class)->forget();
    $this->actingAs(memberOf(Company::factory()->create()))->put(route('team.book-jobs', membershipId($this->tech)), ['can_book_jobs' => true])->assertNotFound();
    expect($this->tech->fresh()->membershipFor($this->company)->can_book_jobs)->toBeFalse();
});

test('without the right the server refuses every step and the buttons are not there', function () {
    $this->actingAs($this->tech);

    $this->get(route('jobs.create', ['book' => 1]))->assertForbidden();
    $this->get(route('jobs.quick-booking'))->assertForbidden();
    $this->postJson(route('jobs.quick-booking.parse'), ['text' => 'x'])->assertForbidden();
    $this->postJson(route('jobs.parse-message'), ['text' => 'Shez 604 555 0142'])->assertForbidden();
    $this->getJson(route('jobs.lookup', ['search' => '6045550142', 'by' => 'match']))->assertForbidden();
    $this->post(route('jobs.store'), techBooking())->assertForbidden();
    expect(ServiceJob::withoutCompanyScope()->count())->toBe(0);
    $this->get(route('jobs.mine'))->assertInertia(fn (Assert $page) => $page->where('auth.can.bookJobs', false)->where('auth.can.createJobs', false));
});

test('Sales does not get booking from the column', function () {
    $sales = memberOf($this->company, UserRole::Sales);
    canBook($sales);
    $this->actingAs($sales)->post(route('jobs.store'), techBooking())->assertForbidden();
});

test('the right opens booking and nothing else', function () {
    canBook($this->tech);
    $job = ServiceJob::factory()->for(Property::factory()->for(Customer::factory()->for($this->company)->create())->create())->create();
    $this->actingAs($this->tech);

    $this->get(route('jobs.mine'))->assertInertia(fn (Assert $page) => $page
        ->where('auth.can.bookJobs', true)->where('auth.can.createJobs', false)->where('auth.can.useAssistant', false)
        ->where('auth.can.viewJobs', false)->where('auth.can.viewCustomers', false));
    $this->get(route('jobs.create', ['date' => '2026-12-29', 'start' => '10:00']))->assertInertia(fn (Assert $page) => $page
        ->component('jobs/quick-book')->where('ownBooking', true)->where('bookingDate', '2026-12-29')->where('bookingStart', '10:00')
        ->where('bookingTechnician', $this->tech->id)->where('assignableUsers', []));
    $this->get(route('jobs.quick-booking'))->assertOk();

    // Neither the list of jobs, nor somebody else's job, nor the customers and companies.
    $this->get(route('jobs.index'))->assertRedirect(route('jobs.mine'));
    $this->get(route('jobs.show', $job))->assertForbidden();
    $this->get(route('jobs.edit', $job))->assertForbidden();
    $this->get(route('customers.index'))->assertForbidden();
});

test('Book customer: the job is the technician\'s, the customer is confirmed, the Owner hears once', function () {
    canBook($this->tech);
    $token = 'open-1';

    $this->actingAs($this->tech)->post(route('jobs.store'), techBooking(['booking_token' => $token]))
        ->assertSessionHasNoErrors()->assertRedirect(route('jobs.mine', ['date' => '2026-12-29']));
    // A double tap: the same job again.
    $this->post(route('jobs.store'), techBooking(['booking_token' => $token]))->assertRedirect(route('jobs.mine', ['date' => '2026-12-29']));

    $job = newestJob();
    expect(ServiceJob::withoutCompanyScope()->count())->toBe(1)
        ->and($job->created_by)->toBe($this->tech->id)
        ->and($job->visits->sole()->assignees->pluck('id')->all())->toBe([$this->tech->id])
        ->and(ownerNotes())->toBe(["Anton booked job #{$job->number} (Shez): Tue, Dec 29, 10–12"])
        ->and($this->owner->notifications()->get()->firstWhere('data.kind', 'job_booked')->data['url'])->toBe(route('jobs.show', $job));
    expect(inCompany($this->company, fn () => Message::query()->where('to', '+16045550142')->count()))->toBe(1);

    // History says who made it.
    $this->actingAs($this->owner)->getJson(route('history.show', ['type' => 'job', 'id' => $job->id]))->assertOk()->assertSee('Anton');
});

test('a technician sent for somebody else is refused', function () {
    canBook($this->tech);

    $this->actingAs($this->tech)->post(route('jobs.store'), techBooking(['visit' => ['date' => '2026-12-29', 'start_time' => '10:00', 'end_time' => '12:00', 'assignee_ids' => [$this->other->id]]]))
        ->assertSessionHasErrors();
    expect(ServiceJob::withoutCompanyScope()->count())->toBe(0);
});

test('without a time, without a date and an empty booking stay with the technician and show in My jobs', function (array $data) {
    canBook($this->tech);
    $this->actingAs($this->tech)->post(route('jobs.store'), $data)->assertSessionHasNoErrors();

    $job = newestJob();
    expect(inCompany($this->company, fn () => $job->isAssigned($this->tech)))->toBeTrue();
    $props = $this->get(route('jobs.mine', ['date' => $job->planned_date?->toDateString() ?? '2026-12-28']))->assertOk()->viewData('page')['props'];
    expect(preg_match("/\"number\":\"?{$job->number}\b/", (string) json_encode($props)))->toBe(1);
    $this->get(route('jobs.show', $job))->assertOk();
    expect(ownerNotes())->toHaveCount(1);
})->with([
    'no time' => [fn () => techBooking(['add_visit' => false, 'visit' => [], 'planned_date' => '2026-12-29'])],
    'no date' => [fn () => techBooking(['add_visit' => false, 'visit' => []])],
    'empty' => [fn () => ['quick_booking' => true]],
]);

test('Save as draft tells nobody; finishing it does', function () {
    canBook($this->tech);
    $this->actingAs($this->tech)->post(route('jobs.store'), techBooking(['draft' => true]))->assertSessionHasNoErrors();
    $job = newestJob();
    expect($job->status)->toBe(JobStatus::Draft)
        ->and(ownerNotes())->toBe([])
        ->and(inCompany($this->company, fn () => Message::query()->count()))->toBe(0);

    $this->post(route('jobs.finish-booking', $job))->assertSessionHasNoErrors();
    expect(newestJob()->status)->toBe(JobStatus::Scheduled)->and(ownerNotes())->toHaveCount(1)
        ->and(inCompany($this->company, fn () => Message::query()->count()))->toBe(1);
});

test('an Owner\'s own booking sends no such note', function () {
    $this->actingAs($this->owner)->post(route('jobs.store'), techBooking())->assertSessionHasNoErrors();
    expect(ownerNotes())->toBe([]);
});

test('the customer is found by the whole number only', function () {
    canBook($this->tech);
    $customer = Customer::factory()->for($this->company)->withPhone('604-555-0142')->create(['first_name' => 'Shez', 'last_name' => 'Known']);
    Property::factory()->for($customer)->create(['line1' => '12 Main St']);
    $this->actingAs($this->tech);

    foreach (['0142', '555-0142', '604555014', 'Shez', 'Known'] as $part) {
        foreach (['match', 'phone', null] as $by) {
            $this->getJson(route('jobs.lookup', array_filter(['search' => $part, 'by' => $by])))->assertOk()->assertDontSee('Known')->assertDontSee('12 Main');
        }
    }
    $this->getJson(route('jobs.lookup', ['search' => '(604) 555-0142', 'by' => 'match']))->assertJsonPath('matches.0.id', $customer->id);

    // Picking a customer the phone does not find is refused.
    $this->post(route('jobs.store'), techBooking(['new_customer_mode' => false, 'customer_id' => $customer->id, 'customer_phone' => '604-555-0100']))->assertSessionHasErrors();
    $this->post(route('jobs.store'), techBooking(['new_customer_mode' => false, 'customer_id' => $customer->id, 'customer_phone' => '604-555-0142', 'property_id' => $customer->properties()->withoutGlobalScopes()->value('id')]))->assertSessionHasNoErrors();
    expect(newestJob()->customer_id)->toBe($customer->id);
});

test('Quick booking finds a customer by name and address: the technician is told nothing, the Owner sees Possible duplicate', function () {
    canBook($this->tech);
    $known = Customer::factory()->for($this->company)->withPhone('604-555-0100')->create(['first_name' => 'Anna', 'last_name' => 'Kim']);
    Property::factory()->for($known)->create(['line1' => '123 Main St', 'city' => 'Surrey']);
    FakeAiTransport::install([
        'first_name' => 'Anna', 'last_name' => 'Kim', 'phone' => '604-555-0199', 'email' => null,
        'address' => ['line1' => '123 Main St', 'city' => 'Surrey', 'region' => null, 'postal_code' => null],
        'unit' => null, 'buzzer' => null, 'appliance_type' => null, 'brand' => null, 'model' => null, 'problem' => 'x', 'date' => null, 'arrival_now' => false,
        'arrival_start' => null, 'arrival_end' => null, 'notes' => null, 'uncertain_fields' => [],
    ]);
    $this->actingAs($this->tech)->postJson(route('jobs.quick-booking.parse'), ['text' => 'x'])->assertOk()
        ->assertJsonPath('customer', null)->assertDontSee('5550100');

    $this->post(route('jobs.store'), techBooking(customer: ['first_name' => 'Anna', 'last_name' => 'Kim', 'phone' => '604-555-0199', 'property' => ['line1' => '123 Main St', 'city' => 'Surrey']]))->assertSessionHasNoErrors();
    $job = newestJob();
    expect($job->customer_id)->not->toBe($known->id)->and($job->customer->possible_duplicate_of_id)->toBe($known->id);

    $this->get(route('jobs.show', $job))->assertInertia(fn (Assert $page) => $page->where('possibleDuplicate', null));
    $this->actingAs($this->owner)->get(route('jobs.show', $job))->assertInertia(fn (Assert $page) => $page->where('possibleDuplicate.name', 'Anna Kim'));
});

test('Previous jobs: all of them to look at, and no money for a technician anywhere in the data', function () {
    canBook($this->tech);
    $customer = Customer::factory()->for($this->company)->withPhone('604-555-0142')->create(['first_name' => 'Shez']);
    $property = Property::factory()->for($customer)->create(['line1' => '12 Main St']);
    $appliance = Appliance::factory()->for($property)->create(['type' => 'dryer', 'manufacturer' => 'Blomberg']);
    $past = ServiceJob::factory()->for($property)->withAppliances([$appliance])->create(['description' => 'No heat, quoted $777.50', 'tech_notes' => 'Replaced the fuse for 777.50 CAD', 'status' => 'completed']);
    $this->actingAs($this->owner)->post(route('invoices.store', $past), documentPayload([
        'items' => [['description' => 'Fuse', 'quantity' => '1', 'unit_price' => '777.50', 'taxable' => false]],
    ]))->assertSessionHasNoErrors();
    expect(Invoice::withoutCompanyScope()->count())->toBe(1);

    $this->actingAs($this->tech)->post(route('jobs.store'), techBooking(['new_customer_mode' => false, 'customer_id' => $customer->id, 'customer_phone' => '6045550142', 'property_id' => $property->id]))->assertSessionHasNoErrors();
    $job = newestJob();

    $own = $this->get(route('jobs.show', $job))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('previousJobs.0.number', $past->number)->where('previousJobs.0.brand', 'Blomberg')->where('previousJobs.0.url', null)
        ->missing('previousJobs.0.total'));
    $card = $this->getJson(route('jobs.lookup', ['search' => '6045550142', 'by' => 'match']))->assertOk();
    foreach ([$own, $card] as $response) {
        expect($response->getContent())->not->toContain('777');
    }

    $this->actingAs($this->owner)->get(route('jobs.show', $job))->assertInertia(fn (Assert $page) => $page
        ->where('previousJobs.0.total', fn ($total) => str_contains($total, '777.50'))->where('previousJobs.0.url', route('jobs.show', $past)));
});
