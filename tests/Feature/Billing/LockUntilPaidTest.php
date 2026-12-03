<?php

use App\Actions\Billing\SendDocument;
use App\Enums\UserRole;
use App\Mail\DocumentMail;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Support\Billing\Money;
use App\Support\Billing\PublicDocument;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->company = Company::factory()->inUnitedStates()->create();
    $this->owner = memberOf($this->company, UserRole::Owner);
    $customer = Customer::factory()->for($this->company)->withEmail('maria@example.com')->create(['first_name' => 'Maria']);
    $this->job = ServiceJob::factory()->for(Property::factory()->for($customer)->state(['country' => 'US']))->create();
    $this->actingAs($this->owner);
});

function lockedInvoice(object $test, array $overrides = []): Invoice
{
    $test->post(route('invoices.store', $test->job), documentPayload($overrides))->assertSessionHasNoErrors();

    return inCompany($test->company, fn () => Invoice::sole());
}

test('a new invoice is locked until paid by default and the checkbox turns it off', function () {
    $invoice = lockedInvoice($this);
    expect($invoice->lock_until_paid)->toBeTrue();

    $this->put(route('invoices.update', $invoice), documentPayload(['lock_until_paid' => false]))->assertSessionHasNoErrors();
    expect($invoice->fresh()->lock_until_paid)->toBeFalse();
});

test('a locked invoice gives no PDF and no lines online until it is paid in full', function () {
    $invoice = lockedInvoice($this);
    $token = inCompany($this->company, fn () => PublicDocument::token($invoice));
    app(CurrentCompany::class)->forget();
    auth()->logout();

    $this->get(route('documents.public', $token))->assertInertia(fn (Assert $page) => $page
        ->component('public/document')
        ->where('document', null)
        ->where('report', null)
        ->where('locked.number', $invoice->number)
        ->where('locked.amount_due', '$280.50')
        ->missing('locked.items'));
    $this->get(route('documents.public.pdf', $token))->assertNotFound();

    // Paid in full: the whole invoice and the PDF.
    $this->actingAs($this->owner);
    $this->post(route('payments.store', $invoice), ['amount' => '280.50', 'method' => 'cash'])->assertSessionHasNoErrors();
    app(CurrentCompany::class)->forget();
    auth()->logout();

    $this->get(route('documents.public', $token))->assertInertia(fn (Assert $page) => $page
        ->where('locked', null)
        ->where('document.number', $invoice->number));
    $this->get(route('documents.public.pdf', $token))->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

test('a partly paid locked invoice stays locked', function () {
    $invoice = lockedInvoice($this);
    $this->post(route('payments.store', $invoice), ['amount' => '100', 'method' => 'cash'])->assertSessionHasNoErrors();
    $token = inCompany($this->company, fn () => PublicDocument::token($invoice));
    app(CurrentCompany::class)->forget();

    $this->get(route('documents.public', $token))->assertInertia(fn (Assert $page) => $page->where('locked.amount_due', '$180.50'));
    $this->get(route('documents.public.pdf', $token))->assertNotFound();
});

test('the email of a locked invoice carries only the payment link, no PDF', function () {
    Mail::fake();
    $invoice = lockedInvoice($this);

    $this->post(route('invoices.send', $invoice), ['email' => 'maria@example.com', 'message' => 'Hi Maria'])->assertSessionHasNoErrors();

    Mail::assertQueued(DocumentMail::class, fn (DocumentMail $mail) => $mail->attachments() === []
        && str_contains($mail->render(), route('invoices.open', $invoice->fresh()->public_token)));
});

test('an unlocked invoice behaves as before: lines online and the PDF attached', function () {
    Mail::fake();
    $invoice = lockedInvoice($this, ['lock_until_paid' => false]);

    $this->post(route('invoices.send', $invoice), ['email' => 'maria@example.com', 'message' => 'Hi'])->assertSessionHasNoErrors();
    Mail::assertQueued(DocumentMail::class, fn (DocumentMail $mail) => count($mail->attachments()) === 1);

    $token = $invoice->fresh()->public_token;
    app(CurrentCompany::class)->forget();
    $this->get(route('documents.public.pdf', $token))->assertOk();
});

test('the email of a locked unpaid invoice says nothing about an attachment, on Send and Resend', function () {
    Mail::fake();
    $invoice = lockedInvoice($this);
    $message = inCompany($this->company, fn () => SendDocument::defaultMessage($invoice->fresh()));
    $total = inCompany($this->company, fn () => Money::format($invoice->fresh()->total, $invoice->currency, $this->company->locale));

    expect($message)
        ->toContain("Your invoice {$invoice->number} for {$total} is ready.\n\nYou can pay it securely online using the button below. The full invoice with the work report and photos will be available after payment.")
        ->not->toContain('attached');

    // Send, then Resend.
    $this->post(route('invoices.send', $invoice), ['email' => 'maria@example.com', 'message' => $message])->assertSessionHasNoErrors();
    $this->post(route('invoices.send', $invoice), ['email' => 'maria@example.com', 'message' => $message])->assertSessionHasNoErrors();

    Mail::assertQueued(DocumentMail::class, 2);
    Mail::assertQueued(DocumentMail::class, fn (DocumentMail $mail) => $mail->attachments() === []
        && ! str_contains(mb_strtolower($mail->render()), 'attached')
        && str_contains($mail->render(), 'The full invoice with the work report and photos will be available after payment.'));
});

test('an invoice without the lock keeps the usual text with the PDF attached', function () {
    $invoice = lockedInvoice($this, ['lock_until_paid' => false]);
    $message = inCompany($this->company, fn () => SendDocument::defaultMessage($invoice->fresh()));

    expect($message)->toContain("Please find invoice {$invoice->number} for")->toContain('attached.')
        ->not->toContain('available after payment');
});
