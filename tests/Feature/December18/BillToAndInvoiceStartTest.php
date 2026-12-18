<?php

use App\Enums\CustomerType;
use App\Enums\UserRole;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\JobVisit;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Support\Billing\DocumentPrint;
use App\Support\Messaging\SendTargets;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * December 18 task: "Bill to" a company (property manager) on invoices and estimates, and "+" → Invoice.
 */
beforeEach(function () {
    $this->company = Company::factory()->create(['country' => 'CA', 'timezone' => 'America/Vancouver']);
    $this->owner = memberOf($this->company);
    $this->brand = Brand::factory()->for($this->company)->create();
    $this->customer = Customer::factory()->for($this->company)->withPhone('604-555-0142')->withEmail('tenant.owner@example.com')
        ->create(['first_name' => 'Maria', 'last_name' => 'Garcia']);
    $this->property = Property::factory()->for($this->customer)->create([
        'line1' => '295 Guildford Way', 'unit' => '1204', 'city' => 'Port Moody', 'region' => 'BC', 'postal_code' => 'V3H 0A1', 'country' => 'CA',
        'site_contact_name' => 'Tom Tenant', 'site_contact_phone' => '+16045550177',
    ]);
    $this->job = ServiceJob::factory()->for($this->property)->create(['brand_id' => $this->brand->id]);
    $this->actingAs($this->owner);
});

function companyBillTo(array $overrides = []): array
{
    return array_replace([
        'company_name' => 'Harbour Strata Management',
        'manager' => 'Linda Park',
        'email' => 'linda@harbour.example.com',
        'phone' => '604 555 0199',
        'billing' => ['line1' => '700 W Georgia St', 'unit' => 'Suite 1500', 'city' => 'Vancouver', 'region' => 'BC', 'postal_code' => 'V7Y 1A1', 'country' => 'CA'],
    ], $overrides);
}

test('an invoice billed to a company prints Bill to with Attn and a separate Service address', function () {
    $this->post(route('invoices.store', $this->job), documentPayload(['bill_to' => companyBillTo()]))->assertSessionHasNoErrors();

    $invoice = inCompany($this->company, fn () => Invoice::sole());
    $billed = inCompany($this->company, fn () => Customer::query()->find($invoice->customer_id));
    expect($billed->id)->not->toBe($this->customer->id)
        ->and($billed->type)->toBe(CustomerType::PropertyManager)
        ->and($billed->display_name)->toBe('Harbour Strata Management')
        // The job stays the customer's (service address).
        ->and($this->job->fresh()->customer_id)->toBe($this->customer->id);

    $print = inCompany($this->company, fn () => DocumentPrint::data($invoice->fresh()));
    expect($print['customer']['name'])->toBe('Harbour Strata Management')
        ->and($print['customer']['attn'])->toBe('Linda Park')
        ->and($print['customer']['address'])->toContain('700 W Georgia St')
        ->and($print['customer']['email'])->toBe('linda@harbour.example.com')
        ->and($print['customer']['phone'])->not->toBeNull()
        ->and($print['service']['address'])->toContain('295 Guildford Way')->toContain('1204')
        ->and($print['service']['tenant'])->toContain('Tom Tenant');

    $html = inCompany($this->company, fn () => view('pdf.document', ['doc' => $print, 'url' => 'https://example.test', 'report' => null])->render());
    expect($html)->toContain('Bill to')->toContain('Attn: Linda Park')->toContain('Service address')->toContain('Tom Tenant');

    $this->get(route('invoices.pdf', $invoice))->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

test('the manager is emailed first and ticked, the job customer second and unticked', function () {
    $this->post(route('invoices.store', $this->job), documentPayload(['bill_to' => companyBillTo()]))->assertSessionHasNoErrors();
    $invoice = inCompany($this->company, fn () => Invoice::sole());

    $emails = inCompany($this->company, fn () => SendTargets::forDocument($invoice->fresh())['emails']);
    expect($emails[0]['email'])->toBe('linda@harbour.example.com')
        ->and($emails[0]['checked'])->toBeTrue()
        ->and($emails[1]['email'])->toBe('tenant.owner@example.com')
        ->and($emails[1]['checked'])->toBeFalse();
});

test('a customer billed to their own job prints no Service address', function () {
    $this->post(route('invoices.store', $this->job), documentPayload())->assertSessionHasNoErrors();
    $invoice = inCompany($this->company, fn () => Invoice::sole());
    $print = inCompany($this->company, fn () => DocumentPrint::data($invoice->fresh()));

    expect($invoice->customer_id)->toBe($this->customer->id)
        ->and($print['customer']['attn'])->toBeNull()
        ->and($print['service'])->toBeNull();
});

test('"Always bill" makes the next invoice of this customer go to the company; it is picked again from the list', function () {
    $this->post(route('invoices.store', $this->job), documentPayload(['bill_to' => companyBillTo(), 'bill_to_always' => true]))->assertSessionHasNoErrors();
    $firm = inCompany($this->company, fn () => Invoice::sole()->customer_id);
    expect($this->customer->fresh()->bill_to_customer_id)->toBe($firm);

    $next = ServiceJob::factory()->for($this->property)->create(['brand_id' => $this->brand->id]);
    $this->get(route('invoices.create', $next))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('billTo.customer_id', $firm)
        ->where('billTo.manager', 'Linda Park')
        ->where('billToAlways', true)
        ->where('billToOptions.0.customer_id', $firm));

    // Picking the company again (a field changed) does not make a second one; an estimate can be billed to it too.
    $this->post(route('estimates.store', $next), documentPayload(['bill_to' => companyBillTo(['customer_id' => $firm, 'manager' => 'Sam Park'])]))
        ->assertSessionHasNoErrors();
    expect(inCompany($this->company, fn () => Estimate::sole()->customer_id))->toBe($firm)
        ->and(inCompany($this->company, fn () => Customer::query()->find($firm)->first_name))->toBe('Sam')
        ->and(inCompany($this->company, fn () => Customer::query()->where('type', CustomerType::PropertyManager)->count()))->toBe(1);
});

test('a company of another tenant cannot be billed', function () {
    $foreign = Company::factory()->create();
    $theirs = Customer::factory()->for($foreign)->create(['company_name' => 'Secret Corp', 'type' => 'property_manager']);

    $this->post(route('invoices.store', $this->job), documentPayload(['bill_to' => companyBillTo(['customer_id' => $theirs->id, 'company_name' => 'Mine Ltd'])]))
        ->assertSessionHasNoErrors();
    $invoice = inCompany($this->company, fn () => Invoice::sole());

    expect($invoice->customer_id)->not->toBe($theirs->id)
        ->and(inCompany($foreign, fn () => $theirs->fresh()->company_name))->toBe('Secret Corp');
});

test('"+" offers Invoice to whoever invoices; the picker lists open jobs, today\'s first, and searches every job', function () {
    $today = ServiceJob::factory()->for($this->property)->create(['brand_id' => $this->brand->id]);
    JobVisit::factory()->for($today, 'job')->create(['scheduled_start' => now('America/Vancouver')->setTime(14, 0)->utc(), 'scheduled_end' => now('America/Vancouver')->setTime(16, 0)->utc()]);
    $paid = ServiceJob::factory()->for($this->property)->create(['brand_id' => $this->brand->id, 'status' => 'paid', 'description' => 'Old paid fridge job']);

    $this->get(route('invoices.start'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('invoices/start')
        ->where('auth.can.createInvoices', true)
        ->where('jobs.0.id', $today->id)->where('jobs.0.today', true)
        ->has('jobs', 2));

    $this->get(route('invoices.start', ['search' => 'Old paid fridge']))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('jobs', 1)->where('jobs.0.id', $paid->id));

    $this->get(route('invoices.create', $today))->assertOk()->assertInertia(fn (Assert $page) => $page->component('billing/form'));
});

test('"New invoice — new customer" makes the customer, the job and the invoice on save', function () {
    $this->get(route('invoices.blank'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('billing/form')->where('newCustomer', true)->where('job', null));

    $this->post(route('invoices.store-blank'), documentPayload(['customer' => [
        'name' => 'Walk In', 'phone' => '604 555 0123', 'email' => 'walk@example.com',
        'property' => ['line1' => '9 Pine Rd', 'city' => 'Surrey', 'region' => 'BC', 'country' => 'CA'],
    ]]))->assertSessionHasNoErrors()->assertRedirect();

    $invoice = inCompany($this->company, fn () => Invoice::query()->with('job.customer', 'job.property')->sole());
    expect($invoice->job->customer->display_name)->toBe('Walk In')
        ->and($invoice->customer_id)->toBe($invoice->job->customer_id)
        ->and($invoice->job->property->line1)->toBe('9 Pine Rd')
        ->and($invoice->total)->toBe(28050);
});

test('a technician gets the Invoice item and sees only their own jobs', function () {
    $user = memberOf($this->company, UserRole::Technician);
    $this->actingAs($user)->get(route('invoices.start'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('auth.can.createInvoices', true)->has('jobs', 0));
});
