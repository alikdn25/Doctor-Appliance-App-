<?php

use App\Enums\UserRole;
use App\Mail\BookingConfirmationMail;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Message;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\SmsAccount;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * Send Booking Confirmation: by email or SMS to the customer (the one who pays); the tenant gets their own SMS without the policy.
 */
beforeEach(function () {
    config(['services.twilio' => [
        'account_sid' => 'ACmaster', 'auth_token' => 'master-token',
        'base_url' => 'https://api.twilio.com', 'messaging_url' => 'https://messaging.twilio.com',
    ]]);
    Http::fake(['https://api.twilio.com/2010-04-01/Accounts/ACsub/Messages.json' => Http::response(['sid' => 'SM1', 'status' => 'queued'], 201)]);
    Mail::fake();
    $this->travelTo(CarbonImmutable::parse('2026-10-14 12:00', 'America/Vancouver'));

    $this->company = Company::factory()->create(['sms_mode' => 'automatic', 'country' => 'CA', 'timezone' => 'America/Vancouver']);
    $this->owner = memberOf($this->company);
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id, 'name' => 'Doctor Appliance']);
    $this->customer = Customer::factory()->for($this->company)->withPhone('604-555-0142')->withEmail('payer@example.com')
        ->create(['first_name' => 'Paula', 'last_name' => 'Payer']);
    $this->property = Property::factory()->for($this->customer)->create([
        'line1' => '500 Rental Ave', 'city' => 'Surrey', 'site_contact_name' => 'Tina Tenant', 'site_contact_phone' => '+16045550177',
    ]);
    $this->job = ServiceJob::factory()->for($this->property)->withVisit($this->owner, [
        'scheduled_start' => CarbonImmutable::parse('2026-10-15 09:00', 'America/Vancouver')->utc(),
        'scheduled_end' => CarbonImmutable::parse('2026-10-15 11:00', 'America/Vancouver')->utc(),
    ])->create(['brand_id' => $this->brand->id]);
    inCompany($this->company, fn () => SmsAccount::create([
        'provider' => 'twilio', 'account_sid' => 'ACsub', 'auth_token' => 'sub-token', 'phone_number' => '+16045550100',
    ]));
    $this->actingAs($this->owner);
});

test('the preview names the day, window and address and says how it goes', function () {
    $this->getJson(route('jobs.booking-confirmation.show', $this->job))
        ->assertOk()
        ->assertJsonPath('channel', 'sms')
        ->assertJsonPath('to', '+16045550142')
        ->assertJsonPath('reason', null)
        ->assertJson(fn ($json) => $json->where('body', fn (string $body) => str_contains($body, 'Hi Paula')
            && str_contains($body, 'Doctor Appliance')
            && str_contains($body, 'Thursday, October 15')
            && str_contains($body, '9:00 a.m. - 11:00 a.m.')
            && str_contains($body, '500 Rental Ave'))->etc());
});

test('Resend goes by SMS to the customer\'s phone; the tenant gets their own text (December 7 task)', function () {
    $this->post(route('jobs.booking-confirmation.send', $this->job))->assertSessionHasNoErrors();

    $message = inCompany($this->company, fn () => Message::query()->where('channel', Message::SMS)->where('to_tenant', false)->sole());
    expect($message->kind->value)->toBe('booking_confirmation')
        ->and($message->to)->toBe('+16045550142')
        ->and($message->channel)->toBe(Message::SMS);
    Http::assertSent(fn (Request $request) => $request['To'] === '+16045550142');
    Http::assertSent(fn (Request $request) => ($request['To'] ?? null) === '+16045550177');
});

test('when a text cannot go it is emailed instead', function () {
    inCompany($this->company, fn () => $this->customer->phones()->update(['sms_opted_out_at' => now()]));

    $this->getJson(route('jobs.booking-confirmation.show', $this->job))
        ->assertJsonPath('channel', 'email')->assertJsonPath('to', 'payer@example.com')
        ->assertJsonPath('reason', __('messages.blocked.opted_out'));
    $this->post(route('jobs.booking-confirmation.send', $this->job))->assertSessionHasNoErrors();

    $message = inCompany($this->company, fn () => Message::query()->where('to_tenant', false)->sole());
    expect($message->channel)->toBe(Message::EMAIL)->and($message->to)->toBe('payer@example.com');
    Mail::assertQueued(BookingConfirmationMail::class, fn (BookingConfirmationMail $mail) => $mail->hasTo('payer@example.com'));
});

test('without a phone that can be texted or an email nothing goes and the reason is said', function () {
    inCompany($this->company, function () {
        $this->customer->phones()->update(['sms_opted_out_at' => now()]);
        $this->customer->emails()->delete();
    });

    $this->getJson(route('jobs.booking-confirmation.show', $this->job))->assertJsonPath('channel', null);
    $this->post(route('jobs.booking-confirmation.send', $this->job));

    // Only the tenant's own text goes; nothing to the customer.
    expect(inCompany($this->company, fn () => Message::query()->where('to_tenant', false)->count()))->toBe(0);
    expect(session('inertia.flash_data.toast.type'))->toBe('error');
    Mail::assertNothingQueued();
});

test('with SMS off no text goes; the email still does', function () {
    $this->company->update(['sms_mode' => 'off']);

    $this->getJson(route('jobs.booking-confirmation.show', $this->job))
        ->assertJsonPath('channel', 'email')->assertJsonPath('reason', __('jobs.confirmation.sms_off'));
    $this->post(route('jobs.booking-confirmation.send', $this->job));

    expect(inCompany($this->company, fn () => Message::query()->pluck('channel')->all()))->toBe([Message::EMAIL]);
    Mail::assertQueued(BookingConfirmationMail::class);
    Http::assertNothingSent();
});

test('from the technician\'s phone the page opens the messages app with the text', function () {
    $this->company->update(['sms_mode' => 'technician_phone']);

    $this->getJson(route('jobs.booking-confirmation.show', $this->job))
        ->assertJsonPath('channel', 'phone')->assertJsonPath('to', '+16045550142');
    Http::assertNothingSent();
});

test('another company\'s job is not found and a collector cannot send', function () {
    $stranger = memberOf(Company::factory()->create());
    $collector = memberOf($this->company, UserRole::Collector);
    $this->actingAs($stranger)->getJson(route('jobs.booking-confirmation.show', $this->job))->assertNotFound();
    $this->actingAs($stranger)->post(route('jobs.booking-confirmation.send', $this->job))->assertNotFound();

    $this->actingAs($collector)->post(route('jobs.booking-confirmation.send', $this->job))->assertForbidden();
    expect(inCompany($this->company, fn () => Message::query()->count()))->toBe(0);
});
