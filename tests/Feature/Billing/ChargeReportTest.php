<?php

use App\Enums\UserRole;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Payment;
use App\Support\Billing\DocumentPdf;
use App\Support\PrivateMedia;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * December 3 task, section 7: "+ Add report" on Charge reader / New charge — text and photos saved on the paid invoice
 * and in the receipt PDF.
 */
beforeEach(function () {
    Storage::fake(PrivateMedia::diskName());
    $this->company = Company::factory()->inUnitedStates()->create();
    $this->owner = memberOf($this->company, UserRole::Owner);
    Brand::factory()->create(['company_id' => $this->company->id]);
    $this->stranger = memberOf(Company::factory()->create());
    $this->actingAs($this->owner);
});

function cashCharge(): Payment
{
    $paymentId = test()->postJson(route('charges.store'), ['method' => 'cash', 'draft' => [
        'lines' => [['description' => 'Dryer repair', 'amount' => '150', 'tax_rate_ids' => []]],
        'amounts_include_tax' => false,
        'customer' => null,
    ]])->assertOk()->assertJsonPath('status', 'paid')->json('payment_id');

    return inCompany(test()->company, fn () => Payment::query()->findOrFail($paymentId));
}

test('the report typed and photographed before the charge is saved on the paid invoice', function () {
    $payment = cashCharge();

    $this->post(route('payments.report', $payment), [
        'text' => 'Replaced the drum belt.',
        'photos' => [UploadedFile::fake()->image('after.jpg', 400, 300)],
    ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('saved', true);

    $invoice = inCompany($this->company, fn () => Invoice::query()->findOrFail($payment->invoice_id));
    expect($invoice->has_report)->toBeTrue()
        ->and($invoice->report_text)->toBe('Replaced the drum belt.')
        ->and(inCompany($this->company, fn () => $invoice->reportPhotos()->count()))->toBe(1);

    // In the receipt PDF.
    expect(inCompany($this->company, fn () => DocumentPdf::render($invoice->fresh())))->toStartWith('%PDF');
});

test('an empty report changes nothing and another company cannot add one', function () {
    $payment = cashCharge();
    $this->postJson(route('payments.report', $payment), ['text' => ''])->assertOk()->assertJsonPath('saved', false);
    expect(inCompany($this->company, fn () => Invoice::query()->findOrFail($payment->invoice_id))->has_report)->toBeFalse();

    app(CurrentCompany::class)->forget();
    $this->actingAs($this->stranger);
    $this->postJson(route('payments.report', $payment), ['text' => 'x'])->assertNotFound();
});
