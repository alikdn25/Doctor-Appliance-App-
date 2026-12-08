<?php

use App\Enums\JobStatus;
use App\Enums\UserRole;
use App\Mail\ReceiptMail;
use App\Mail\ReviewRequestMail;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\GoogleProfile;
use App\Models\Invoice;
use App\Models\JobPart;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\Task;
use App\Services\AI\Assistant\AssistantTools;
use App\Support\Parts\PartNeeded;
use Carbon\CarbonImmutable;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Mime\Email;
use Tests\Fakes\FakeAiTransport;

/**
 * December 8 task: every job search looks at every job on any date; "Part needed" at booking saves the job as Need to
 * order parts; the review request email is a personal note that lands in the inbox.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-08 12:00', 'America/Vancouver'));
    $this->company = Company::factory()->create(['country' => 'CA', 'timezone' => 'America/Vancouver']);
    $this->owner = memberOf($this->company, UserRole::Owner, ['name' => 'Alex Kh']);
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id, 'name' => 'Doctor Appliance']);
    $this->actingAs($this->owner);
});

/** A job of a customer named $name, with a visit at $start (company time) or none. */
function dec8Job(string $name, ?string $start, array $attributes = []): ServiceJob
{
    $customer = Customer::factory()->for(test()->company)->withPhone('604-555-'.random_int(1000, 9999))->create(['first_name' => $name, 'last_name' => 'Kettle']);
    $factory = ServiceJob::factory()->for(Property::factory()->for($customer));
    if ($start !== null) {
        $at = CarbonImmutable::parse($start, 'America/Vancouver')->utc();
        $factory = $factory->withVisit(test()->owner, ['scheduled_start' => $at, 'scheduled_end' => $at->addHours(2)]);
    }

    return $factory->create(['brand_id' => test()->brand->id, ...$attributes]);
}

// ── Search: every job on any date ──────────────────────────────────────────────────────────────────────────────────

test('a search on My Jobs (today chosen) finds yesterday, tomorrow, last month, no date, closed and deleted jobs', function () {
    $lastMonth = dec8Job('Monthago', '2026-11-08 10:00');
    $yesterday = dec8Job('Yesterday', '2026-12-07 10:00');
    $tomorrow = dec8Job('Tomorrow', '2026-12-09 10:00');
    $noDate = dec8Job('Nodate', null, ['status' => JobStatus::New]);
    $closed = dec8Job('Closed', '2026-12-01 10:00', ['status' => JobStatus::Completed]);
    $deleted = dec8Job('Deleted', '2026-12-02 10:00');
    inCompany($this->company, fn () => $deleted->delete());
    // Another company's job with the same name is never found.
    $foreign = Company::factory()->create();
    inCompany($foreign, fn () => ServiceJob::factory()->for(Property::factory()->for(Customer::factory()->for($foreign)->create(['last_name' => 'Kettle'])))
        ->create(['brand_id' => Brand::factory()->create(['company_id' => $foreign->id])->id]));

    // Open by date (nearest on top, no date last), then closed, then the trash; the day and the tab do not matter.
    foreach ([['date' => '2026-12-08'], ['tab' => 'completed'], ['date' => '2026-12-20']] as $query) {
        $this->get(route('jobs.mine', [...$query, 'search' => 'kettle']))->assertInertia(fn (Assert $page) => $page
            ->has('visits', 0)
            ->has('noTime', 0)
            ->where('searchResults.total', 6)
            ->where('searchResults.data', fn ($rows) => collect($rows)->pluck('id')->all() === [
                $lastMonth->id, $yesterday->id, $tomorrow->id, $noDate->id, $closed->id, $deleted->id,
            ])
            ->where('searchResults.data.3.last_visit', null)
            ->where('searchResults.data.4.search_status', 'completed')
            ->where('searchResults.data.5.deleted', true));
    }

    // Cleared: back to the chosen day and its filters.
    $this->get(route('jobs.mine', ['date' => '2026-12-09']))->assertInertia(fn (Assert $page) => $page
        ->missing('searchResults')
        ->where('visits.0.job.id', $tomorrow->id));
});

test('"Lotus" booked for December 7 is found with December 8 chosen', function () {
    $lotus = dec8Job('Lotus', '2026-12-07 09:00');

    $this->get(route('jobs.mine', ['date' => '2026-12-08', 'search' => 'Lotus']))->assertInertia(fn (Assert $page) => $page
        ->where('searchResults.total', 1)
        ->where('searchResults.data.0.id', $lotus->id)
        ->where('searchResults.data.0.number', $lotus->number));

    // The same search on Jobs, the calendar and the assistant.
    $this->get(route('jobs.index', ['search' => 'lotus']))->assertInertia(fn (Assert $page) => $page->where('jobs.data.0.id', $lotus->id));
    $this->get(route('calendar', ['view' => 'day', 'date' => '2026-12-08', 'search' => 'lotus']))
        ->assertInertia(fn (Assert $page) => $page->where('searchResults.data.0.id', $lotus->id));
    $found = inCompany($this->company, fn () => json_decode(app(AssistantTools::class)->run('find_jobs', ['query' => 'lotus'], $this->owner, 'dec8'), true));
    expect($found['count'] ?? null)->toBe(1)->and($found['jobs'][0]['job_id'])->toBe($lotus->id);
});

test('the search reads the tenant, the last 4 digits of a phone, the house number and the city', function () {
    $job = dec8Job('Larry', '2026-10-01 09:00');
    inCompany($this->company, fn () => $job->property->update([
        'line1' => '9715 161 St', 'unit' => '67', 'city' => 'Surrey', 'site_contact_name' => 'Anna Renter', 'site_contact_phone' => '+16045551234',
    ]));

    foreach (['anna', '1234', '(604) 555-1234', '9715', 'surrey', '67-9715'] as $term) {
        $this->get(route('jobs.mine', ['search' => $term]))->assertInertia(fn (Assert $page) => $page
            ->where('searchResults.data', fn ($rows) => collect($rows)->contains('id', $job->id)));
    }
});

test('a search on My Jobs also finds to-dos on any day', function () {
    inCompany($this->company, fn () => Task::create(['user_id' => $this->owner->id, 'title' => 'Pick up kettle element', 'task_date' => '2026-11-20', 'all_day' => true]));

    $this->get(route('jobs.mine', ['search' => 'kettle']))->assertInertia(fn (Assert $page) => $page
        ->where('searchTasks.0.title', 'Pick up kettle element'));
});

// ── Part needed at booking ─────────────────────────────────────────────────────────────────────────────────────────

function dec8Booking(array $overrides = []): array
{
    return array_replace_recursive([
        'quick_booking' => true,
        'brand_id' => test()->brand->id,
        'job_type' => 'repair',
        'new_customer_mode' => true,
        'new_customer' => [
            'first_name' => 'Pat', 'last_name' => 'Parts', 'phone' => '+16045550111',
            'property' => ['line1' => '500 Rental Ave', 'city' => 'Surrey', 'country' => 'CA'],
        ],
        'description' => 'Washer not draining',
        'add_visit' => true,
        'visit' => ['date' => '2026-12-09', 'start_time' => '09:00', 'end_time' => '11:00', 'assignee_ids' => [test()->owner->id]],
    ], $overrides);
}

test('a booking with "+ Add part" is saved as Need to order parts, the part in Parts → To order, on its day and time', function () {
    $this->post(route('jobs.store'), dec8Booking([
        'parts' => [['name' => 'Drain pump', 'part_number' => 'W10276397', 'supplier' => '']],
        'need_parts' => true,
    ]))->assertSessionHasNoErrors();

    inCompany($this->company, function () {
        $job = ServiceJob::query()->latest('id')->first();
        $visit = $job->visits()->sole();

        expect($job->status)->toBe(JobStatus::NeedToOrderParts)
            ->and(JobPart::query()->where('service_job_id', $job->id)->where('status', JobPart::TO_ORDER)->pluck('name', 'part_number')->all())->toBe(['W10276397' => 'Drain pump'])
            ->and($visit->scheduled_start->setTimezone('America/Vancouver')->format('Y-m-d H:i'))->toBe('2026-12-09 09:00');
    });

    // Still on its day in My Jobs, and counted under Need to order parts.
    $this->get(route('jobs.mine', ['date' => '2026-12-09']))->assertInertia(fn (Assert $page) => $page
        ->where('visits.0.job.status', 'need_to_order_parts')
        ->where('unfinishedJobs.counts.need_to_order_parts', 1));
});

test('"need a part" said without a part name saves Need to order parts with a row in Parts', function () {
    $this->post(route('jobs.store'), dec8Booking(['need_parts' => true]))->assertSessionHasNoErrors();

    inCompany($this->company, function () {
        $job = ServiceJob::query()->latest('id')->first();

        expect($job->status)->toBe(JobStatus::NeedToOrderParts)
            ->and(JobPart::query()->where('service_job_id', $job->id)->where('status', JobPart::TO_ORDER)->count())->toBe(1);
    });
});

test('the status taken off in the form keeps the job Scheduled; the part still goes to Parts', function () {
    $this->post(route('jobs.store'), dec8Booking([
        'parts' => [['name' => 'Door gasket', 'part_number' => '', 'supplier' => '']],
        'need_parts' => false,
    ]))->assertSessionHasNoErrors();

    inCompany($this->company, function () {
        $job = ServiceJob::query()->latest('id')->first();

        expect($job->status)->toBe(JobStatus::Scheduled)
            ->and(JobPart::query()->where('service_job_id', $job->id)->value('name'))->toBe('Door gasket');
    });
});

test('Quick booking reads "need a part" / "нужна запчасть" as Need to order parts', function (string $text) {
    FakeAiTransport::install([
        'first_name' => 'Larry', 'last_name' => '', 'phone' => '6045550142', 'email' => '',
        'address' => ['line1' => '', 'city' => '', 'region' => '', 'postal_code' => ''],
        'unit' => '', 'buzzer' => '', 'appliance_type' => 'washer', 'brand' => '', 'model' => '', 'serial_number' => '',
        'problem' => 'Washer not draining', 'date' => '', 'arrival_now' => false, 'arrival_start' => '', 'arrival_end' => '',
        'notes' => '', 'tenant_name' => '', 'tenant_phone' => '', 'tenant_email' => '', 'parts' => [], 'need_parts' => false, 'uncertain_fields' => [],
    ]);

    $this->postJson(route('jobs.quick-booking.parse'), ['text' => "Larry 604 555 0142 washer not draining, {$text}"])
        ->assertOk()
        ->assertJsonPath('fields.need_parts', true);
})->with(['need a part', 'part needed', 'order a part', 'нужна запчасть', 'надо заказать деталь']);

test('the phrase reader knows "part needed" and does not see it in ordinary words', function () {
    foreach (['need a part', 'Needs new drain pump part', 'part needed', 'parts required', 'order the part', 'waiting for parts', 'нужна запчасть', 'нужно заказать деталь', 'заказать запчасть', 'запчасть нужна'] as $text) {
        expect(PartNeeded::said($text))->toBeTrue("'{$text}' should read as part needed");
    }
    foreach (['washer not draining', 'need a technician tomorrow', 'apartment 5', 'department store', 'нужен мастер завтра'] as $text) {
        expect(PartNeeded::said($text))->toBeFalse("'{$text}' should not read as part needed");
    }
});

test('Edit by voice "need a part" puts the job in Need to order parts with the part named', function () {
    $job = dec8Job('Voice', '2026-12-09 09:00');
    FakeAiTransport::install([
        'changed_fields' => [], 'date' => '', 'arrival_start' => '', 'arrival_end' => '', 'arrival_now' => false, 'technician' => '',
        'first_name' => '', 'last_name' => '', 'phone' => '', 'email' => '', 'address' => '', 'problem' => '', 'notes' => '',
        'need_parts' => true, 'part_name' => 'Drain pump', 'part_number' => 'w10276397',
    ]);

    $changes = $this->postJson(route('jobs.quick-edit', $job), ['text' => 'need to order the drain pump w10276397', 'current' => []])
        ->assertOk()->json('changes');
    expect($changes['need_parts'])->toBeTrue()
        ->and($changes['parts'][0])->toMatchArray(['name' => 'Drain pump', 'part_number' => 'W10276397']);

    $this->put(route('jobs.details', $job), ['need_parts' => true, 'new_parts' => $changes['parts']])->assertSessionHasNoErrors();

    inCompany($this->company, fn () => expect($job->fresh()->status)->toBe(JobStatus::NeedToOrderParts)
        ->and(JobPart::query()->where('service_job_id', $job->id)->pluck('name')->all())->toBe(['Drain pump'])
        ->and($job->visits()->sole()->scheduled_start->setTimezone('America/Vancouver')->format('Y-m-d H:i'))->toBe('2026-12-09 09:00'));
});

// ── Review request email ───────────────────────────────────────────────────────────────────────────────────────────

/** The review request mail as the customer's mail server receives it. */
function dec8Delivered(ReviewRequestMail $mail): Email
{
    $manager = new MailManager(app());
    $mail->to('jane@example.com')->send($manager->mailer('array'));

    return $manager->mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
}

function dec8Invoice(): Invoice
{
    $customer = Customer::factory()->for(test()->company)->withPhone('604-555-0142')->withEmail('jane@example.com')->create(['first_name' => 'Jane']);
    $job = ServiceJob::factory()->for(Property::factory()->for($customer))->create(['brand_id' => test()->brand->id, 'status' => 'completed']);
    test()->post(route('invoices.store', $job), documentPayload())->assertSessionHasNoErrors();

    return inCompany(test()->company, fn () => Invoice::latest('id')->first());
}

beforeEach(function () {
    config(['mail.from.address' => 'office@doctor-appliance.ca', 'mail.from.name' => 'Doctor Appliance']);
    $this->brand->update(['email' => 'office@doctor-appliance.ca']);
    $this->profile = inCompany($this->company, fn () => GoogleProfile::create(['label' => 'Surrey', 'review_url' => 'https://g.page/r/surrey/review']));
});

test('the review request is a personal note: no pictures, no mailing headers, one link (the Google review link), text and HTML', function () {
    Mail::fake();
    $invoice = dec8Invoice();

    $this->post(route('invoices.review-request', $invoice), ['google_profile_id' => $this->profile->id, 'email' => 'jane@example.com'])->assertSessionHasNoErrors();

    $mail = null;
    Mail::assertQueued(ReviewRequestMail::class, function (ReviewRequestMail $queued) use (&$mail) {
        $mail = $queued;

        return true;
    });
    $email = dec8Delivered($mail);
    $html = (string) $email->getHtmlBody();
    $text = (string) $email->getTextBody();
    preg_match_all('~href="([^"]+)"~', $html, $links);

    expect($email->getSubject())->toBe('Jane, quick favor')
        ->and($email->getFrom()[0]->getName())->toBe('Alex, Doctor Appliance')
        ->and($email->getFrom()[0]->getAddress())->toBe('office@doctor-appliance.ca')
        ->and($email->getReplyTo()[0]->getAddress())->toBe('office@doctor-appliance.ca')
        ->and($text)->toContain('Hey Jane, would you take 30 seconds')->toContain('https://g.page/r/surrey/review')->toContain('Alex, Doctor Appliance')->not->toContain('<b>')
        ->and($html)->toContain('<b>Hey Jane, would you take 30 seconds</b>')
        ->and($links[1])->toBe(['https://g.page/r/surrey/review'])
        ->and($html)->not->toContain('<img')->not->toContain('<table')->not->toContain('style=')->not->toContain('reviews/go')
        ->and($email->getHeaders()->has('List-Unsubscribe'))->toBeFalse()
        ->and($email->getHeaders()->has('Precedence'))->toBeFalse()
        ->and($email->getHeaders()->has('In-Reply-To'))->toBeFalse();
    foreach ($email->getHeaders()->all() as $header) {
        expect(mb_strtolower($header->getName()))->not->toStartWith('x-campaign');
    }
});

test('without a first name the subject is "Quick favor from Doctor Appliance"', function () {
    expect(ReviewRequestMail::subjectFor(null, 'Doctor Appliance'))->toBe('Quick favor from Doctor Appliance');
});

test('after a receipt by email the review request is a reply in the same conversation', function () {
    Mail::fake();
    $invoice = dec8Invoice();
    $this->post(route('payments.store', $invoice), ['amount' => '280.50', 'method' => 'cash'])->assertSessionHasNoErrors();
    $this->post(route('invoices.receipt', $invoice), ['email' => 'jane@example.com'])->assertSessionHasNoErrors();

    $receiptId = null;
    Mail::assertQueued(ReceiptMail::class, function (ReceiptMail $receipt) use (&$receiptId) {
        $receiptId = $receipt->threadId;

        return true;
    });
    expect(inCompany($this->company, fn () => AuditLog::query()->where('action', 'invoice.receipt_sent')->sole()->changes['message_id']))->toBe($receiptId);

    $this->post(route('invoices.review-request', $invoice), ['google_profile_id' => $this->profile->id, 'email' => 'jane@example.com'])->assertSessionHasNoErrors();

    $mail = null;
    Mail::assertQueued(ReviewRequestMail::class, function (ReviewRequestMail $queued) use (&$mail) {
        $mail = $queued;

        return true;
    });
    $email = dec8Delivered($mail);

    expect($email->getSubject())->toBe('Re: Receipt from Doctor Appliance · '.$invoice->number)
        ->and($email->getHeaders()->get('In-Reply-To')->getBodyAsString())->toBe("<{$receiptId}>")
        ->and($email->getHeaders()->get('References')->getBodyAsString())->toContain($receiptId);
});

test('the one reminder is the same personal note with the Google link itself', function () {
    Mail::fake();
    $invoice = dec8Invoice();
    $this->post(route('payments.store', $invoice), ['amount' => '280.50', 'method' => 'cash'])->assertSessionHasNoErrors();
    $this->post(route('invoices.review-request', $invoice), ['google_profile_id' => $this->profile->id, 'email' => 'jane@example.com'])->assertSessionHasNoErrors();

    $this->travel(2)->days();
    $this->artisan('reviews:send-reminders');

    Mail::assertQueued(ReviewRequestMail::class, 2);
});
