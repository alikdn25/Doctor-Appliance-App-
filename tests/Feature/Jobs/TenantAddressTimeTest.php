<?php

use App\Mail\BookingConfirmationMail;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\JobVisit;
use App\Models\Message;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\SmsAccount;
use App\Models\SmsRegistration;
use App\Support\Jobs\SpokenTime;
use App\Support\Locale\UnitAddress;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fakes\FakeAiTransport;

/**
 * December 7 task: the tenant in a booking (the customer is the landlord who pays), unit-first addresses
 * ("67-9715 161 St") and the exact time asked for in Quick booking.
 */
beforeEach(function () {
    config(['services.twilio' => [
        'account_sid' => 'ACmaster', 'auth_token' => 'master-token',
        'base_url' => 'https://api.twilio.com', 'messaging_url' => 'https://messaging.twilio.com',
    ]]);
    Http::fake(['https://api.twilio.com/2010-04-01/Accounts/ACsub/Messages.json' => Http::response(['sid' => 'SM'.uniqid(), 'status' => 'queued'], 201)]);
    Mail::fake();
    $this->travelTo(CarbonImmutable::parse('2026-10-14 12:00', 'America/Vancouver'));

    $this->company = Company::factory()->create(['sms_mode' => 'automatic', 'country' => 'CA', 'timezone' => 'America/Vancouver']);
    $this->owner = memberOf($this->company, attributes: ['name' => 'Tom Fixer']);
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id, 'name' => 'Doctor Appliance']);
    $this->landlord = Customer::factory()->for($this->company)->withPhone('604-555-0142')->withEmail('landlord@example.com')
        ->create(['first_name' => 'Larry', 'last_name' => 'Landlord']);
    $this->property = Property::factory()->for($this->landlord)->create([
        'line1' => '9715 161 St', 'unit' => '67', 'city' => 'Surrey', 'region' => 'BC', 'country' => 'CA',
        'site_contact_name' => 'Tina Tenant', 'site_contact_phone' => '604-555-0177', 'site_contact_email' => 'Tina@Example.com',
    ]);
    $this->job = ServiceJob::factory()->for($this->property)->withVisit($this->owner, [
        'scheduled_start' => CarbonImmutable::parse('2026-10-15 13:00', 'America/Vancouver')->utc(),
        'scheduled_end' => CarbonImmutable::parse('2026-10-15 15:00', 'America/Vancouver')->utc(),
    ])->create(['brand_id' => $this->brand->id, 'status' => 'scheduled']);
    inCompany($this->company, fn () => SmsAccount::create([
        'provider' => 'twilio', 'account_sid' => 'ACsub', 'auth_token' => 'sub-token', 'phone_number' => '+16045550100',
    ]));
    inCompany($this->company, fn () => SmsRegistration::create(['status' => 'approved']));
    $this->actingAs($this->owner);
});

function tenantMessages(Company $company)
{
    return inCompany($company, fn () => Message::query()->orderBy('id')->get());
}

function tenantBooking(array $overrides = []): array
{
    return array_replace_recursive([
        'quick_booking' => true,
        'brand_id' => test()->brand->id,
        'job_type' => 'repair',
        'new_customer_mode' => true,
        'new_customer' => [
            'first_name' => 'Pat', 'last_name' => 'Owner', 'phone' => '+16045550111', 'email' => 'pat@example.com',
            'property' => ['line1' => '500 Rental Ave', 'city' => 'Surrey', 'country' => 'CA'],
        ],
        'occupant' => ['enabled' => true, 'name' => 'Rita Renter', 'phone' => '(604) 555-0133', 'email' => 'Rita@Example.com', 'access_notes' => 'Side door'],
        'add_visit' => true,
        'visit' => ['date' => '2026-10-20', 'start_time' => '09:00', 'end_time' => '11:00', 'assignee_ids' => [test()->owner->id]],
        'draft' => true,
    ], $overrides);
}

/** A full Quick booking answer of the AI with the given fields changed. */
function tenantQuickAnswer(array $fields = []): array
{
    return array_merge([
        'first_name' => 'Larry', 'last_name' => 'Landlord', 'phone' => '6045550142', 'email' => '',
        'address' => ['line1' => '', 'city' => '', 'region' => '', 'postal_code' => ''],
        'unit' => '', 'buzzer' => '', 'appliance_type' => 'washer', 'brand' => '', 'model' => '', 'serial_number' => '',
        'problem' => 'Washer not draining', 'date' => '', 'arrival_now' => false, 'arrival_start' => '', 'arrival_end' => '',
        'notes' => '', 'tenant_name' => '', 'tenant_phone' => '', 'tenant_email' => '', 'parts' => [], 'uncertain_fields' => [],
    ], $fields);
}

// ── Tenant ──────────────────────────────────────────────────────────────────────────────────────────────────────────

test('a booking saves the tenant (name, phone, email, access note) with the landlord\'s address', function () {
    $this->post(route('jobs.store'), tenantBooking())->assertSessionHasNoErrors();

    inCompany($this->company, function () {
        $job = ServiceJob::with(['customer', 'property'])->latest('id')->first();

        expect($job->customer->display_name)->toBe('Pat Owner')
            ->and($job->property->site_contact_name)->toBe('Rita Renter')
            ->and($job->property->site_contact_phone)->toBe('+16045550133')
            ->and($job->property->site_contact_email)->toBe('rita@example.com')
            ->and($job->property->access_notes)->toBe('Side door');
    });
});

test('the tenant comes back with the address on the next booking, and can be changed or removed', function () {
    $this->getJson(route('jobs.lookup', ['search' => '6045550142', 'by' => 'phone']))->assertOk()
        ->assertJsonPath('customers.0.properties.0.occupant.name', 'Tina Tenant')
        ->assertJsonPath('customers.0.properties.0.occupant.phone', '+16045550177')
        ->assertJsonPath('customers.0.properties.0.occupant.email', 'tina@example.com');

    // Changed on the next booking of the same address.
    $this->post(route('jobs.store'), tenantBooking([
        'new_customer_mode' => false, 'customer_id' => $this->landlord->id, 'property_id' => $this->property->id,
        'occupant' => ['enabled' => true, 'name' => 'Nora New', 'phone' => '604 555 0188', 'email' => '', 'access_notes' => ''],
    ]))->assertSessionHasNoErrors();
    expect(inCompany($this->company, fn () => $this->property->fresh()->only(['site_contact_name', 'site_contact_phone', 'site_contact_email'])))
        ->toBe(['site_contact_name' => 'Nora New', 'site_contact_phone' => '+16045550188', 'site_contact_email' => null]);

    // Removed in the job's edit sheet.
    $this->put(route('jobs.details', $this->job), ['occupant' => ['enabled' => false]])->assertSessionHasNoErrors();
    expect(inCompany($this->company, fn () => $this->property->fresh()->hasTenant()))->toBeFalse();
});

test('the edit sheet changes the tenant; a tenant phone that cannot be read is saved as typed', function () {
    $this->put(route('jobs.details', $this->job), ['occupant' => ['enabled' => true, 'name' => 'Ted', 'phone' => '12', 'email' => '']])
        ->assertSessionHasNoErrors();
    expect(inCompany($this->company, fn () => $this->property->fresh()->site_contact_phone))->toBe('12');

    $this->put(route('jobs.details', $this->job), ['occupant' => ['enabled' => true, 'name' => 'Ted Tenant', 'phone' => '(778) 555-0101', 'email' => 'ted@example.com', 'access_notes' => 'Code 12']])
        ->assertSessionHasNoErrors();

    expect(inCompany($this->company, fn () => $this->property->fresh()->only(['site_contact_name', 'site_contact_phone', 'site_contact_email', 'access_notes'])))
        ->toBe(['site_contact_name' => 'Ted Tenant', 'site_contact_phone' => '+17785550101', 'site_contact_email' => 'ted@example.com', 'access_notes' => 'Code 12']);
});

test('job cards show the tenant and Call rings the tenant; the landlord\'s phone stays for "Call landlord"', function () {
    $this->get(route('jobs.mine', ['date' => '2026-10-15']))->assertInertia(fn (Assert $page) => $page
        ->where('visits.0.job.tenant', ['name' => 'Tina Tenant', 'phone' => '+16045550177'])
        ->where('visits.0.job.phone', '+16045550142'));

    $this->get(route('jobs.show', $this->job))->assertInertia(fn (Assert $page) => $page
        ->where('job.property.site_contact_name', 'Tina Tenant')
        ->where('job.property.site_contact_phone', '+16045550177')
        ->where('job.property.site_contact_email', 'tina@example.com'));

    // Without a tenant the card has none (Call rings the customer, as before).
    inCompany($this->company, fn () => $this->property->update(['site_contact_name' => null, 'site_contact_phone' => null, 'site_contact_email' => null]));
    $this->get(route('jobs.mine', ['date' => '2026-10-15']))->assertInertia(fn (Assert $page) => $page
        ->where('visits.0.job.tenant', null));
});

test('On my way and the visit reminder go to the tenant by SMS; without a tenant to the customer', function () {
    $visit = inCompany($this->company, fn () => JobVisit::sole());

    $this->post(route('visits.on-my-way', $visit))->assertSessionHasNoErrors();
    $onMyWay = tenantMessages($this->company)->last();
    expect($onMyWay)->kind->value->toBe('on_my_way')->channel->toBe('sms')->to->toBe('+16045550177')->to_tenant->toBeTrue()
        ->customer_id->toBe($this->landlord->id)->service_job_id->toBe($this->job->id)
        ->and($onMyWay->body)->toStartWith('Hi Tina,');

    // The reminder the day before.
    $visit->refresh()->forceFill(['status' => 'scheduled', 'reminder_sent_at' => null])->save();
    $this->travelTo(CarbonImmutable::parse('2026-10-14 17:05', 'America/Vancouver'));
    $this->artisan('messages:send-visit-reminders')->assertSuccessful();
    expect(tenantMessages($this->company)->last())->kind->value->toBe('visit_reminder')->to->toBe('+16045550177')->to_tenant->toBeTrue();

    // No tenant: the customer, as before.
    inCompany($this->company, fn () => $this->property->update(['site_contact_name' => null, 'site_contact_phone' => null, 'site_contact_email' => null]));
    $visit->refresh()->forceFill(['status' => 'scheduled'])->save();
    $this->post(route('visits.on-my-way', $visit))->assertSessionHasNoErrors();
    expect(tenantMessages($this->company)->last())->to->toBe('+16045550142')->to_tenant->toBeFalse();
});

test('the booking confirmation goes to the landlord (SMS and email, with the $85 policy) and to the tenant (SMS without it)', function () {
    $this->post(route('jobs.booking-confirmation.send', $this->job))->assertSessionHasNoErrors();

    $messages = tenantMessages($this->company)->where('kind.value', 'booking_confirmation');
    $landlordSms = $messages->first(fn (Message $m) => $m->channel === 'sms' && ! $m->to_tenant);
    $tenantSms = $messages->first(fn (Message $m) => $m->to_tenant);

    expect($landlordSms->to)->toBe('+16045550142')
        ->and($landlordSms->body)->toContain('Hi Larry')->toContain('$85')
        ->and($tenantSms->to)->toBe('+16045550177')->and($tenantSms->channel)->toBe('sms')
        ->and($tenantSms->body)->toContain('Hi Tina')->toContain('Thursday, October 15')->toContain('1:00 p.m. - 3:00 p.m.')
        ->toContain('67-9715 161 St')->not->toContain('$85')->not->toContain('cancellation')
        ->and($messages->where('channel', 'email')->pluck('to')->all())->toBe(['landlord@example.com']);
    Mail::assertQueued(BookingConfirmationMail::class, fn ($mail) => $mail->hasTo('landlord@example.com') && ! $mail->hasTo('tina@example.com'));
});

test('a reschedule with "Notify client" texts both the landlord and the tenant', function () {
    $this->put(route('jobs.details', $this->job), ['date' => '2026-10-16', 'start_time' => '10:00', 'end_time' => '12:00', 'notify' => true])
        ->assertSessionHasNoErrors();

    $sms = tenantMessages($this->company)->where('channel', 'sms');
    expect($sms->pluck('to')->sort()->values()->all())->toBe(['+16045550142', '+16045550177'])
        ->and($sms->firstWhere('to_tenant', true)->body)->toContain('Friday, October 16');
});

test('invoices, receipts, reports and review requests go only to the landlord, never to the tenant', function () {
    $this->post(route('invoices.store', $this->job), documentPayload())->assertSessionHasNoErrors();
    $invoice = inCompany($this->company, fn () => $this->job->invoices()->sole());

    $this->post(route('invoices.send', $invoice), ['emails' => ['landlord@example.com'], 'channels' => ['email', 'sms'], 'message' => 'Thanks'])
        ->assertSessionHasNoErrors();

    $sent = tenantMessages($this->company);
    expect($sent)->not->toBeEmpty()
        ->and($sent->where('to_tenant', true))->toBeEmpty()
        ->and($sent->pluck('to')->filter()->unique()->values()->all())->each->not->toBeIn(['+16045550177', 'tina@example.com']);
});

test('jobs are found by the tenant\'s name, phone and its last 4 digits', function () {
    foreach (['Tina', 'tenant', '0177', '6045550177', '(604) 555-0177'] as $term) {
        $this->get(route('jobs.index', ['tab' => 'open', 'search' => $term]))->assertInertia(fn (Assert $page) => $page
            ->where('jobs.data', fn ($rows) => collect($rows)->pluck('id')->contains($this->job->id)));
    }
});

test('a text from the tenant\'s number goes to the job where they are the tenant, shown "Tenant of {landlord}"', function () {
    $url = route('webhooks.sms.inbound', 'twilio');
    $params = ['AccountSid' => 'ACsub', 'From' => '+16045550177', 'To' => '+16045550100', 'Body' => 'Can you come after 3?', 'MessageSid' => 'SMtenant1'];
    ksort($params);
    $data = $url;
    foreach ($params as $k => $v) {
        $data .= $k.$v;
    }
    $this->withHeader('X-Twilio-Signature', base64_encode(hash_hmac('sha1', $data, 'sub-token', true)))->post($url, $params)->assertOk();

    $incoming = tenantMessages($this->company)->last();
    expect($incoming)->direction->toBe('inbound')->customer_id->toBe($this->landlord->id)
        ->service_job_id->toBe($this->job->id)->to_tenant->toBeTrue();

    $this->get(route('messages.index', ['phone' => '+16045550177']))->assertInertia(fn (Assert $page) => $page
        ->where('conversation.tenant_of', 'Tenant of Larry Landlord')
        ->where('conversation.tenant_name', 'Tina Tenant')
        ->where('conversation.job.id', $this->job->id)
        ->where('conversation.blocked', null)
        ->where('threads.data.0.customer_name', 'Tenant of Larry Landlord'));

    // A reply goes to the tenant, on the landlord's job.
    $this->post(route('messages.send'), ['phone' => '+16045550177', 'body' => 'Yes, 3:30 works'])->assertSessionHasNoErrors();
    expect(tenantMessages($this->company)->last())->to->toBe('+16045550177')->to_tenant->toBeTrue()->service_job_id->toBe($this->job->id);
});

test('the tenant\'s phone is shown as every US and Canadian number', function () {
    $this->get(route('jobs.show', $this->job))->assertOk();
    expect(PhoneNumber::display('+16045550177', 'CA'))->toBe('+1 (604) 555-0177');
});

test('the AI puts the tenant into the tenant fields, the caller who pays stays the customer', function () {
    $fake = FakeAiTransport::install(tenantQuickAnswer(['tenant_name' => 'Anna', 'tenant_phone' => '604 555 1234', 'tenant_email' => 'Anna@Mail.com']));

    $this->postJson(route('jobs.quick-booking.parse'), ['text' => 'Larry 604 555 0142, my tenant Anna 604 555 1234 washer not draining'])
        ->assertOk()
        ->assertJsonPath('fields.first_name', 'Larry')
        ->assertJsonPath('fields.phone', '+16045550142')
        ->assertJsonPath('fields.tenant_name', 'Anna')
        ->assertJsonPath('fields.tenant_phone', '+16045551234')
        ->assertJsonPath('fields.tenant_email', 'anna@mail.com');

    expect($fake->requests[0]['system'] ?? json_encode($fake->requests[0]))->toContain('my tenant')->toContain('жилец')->toContain('арендатор');
});

test('Paste from message reads the tenant with the basic reader too ("my tenant", "жилец")', function () {
    config(['ai.key' => null]);

    $this->postJson(route('jobs.parse-message'), ['text' => "Larry Landlord 604-555-0142\nMy tenant Anna 604-555-1234\n67-9715 161 St, Surrey\nWasher not draining"])
        ->assertOk()
        ->assertJsonPath('fields.phone', '+16045550142')
        ->assertJsonPath('fields.occupant_phone', '+16045551234')
        ->assertJsonPath('fields.job_address.unit', '67')
        ->assertJsonPath('fields.job_address.line1', '9715 161 St');
});

// ── Address: unit-house ─────────────────────────────────────────────────────────────────────────────────────────────

test('every way of writing the unit is read: the number before the dash is the unit, after it the house number', function (string $line) {
    expect(UnitAddress::split($line))->toBe(['unit' => '67', 'street' => '9715 161 St']);
})->with([
    '67-9715 161 St', '#67 9715 161 St', 'Unit 67, 9715 161 St', 'Apt 67 9715 161 St', 'Suite 67 - 9715 161 St',
    'TH 67 9715 161 St', '9715 161 St #67', '9715 161 St Unit 67',
]);

test('a line with a city keeps it, a line without a unit is left alone', function () {
    expect(UnitAddress::split('67-9715 161 St, Surrey'))->toBe(['unit' => '67', 'street' => '9715 161 St, Surrey'])
        ->and(UnitAddress::split('9715 161 St, Unit 67, Surrey'))->toBe(['unit' => '67', 'street' => '9715 161 St, Surrey'])
        ->and(UnitAddress::split('123 4th Ave'))->toBe(['unit' => null, 'street' => '123 4th Ave'])
        ->and(UnitAddress::split('9715 161 St'))->toBe(['unit' => null, 'street' => '9715 161 St']);
});

test('an AI answer that breaks the unit-first rule is corrected by code', function () {
    // The AI put the house number into the unit.
    FakeAiTransport::install(tenantQuickAnswer(['address' => ['line1' => '161 St', 'city' => 'Surrey', 'region' => 'BC', 'postal_code' => ''], 'unit' => '9715']));
    $this->postJson(route('jobs.quick-booking.parse'), ['text' => 'Larry 604 555 0142, washer at 67-9715 161 St, Surrey'])
        ->assertOk()->assertJsonPath('fields.unit', '67')->assertJsonPath('fields.address.line1', '9715 161 St');

    // The AI left the unit in the street line.
    FakeAiTransport::install(tenantQuickAnswer(['address' => ['line1' => '#67 9715 161 St', 'city' => 'Surrey', 'region' => 'BC', 'postal_code' => ''], 'unit' => '']));
    $this->postJson(route('jobs.quick-booking.parse'), ['text' => 'washer at #67 9715 161 St Surrey'])
        ->assertOk()->assertJsonPath('fields.unit', '67')->assertJsonPath('fields.address.line1', '9715 161 St');
});

test('the AI prompts carry the North American unit-first rule', function () {
    $fake = FakeAiTransport::install(tenantQuickAnswer());
    $this->postJson(route('jobs.quick-booking.parse'), ['text' => 'washer'])->assertOk();

    expect(json_encode($fake->requests[0], JSON_UNESCAPED_UNICODE))->toContain('UNIT-HOUSE STREET');
});

test('an address typed with its unit is saved split and shown "67-9715 161 St, Surrey"; Navigate gets no unit', function () {
    $this->post(route('jobs.store'), tenantBooking([
        'new_customer' => ['phone' => '+16045550199', 'property' => ['line1' => '12-3456 King George Blvd', 'unit' => '', 'city' => 'Surrey']],
    ]))->assertSessionHasNoErrors();

    inCompany($this->company, function () {
        $property = ServiceJob::with('property')->latest('id')->first()->property;

        expect($property->unit)->toBe('12')
            ->and($property->line1)->toBe('3456 King George Blvd')
            ->and($property->fullAddress())->toBe('12-3456 King George Blvd, Surrey')
            ->and($property->navAddress())->toBe('3456 King George Blvd, Surrey')
            ->and($this->property->fresh()->fullAddress())->toStartWith('67-9715 161 St, Surrey, BC');
    });
});

test('saved addresses are not changed until their street line is typed again', function () {
    inCompany($this->company, function () {
        // Written straight to the database, as old data is.
        DB::table('properties')->where('id', $this->property->id)->update(['line1' => '67-9715 161 St', 'unit' => null]);
        $property = Property::find($this->property->id);
        $property->update(['gate_code' => '1234']);

        expect($property->fresh()->only(['line1', 'unit']))->toBe(['line1' => '67-9715 161 St', 'unit' => null]);
    });
});

// ── Time: exactly as asked ──────────────────────────────────────────────────────────────────────────────────────────

test('times named in the text are read exactly; the end is two hours later unless named', function (string $text, string $start, string $end) {
    expect(SpokenTime::find($text))->toBe(['start' => $start, 'end' => $end]);
})->with([
    ['come at 7:45', '07:45', '09:45'],
    ['13:15 works', '13:15', '15:15'],
    ['8 PM please', '20:00', '22:00'],
    ['at 3', '15:00', '17:00'],
    ['between 4 and 6', '16:00', '18:00'],
    ['tomorrow 5:30', '17:30', '19:30'],
]);

test('no time in the text: nothing is guessed', function () {
    expect(SpokenTime::find('washer not draining, call 604-555-0142, 67-9715 161 St'))->toBeNull()
        ->and(SpokenTime::find('tomorrow morning'))->toBeNull();
});

test('Quick booking keeps the exact time even when the AI gives a window or no time', function (string $text, array $ai, ?string $start, ?string $end) {
    FakeAiTransport::install(tenantQuickAnswer($ai));

    $this->postJson(route('jobs.quick-booking.parse'), ['text' => $text])->assertOk()
        ->assertJsonPath('fields.arrival_start', $start)
        ->assertJsonPath('fields.arrival_end', $end);
})->with([
    'a window instead of 7:45' => ['Larry, washer, tomorrow at 7:45', ['date' => '2026-10-15', 'arrival_start' => '08:00', 'arrival_end' => '10:00'], '07:45', '09:45'],
    '13:15 without an end' => ['washer 13:15', ['arrival_start' => '13:15', 'arrival_end' => ''], '13:15', '15:15'],
    '8 PM not read by the AI' => ['washer, 8 PM', [], '20:00', '22:00'],
    'at 3 in the morning by the AI' => ['washer at 3', ['arrival_start' => '03:00', 'arrival_end' => '05:00'], '15:00', '17:00'],
    'between 4 and 6' => ['washer between 4 and 6', ['arrival_start' => '16:00', 'arrival_end' => '18:00'], '16:00', '18:00'],
    'tomorrow 5:30' => ['washer tomorrow 5:30', ['date' => '2026-10-15', 'arrival_start' => '05:30', 'arrival_end' => ''], '17:30', '19:30'],
    'no time: none' => ['washer tomorrow', ['date' => '2026-10-15', 'arrival_start' => '09:00', 'arrival_end' => '11:00'], '09:00', '11:00'],
    'nothing at all' => ['washer not draining', [], null, null],
]);

test('Edit by voice keeps the exact time said', function () {
    FakeAiTransport::install([
        'changed_fields' => ['arrival'], 'date' => '', 'arrival_start' => '08:00', 'arrival_end' => '10:00', 'arrival_now' => false,
        'technician' => '', 'first_name' => '', 'last_name' => '', 'phone' => '', 'email' => '', 'address' => '', 'problem' => '', 'notes' => '',
    ]);

    $this->postJson(route('jobs.quick-edit', $this->job), ['text' => 'make it 7:45', 'current' => ['date' => '2026-10-15']])
        ->assertOk()->assertJsonPath('changes.start_time', '07:45')->assertJsonPath('changes.end_time', '09:45');
});

test('a booking saved with a time outside the windows keeps exactly that time, two hours long', function () {
    $this->post(route('jobs.store'), tenantBooking([
        'new_customer' => ['phone' => '+16045550198'],
        'visit' => ['date' => '2026-10-20', 'start_time' => '13:15', 'end_time' => null],
    ]))->assertSessionHasNoErrors();

    $visit = inCompany($this->company, fn () => JobVisit::query()->latest('id')->first());
    expect($visit->scheduled_start->setTimezone('America/Vancouver')->format('H:i'))->toBe('13:15')
        ->and($visit->scheduled_end->setTimezone('America/Vancouver')->format('H:i'))->toBe('15:15');
});
