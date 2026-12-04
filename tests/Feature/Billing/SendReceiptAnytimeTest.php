<?php

use App\Enums\JobStatus;
use App\Enums\UserRole;
use App\Mail\ReceiptMail;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerEmail;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * "Send receipt" at any time (December 4 task): on every job, invoice and payment with a payment, any number of
 * times; the receipt covers everything paid with each payment and refunds taken off; every send is in the history.
 */
beforeEach(function () {
    $this->company = Company::factory()->inUnitedStates()->create();
    $this->owner = memberOf($this->company, UserRole::Owner);
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id, 'name' => 'Lone Star Appliance']);
    $this->customer = Customer::factory()->for($this->company)->withEmail('maria@example.com')
        ->create(['first_name' => 'Maria', 'last_name' => 'Garcia']);
    $this->job = ServiceJob::factory()->for(Property::factory()->for($this->customer))
        ->create(['brand_id' => $this->brand->id, 'status' => 'completed']);
    $this->actingAs($this->owner);

    $this->post(route('invoices.store', $this->job), documentPayload(['items' => [
        ['description' => 'Dryer repair', 'quantity' => '1', 'unit_price' => '200.00', 'taxable' => false],
    ]]))->assertSessionHasNoErrors();
    $this->invoice = inCompany($this->company, fn () => Invoice::sole());
});

function payReceiptInvoice(string $amount): void
{
    test()->post(route('payments.store', test()->invoice), ['amount' => $amount, 'method' => 'cash'])->assertSessionHasNoErrors();
}

test('no payments: no Send receipt on the job or the invoice, and it cannot be sent', function () {
    Mail::fake();

    $this->get(route('jobs.show', $this->job))->assertInertia(fn (Assert $page) => $page->where('receipt', null));
    $this->get(route('invoices.show', $this->invoice))->assertInertia(fn (Assert $page) => $page->where('delivery.receipt', null));

    $this->post(route('jobs.receipt', $this->job), ['email' => 'maria@example.com'])->assertForbidden();
    $this->post(route('invoices.receipt', $this->invoice), ['email' => 'maria@example.com'])->assertForbidden();
    Mail::assertNothingQueued();
});

test('Send receipt is on an open job with a payment and on the partly paid invoice', function () {
    inCompany($this->company, fn () => $this->job->forceFill(['status' => JobStatus::InProgress])->save());
    payReceiptInvoice('50.00');

    $this->get(route('jobs.show', $this->job))->assertInertia(fn (Assert $page) => $page
        ->where('receipt.url', route('jobs.receipt', $this->job))
        ->where('receipt.email', 'maria@example.com')
        ->where('receipt.sent', []));
    $this->get(route('invoices.show', $this->invoice))->assertInertia(fn (Assert $page) => $page
        ->where('delivery.receipt.url', route('invoices.receipt', $this->invoice)));
});

test('Send receipt is on a closed job and the fully paid invoice', function () {
    payReceiptInvoice('200.00');
    $this->post(route('jobs.close', $this->job), ['outcome' => 'repaired']);
    expect(inCompany($this->company, fn () => $this->job->fresh()->status))->toBe(JobStatus::Paid);

    $this->get(route('jobs.show', $this->job))->assertInertia(fn (Assert $page) => $page
        ->where('receipt.url', route('jobs.receipt', $this->job)));
    $this->get(route('invoices.show', $this->invoice))->assertInertia(fn (Assert $page) => $page
        ->where('delivery.receipt.url', route('invoices.receipt', $this->invoice)));
});

test('Send receipt is on the screen of a payment without a booking (New charge)', function () {
    $response = $this->postJson(route('charges.store'), [
        'method' => 'cash',
        'draft' => [
            'lines' => [['description' => 'Dryer repair', 'amount' => '112.00']],
            'amounts_include_tax' => true,
            'customer' => null,
        ],
    ])->assertOk();

    $this->get($response->json('paid_url'))->assertInertia(fn (Assert $page) => $page
        ->component('payments/paid')
        ->where('receipt.url', fn (string $url) => str_contains($url, '/receipt')));
});

test('sending queues the email and writes the history; it can be sent again; a new email is kept on the customer', function () {
    Mail::fake();
    payReceiptInvoice('200.00');

    $this->post(route('jobs.receipt', $this->job), ['email' => 'maria@example.com'])->assertSessionHasNoErrors();
    Mail::assertQueued(ReceiptMail::class, fn (ReceiptMail $mail) => $mail->hasTo('maria@example.com'));

    // Again, to a new address typed in the window.
    $this->post(route('invoices.receipt', $this->invoice), ['email' => 'Maria.New@Example.com'])->assertSessionHasNoErrors();
    Mail::assertQueued(ReceiptMail::class, 2);
    Mail::assertQueued(ReceiptMail::class, fn (ReceiptMail $mail) => $mail->hasTo('maria.new@example.com'));

    inCompany($this->company, function () {
        expect(CustomerEmail::query()->where('customer_id', $this->customer->id)->pluck('email')->all())
            ->toContain('maria@example.com', 'maria.new@example.com');
        expect(AuditLog::query()->where('action', 'invoice.receipt_sent')->count())->toBe(2);
    });

    // History on the job and the invoice; the window shows who it went to and fills in the last address.
    $this->get(route('jobs.show', $this->job))->assertInertia(fn (Assert $page) => $page
        ->where('job.receipts_sent.0.to', 'maria.new@example.com')
        ->where('job.receipts_sent.1.to', 'maria@example.com')
        ->has('job.receipts_sent.0.at')
        ->where('receipt.email', 'maria.new@example.com')
        ->has('receipt.sent', 2));
    $this->get(route('invoices.show', $this->invoice))->assertInertia(fn (Assert $page) => $page
        ->has('delivery.receipts_sent', 2)
        ->where('delivery.receipt.sent.0.to', 'maria.new@example.com'));
});

test('the receipt covers everything paid: each payment, refunds taken off', function () {
    Mail::fake();
    payReceiptInvoice('120.00');
    payReceiptInvoice('80.00');
    $this->post(route('invoices.refund', $this->invoice), ['amount' => '30.00', 'reason' => 'Goodwill'])->assertSessionHasNoErrors();

    $this->post(route('invoices.receipt', $this->invoice), ['email' => 'maria@example.com'])->assertSessionHasNoErrors();

    Mail::assertQueued(ReceiptMail::class, function (ReceiptMail $mail) {
        $mail->assertSeeInHtml('Payments');
        $mail->assertSeeInHtml('$120.00');
        $mail->assertSeeInHtml('$80.00');
        $mail->assertSeeInHtml('Refunded');
        $mail->assertSeeInHtml('$30.00');
        $mail->assertSeeInHtml('Total paid');
        $mail->assertSeeInHtml('$170.00');

        return true;
    });
});

test('a technician sends receipts for their own jobs only; Sales never', function () {
    Mail::fake();
    payReceiptInvoice('200.00');
    $tech = memberOf($this->company, UserRole::Technician);
    $sales = memberOf($this->company, UserRole::Sales);

    app(CurrentCompany::class)->forget();
    $this->actingAs($tech)->post(route('invoices.receipt', $this->invoice), ['email' => 'maria@example.com'])->assertForbidden();

    inCompany($this->company, fn () => $this->job->assignees()->sync([$tech->id]));
    inCompany($this->company, fn () => $this->job->forceFill(['assignment_is_explicit' => true])->save());
    app(CurrentCompany::class)->forget();
    $this->actingAs($tech)->get(route('jobs.show', $this->job))->assertInertia(fn (Assert $page) => $page
        ->where('receipt.url', route('jobs.receipt', $this->job)));
    $this->actingAs($tech)->post(route('jobs.receipt', $this->job), ['email' => 'maria@example.com'])->assertSessionHasNoErrors();
    Mail::assertQueued(ReceiptMail::class, 1);

    app(CurrentCompany::class)->forget();
    $this->actingAs($sales)->post(route('invoices.receipt', $this->invoice), ['email' => 'maria@example.com'])->assertForbidden();
});

test('a receipt from another company cannot be sent', function () {
    Mail::fake();
    payReceiptInvoice('200.00');

    app(CurrentCompany::class)->forget();
    $other = memberOf(Company::factory()->create(), UserRole::Owner);
    app(CurrentCompany::class)->forget();
    $this->actingAs($other)->post(route('invoices.receipt', $this->invoice), ['email' => 'x@example.com'])->assertNotFound();
    $this->actingAs($other)->post(route('jobs.receipt', $this->job), ['email' => 'x@example.com'])->assertNotFound();
    Mail::assertNothingQueued();
    expect(Payment::query()->withoutGlobalScopes()->count())->toBe(1);
});
