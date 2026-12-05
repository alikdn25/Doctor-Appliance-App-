<?php

use App\Enums\UserRole;
use App\Mail\DocumentMail;
use App\Mail\JobReportMail;
use App\Mail\ReceiptMail;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerEmail;
use App\Models\GoogleProfile;
use App\Models\Invoice;
use App\Models\JobReport;
use App\Models\Message;
use App\Models\Property;
use App\Models\ReviewRequest;
use App\Models\ServiceJob;
use App\Models\SmsAccount;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * December 5 task: send windows with the customer's emails as ticks, "Add email", and the Email / SMS channels; the
 * SMS goes through Telnyx with a link to the online page; every email typed is kept on the customer.
 */
beforeEach(function () {
    config([
        'sms.provider' => 'telnyx',
        'services.telnyx' => ['api_key' => 'KEYtest', 'base_url' => 'https://api.telnyx.com', 'public_key' => base64_encode(str_repeat('k', 32))],
    ]);
    Http::fake(['https://api.telnyx.com/v2/messages' => Http::response(['data' => ['id' => 'tx-'.uniqid()]])]);
    Mail::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-05 12:00', 'America/Vancouver'));

    $this->company = Company::factory()->create([
        'name' => 'Doctor Appliance', 'sms_mode' => 'automatic', 'timezone' => 'America/Vancouver', 'country' => 'CA', 'currency' => 'CAD',
    ]);
    $this->owner = memberOf($this->company, UserRole::Owner);
    inCompany($this->company, fn () => SmsAccount::create([
        'provider' => 'telnyx', 'account_sid' => 'profile-1', 'auth_token' => '', 'phone_number' => '+16045550100',
    ]));
    $this->profile = inCompany($this->company, fn () => GoogleProfile::create(['label' => 'Surrey', 'review_url' => 'https://g.page/r/surrey/review']));
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id, 'name' => 'Doctor Appliance', 'google_profile_id' => $this->profile->id]);
    $this->customer = Customer::factory()->for($this->company)->withEmail('maria@example.com')->withPhone('604-555-0142')
        ->create(['first_name' => 'Maria', 'last_name' => 'Garcia']);
    $this->job = ServiceJob::factory()->for(Property::factory()->for($this->customer))
        ->create(['brand_id' => $this->brand->id, 'status' => 'completed']);
    $this->actingAs($this->owner);

    $this->post(route('invoices.store', $this->job), documentPayload(['items' => [
        ['description' => 'Dryer repair', 'quantity' => '1', 'unit_price' => '200.00', 'taxable' => false],
    ]]))->assertSessionHasNoErrors();
    $this->invoice = inCompany($this->company, fn () => Invoice::sole());
});

function telnyxTexts(): array
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0])
        ->filter(fn (Request $r) => $r->url() === 'https://api.telnyx.com/v2/messages')
        ->map(fn (Request $r) => (string) $r['text'])->values()->all();
}

test('a customer with an email and a phone: Email and SMS both on, the primary email ticked', function () {
    $this->get(route('invoices.show', $this->invoice))->assertInertia(fn (Assert $page) => $page
        ->where('delivery.targets.emails.0.email', 'maria@example.com')
        ->where('delivery.targets.emails.0.checked', true)
        ->where('delivery.targets.phone', '+16045550142')
        ->where('delivery.targets.sms', true));
});

test('a customer without a phone: SMS is off', function () {
    inCompany($this->company, fn () => $this->customer->phones()->delete());

    $this->get(route('invoices.show', $this->invoice))->assertInertia(fn (Assert $page) => $page
        ->where('delivery.targets.phone', null)
        ->where('delivery.targets.sms', false));
});

test('the invoice goes to two emails; the new one is kept on the customer', function () {
    $this->post(route('invoices.send', $this->invoice), [
        'emails' => ['maria@example.com', 'Juan@Example.com'],
        'channels' => ['email'],
        'message' => 'Your invoice',
    ])->assertSessionHasNoErrors();

    Mail::assertQueued(DocumentMail::class, 2);
    Mail::assertQueued(DocumentMail::class, fn ($mail) => $mail->hasTo('juan@example.com'));
    expect(inCompany($this->company, fn () => CustomerEmail::query()->where('customer_id', $this->customer->id)->pluck('email')->sort()->values()->all()))
        ->toBe(['juan@example.com', 'maria@example.com']);

    // Both addresses are offered next time.
    $this->get(route('invoices.show', $this->invoice))->assertInertia(fn (Assert $page) => $page
        ->has('delivery.targets.emails', 2));
});

test('the invoice by SMS goes through Telnyx with the online page link and the review line', function () {
    $this->post(route('invoices.send', $this->invoice), ['channels' => ['sms']])->assertSessionHasNoErrors();

    Mail::assertNothingQueued();
    $message = inCompany($this->company, fn () => Message::query()->where('channel', Message::SMS)->sole());
    expect($message->to)->toBe('+16045550142')
        ->and($message->from)->toBe('+16045550100')
        ->and($message->body)->toContain(route('invoices.open', inCompany($this->company, fn () => $this->invoice->fresh()->public_token)))
        ->and($message->body)->toContain('Google review')
        ->and($message->body)->toContain('/r/');
    expect(telnyxTexts())->toHaveCount(1);
    expect(inCompany($this->company, fn () => $this->invoice->fresh()->sent_to))->toBe('+16045550142');
});

test('email and SMS at once', function () {
    $this->post(route('invoices.send', $this->invoice), [
        'emails' => ['maria@example.com'], 'channels' => ['email', 'sms'], 'message' => 'Your invoice',
    ])->assertSessionHasNoErrors();

    Mail::assertQueued(DocumentMail::class, 1);
    expect(inCompany($this->company, fn () => Message::query()->where('channel', Message::SMS)->count()))->toBe(1);
});

test('nothing ticked is refused', function () {
    $this->post(route('invoices.send', $this->invoice), ['channels' => [], 'message' => 'x'])->assertSessionHasErrors('channels');
    $this->post(route('invoices.send', $this->invoice), ['emails' => [], 'channels' => ['email'], 'message' => 'x'])->assertSessionHasErrors('emails');
    Mail::assertNothingQueued();
});

test('the receipt goes to two emails and by SMS; history and a new booking get the email', function () {
    $this->post(route('payments.store', $this->invoice), ['amount' => '200.00', 'method' => 'cash'])->assertSessionHasNoErrors();

    $this->post(route('invoices.receipt', $this->invoice), [
        'emails' => ['maria@example.com', 'office@garcia.test'], 'channels' => ['email', 'sms'],
    ])->assertSessionHasNoErrors();

    Mail::assertQueued(ReceiptMail::class, 2);
    $sms = inCompany($this->company, fn () => Message::query()->where('channel', Message::SMS)->sole());
    expect($sms->body)->toContain('$200.00')->and($sms->body)->toContain('Google review');
    $history = inCompany($this->company, fn () => AuditLog::query()->where('action', 'invoice.receipt_sent')->pluck('changes')->pluck('to')->all());
    expect($history)->toContain('maria@example.com', 'office@garcia.test', 'SMS +16045550142');

    // The email typed there is on the customer, and a new booking fills it in.
    $found = $this->getJson(route('jobs.lookup', ['search' => '5550142', 'by' => 'phone']))->json('customers');
    expect($found[0]['email'])->toBe('maria@example.com');
    expect(inCompany($this->company, fn () => $this->customer->emails()->pluck('email')->all()))->toContain('office@garcia.test');
});

test('the review request goes by SMS with the location link, and the reminder follows by SMS', function () {
    $this->post(route('payments.store', $this->invoice), ['amount' => '200.00', 'method' => 'cash'])->assertSessionHasNoErrors();
    $this->post(route('jobs.close', $this->job), ['outcome' => 'repaired']);

    $this->post(route('jobs.review-request', $this->job), [
        'google_profile_id' => $this->profile->id, 'channels' => ['sms'],
    ])->assertSessionHasNoErrors();

    $sms = inCompany($this->company, fn () => Message::query()->where('channel', Message::SMS)->where('kind', 'review_request')->sole());
    expect($sms->body)->toContain('Google review')->and($sms->body)->toContain('/r/');
    expect(inCompany($this->company, fn () => ReviewRequest::sole()->channel))->toBe('sms');

    $this->travel(2)->days();
    $this->artisan('reviews:send-reminders')->assertSuccessful();
    expect(inCompany($this->company, fn () => Message::query()->where('channel', Message::SMS)->where('kind', 'review_request')->count()))->toBe(2);
});

test('the report goes to two emails and by SMS with its page link', function () {
    $report = inCompany($this->company, function () {
        $report = new JobReport;
        $report->forceFill(['service_job_id' => $this->job->id, 'public_token' => 'tok'.str_repeat('x', 37), 'description' => 'Replaced belt'])->save();

        return $report;
    });

    $this->post(route('jobs.reports.send', $report), [
        'emails' => ['maria@example.com', 'juan@example.com'], 'channels' => ['email', 'sms'],
    ])->assertSessionHasNoErrors();

    Mail::assertQueued(JobReportMail::class, 2);
    $sms = inCompany($this->company, fn () => Message::query()->where('channel', Message::SMS)->sole());
    expect($sms->body)->toContain(route('reports.public', $report->public_token));
});
