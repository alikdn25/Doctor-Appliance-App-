<?php

use App\Enums\UserRole;
use App\Models\BookingLink;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Support\Bot\BookingBot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * "Already a customer" (December 29 task): the whole phone in any format, tenants too; nothing is saved as a second
 * customer without the question, and where nobody can be asked the Owner sees "Possible duplicate".
 */

beforeEach(function () {
    Mail::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-28 07:00', 'America/Vancouver'));
    $this->company = Company::factory()->create(['country' => 'CA', 'timezone' => 'America/Vancouver', 'business_hours' => Company::defaultBusinessHours(), 'works_alone' => true]);
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id]);
    $this->owner = memberOf($this->company);
    $this->customer = Customer::factory()->for($this->company)->withPhone('604-555-0142')->create(['first_name' => 'Shez', 'last_name' => 'Khan']);
    $this->property = Property::factory()->for($this->customer)->create(['line1' => '12 Main St', 'city' => 'Surrey', 'is_primary' => true]);
    $this->actingAs($this->owner);
});

function bookWith(array $customer = [], array $extra = []): array
{
    return ['quick_booking' => true, 'new_customer_mode' => true, 'new_customer' => ['phone' => '6045550142', ...$customer], ...$extra];
}

function customersCount(): int
{
    return inCompany(test()->company, fn () => Customer::query()->where('is_walk_in', false)->count());
}

function lastJob(): ServiceJob
{
    return inCompany(test()->company, fn () => ServiceJob::query()->with('property')->latest('id')->firstOrFail());
}

test('the card is found by the number in every format, with the addresses, jobs and the last job', function () {
    ServiceJob::factory()->for($this->property)->create(['description' => 'Dryer has no heat']);

    foreach (['6045550142', '(604) 555-0142', '+1 604 555 0142', '1-604-555-0142', '604.555.0142'] as $typed) {
        foreach ([route('jobs.lookup', ['search' => $typed, 'by' => 'match']), route('customers.phone-matches', ['phone' => $typed])] as $url) {
            $this->getJson($url)->assertOk()->assertJsonCount(1, 'matches')
                ->assertJsonPath('matches.0.id', $this->customer->id)
                ->assertJsonPath('matches.0.properties.0.line1', '12 Main St')
                ->assertJsonPath('matches.0.jobs_count', 1)
                ->assertJsonPath('matches.0.last_job.problem', 'Dryer has no heat');
        }
    }
    $this->getJson(route('customers.phone-matches', ['phone' => '604555']))->assertJsonCount(0, 'matches');
});

test('the same name or no name is that customer without a question', function (array $name) {
    $this->post(route('jobs.store'), bookWith($name))->assertSessionHasNoErrors();
    expect(customersCount())->toBe(1)->and(lastJob()->customer_id)->toBe($this->customer->id);
})->with(['same name' => [['first_name' => 'shez', 'last_name' => 'Khan']], 'no name' => [[]]]);

test('another name is not saved without a choice; then each button saves at once', function () {
    $this->post(route('jobs.store'), bookWith(['first_name' => 'Bob']))->assertSessionHasErrors('customer_match');
    expect(customersCount())->toBe(1)->and(ServiceJob::withoutCompanyScope()->count())->toBe(0);

    $this->post(route('jobs.store'), bookWith(['first_name' => 'Bob'], ['different_person' => true]))->assertSessionHasNoErrors();
    expect(customersCount())->toBe(2)->and(lastJob()->customer_id)->not->toBe($this->customer->id);

    $this->post(route('jobs.store'), ['quick_booking' => true, 'customer_id' => $this->customer->id, 'property_id' => $this->property->id, 'description' => 'Oven'])->assertSessionHasNoErrors();
    expect(customersCount())->toBe(2)->and(lastJob()->customer_id)->toBe($this->customer->id)
        ->and($this->customer->fresh()->first_name)->toBe('Shez');
});

test('a double tap on "Different person" makes one customer and one job', function () {
    $data = bookWith(['first_name' => 'Bob'], ['different_person' => true, 'booking_token' => 'tap-1']);
    $this->post(route('jobs.store'), $data)->assertSessionHasNoErrors();
    $this->post(route('jobs.store'), $data)->assertSessionHasNoErrors();
    expect(customersCount())->toBe(2)->and(ServiceJob::withoutCompanyScope()->count())->toBe(1);
});

test('a new address goes to the same customer and the old one stays', function () {
    $this->post(route('jobs.store'), [
        'quick_booking' => true, 'customer_id' => $this->customer->id,
        'new_property' => ['line1' => '9 Oak Ave', 'city' => 'Burnaby'],
    ])->assertSessionHasNoErrors();

    $lines = inCompany($this->company, fn () => $this->customer->properties()->orderBy('id')->pluck('line1')->all());
    expect($lines)->toBe(['12 Main St', '9 Oak Ave'])
        ->and(lastJob()->property->line1)->toBe('9 Oak Ave')
        ->and($this->property->fresh()->is_primary)->toBeTrue()
        ->and(customersCount())->toBe(1);
});

test('several customers on one number are all shown and always asked about', function () {
    $second = Customer::factory()->for($this->company)->withPhone('+1 604 555 0142')->create(['first_name' => 'Maria']);
    $this->getJson(route('customers.phone-matches', ['phone' => '6045550142']))
        ->assertJsonPath('matches', fn ($matches) => collect($matches)->pluck('id')->all() === [$this->customer->id, $second->id]);

    $this->post(route('jobs.store'), bookWith(['first_name' => 'Shez', 'last_name' => 'Khan']))->assertSessionHasErrors('customer_match');
});

test('a tenant\'s phone shows the address and books there for the same landlord', function () {
    $this->property->forceFill(['site_contact_name' => 'Tina', 'site_contact_phone' => '778 555 0111'])->save();

    $this->getJson(route('jobs.lookup', ['search' => '(778) 555-0111', 'by' => 'match']))
        ->assertJsonPath('matches.0.id', $this->customer->id)
        ->assertJsonPath('matches.0.tenant_at.property_id', $this->property->id)
        ->assertJsonPath('matches.0.tenant_at.name', 'Tina');
    $this->post(route('jobs.store'), bookWith(['phone' => '7785550111', 'first_name' => 'Tina']))->assertSessionHasErrors('customer_match');
});

test('New job, Add customer and New invoice ask the same question', function () {
    $this->post(route('jobs.store'), ['brand_id' => $this->brand->id, 'job_type' => 'repair', 'new_customer_mode' => true, 'new_customer' => ['first_name' => 'Bob', 'phone' => '6045550142']])
        ->assertSessionHasErrors('customer_match');
    $this->post(route('customers.store'), ['type' => 'residential', 'first_name' => 'Bob', 'phones' => [['label' => 'mobile', 'number' => '6045550142']]])
        ->assertSessionHasErrors('customer_match');
    $this->post(route('invoices.store-blank'), documentPayload(['customer' => ['name' => 'Bob', 'phone' => '6045550142']]))
        ->assertSessionHasErrors('customer_match');
    expect(customersCount())->toBe(1);
});

test('the booking bot asks nobody: another name is saved and flagged for the Owner, never merged', function () {
    $made = inCompany($this->company, fn () => app(BookingBot::class)->createCustomer(['first_name' => 'Bob', 'phone' => '6045550142']));
    $new = inCompany($this->company, fn () => Customer::query()->latest('id')->firstOrFail());
    expect($made['existing'])->toBeFalse()->and($new->id)->not->toBe($this->customer->id)->and($new->possible_duplicate_of_id)->toBe($this->customer->id);

    $this->get(route('customers.show', $new))->assertInertia(fn (Assert $page) => $page->where('possibleDuplicate.url', route('customers.show', $this->customer)));
    $this->post(route('customers.not-duplicate', $new))->assertSessionHasNoErrors();
    expect($new->fresh()->possible_duplicate_of_id)->toBeNull()->and(customersCount())->toBe(2);
});

test('the customer\'s own link: another name on a known phone is saved and flagged', function () {
    $link = inCompany($this->company, fn () => tap(new BookingLink, fn (BookingLink $l) => $l->forceFill(['token' => str_repeat('a', 40), 'expires_at' => now()->addDay()])->save()));
    $windows = $this->get(route('self-booking.show', $link->token))->assertOk()->viewData('page')['props']['windows'];
    $window = $windows[0];

    $this->post(route('self-booking.store', $link->token), [
        'date' => $window['date'], 'start' => $window['start'], 'end' => $window['end'],
        'name' => 'Bob Ray', 'phone' => '604 555 0142', 'address' => '9 Oak Ave, Surrey', 'problem' => 'Leak',
    ])->assertSessionHasNoErrors();
    $new = inCompany($this->company, fn () => Customer::query()->latest('id')->firstOrFail());
    expect($new->first_name)->toBe('Bob')->and($new->possible_duplicate_of_id)->toBe($this->customer->id);
});

test('a booking read from an SMS or by the Assistant is not asked about: saved and flagged; a technician cannot skip the question', function () {
    $this->post(route('jobs.store'), bookWith(['first_name' => 'Bob'], ['unasked' => true]))->assertSessionHasNoErrors();
    $job = lastJob();
    expect(customersCount())->toBe(2)->and($job->customer_id)->not->toBe($this->customer->id);
    $this->get(route('jobs.show', $job))->assertInertia(fn (Assert $page) => $page->where('possibleDuplicate.url', route('customers.show', $this->customer)));

    $tech = memberOf($this->company, UserRole::Technician);
    $tech->membershipFor($this->company)->forceFill(['can_book_jobs' => true])->save();
    $this->actingAs($tech)->post(route('jobs.store'), bookWith(['first_name' => 'Tom'], ['unasked' => true]))->assertSessionHasErrors('customer_match');
    expect(customersCount())->toBe(2);
});

test('another company never sees or uses these customers', function () {
    $other = Company::factory()->create(['country' => 'CA']);
    Brand::factory()->create(['company_id' => $other->id]);
    $this->actingAs(memberOf($other, UserRole::Owner));

    $this->getJson(route('jobs.lookup', ['search' => '6045550142', 'by' => 'match']))->assertExactJson(['matches' => []]);
    $this->getJson(route('customers.phone-matches', ['phone' => '6045550142']))->assertExactJson(['matches' => []]);
    $this->post(route('jobs.store'), ['quick_booking' => true, 'customer_id' => $this->customer->id])->assertSessionHasErrors();
    // The same number there is a customer of their own.
    $this->post(route('jobs.store'), bookWith(['first_name' => 'Bob']))->assertSessionHasNoErrors();
    expect(customersCount())->toBe(1)->and(inCompany($other, fn () => Customer::query()->sole()->possible_duplicate_of_id))->toBeNull();
});
