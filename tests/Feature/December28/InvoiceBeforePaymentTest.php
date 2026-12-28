<?php

use App\Enums\UserRole;
use App\Mail\DocumentMail;
use App\Mail\ReceiptMail;
use App\Models\Appliance;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JobPhoto;
use App\Models\Property;
use App\Models\ReportPhoto;
use App\Models\ServiceJob;
use App\Models\TaxRate;
use App\Support\Billing\PublicDocument;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * An invoice locked until it is paid (December 28 task): the customer sees the appliance, address, lines, prices, taxes
 * and warranty, but not the report, photos, PDF, part numbers or anything of the company's own.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['country' => 'CA', 'currency' => 'CAD', 'locale' => 'en-CA', 'warranty_terms' => 'Labour warranty covers the same repair only.']);
    $this->owner = memberOf($this->company, UserRole::Owner);
    $this->tech = memberOf($this->company, UserRole::Technician, ['name' => 'Anton Buyer']);
    $this->customer = Customer::factory()->for($this->company)->withEmail('shez@example.com')->create(['first_name' => 'Shez']);
    $property = Property::factory()->for($this->customer)->create(['line1' => '12 Main St', 'city' => 'Surrey']);
    $appliance = Appliance::factory()->for($property)->create(['type' => 'dryer', 'manufacturer' => 'Blomberg', 'model_number' => 'DV17542', 'serial_number' => 'SN-998877']);
    $this->job = ServiceJob::factory()->for($property)->withAppliances([$appliance])->create(['description' => 'No heat', 'notes' => 'Gate behind the shed']);
    $this->taxes = collect(['GST' => 5, 'PST' => 7])->map(fn (int $rate, string $name) => TaxRate::factory()->create(['company_id' => $this->company->id, 'name' => $name, 'rate' => $rate, 'is_default' => true, 'sort_order' => $rate])->id)->all();
    $this->actingAs($this->owner);
});

/** Work, a part with everything the customer must not see, a material and an internal line. */
function lockedInvoiceOf(array $overrides = []): Invoice
{
    $both = array_values(test()->taxes);
    test()->post(route('invoices.store', test()->job), documentPayload([
        'tax_rate_ids' => $both,
        'discount_type' => 'amount', 'discount_value' => '10.00',
        'items' => [
            ['description' => 'Dryer repair', 'kind' => 'service', 'quantity' => '1', 'unit_price' => '150.00', 'taxable' => true, 'tax_rate_ids' => [$both[0]]],
            ['description' => 'Thermal fuse WP3392519', 'kind' => 'part', 'quantity' => '2', 'unit_price' => '40.00', 'taxable' => true, 'tax_rate_ids' => $both,
                'part_number' => 'WP3392519', 'unit_cost' => '13.37', 'supplier' => 'Secret Supplier', 'paid_by' => test()->tech->id],
            ['description' => 'Vent tape', 'kind' => 'material', 'quantity' => '1', 'unit_price' => '5.00', 'taxable' => false],
            ['description' => 'Internal shop time', 'kind' => 'material', 'quantity' => '1', 'unit_price' => '0', 'taxable' => false, 'unit_cost' => '22.22', 'bill_to_customer' => false],
        ],
        'report' => ['enabled' => true, 'text' => 'Replaced the fuse and cleaned the vent.', 'photos' => []],
        ...$overrides,
    ]))->assertSessionHasNoErrors();

    return Invoice::withoutCompanyScope()->latest('id')->first();
}

function asCustomer(Invoice $invoice): string
{
    $token = inCompany(test()->company, fn () => PublicDocument::token($invoice->fresh()));
    app(CurrentCompany::class)->forget();
    auth()->logout();

    return $token;
}

/** Nothing of these may reach the customer in any form. */
function expectNothingPrivate(string $content): void
{
    foreach (['WP3392519', '13.37', '1337', 'Secret Supplier', 'Internal shop time', '22.22', 'Anton Buyer', 'Gate behind the shed', 'Replaced the fuse', 'DV17542', 'SN-998877'] as $private) {
        expect($content)->not->toContain($private);
    }
}

test('before payment the page has the lines, prices, taxes and warranty and nothing private', function () {
    $invoice = lockedInvoiceOf();
    $token = asCustomer($invoice);

    $response = $this->get(route('documents.public', $token))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('public/document')
        ->where('document', null)->where('report', null)
        ->where('locked.appliances', ['Blomberg Dryer'])
        ->where('locked.address', fn ($address) => str_contains($address, '12 Main St'))
        ->where('locked.groups', fn ($groups) => collect($groups)->pluck('title')->all() === ['Labour', 'Parts', 'Materials'])
        ->where('locked.groups.0.items.0.description', 'Dryer repair')
        ->where('locked.groups.0.items.0.warranty', '12 months')
        ->where('locked.groups.1.items.0.description', 'Thermal fuse')
        ->where('locked.groups.1.items.0.quantity', '2')
        ->where('locked.groups.1.items.0.warranty', '3 months')
        ->where('locked.groups.1.items.0.tax_names', array_keys($this->taxes))
        ->where('locked.groups.2.items.0.warranty', null)
        ->has('locked.taxes', 2)
        ->where('locked.discount', fn ($discount) => str_contains($discount, '10.00'))
        ->where('locked.amount_paid', null)
        ->where('locked.warranty_terms', 'Labour warranty covers the same repair only.'));
    expectNothingPrivate($response->getContent());
    expect(json_encode($response->viewData('page')['props']['locked']))->not->toContain('paid_by')->not->toContain('cost')->not->toContain('supplier')->not->toContain('part_number');

    $this->get(route('documents.public.pdf', $token))->assertNotFound();
});

test('a photo of the report cannot be opened by its direct link before payment', function () {
    $invoice = lockedInvoiceOf();
    $photo = inCompany($this->company, function () use ($invoice) {
        $photo = new JobPhoto(['kind' => 'after', 'client_uuid' => fake()->uuid(), 'taken_at' => now()]);
        $photo->forceFill(['service_job_id' => $this->job->id, 'user_id' => $this->owner->id, 'path' => 'x.jpg', 'size' => 1])->save();
        $row = new ReportPhoto;
        $row->forceFill(['job_photo_id' => $photo->id, 'position' => 1, 'reportable_type' => $invoice->getMorphClass(), 'reportable_id' => $invoice->id]);
        $row->save();

        return $row;
    });
    $token = asCustomer($invoice);

    $this->get(route('documents.public.photo', [$token, $photo->id]))->assertNotFound();
});

test('the email shows the same lines and no attachment, and nothing private', function () {
    Mail::fake();
    $invoice = lockedInvoiceOf();
    $this->post(route('invoices.send', $invoice), ['email' => 'shez@example.com', 'message' => 'Hi'])->assertSessionHasNoErrors();

    Mail::assertQueued(DocumentMail::class, function (DocumentMail $mail) {
        $html = $mail->render();
        expect($mail->attachments())->toBe([])
            ->and($html)->toContain('Blomberg Dryer', '12 Main St', 'Labour', 'Parts', 'Materials', 'Dryer repair', 'Thermal fuse', '12 months', '3 months', 'The work report, photos and PDF open here after payment.');
        expectNothingPrivate($html);

        return true;
    });
});

test('partly paid it stays locked and shows what is paid and left; paid in full everything opens at the same link', function () {
    $invoice = lockedInvoiceOf();
    $token = asCustomer($invoice);
    $this->actingAs($this->owner)->post(route('payments.store', $invoice), ['amount' => '100', 'method' => 'cash'])->assertSessionHasNoErrors();
    // The receipt of the part payment gives neither the PDF nor the part number.
    $receipt = new ReceiptMail($invoice->fresh());
    expect($receipt->attachments())->toBe([])->and($receipt->render())->not->toContain('WP3392519')->not->toContain('/pdf');
    asCustomer($invoice);

    $this->get(route('documents.public', $token))->assertInertia(fn (Assert $page) => $page
        ->where('document', null)
        ->where('locked.amount_paid', fn ($paid) => str_contains($paid, '100.00'))
        ->where('locked.amount_due', fn ($due) => str_contains($due, number_format($invoice->fresh()->balance / 100, 2))));
    $this->get(route('documents.public.pdf', $token))->assertNotFound();

    $this->actingAs($this->owner)->post(route('payments.store', $invoice), ['method' => 'cash'])->assertSessionHasNoErrors();
    asCustomer($invoice);
    $this->get(route('documents.public', $token))->assertInertia(fn (Assert $page) => $page
        ->where('locked', null)
        ->where('document.items.1.part_number', 'WP3392519')
        ->where('report.text', 'Replaced the fuse and cleaned the vent.'));
    $this->get(route('documents.public.pdf', $token))->assertOk();
});

test('an invoice already sent shows the new page by its old link and is not sent again', function () {
    Mail::fake();
    $invoice = lockedInvoiceOf();
    DB::table('invoices')->where('id', $invoice->id)->update(['public_token' => 'i'.str_repeat('a', 47), 'sent_at' => now()->subDays(10)]);
    asCustomer($invoice);

    $this->get(route('documents.public', 'i'.str_repeat('a', 47)))->assertInertia(fn (Assert $page) => $page->has('locked.groups', 3));
    Mail::assertNothingQueued();
});

test('without a single line for the customer the job description is shown as before', function () {
    $invoice = lockedInvoiceOf(['items' => [], 'discount_type' => null, 'discount_value' => null]);

    $this->get(route('documents.public', asCustomer($invoice)))->assertInertia(fn (Assert $page) => $page
        ->where('locked.groups', [])->where('locked.description', 'No heat'));
});

test('without the lock the customer sees everything as before', function () {
    $invoice = lockedInvoiceOf(['lock_until_paid' => false]);

    $this->get(route('documents.public', asCustomer($invoice)))->assertInertia(fn (Assert $page) => $page->where('locked', null)->where('document.items.1.part_number', 'WP3392519'));
});

test('the preview before sending is the customer\'s own page', function () {
    $invoice = lockedInvoiceOf();
    $this->get(route('invoices.show', $invoice))->assertInertia(fn (Assert $page) => $page->where('delivery.customer_view_url', route('invoices.customer-view', $invoice)));
    $this->get(route('invoices.customer-view', $invoice))->assertRedirect(route('documents.public', $invoice->fresh()->public_token));
    expect($invoice->fresh()->viewed_at)->toBeNull();

    // Another company cannot open it.
    $other = Company::factory()->create();
    $this->actingAs(inCompany($other, fn () => memberOf($other, UserRole::Owner)))->get(route('invoices.customer-view', $invoice))->assertNotFound();
});
