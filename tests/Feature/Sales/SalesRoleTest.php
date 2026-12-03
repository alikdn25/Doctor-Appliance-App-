<?php

use App\Enums\InvoiceStatus;
use App\Enums\UserRole;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\TaxRate;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Sales role (December 3 task, section 3): own customers, estimates and invoices only; send and remind; never take
 * or mark a payment, refund, change a paid invoice, delete, or open the office screens.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['country' => 'CA', 'currency' => 'CAD', 'works_alone' => false]);
    $this->owner = memberOf($this->company, UserRole::Owner);
    $this->sales = memberOf($this->company, UserRole::Sales, ['name' => 'Sam Sales']);
    $this->otherSales = memberOf($this->company, UserRole::Sales);
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);
    TaxRate::factory()->create(['company_id' => $this->company->id, 'name' => 'GST', 'rate' => 5, 'is_default' => true]);
});

function salesInvoice($by, ?Customer $customer = null): Invoice
{
    $customer ??= Customer::factory()->for(test()->company)->create();
    $job = ServiceJob::factory()->for(Property::factory()->for($customer))->create(['brand_id' => test()->brand->id, 'created_by' => $by->id]);
    $invoice = Invoice::factory()->create(['service_job_id' => $job->id, 'currency' => 'CAD']);
    $invoice->forceFill(['created_by' => $by->id, 'total' => 10000, 'subtotal' => 10000, 'balance' => 10000])->save();

    return $invoice;
}

test('the owner can give the Sales role in Team', function () {
    $this->actingAs($this->owner)->get(route('team.index'))->assertInertia(fn (Assert $page) => $page
        ->where('roles', fn ($roles) => collect($roles)->pluck('value')->contains('sales')));
    $this->post(route('team.store'), ['name' => 'New Sales', 'email' => 'ns@example.com', 'role' => 'sales'])->assertRedirect(route('team.index'));
});

test('sales adds a customer and makes an invoice and an estimate for them', function () {
    $this->actingAs($this->sales)->post(route('customers.store'), [
        'type' => 'residential', 'first_name' => 'Ann', 'last_name' => 'Buyer',
        'phones' => [['number' => '(604) 555-0101', 'label' => 'mobile', 'is_primary' => true]],
    ])->assertRedirect();
    $ann = Customer::query()->withoutGlobalScopes()->where('first_name', 'Ann')->sole();
    expect($ann->created_by)->toBe($this->sales->id);

    $this->post(route('customers.sales-document', $ann), ['kind' => 'invoice'])->assertRedirect();
    $job = ServiceJob::query()->withoutGlobalScopes()->where('customer_id', $ann->id)->sole();
    $this->get(route('invoices.create', $job))->assertOk();
    $this->post(route('invoices.store', $job), [
        'issued_on' => now()->toDateString(), 'items' => [['description' => 'Install', 'quantity' => 1, 'unit_price' => '100.00', 'kind' => 'service']],
    ])->assertSessionHasNoErrors();
    expect(Invoice::query()->withoutGlobalScopes()->where('service_job_id', $job->id)->sole()->created_by)->toBe($this->sales->id);

    $this->post(route('customers.sales-document', $ann), ['kind' => 'estimate'])->assertRedirect();
});

test('sales does not see other invoices and cannot take or mark a payment', function () {
    $mine = salesInvoice($this->sales);
    $theirs = salesInvoice($this->otherSales);
    $owners = salesInvoice($this->owner);

    $this->actingAs($this->sales);
    $this->get(route('invoices.index', ['status' => 'all']))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('invoices.data', 1)->where('invoices.data.0.id', $mine->id));
    $this->get(route('invoices.show', $theirs))->assertForbidden();
    $this->get(route('invoices.show', $owners))->assertForbidden();
    $this->get(route('invoices.show', $mine))->assertOk()->assertInertia(fn (Assert $page) => $page->where('can.recordPayment', false));

    $this->post(route('payments.store', $mine), ['amount' => '100.00', 'method' => 'cash', 'received_at' => now()->toDateString()])->assertForbidden();
    $this->get(route('invoices.take-payment', $mine))->assertForbidden();
    $this->post(route('invoices.payment-link', $mine))->assertForbidden();
    $this->post(route('invoices.void', $mine), ['reason' => 'x'])->assertForbidden();
    expect($mine->refresh()->amount_paid)->toBe(0);
});

test('sales cannot change a paid invoice', function () {
    $mine = salesInvoice($this->sales);
    $mine->forceFill(['status' => InvoiceStatus::Paid, 'amount_paid' => 10000, 'balance' => 0, 'paid_at' => now()])->save();
    $this->actingAs($this->sales)->get(route('invoices.edit', $mine))->assertForbidden();
});

test('sales sees only own customers and is linked to an existing customer by phone without a duplicate', function () {
    $existing = Customer::factory()->for($this->company)->create(['first_name' => 'Old', 'notes' => 'VIP gate code 1234']);
    inCompany($this->company, fn () => $existing->phones()->create(['number' => '+16045550199', 'label' => 'mobile', 'is_primary' => true]));
    $other = Customer::factory()->for($this->company)->create(['first_name' => 'Hidden']);

    $this->actingAs($this->sales)->get(route('customers.index'))->assertInertia(fn (Assert $page) => $page->has('customers.data', 0));
    $this->get(route('customers.show', $other))->assertForbidden();

    $this->post(route('customers.store'), [
        'type' => 'residential', 'first_name' => 'Typed',
        'phones' => [['number' => '604-555-0199', 'label' => 'mobile', 'is_primary' => true]],
    ])->assertRedirect(route('customers.show', $existing));
    expect(Customer::query()->withoutGlobalScopes()->where('first_name', 'Typed')->exists())->toBeFalse();
    $this->get(route('customers.index'))->assertInertia(fn (Assert $page) => $page->has('customers.data', 1));
    $this->get(route('customers.show', $existing))->assertOk()->assertInertia(fn (Assert $page) => $page->has('history', 0)->has('invoices', 0));
    $this->delete(route('customers.destroy', $existing))->assertForbidden();
});

test('sales cannot open office screens', function () {
    $this->actingAs($this->sales);
    foreach (['calendar', 'jobs.index', 'team.index', 'statistics.index', 'expenses-hub', 'company.settings.edit', 'brands.index', 'charges.create', 'trips.index'] as $route) {
        $this->get(route($route))->assertForbidden();
    }
    // Today is not theirs: the start screen sends them on to their invoices.
    $this->get(route('jobs.mine'))->assertRedirect(route('invoices.index'));
});

test('sales texts only own customers', function () {
    $this->company->forceFill(['sms_mode' => 'automatic'])->save();
    $stranger = Customer::factory()->for($this->company)->create();
    inCompany($this->company, fn () => $stranger->phones()->create(['number' => '+16045550177', 'label' => 'mobile', 'is_primary' => true]));

    $this->actingAs($this->sales)->post(route('messages.send'), ['phone' => '+16045550177', 'body' => 'Hi'])->assertForbidden();
    $this->post(route('messages.send'), ['phone' => '+16045550111', 'body' => 'Hi'])->assertForbidden();
});

test('the owner sees created by and filters invoices by it', function () {
    salesInvoice($this->sales);
    salesInvoice($this->otherSales);
    $this->actingAs($this->owner)->get(route('invoices.index', ['status' => 'all', 'created_by' => $this->sales->id]))
        ->assertInertia(fn (Assert $page) => $page->has('invoices.data', 1)->where('invoices.data.0.created_by_name', 'Sam Sales')
            ->where('creators', fn ($c) => collect($c)->pluck('label')->contains('Sam Sales')));
});
