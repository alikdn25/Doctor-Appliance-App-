<?php

use App\Enums\UserRole;
use App\Mail\DocumentMail;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Message;
use App\Models\ServiceJob;
use App\Models\SmsAccount;
use App\Support\Billing\DocumentPrint;
use App\Support\Jobs\JobPayer;
use App\Support\Messaging\SendTargets;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * December 23 task, section 5: who called (owner / landlord or tenant), the job site address, "Bill to" and the
 * billing address in every booking form; the choice stays on the job and goes to its documents.
 */
beforeEach(function () {
    Mail::fake();
    $this->travelTo('2026-12-23 18:00:00');
    $this->company = Company::factory()->create(['country' => 'CA', 'currency' => 'CAD', 'timezone' => 'America/Vancouver']);
    $this->owner = memberOf($this->company);
    $this->brand = Brand::factory()->for($this->company)->create();
    $this->actingAs($this->owner);
});

const SITE = '295 Guildford Way';

/** Books a new customer; returns the job. */
function book23(array $overrides = [], array $customer = []): ServiceJob
{
    $test = test();
    $before = inCompany($test->company, fn () => ServiceJob::query()->pluck('id')->all());
    $test->post(route('jobs.store'), [
        'quick_booking' => true, 'brand_id' => $test->brand->id, 'job_type' => 'repair', 'new_customer_mode' => true,
        'new_customer' => array_replace([
            'first_name' => 'Maria', 'last_name' => 'Garcia', 'phone' => '604 555 0142', 'email' => 'maria@example.com',
            'property' => ['line1' => SITE, 'unit' => '1204', 'city' => 'Port Moody', 'region' => 'BC', 'postal_code' => 'V3H 0A1', 'country' => 'CA'],
        ], $customer),
        ...$overrides,
    ])->assertSessionHasNoErrors();

    return inCompany($test->company, fn () => ServiceJob::query()->whereNotIn('id', $before)->sole());
}

function billing23(string $line1 = '700 W Georgia St'): array
{
    return ['line1' => $line1, 'unit' => '', 'city' => 'Vancouver', 'region' => 'BC', 'postal_code' => 'V7Y 1A1', 'country' => 'CA'];
}

function company23(array $overrides = []): array
{
    return ['kind' => 'company', 'company_name' => 'Harbour Strata', 'manager' => 'Linda Park', 'phone' => '604 555 0199', 'email' => 'linda@harbour.example.com', 'billing' => billing23(), 'same_as_site' => false, ...$overrides];
}

/** The job page and a new invoice name the payer and both addresses. */
function assertPayer(ServiceJob $job, string $name, string $billing): array
{
    $test = test();
    $test->get(route('jobs.show', $job))->assertInertia(fn (Assert $page) => $page
        ->where('job.bill_to.name', $name)
        ->where('job.bill_to.missing', false)
        ->where('job.bill_to.address', fn (?string $a) => str_contains((string) $a, $billing)));

    // A new invoice brings the payer from the job by itself.
    $props = $test->get(route('invoices.create', $job))->assertOk()->viewData('page')['props'];
    $test->post(route('invoices.store', $job), documentPayload(['bill_to' => $props['billTo']]))->assertSessionHasNoErrors();
    $invoice = inCompany($test->company, fn () => Invoice::query()->where('service_job_id', $job->id)->latest('id')->first());
    $print = inCompany($test->company, fn () => DocumentPrint::data($invoice->fresh()));
    expect($print['customer']['name'])->toBe($name)
        ->and($print['customer']['address'])->toContain($billing)
        ->and($print['service']['address'])->toContain(SITE);

    return $print;
}

test('an owner with one address: the customer pays and the billing address is the job site', function () {
    $job = book23(['customer_role' => 'owner', 'bill_to' => ['kind' => 'customer', 'same_as_site' => true]]);

    expect($job->customer_role)->toBe('owner')->and($job->bill_to_kind)->toBe('customer');
    assertPayer($job, 'Maria Garcia', SITE);
});

test('an owner with another billing address: neither address changes the other', function () {
    $job = book23(['customer_role' => 'owner', 'bill_to' => ['kind' => 'customer', 'same_as_site' => false, 'billing' => billing23('88 Home Rd')]]);
    assertPayer($job, 'Maria Garcia', '88 Home Rd');

    // Editing the job site leaves the billing address, and the reverse.
    $this->put(route('jobs.payer', $job), ['bill_to' => ['kind' => 'customer', 'same_as_site' => false, 'billing' => billing23('90 Home Rd')]])->assertSessionHasNoErrors();
    inCompany($this->company, function () use ($job) {
        expect($job->fresh()->property->line1)->toBe(SITE)->and($job->fresh()->customer->billingAddress())->toContain('90 Home Rd');
        $job->property->update(['line1' => '1 New Site St']);
        expect($job->fresh()->customer->billingAddress())->toContain('90 Home Rd');
    });
});

test('a tenant without a landlord is booked; the job says so and nothing is sent until somebody pays', function () {
    $job = book23(['customer_role' => 'tenant', 'bill_to' => ['kind' => null]]);

    inCompany($this->company, function () use ($job) {
        expect($job->property->site_contact_name)->toBe('Maria Garcia')
            ->and($job->property->site_contact_phone)->toBe('+16045550142')
            ->and($job->property->site_contact_email)->toBe('maria@example.com')
            ->and(JobPayer::missing($job))->toBeTrue();
    });
    $this->get(route('jobs.show', $job))->assertInertia(fn (Assert $page) => $page
        ->where('job.bill_to.missing', true)->where('job.bill_to.name', null)
        ->where('job.contacts.0.role', 'tenant')->where('job.contacts.0.phone', '+16045550142'));

    $this->post(route('invoices.store', $job), documentPayload())->assertSessionHasNoErrors();
    $invoice = inCompany($this->company, fn () => Invoice::sole());
    $this->get(route('invoices.edit', $invoice))->assertInertia(fn (Assert $page) => $page->where('billToMissing', true));
    expect(inCompany($this->company, fn () => SendTargets::forDocument($invoice))['payer_missing']['tenant'])->toBe('Maria Garcia');
    $this->post(route('invoices.send', $invoice), ['email' => 'maria@example.com', 'message' => 'Thanks'])->assertSessionHasErrors('payer');
    Mail::assertNotQueued(DocumentMail::class);

    // "Add landlord" before sending: the invoice moves to the landlord and can be sent.
    $this->put(route('jobs.payer', $job), ['bill_to' => ['kind' => 'landlord', 'company_name' => 'Leo Lord', 'phone' => '604 555 0111', 'email' => 'leo@example.com', 'billing' => billing23()]])->assertSessionHasNoErrors();
    $print = inCompany($this->company, fn () => DocumentPrint::data($invoice->fresh()));
    expect($print['customer']['name'])->toBe('Leo Lord')->and($print['service']['address'])->toContain(SITE)
        ->and(inCompany($this->company, fn () => SendTargets::forDocument($invoice->fresh())))->not->toHaveKey('payer_missing');
    $this->post(route('invoices.send', $invoice), ['email' => 'leo@example.com', 'message' => 'Thanks'])->assertSessionHasNoErrors();
});

test('"Bill the tenant" makes the tenant pay', function () {
    $job = book23(['customer_role' => 'tenant']);
    $this->put(route('jobs.payer', $job), ['bill_to' => ['kind' => 'tenant']])->assertSessionHasNoErrors();

    expect($job->fresh()->bill_to_kind)->toBe('tenant');
    assertPayer($job, 'Maria Garcia', SITE);
});

test('a tenant and a landlord: two contacts, the landlord pays at their own address', function () {
    $job = book23(['customer_role' => 'tenant', 'bill_to' => ['kind' => 'landlord', 'company_name' => 'Leo Lord', 'phone' => '604 555 0111', 'email' => 'leo@example.com', 'billing' => billing23()]]);

    $this->get(route('jobs.show', $job))->assertInertia(fn (Assert $page) => $page
        ->where('job.contacts', [
            ['role' => 'tenant', 'name' => 'Maria Garcia', 'phone' => '+16045550142'],
            ['role' => 'landlord', 'name' => 'Leo Lord', 'phone' => '+16045550111'],
        ]));
    assertPayer($job, 'Leo Lord', '700 W Georgia St');
});

test('a tenant and a new company: the company is saved, offered next time, and its manager is on the job page', function () {
    $job = book23(['customer_role' => 'tenant', 'bill_to' => company23()]);

    $print = assertPayer($job, 'Harbour Strata', '700 W Georgia St');
    expect($print['customer']['attn'])->toBe('Linda Park');
    $this->get(route('jobs.show', $job))->assertInertia(fn (Assert $page) => $page
        ->where('job.contacts.1', ['role' => 'company', 'name' => 'Harbour Strata, Linda Park', 'phone' => '+16045550199']));
    $this->getJson(route('jobs.payer.companies'))->assertOk()->assertJsonPath('companies.0.company_name', 'Harbour Strata');
});

test('a saved company with "Always bill": the next booking of the customer brings it by itself', function () {
    $first = book23(['customer_role' => 'owner', 'bill_to' => company23(['always' => true])]);
    $company = $first->bill_to_customer_id;

    $this->post(route('jobs.store'), [
        'quick_booking' => true, 'brand_id' => $this->brand->id, 'job_type' => 'repair',
        'customer_id' => $first->customer_id, 'property_id' => $first->property_id,
    ])->assertSessionHasNoErrors();
    $second = inCompany($this->company, fn () => ServiceJob::query()->latest('id')->first());
    expect($second->id)->not->toBe($first->id);
    assertPayer($second, 'Harbour Strata', '700 W Georgia St');

    // Picked from the saved list: no copy of the company.
    $third = book23(['customer_role' => 'tenant', 'bill_to' => ['kind' => 'company', 'customer_id' => $company, 'company_name' => 'Harbour Strata']], ['first_name' => 'Tina', 'phone' => '604 555 0177']);
    expect($third->bill_to_customer_id)->toBe($company);
    assertPayer($third, 'Harbour Strata', '700 W Georgia St');
    expect(inCompany($this->company, fn () => Customer::query()->where('company_name', 'Harbour Strata')->count()))->toBe(1);
});

test('changing the role keeps the name, phone, email, jobs and invoices', function () {
    $job = book23(['customer_role' => 'owner']);
    $this->post(route('invoices.store', $job), documentPayload())->assertSessionHasNoErrors();

    foreach (['tenant', 'owner'] as $role) {
        $this->put(route('jobs.payer', $job), ['customer_role' => $role])->assertSessionHasNoErrors();
        inCompany($this->company, function () use ($job, $role) {
            $job = $job->fresh();
            expect($job->customer_role)->toBe($role)
                ->and($job->customer->display_name)->toBe('Maria Garcia')
                ->and($job->customer->primaryPhone->number)->toBe('+16045550142')
                ->and($job->customer->primaryEmail->email)->toBe('maria@example.com')
                ->and(Invoice::sole()->customer_id)->toBe($job->customer_id)
                ->and($job->property->hasTenant())->toBe($role === 'tenant');
        });
    }
});

test('the invoice\'s own "Bill to" can still be changed', function () {
    $job = book23(['customer_role' => 'tenant', 'bill_to' => company23()]);
    $this->post(route('invoices.store', $job), documentPayload(['bill_to' => ['kind' => 'company', 'company_name' => 'Other Realty', 'billing' => billing23('5 Other St')]]))->assertSessionHasNoErrors();

    $invoice = inCompany($this->company, fn () => Invoice::sole()->load('customer'));
    expect($invoice->customer->display_name)->toBe('Other Realty');
});

test('the confirmation: the payer gets the cancellation amount, the tenant a text without it', function () {
    config(['services.twilio' => ['account_sid' => 'ACmaster', 'auth_token' => 'x', 'base_url' => 'https://api.twilio.com', 'messaging_url' => 'https://messaging.twilio.com']]);
    Http::fake(['https://api.twilio.com/*' => Http::response(['sid' => 'SM1', 'status' => 'queued'], 201)]);
    $this->company->update(['sms_mode' => 'automatic']);
    inCompany($this->company, fn () => SmsAccount::create(['provider' => 'twilio', 'account_sid' => 'ACsub', 'auth_token' => 'sub', 'phone_number' => '+16045550100']));

    $visit = ['add_visit' => true, 'visit' => ['date' => '2026-12-28', 'start_time' => '09:00', 'end_time' => '11:00', 'assignee_ids' => [$this->owner->id]]];
    $job = book23([...$visit, 'customer_role' => 'tenant', 'bill_to' => ['kind' => 'landlord', 'company_name' => 'Leo Lord', 'phone' => '604 555 0111', 'email' => 'leo@example.com', 'billing' => billing23()]]);
    inCompany($this->company, fn () => Message::query()->delete());
    $this->post(route('jobs.booking-confirmation.send', $job))->assertSessionHasNoErrors();

    $texts = inCompany($this->company, fn () => Message::query()->where('channel', 'sms')->get()->pluck('body', 'to'));
    expect($texts->keys()->sort()->values()->all())->toBe(['+16045550111', '+16045550142'])
        ->and($texts['+16045550111'])->toContain('$85')
        ->and($texts['+16045550142'])->not->toContain('$85');
});

test('the payer is never another company\'s customer, and a stranger cannot set it', function () {
    $technician = memberOf($this->company, UserRole::Technician);
    $other = Company::factory()->create();
    $stranger = memberOf($other);
    $job = book23(['customer_role' => 'tenant']);
    $foreign = inCompany($other, fn () => Customer::factory()->for($other)->create(['company_name' => 'Foreign Realty']));

    $this->put(route('jobs.payer', $job), ['bill_to' => ['kind' => 'company', 'customer_id' => $foreign->id, 'company_name' => 'Foreign Realty']]);
    expect($job->fresh()->bill_to_customer_id)->not->toBe($foreign->id);

    $this->actingAs($stranger)->put(route('jobs.payer', $job), ['bill_to' => ['kind' => 'tenant']])->assertNotFound();
    expect(collect($this->getJson(route('jobs.payer.companies'))->json('companies'))->pluck('company_name')->all())->not->toContain('Harbour Strata');

    // A technician who is not on the job cannot either.
    $this->actingAs($technician);
    expect($this->put(route('jobs.payer', $job), ['bill_to' => ['kind' => 'tenant']])->status())->toBeIn([403, 404]);
});
