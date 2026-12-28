<?php

use App\Enums\UserRole;
use App\Mail\BookingConfirmationMail;
use App\Models\AssistantAction;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerPhone;
use App\Models\Invoice;
use App\Models\Message;
use App\Models\ServiceJob;
use App\Models\SmsAccount;
use App\Services\AI\Assistant\AssistantTools;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fakes\FakeAiTransport;

/*
 * Owner's task of December 23: one phone format everywhere, international numbers, and a number that cannot be read is
 * never lost and never stops a booking.
 */
beforeEach(function () {
    config(['ai.key' => null, 'services.twilio' => [
        'account_sid' => 'ACmaster', 'auth_token' => 'master-token',
        'base_url' => 'https://api.twilio.com', 'messaging_url' => 'https://messaging.twilio.com',
    ]]);
    $this->smsAnswer = fn () => Http::response(['sid' => 'SM'.uniqid(), 'status' => 'queued'], 201);
    Http::fake(['https://api.twilio.com/*' => fn () => (test()->smsAnswer)()]);
    Mail::fake();
    $this->travelTo(CarbonImmutable::parse('2026-10-14 12:00', 'America/Vancouver'));

    $this->company = Company::factory()->create(['sms_mode' => 'automatic', 'country' => 'CA', 'timezone' => 'America/Vancouver', 'currency' => 'CAD', 'locale' => 'en-CA']);
    $this->owner = memberOf($this->company, UserRole::Owner);
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id, 'phone' => '+16045550190']);
    inCompany($this->company, fn () => SmsAccount::create([
        'provider' => 'twilio', 'account_sid' => 'ACsub', 'auth_token' => 'sub-token', 'phone_number' => '+16045550100',
    ]));
    $this->actingAs($this->owner);
});

/** Books a new customer with this phone and returns the job. */
function bookPhone(string $phone, array $customer = [], array $extra = []): ServiceJob
{
    test()->post(route('jobs.store'), [
        'quick_booking' => true, 'brand_id' => test()->brand->id, 'job_type' => 'repair', 'new_customer_mode' => true,
        'different_person' => true,
        'new_customer' => [
            'first_name' => 'Olena', 'last_name' => 'Test', 'phone' => $phone, 'email' => 'olena@example.com',
            'property' => ['line1' => '5 Oak St', 'city' => 'Surrey'], ...$customer,
        ],
        'add_visit' => true,
        'visit' => ['date' => '2026-10-16', 'start_time' => '13:00', 'end_time' => '15:00', 'assignee_ids' => [test()->owner->id]],
        ...$extra,
    ])->assertSessionHasNoErrors();

    return inCompany(test()->company, fn () => ServiceJob::with('customer.primaryPhone', 'property')->latest('id')->first());
}

/** The texts to customers so far. */
function textsSent(): array
{
    return inCompany(test()->company, fn () => Message::query()->where('channel', Message::SMS)->where('status', '!=', 'blocked')->pluck('to')->all());
}

/** @return array<string, array<string, mixed>> */
function phoneRows(): array
{
    $rows = json_decode((string) file_get_contents(__DIR__.'/../../fixtures/phone-numbers.json'), true, flags: JSON_THROW_ON_ERROR);

    return collect($rows)->mapWithKeys(fn (array $row) => ["{$row['country']} {$row['input']}" => $row])->all();
}

// The same file is read by tests/js/phone.test.ts: one rule on the server and on the screens.
test('every format is read, stored and shown one way', function () {
    foreach (phoneRows() as $name => $row) {
        expect(PhoneNumber::normalize($row['input'], $row['country']))->toBe($row['stored'], $name)
            ->and(PhoneNumber::display($row['input'], $row['country']))->toBe($row['shown'], $name)
            ->and(PhoneNumber::display($row['stored'], $row['country']))->toBe($row['shown'], $name)
            ->and(PhoneNumber::isPossible($row['input'], $row['country']))->toBe($row['readable'], $name);
    }
});

test('a booking with an international number is saved and texted at its E.164 number', function (string $typed, string $stored) {
    $job = bookPhone($typed);

    expect($job->customer->primaryPhone->number)->toBe($stored)
        ->and(textsSent())->toBe([$stored]);
})->with([
    ['442079460958', '+442079460958'],
    ['011442079460958', '+442079460958'],
    ['+380501234567', '+380501234567'],
]);

test('a booking with a number that cannot be read is saved as typed: no SMS, the email goes, the job says why', function () {
    $job = bookPhone('555-0142');

    expect($job->customer->primaryPhone->number)->toBe('555-0142')
        ->and(textsSent())->toBe([])
        ->and($job->confirmation_sms_status)->toBe('failed')
        ->and($job->confirmation_email_status)->toBe('sent')
        ->and($job->confirmation_error)->toBe('SMS not sent: check the phone number');
    Http::assertNothingSent();
    Mail::assertQueued(BookingConfirmationMail::class, fn ($mail) => $mail->hasTo('olena@example.com'));

    $this->get(route('jobs.show', $job))->assertInertia(fn (Assert $page) => $page
        ->where('job.confirmation.error', 'SMS not sent: check the phone number')
        ->where('messaging.sms_blocked', 'check the phone number')
        ->where('messaging.on_my_way_to', null)
        ->where('messaging.chat_url', null));
});

test('from the technician\'s phone a number that cannot be read is not offered for a text either', function () {
    $this->company->update(['sms_mode' => 'technician_phone']);
    $job = bookPhone('555-0142');

    expect($job->confirmation_error)->toBe('SMS not sent: check the phone number')
        ->and($job->confirmation_email_status)->toBe('sent');
});

test('the booking and its email are saved when the SMS provider does not answer', function () {
    $this->smsAnswer = fn () => throw new ConnectionException('down');
    $job = bookPhone('604 555 0142');

    expect($job->customer->primaryPhone->number)->toBe('+16045550142')
        ->and($job->confirmation_email_status)->toBe('sent');
    Mail::assertQueued(BookingConfirmationMail::class);
});

test('the tenant, the payer, the job edit, the customer card and the invoice keep both kinds of numbers', function (string $typed, string $stored) {
    $job = bookPhone('604 555 0142', [], [
        'customer_role' => 'owner',
        'occupant' => ['enabled' => true, 'name' => 'Tina', 'phone' => $typed, 'email' => ''],
        'bill_to' => ['kind' => 'company', 'company_name' => 'Harbour Strata', 'manager' => '', 'phone' => $typed, 'email' => 'pay@example.com', 'billing' => ['line1' => '1 Bay St', 'city' => 'Surrey']],
    ]);
    expect($job->property->site_contact_phone)->toBe($stored)
        ->and(inCompany($this->company, fn () => Customer::query()->where('company_name', 'Harbour Strata')->sole()->primaryPhone->number))->toBe($stored);

    $this->put(route('jobs.details', $job), ['phone' => $typed])->assertSessionHasNoErrors();
    expect(inCompany($this->company, fn () => $job->customer->primaryPhone()->value('number')))->toBe($stored);

    $this->post(route('customers.store'), ['type' => 'residential', 'first_name' => 'Card', 'different_person' => true, 'phones' => [['label' => 'mobile', 'number' => $typed, 'is_primary' => true]]])
        ->assertSessionHasNoErrors();
    expect(inCompany($this->company, fn () => Customer::query()->where('first_name', 'Card')->sole()->primaryPhone->number))->toBe($stored);
})->with([
    'international' => ['011 44 20 7946 0958', '+442079460958'],
    'not readable' => ['555-0142', '555-0142'],
]);

test('a customer is found by the last 4 digits, by 10 digits and by the number in any format', function () {
    $local = Customer::factory()->for($this->company)->withPhone('604-555-0142')->create();
    $abroad = Customer::factory()->for($this->company)->withPhone('+44 20 7946 0958')->create();
    $unread = Customer::factory()->for($this->company)->withPhone('555-0777')->create();

    foreach ([
        [$local, ['0142', '6045550142', '(604) 555-0142', '1 604 555 0142', '+1 (604) 555-0142']],
        [$abroad, ['0958', '442079460958', '+44 20 7946 0958', '011 44 20 7946 0958', '0044 20 7946 0958', '2079460958']],
        [$unread, ['0777', '555-0777', '555 0777', '5550777']],
    ] as [$customer, $searches]) {
        foreach ($searches as $search) {
            $this->get(route('customers.index', ['search' => $search]))->assertInertia(fn (Assert $page) => $page
                ->has('customers.data', 1)->where('customers.data.0.id', $customer->id));
            $this->getJson(route('jobs.lookup', ['search' => $search, 'by' => 'phone']))->assertOk()
                ->assertJsonCount(1, 'customers')->assertJsonPath('customers.0.id', $customer->id);
        }
    }
});

test('the same number in another format makes no second customer', function (string $first, string $second) {
    $one = bookPhone($first);
    $two = bookPhone($second, ['email' => 'other@example.com'], ['different_person' => false]);

    expect($two->id)->not->toBe($one->id)
        ->and($two->customer_id)->toBe($one->customer_id)
        ->and($two->property_id)->toBe($one->property_id)
        ->and(inCompany($this->company, fn () => [Customer::count(), CustomerPhone::count()]))->toBe([1, 1])
        // What was typed new is added, nothing saved is lost.
        ->and(inCompany($this->company, fn () => $one->customer->emails()->orderBy('id')->pluck('email')->all()))->toBe(['olena@example.com', 'other@example.com']);
})->with([
    ['6045550142', '+1 (604) 555-0142'],
    ['+442079460958', '011 44 20 7946 0958'],
    ['555-0142', '555 01 42'],
]);

test('another name on the same phone is another person, and another company\'s customer is never used', function () {
    $other = Company::factory()->create(['country' => 'CA']);
    $theirs = Customer::factory()->for($other)->withPhone('604 555 0142')->create(['first_name' => 'Olena', 'last_name' => 'Test']);

    $mine = bookPhone('604 555 0142');
    bookPhone('604 555 0142', ['first_name' => 'Boris', 'last_name' => 'Else']);

    expect($mine->customer_id)->not->toBe($theirs->id)
        ->and(inCompany($this->company, fn () => Customer::count()))->toBe(2)
        ->and(inCompany($other, fn () => [Customer::count(), ServiceJob::count()]))->toBe([1, 0]);
});

test('quick booking keeps an international number and marks one that cannot be read', function (string $answer, string $text, string $phone, bool $unsure) {
    FakeAiTransport::install([
        'first_name' => 'Anna', 'last_name' => 'Kim', 'phone' => $answer, 'email' => '',
        'address' => ['line1' => '', 'city' => '', 'region' => '', 'postal_code' => ''], 'unit' => '', 'buzzer' => '',
        'appliance_type' => 'washer', 'brand' => '', 'model' => '', 'problem' => 'Leaks', 'date' => null, 'arrival_now' => false,
        'arrival_start' => null, 'arrival_end' => null, 'notes' => null, 'uncertain_fields' => [],
    ]);

    $fields = $this->postJson(route('jobs.quick-booking.parse'), ['text' => $text])->assertOk()->json('fields');
    expect($fields['phone'])->toBe($phone)
        ->and(in_array('phone', $fields['uncertain_fields'], true))->toBe($unsure);
})->with([
    'as answered' => ['+44 20 7946 0958', 'Anna Kim +44 20 7946 0958 washer', '+442079460958', false],
    'the code lost by the AI' => ['20 7946 0958', 'Anna Kim +44 20 7946 0958 washer', '+442079460958', false],
    'the number lost by the AI' => ['', 'Anna Kim 011 44 20 7946 0958 washer', '+442079460958', true],
    'a digit missing' => ['555-0142', 'Anna Kim 555-0142 washer', '555-0142', true],
]);

test('paste from message keeps both kinds of numbers, with the AI and without it', function () {
    $basic = $this->postJson(route('jobs.parse-message'), ['text' => "Anna Kim\n+44 20 7946 0958\nWasher leaks"])->assertOk()->json('fields');
    expect($basic['phone'])->toBe('+442079460958')->and($basic['uncertain_fields'])->toBe([]);

    $basic = $this->postJson(route('jobs.parse-message'), ['text' => "Anna Kim\nphone 604 555 01421\nWasher leaks"])->assertOk()->json('fields');
    expect($basic['phone'])->toBe('604 555 01421')->and($basic['uncertain_fields'])->toContain('phone');
});

test('the assistant\'s invoice keeps a number that cannot be read and marks it', function () {
    $input = [
        'customer_name' => 'New Person', 'phone' => '555-0142', 'email' => 'new@example.com',
        'address' => ['line1' => '', 'unit' => '', 'city' => '', 'region' => '', 'postal_code' => ''],
        'lines' => [['description' => 'Repair', 'amount' => 100]], 'amounts_include_tax' => false, 'notes' => '',
    ];
    $conversation = (string) Str::uuid();
    inCompany($this->company, fn () => app(AssistantTools::class)->run('create_invoice', $input, $this->owner, $conversation));

    $draft = inCompany($this->company, fn () => AssistantAction::query()->sole()->params['draft']);
    expect($draft['customer']['phone'])->toBe('555-0142')->and($draft['customer']['phone_unsure'])->toBeTrue();
});

test('an invoice for a new customer takes any number, and the same number again makes no second customer', function () {
    foreach (['+44 20 7946 0958', '442079460958'] as $phone) {
        $this->post(route('invoices.store-blank'), [
            'customer' => ['name' => 'Ivy Bill', 'phone' => $phone, 'email' => ''],
            ...documentPayload(),
        ])->assertSessionHasNoErrors();
    }
    expect(inCompany($this->company, fn () => [Invoice::count(), Customer::count(), CustomerPhone::query()->value('number')]))
        ->toBe([2, 1, '+442079460958']);
});
