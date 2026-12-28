<?php

use App\Enums\InvoiceStatus;
use App\Enums\JobOutcome;
use App\Enums\JobStatus;
use App\Enums\UserRole;
use App\Models\Brand;
use App\Models\BusinessExpense;
use App\Models\BusinessExpenseCategory;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JobVisit;
use App\Models\Membership;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\TechnicianPayout;
use App\Models\TechnicianReviewBonus;
use App\Models\User;
use App\Notifications\AppAlert;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The technician's cabinet (December 24 task): a percent per technician that fills itself, bonuses for reviews, payouts
 * for all time, Need to close, and the statistics. The technician gets only their own amounts.
 */

beforeEach(function () {
    // Wednesday, December 2, 2026 in Vancouver.
    $this->travelTo('2026-12-02 20:00:00');
    $this->company = Company::factory()->create(['timezone' => 'America/Vancouver', 'country' => 'CA', 'currency' => 'CAD', 'works_alone' => false]);
    $this->owner = memberOf($this->company, UserRole::Owner);
    $this->tom = memberOf($this->company, UserRole::Technician, ['name' => 'Tom']);
    $this->sam = memberOf($this->company, UserRole::Technician, ['name' => 'Sam']);
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id]);
    $this->actingAs($this->owner);
});

/** A job of these technicians closed now: $total with $tax, paid by the customer or not, null without an invoice. */
function cabinetJob(array $people, ?int $total = 10000, int $tax = 0, bool $paid = true, bool $closed = true, bool $sent = true): ServiceJob
{
    $customer = Customer::factory()->for(test()->company)->create();
    $job = ServiceJob::factory()->for(Property::factory()->for($customer))->create(['brand_id' => test()->brand->id]);
    $visit = JobVisit::factory()->for($job, 'job')->assignedTo($people[0])->create(['scheduled_start' => now()->subHours(3), 'scheduled_end' => now()->subHours(2)]);
    foreach (array_slice($people, 1) as $person) {
        $visit->assignees()->attach($person->id, ['company_id' => test()->company->id]);
    }
    if ($total !== null) {
        Invoice::factory()->create(['service_job_id' => $job->id, 'currency' => 'CAD'])->forceFill([
            'subtotal' => $total - $tax, 'tax_total' => $tax, 'total' => $total,
            'amount_paid' => $paid ? $total : 0, 'balance' => $paid ? 0 : $total,
            'status' => $paid ? InvoiceStatus::Paid : InvoiceStatus::Unpaid, 'paid_at' => $paid ? now() : null, 'sent_at' => $sent ? now() : null,
        ])->save();
    }
    if ($closed) {
        cabClose($job, $total === null ? JobStatus::Completed : ($paid ? JobStatus::Paid : JobStatus::AwaitingPayment));
    }

    return $job;
}

function cabClose(ServiceJob $job, JobStatus $status = JobStatus::Paid): void
{
    $job->forceFill(['status' => $status, 'completed_at' => now(), 'closed_at' => now()])->save();
}

function cabMember(User $person): Membership
{
    return $person->membershipFor(test()->company);
}

function cabPercent(User $person, int|float|string|null $percent): TestResponse
{
    return test()->actingAs(test()->owner)->put(route('technicians.percent', cabMember($person)), ['percent' => $percent]);
}

function cabShare(User $person, ServiceJob $job, string $type, mixed $value): TestResponse
{
    return test()->actingAs(test()->owner)->put(route('team.payouts.share', [cabMember($person), $job]), ['share_type' => $type, 'share_value' => $value]);
}

function cabReview(ServiceJob $job, array $amounts, array $data = []): TestResponse
{
    return test()->actingAs(test()->owner)->put(route('jobs.review-received', $job), [
        'people' => collect($amounts)->map(fn ($amount, $id) => ['user_id' => $id, 'amount' => $amount])->values()->all(), ...$data,
    ]);
}

function cabPayOut(User $person, array $jobs, array $data = []): TestResponse
{
    return test()->actingAs(test()->owner)->post(route('team.payouts.store', cabMember($person)), [
        'job_ids' => collect($jobs)->pluck('id')->all(), 'paid_on' => '2026-12-02', 'method' => 'e_transfer', ...$data,
    ]);
}

function cabParts(ServiceJob $job, User $by, int $amount): void
{
    inCompany(test()->company, function () use ($job, $by, $amount) {
        $expense = new BusinessExpense(['service_job_id' => $job->id, 'spent_on' => now()->toDateString(), 'description' => 'Part', 'amount' => $amount, 'tax_amount' => 0, 'paid_by_user_id' => $by->id]);
        $expense->forceFill(['currency' => 'CAD', 'created_by' => $by->id, 'category_id' => BusinessExpenseCategory::query()->firstOrCreate(['normalized_name' => 'job'], ['name' => 'Job'])->id])->save();
    });
}

/** What the technician's own screen gets. */
function cabMine(User $person): array
{
    return test()->actingAs($person)->get(route('cabinet.index'))->assertOk()->viewData('page')['props'];
}

/** What the Owner's screen of the technician gets. */
function cabTheirs(User $person): array
{
    return test()->actingAs(test()->owner)->get(route('technicians.show', cabMember($person)))->assertOk()->viewData('page')['props'];
}

test('the technician\'s percent fills itself on closing and the share is counted at once', function (string $percent, string $share) {
    cabPercent($this->tom, $percent)->assertSessionHasNoErrors();
    // $1,130 with $130 of taxes, $200 of parts the technician paid: profit $800.
    $job = cabinetJob([$this->tom], 113000, 13000, closed: false);
    cabParts($job, $this->tom, 20000);
    cabClose($job);

    $cabinet = cabMine($this->tom)['cabinet'];
    expect($cabinet['ready_parts'])->toBe(['shares' => $share, 'bonuses' => null, 'reimbursements' => '$200.00'])
        ->and($cabinet['jobs'][0]['status'])->toBe('ready')
        ->and(cabTheirs($this->tom)['member']['percent'])->toBe($percent);
})->with([['41', '$328.00'], ['42.5', '$340.00']]);

test('the percent is 0 to 100 and can be cleared', function () {
    cabPercent($this->tom, 101)->assertSessionHasErrors('percent');
    cabPercent($this->tom, -1)->assertSessionHasErrors('percent');
    cabPercent($this->tom, 'abc')->assertSessionHasErrors('percent');
    cabPercent($this->tom, 0)->assertSessionHasNoErrors();
    expect(cabTheirs($this->tom)['member']['percent'])->toBe('0');
    cabPercent($this->tom, null)->assertSessionHasNoErrors();
    expect(cabTheirs($this->tom)['member']['percent'])->toBeNull();
});

test('one job can have another percent or an amount, and go back to the percent of the technician', function () {
    cabPercent($this->tom, 40);
    $job = cabinetJob([$this->tom]);
    cabinetJob([$this->tom]);

    cabShare($this->tom, $job, 'percent', 55.5)->assertSessionHasNoErrors();
    expect(cabMine($this->tom)['cabinet']['ready'])->toBe('$95.50');
    cabShare($this->tom, $job, 'amount', '12.34');
    expect(cabMine($this->tom)['cabinet']['ready'])->toBe('$52.34');
    cabShare($this->tom, $job, 'percent', null);
    expect(cabMine($this->tom)['cabinet']['ready'])->toBe('$80.00');
});

test('a new percent counts for jobs closed later; Apply to all unpaid jobs changes the rest but nothing paid out', function () {
    cabPercent($this->tom, 40);
    $paidOut = cabinetJob([$this->tom]);
    cabPayOut($this->tom, [$paidOut])->assertSessionHasNoErrors();
    cabinetJob([$this->tom]);
    cabShare($this->tom, cabinetJob([$this->tom]), 'amount', 5);

    cabPercent($this->tom, 50);
    cabinetJob([$this->tom]);
    // $40 as before, $5 typed, $50 closed after the change.
    expect(cabMine($this->tom)['cabinet']['ready'])->toBe('$95.00');

    $this->actingAs($this->owner)->post(route('technicians.percent.apply', cabMember($this->tom)))->assertSessionHasNoErrors();
    $cabinet = cabMine($this->tom)['cabinet'];
    expect($cabinet['ready'])->toBe('$150.00')->and($cabinet['history'][0]['amount'])->toBe('$40.00')
        ->and($cabinet['stats']['total_earned'])->toBe('$190.00');
});

test('jobs without a share get the first percent, shares typed before stay', function () {
    $typed = cabinetJob([$this->tom]);
    cabShare($this->tom, $typed, 'percent', 10);
    cabinetJob([$this->tom]);
    expect(cabTheirs($this->tom)['member']['percent'])->toBeNull()->and(cabMine($this->tom)['cabinet']['ready'])->toBe('$10.00');

    cabPercent($this->tom, 41);
    expect(cabMine($this->tom)['cabinet']['ready'])->toBe('$51.00');
});

test('a job opened again leaves the total and gets the percent of the new closing', function () {
    cabPercent($this->tom, 40);
    $job = cabinetJob([$this->tom]);
    cabPercent($this->tom, 50);
    $job->forceFill(['status' => JobStatus::InProgress, 'completed_at' => null, 'closed_at' => null])->save();
    expect(cabMine($this->tom)['cabinet']['ready'])->toBe('$0.00');
    cabClose($job);
    expect(cabMine($this->tom)['cabinet']['ready'])->toBe('$50.00');
});

test('on a shared job each has a share of the same profit; over 100% warns the Owner and is saved', function () {
    cabPercent($this->tom, 41);
    cabPercent($this->sam, 30);
    $job = cabinetJob([$this->tom, $this->sam], 20000);
    expect(cabMine($this->tom)['cabinet']['ready'])->toBe('$82.00')->and(cabMine($this->sam)['cabinet']['ready'])->toBe('$60.00')
        ->and(cabTheirs($this->tom)['jobs'][0]['over'])->toBeNull();

    cabShare($this->sam, $job, 'percent', 70)->assertSessionHasNoErrors();
    expect(session()->get('inertia.flash_data')['toast']['type'] ?? null)->toBe('warning');
    expect(cabTheirs($this->tom)['jobs'][0]['over'])->toBe('111')->and(cabMine($this->sam)['cabinet']['ready'])->toBe('$140.00');
});

test('waiting for the customer: a preliminary share that is not in the total', function () {
    cabPercent($this->tom, 40);
    cabinetJob([$this->tom], 30000, paid: false);
    $cabinet = cabMine($this->tom)['cabinet'];
    expect($cabinet['ready'])->toBe('$0.00')->and($cabinet['waiting'])->toBe(['amount' => '$120.00', 'count' => 1])
        ->and($cabinet['jobs'][0]['status'])->toBe('waiting')->and($cabinet['jobs'][0]['share'])->toBe('$120.00')
        ->and($cabinet['stats']['total_earned'])->toBeNull()->and($cabinet['stats']['records'])->toBeNull();
});

test('a bonus for a review is in the payout as its own line and can change until paid out', function () {
    cabPercent($this->tom, 40);
    $job = cabinetJob([$this->tom]);
    Notification::fake();

    cabReview($job, [$this->tom->id => '20'], ['received_on' => '2026-12-01', 'note' => 'Five stars'])->assertSessionHasNoErrors();
    Notification::assertSentTo($this->tom, AppAlert::class, fn (AppAlert $alert) => $alert->title === 'New review! +$20');
    expect(cabMine($this->tom)['cabinet']['ready_parts'])->toBe(['shares' => '$40.00', 'bonuses' => '$20.00', 'reimbursements' => null]);

    cabReview($job, [$this->tom->id => '25.50']);
    expect(cabMine($this->tom)['cabinet']['ready'])->toBe('$65.50');
    // One push for one review.
    Notification::assertSentToTimes($this->tom, AppAlert::class, 1);

    $this->actingAs($this->owner)->delete(route('jobs.review-received.destroy', $job))->assertRedirect();
    expect(cabMine($this->tom)['cabinet']['ready'])->toBe('$40.00');

    cabReview($job, [$this->tom->id => '20']);
    cabPayOut($this->tom, [$job])->assertSessionHasNoErrors();
    expect(TechnicianPayout::query()->withoutGlobalScopes()->sole()->amount)->toBe(6000);
    // Paid out: neither another amount nor Remove changes it.
    cabReview($job, [$this->tom->id => '99']);
    $this->actingAs($this->owner)->delete(route('jobs.review-received.destroy', $job));
    expect(TechnicianReviewBonus::query()->withoutGlobalScopes()->sole()->amount)->toBe(2000)
        ->and(cabMine($this->tom)['cabinet']['ready'])->toBe('$0.00');
});

test('a bonus after the payout goes to the next one; without an amount only the review counts', function () {
    cabPercent($this->tom, 40);
    $first = cabinetJob([$this->tom]);
    $second = cabinetJob([$this->tom]);
    cabPayOut($this->tom, [$first, $second]);
    Notification::fake();

    cabReview($second, [$this->tom->id => null])->assertSessionHasNoErrors();
    Notification::assertSentTo($this->tom, AppAlert::class, fn (AppAlert $alert) => $alert->title === 'New review!');
    cabReview($first, [$this->tom->id => 20]);

    $cabinet = cabMine($this->tom)['cabinet'];
    expect($cabinet['ready'])->toBe('$20.00')->and($cabinet['stats']['reviews'])->toBe(['count' => 2, 'earned' => '$20.00']);
    cabPayOut($this->tom, [$first])->assertSessionHasNoErrors();
    $history = cabMine($this->tom)['cabinet']['history'];
    expect($history)->toHaveCount(2)->and($history[0]['amount'])->toBe('$20.00')
        ->and($history[0]['jobs'][0])->toMatchArray(['number' => $first->fresh()->number, 'share' => null, 'bonus' => '$20.00']);
});

test('on a shared job the Owner chooses who gets the bonus and how much', function () {
    $job = cabinetJob([$this->tom, $this->sam]);
    cabReview($job, [$this->tom->id => 20, $this->sam->id => 5]);
    expect(cabMine($this->tom)['cabinet']['ready'])->toBe('$20.00')->and(cabMine($this->sam)['cabinet']['ready'])->toBe('$5.00');
    cabReview($job, [$this->sam->id => 30]);
    expect(cabMine($this->tom)['cabinet']['ready'])->toBe('$0.00')->and(cabMine($this->sam)['cabinet']['ready'])->toBe('$30.00');

    // Someone who was not on the job gets nothing.
    $other = memberOf($this->company, UserRole::Technician);
    cabReview($job, [$this->sam->id => 30, $other->id => 40]);
    expect(TechnicianReviewBonus::query()->withoutGlobalScopes()->where('user_id', $other->id)->exists())->toBeFalse();
});

test('the review button is for the Owner on a closed job only', function () {
    $open = cabinetJob([$this->tom], null, closed: false);
    cabReview($open, [$this->tom->id => 20])->assertNotFound();
    $job = cabinetJob([$this->tom]);
    $this->actingAs($this->owner)->get(route('jobs.show', $job))->assertInertia(fn (Assert $page) => $page->has('reviewReceived.people', 1));
    $this->get(route('jobs.show', $open))->assertInertia(fn (Assert $page) => $page->where('reviewReceived', null));
    $this->actingAs($this->tom)->get(route('jobs.show', $job))->assertInertia(fn (Assert $page) => $page->where('reviewReceived', null));
});

test('money back for parts: a receipt added after the payout goes to the next one', function () {
    cabPercent($this->tom, 50);
    $job = cabinetJob([$this->tom], 20000, closed: false);
    cabParts($job, $this->tom, 4000);
    cabClose($job);
    // 50% of $160 + $40.
    expect(cabMine($this->tom)['cabinet']['ready'])->toBe('$120.00');
    cabPayOut($this->tom, [$job]);

    cabParts($job, $this->tom, 1500);
    $cabinet = cabMine($this->tom)['cabinet'];
    expect($cabinet['ready_parts'])->toBe(['shares' => null, 'bonuses' => null, 'reimbursements' => '$15.00']);
    cabPayOut($this->tom, [$job])->assertSessionHasNoErrors();
    expect(cabMine($this->tom)['cabinet']['ready'])->toBe('$0.00')
        ->and(collect(cabMine($this->tom)['cabinet']['history'])->pluck('amount')->all())->toBe(['$15.00', '$120.00']);
});

test('Paid out pressed twice pays once', function () {
    cabPercent($this->tom, 40);
    $jobs = [cabinetJob([$this->tom]), cabinetJob([$this->tom])];
    cabPayOut($this->tom, $jobs, ['request_key' => 'tap-1', 'expected' => 8000])->assertSessionHasNoErrors();
    cabPayOut($this->tom, $jobs, ['request_key' => 'tap-1', 'expected' => 8000])->assertSessionHasNoErrors();
    // Another tap or another tab, without the same key.
    cabPayOut($this->tom, $jobs, ['request_key' => 'tap-2', 'expected' => 8000])->assertSessionHasErrors('amount');
    cabPayOut($this->tom, $jobs)->assertSessionHasErrors('amount');

    expect(TechnicianPayout::query()->withoutGlobalScopes()->count())->toBe(1)
        ->and(TechnicianPayout::query()->withoutGlobalScopes()->sole()->amount)->toBe(8000);
});

test('only the ticked jobs are paid, and an amount that changed meanwhile stops the payout', function () {
    cabPercent($this->tom, 40);
    $a = cabinetJob([$this->tom]);
    $b = cabinetJob([$this->tom]);
    cabShare($this->tom, $a, 'percent', 60);
    cabPayOut($this->tom, [$a, $b], ['expected' => 8000])->assertSessionHasErrors('amount');
    cabPayOut($this->tom, [$a], ['expected' => 6000, 'amount' => '55'])->assertSessionHasNoErrors();
    expect(TechnicianPayout::query()->withoutGlobalScopes()->sole()->amount)->toBe(5500)
        ->and(cabMine($this->tom)['cabinet']['ready'])->toBe('$40.00');
});

test('the technician gets no profit, cost, percent or data of the others', function () {
    cabPercent($this->tom, 41);
    cabPercent($this->sam, 23);
    // Profit $777 of $987 revenue.
    $job = cabinetJob([$this->tom, $this->sam], 98700, closed: false);
    cabParts($job, $this->sam, 21000);
    cabClose($job);
    cabReview($job, [$this->tom->id => 20, $this->sam->id => 31]);
    cabShare($this->sam, $job, 'amount', 66);
    cabPayOut($this->sam, [$job]);
    cabinetJob([$this->sam], 55500);

    $response = $this->actingAs($this->tom)->get(route('cabinet.index'))->assertOk();
    $props = $response->viewData('page')['props'];
    expect($props['cabinet']['ready'])->toBe('$338.57')->and($props['cabinet']['jobs'])->toHaveCount(1)
        ->and(array_keys($props['cabinet']['jobs'][0]))->toBe(['job_id', 'number', 'date', 'customer', 'url', 'status', 'share', 'bonus', 'reimbursement']);

    $sent = json_encode(['cabinet' => $props['cabinet'], 'auth' => $props['auth'], 'rest' => collect($props)->except(['cabinet', 'auth', 'translations', 'appVersion'])]);
    foreach (['777', '987', '$210', '210.00', '$66.00', '$31.00', 'Sam', 'percent', 'profit', 'revenue', '"expenses"', '"41'] as $secret) {
        expect($sent)->not->toContain($secret);
    }

    // View only, and nobody else's.
    $this->get(route('technicians.show', cabMember($this->tom)))->assertForbidden();
    $this->get(route('technicians.show', cabMember($this->sam)))->assertForbidden();
});

test('the Owner sees the same cabinet as the technician', function () {
    cabPercent($this->tom, 42.5);
    cabReview(cabinetJob([$this->tom]), [$this->tom->id => 20]);
    cabinetJob([$this->tom], 30000, paid: false);
    cabPayOut($this->tom, [cabinetJob([$this->tom], 7000)]);

    $mine = cabMine($this->tom)['cabinet'];
    $theirs = cabTheirs($this->tom)['cabinet'];
    unset($mine['stamp'], $theirs['stamp']);
    expect($theirs)->toBe($mine)->and($mine['stats']['jobs']['count'])->toBe(3);

    $this->get(route('technicians.index'))->assertInertia(fn (Assert $page) => $page
        ->component('cabinet/technicians')->where('total', $mine['ready'])->has('technicians', 2)
        ->where('technicians.1.name', 'Tom')->where('technicians.1.ready', $mine['ready'])
        ->where('technicians.1.waiting', $mine['waiting']['amount'])->where('technicians.1.jobs', 3)->where('technicians.1.reviews', 1));
});

test('records count shares of paid jobs by the day of closing; a new one is congratulated once', function () {
    cabPercent($this->tom, 50);
    // Monday $50 + $50, Tuesday $70 with a bonus that does not count, an unpaid $500 job that does not count.
    $this->travelTo('2026-11-23 20:00:00');
    cabinetJob([$this->tom]);
    cabinetJob([$this->tom]);
    $this->travelTo('2026-11-24 20:00:00');
    cabReview(cabinetJob([$this->tom], 14000), [$this->tom->id => 100]);
    cabinetJob([$this->tom], 100000, paid: false);

    $page = cabMine($this->tom);
    expect($page['cabinet']['stats']['records'])->toBe([
        ['kind' => 'day', 'from' => '2026-11-23', 'to' => '2026-11-23', 'amount' => '$100.00'],
        ['kind' => 'week', 'from' => '2026-11-23', 'to' => '2026-11-29', 'amount' => '$170.00'],
        ['kind' => 'month', 'from' => '2026-11-01', 'to' => '2026-11-30', 'amount' => '$170.00'],
    ])->and($page['cabinet']['stats']['total_earned'])->toBe('$270.00')
        // The first look only remembers what is there.
        ->and($page['newRecords'])->toBe([])->and($page['recordsToSee'])->toBeTrue();
    $this->post(route('cabinet.records-seen'))->assertNoContent();

    $this->travelTo('2026-12-02 20:00:00');
    cabinetJob([$this->tom], 24000);
    expect(cabMine($this->tom)['newRecords'])->toBe(['day']);
    // The Owner looking does not use it up.
    cabTheirs($this->tom);
    expect(cabMine($this->tom)['newRecords'])->toBe(['day']);
    $this->post(route('cabinet.records-seen'));
    $again = cabMine($this->tom);
    expect($again['newRecords'])->toBe([])->and($again['recordsToSee'])->toBeFalse();
    expect(User::find($this->tom->id)->membershipFor($this->company)->toArray())->not->toHaveKeys(['payout_share_percent', 'payout_records']);
});

test('a job closed late in the evening counts for the company\'s day', function () {
    cabPercent($this->tom, 50);
    // The evening of December 1 in Vancouver, December 2 in UTC.
    $this->travelTo('2026-12-02 05:00:00');
    cabinetJob([$this->tom]);
    expect(cabMine($this->tom)['cabinet']['stats']['records'][0]['from'])->toBe('2026-12-01');
});

test('medals and how many jobs are left to the next', function () {
    expect(cabMine($this->tom)['cabinet']['stats'])->toBe(['records' => null, 'reviews' => null, 'jobs' => null, 'total_earned' => null]);
    foreach (range(1, 12) as $_) {
        cabinetJob([$this->tom]);
    }
    expect(cabMine($this->tom)['cabinet']['stats']['jobs'])->toBe(['count' => 12, 'medals' => [10], 'next' => 25, 'left' => 13]);
});

test('Need to close lists what is missing with the right action, and done jobs leave it', function () {
    cabPercent($this->tom, 40);
    $this->travelTo('2026-12-01 20:00:00');
    $notClosed = cabinetJob([$this->tom], null, closed: false);
    $this->travelTo('2026-12-02 20:00:00');
    $noInvoice = cabinetJob([$this->tom], null);
    $notSent = cabinetJob([$this->tom], 20000, paid: false, sent: false);
    $noAmount = cabinetJob([$this->tom], 0, paid: false, sent: false);
    // Nothing missing: today's job, waiting for a part, paid, a diagnosis without a repair.
    cabinetJob([$this->tom], null, closed: false);
    $this->travelTo('2026-12-01 20:00:00');
    cabinetJob([$this->tom], null, closed: false)->forceFill(['status' => JobStatus::WaitingForParts])->save();
    $this->travelTo('2026-12-02 20:00:00');
    cabinetJob([$this->tom]);
    cabinetJob([$this->tom], null)->forceFill(['outcome' => JobOutcome::cases()[1]])->save();

    expect(cabMine($this->tom)['cabinet']['need_to_close'])->toBe(4);
    $rows = collect($this->get(route('cabinet.need-to-close'))->viewData('page')['props']['jobs'])->keyBy('job_id');
    expect($rows)->toHaveCount(4)
        ->and($rows[$notClosed->id]['reason'])->toBe('close_job')->and($rows[$notClosed->id]['action_url'])->toBe(route('jobs.show', ['job' => $notClosed, 'close' => 1]))
        ->and($rows[$noInvoice->id]['reason'])->toBe('create_invoice')->and($rows[$noInvoice->id]['action_url'])->toBe(route('invoices.create', $noInvoice))
        ->and($rows[$notSent->id]['reason'])->toBe('send_invoice')
        ->and($rows[$noAmount->id]['reason'])->toBe('add_amount');
    // Every button opens for the technician.
    foreach ($rows as $row) {
        $this->get($row['action_url'])->assertOk();
    }

    Invoice::withoutCompanyScope()->where('service_job_id', $notSent->id)->sole()->forceFill(['sent_at' => now()])->save();
    $cabinet = cabMine($this->tom)['cabinet'];
    expect($cabinet['need_to_close'])->toBe(3)->and($cabinet['waiting'])->toBe(['amount' => '$80.00', 'count' => 1]);
    $this->actingAs($this->owner)->get(route('technicians.need-to-close', cabMember($this->tom)))->assertInertia(fn (Assert $page) => $page->has('jobs', 3)->where('name', 'Tom'));
});

test('Today shows the technician what is ready, and nobody else', function () {
    cabPercent($this->tom, 40);
    cabinetJob([$this->tom]);
    $this->actingAs($this->tom)->get(route('jobs.mine'))->assertInertia(fn (Assert $page) => $page->where('mySettlement', ['electronic' => '$40.00', 'owes' => '$0.00']));
    $this->get(route('jobs.mine', ['date' => '2026-12-03']))->assertInertia(fn (Assert $page) => $page->where('mySettlement', null));
    $this->get(route('today'))->assertInertia(fn (Assert $page) => $page->where('mySettlement', ['electronic' => '$40.00', 'owes' => '$0.00']));
    $this->get('/my-earnings')->assertRedirect('/my-cabinet');
    $this->actingAs($this->owner)->get(route('jobs.mine'))->assertInertia(fn (Assert $page) => $page->where('mySettlement', null));
});
