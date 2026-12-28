<?php

use App\Enums\InvoiceStatus;
use App\Enums\JobStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\BusinessExpense;
use App\Models\BusinessExpenseCategory;
use App\Models\CashMovement;
use App\Models\CashMovementPart;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JobVisit;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\TechnicianPayout;
use App\Models\User;
use App\Support\Payouts\CashParts;
use Illuminate\Testing\TestResponse;

/*
 * Cash with the technician and the settlement (December 26 and 28 tasks): who has the cash of every job, the two amounts
 * that are never taken off one another, "Cash handed over", the payout, and what the technician gets to see.
 */

beforeEach(function () {
    // Wednesday, December 2, 2026 in Vancouver.
    $this->travelTo('2026-12-02 20:00:00');
    $this->company = Company::factory()->create(['timezone' => 'America/Vancouver', 'country' => 'CA', 'currency' => 'CAD', 'works_alone' => false]);
    $this->owner = memberOf($this->company, UserRole::Owner, ['name' => 'Olga']);
    $this->anton = memberOf($this->company, UserRole::Technician, ['name' => 'Anton']);
    $this->sam = memberOf($this->company, UserRole::Technician, ['name' => 'Sam']);
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id]);
    $this->actingAs($this->owner);
});

/** A job of these technicians with an unpaid invoice of $total. */
function settleJob(array $people, int $total = 31500, bool $closed = true): ServiceJob
{
    $customer = Customer::factory()->for(test()->company)->create(['first_name' => 'Mia', 'last_name' => 'Roy']);
    $job = ServiceJob::factory()->for(Property::factory()->for($customer))->create(['brand_id' => test()->brand->id]);
    $visit = JobVisit::factory()->for($job, 'job')->assignedTo($people[0])->create(['scheduled_start' => now()->subHours(3), 'scheduled_end' => now()->subHours(2)]);
    foreach (array_slice($people, 1) as $person) {
        $visit->assignees()->attach($person->id, ['company_id' => test()->company->id]);
    }
    Invoice::factory()->create(['service_job_id' => $job->id, 'currency' => 'CAD'])->forceFill([
        'subtotal' => $total, 'tax_total' => 0, 'total' => $total, 'amount_paid' => 0, 'balance' => $total,
        'status' => InvoiceStatus::Unpaid, 'sent_at' => now(),
    ])->save();
    if ($closed) {
        $job->forceFill(['status' => JobStatus::AwaitingPayment, 'completed_at' => now(), 'closed_at' => now()])->save();
    }

    return $job;
}

function settleInvoice(ServiceJob $job): Invoice
{
    return Invoice::withoutCompanyScope()->where('service_job_id', $job->id)->sole();
}

function settlePay(User $by, ServiceJob $job, array $data = []): TestResponse
{
    return test()->actingAs($by)->post(route('payments.store', settleInvoice($job)), ['method' => 'cash', ...$data]);
}

/** Paid by e-transfer and closed; the technician's part of it is $share. */
function settleShare(User $person, int $share): ServiceJob
{
    $job = settleJob([$person], 100000);
    settlePay(test()->owner, $job, ['method' => 'bank_transfer'])->assertSessionHasNoErrors();
    $job->refresh()->forceFill(['status' => JobStatus::Paid])->save();
    test()->put(route('team.payouts.share', [settleMember($person), $job]), ['share_type' => 'amount', 'share_value' => $share / 100])->assertSessionHasNoErrors();

    return $job;
}

function settleExpense(ServiceJob $job, User $by, int $amount): void
{
    inCompany(test()->company, function () use ($job, $by, $amount) {
        $expense = new BusinessExpense(['service_job_id' => $job->id, 'spent_on' => now()->toDateString(), 'description' => 'Part', 'amount' => $amount, 'tax_amount' => 0, 'paid_by_user_id' => $by->id]);
        $expense->forceFill(['currency' => 'CAD', 'created_by' => $by->id, 'category_id' => BusinessExpenseCategory::query()->firstOrCreate(['normalized_name' => 'job'], ['name' => 'Job'])->id])->save();
    });
}

function settleMember(User $person): Membership
{
    return $person->membershipFor(test()->company);
}

function settleCashPayment(ServiceJob $job): Payment
{
    return Payment::withoutCompanyScope()->where('invoice_id', settleInvoice($job)->id)->where('method', 'cash')->whereNull('refunded_payment_id')->orderBy('id')->first();
}

function settlePayOut(User $person, array $jobs, array $data = []): TestResponse
{
    return test()->actingAs(test()->owner)->post(route('team.payouts.store', settleMember($person)), [
        'job_ids' => collect($jobs)->pluck('id')->all(), 'paid_on' => '2026-12-02', 'method' => 'e_transfer', ...$data,
    ]);
}

function settleHandOver(User $person, array $data = []): TestResponse
{
    return test()->actingAs(test()->owner)->post(route('technicians.cash.store', settleMember($person)), $data);
}

/** The card of the Owner's screen. */
function settleCard(User $person): array
{
    return settleOwnerPage($person)['cabinet']['settlement'];
}

function settleOwnerPage(User $person): array
{
    return test()->actingAs(test()->owner)->get(route('technicians.show', settleMember($person)))->assertOk()->viewData('page')['props'];
}

/** The card of the technician's own cabinet. */
function settleMine(User $person): array
{
    return test()->actingAs($person)->get(route('cabinet.index'))->assertOk()->viewData('page')['props']['cabinet'];
}

function settleRow(User $viewer, ServiceJob $job): array
{
    return test()->actingAs($viewer)->get(route('jobs.show', $job))->assertOk()->viewData('page')['props']['cashPayments'][0];
}

/** What the company sends and what the technician hands over, the same on both screens, and the lines add up to it. */
function settleExpect(User $person, string $electronic, string $owes): void
{
    $sum = fn (array $lines, string $part) => '$'.number_format(collect($lines)->sum(fn (array $line) => (float) str_replace(['$', ','], '', (string) $line[$part])), 2);
    foreach ([settleCard($person), settleMine($person)['settlement']] as $card) {
        expect($card)->toMatchArray(['electronic' => $electronic, 'owes' => $owes])
            ->and([$sum($card['lines'], 'electronic'), $sum($card['lines'], 'owes')])->toBe([$electronic, $owes]);
    }
}

/** A closed job paid in cash to the technician, with their part of it. */
function settleCashJob(User $person, int $total = 10000, int $share = 5000, bool $closed = true): ServiceJob
{
    $job = settleJob([$person], $total, $closed);
    settlePay($person, $job)->assertSessionHasNoErrors();
    if ($closed) {
        $job->refresh()->forceFill(['status' => JobStatus::Paid])->save();
    }
    test()->actingAs(test()->owner)->put(route('team.payouts.share', [settleMember($person), $job]), ['share_type' => 'amount', 'share_value' => $share / 100])->assertSessionHasNoErrors();

    return $job;
}

function settleLine(User $person, ServiceJob $job): array
{
    return collect(settleCard($person)['lines'])->firstWhere('number', $job->fresh()->number);
}

test('85 + GST in cash at 50% and 214.76 without cash: 214.76 is sent, 46.75 is handed over', function () {
    $cash = settleJob([$this->anton], 8925);
    settleInvoice($cash)->forceFill(['subtotal' => 8500, 'tax_total' => 425])->save();
    settlePay($this->anton, $cash)->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->put(route('team.payouts.share', [settleMember($this->anton), $cash]), ['share_type' => 'percent', 'share_value' => 50])->assertSessionHasNoErrors();
    $other = settleShare($this->anton, 21476);

    settleExpect($this->anton, '$214.76', '$46.75');
    expect(settleCard($this->anton))->toMatchArray(['share' => '$257.26', 'collected' => '$89.25', 'keeps' => '$42.50', 'settled' => null, 'owes_input' => '46.75'])
        ->and(settleLine($this->anton, $cash))->toMatchArray(['date' => '2026-12-02', 'customer' => 'Mia Roy', 'collected' => '$89.25', 'keeps' => '$42.50', 'owes' => '$46.75', 'electronic' => '$0.00'])
        ->and(settleLine($this->anton, $other))->toMatchArray(['collected' => '$0.00', 'keeps' => '$0.00', 'owes' => '$0.00', 'electronic' => '$214.76'])
        ->and($this->actingAs($this->anton)->get(route('today'))->viewData('page')['props']['mySettlement'])->toBe(['electronic' => '$214.76', 'owes' => '$46.75']);

    // The payout sends 214.76 and leaves the debt as it is.
    settlePayOut($this->anton, [$cash, $other], ['expected' => 25726, 'expected_transfer' => 21476])->assertSessionHasNoErrors();
    expect(settleMine($this->anton)['history'][0])->toMatchArray(['share' => '$257.26', 'kept' => '$42.50', 'deducted' => null, 'amount' => '$214.76', 'method_label' => __('payouts.methods.e_transfer')]);
    settleExpect($this->anton, '$0.00', '$46.75');
    settleHandOver($this->anton)->assertSessionHasNoErrors();
    settleExpect($this->anton, '$0.00', '$0.00');
});

test('two cash jobs: 100 is owed, handed over it is 0 and nothing is to be sent', function () {
    $first = settleCashJob($this->anton);
    $second = settleCashJob($this->anton);
    settleExpect($this->anton, '$0.00', '$100.00');
    settleHandOver($this->anton)->assertSessionHasNoErrors();
    settleExpect($this->anton, '$0.00', '$0.00');
    $parts = CashMovementPart::withoutCompanyScope()->orderBy('id')->get(['service_job_id', 'payment_id', 'amount'])->toArray();
    expect($parts)->toBe([
        ['service_job_id' => $first->id, 'payment_id' => settleCashPayment($first)->id, 'amount' => 5000],
        ['service_job_id' => $second->id, 'payment_id' => settleCashPayment($second)->id, 'amount' => 5000],
    ])->and(settleCard($this->anton))->toMatchArray(['collected' => '$200.00', 'settled' => '$100.00', 'keeps' => '$100.00', 'has_cash' => true]);

    // Nothing is sent, and the jobs are still closed with a payout.
    settlePayOut($this->anton, [$first, $second], ['expected_transfer' => 0])->assertSessionHasNoErrors();
    expect(settleMine($this->anton)['history'][0])->toMatchArray(['share' => '$100.00', 'kept' => '$100.00', 'amount' => '$0.00', 'method_label' => __('payouts.methods.offset')]);
    settleExpect($this->anton, '$0.00', '$0.00');
});

test('a share above the cash of its job: the rest is sent', function () {
    $job = settleJob([$this->anton], 30000);
    settlePay($this->anton, $job, ['amount' => '100'])->assertSessionHasNoErrors();
    settlePay($this->owner, $job, ['method' => 'bank_transfer'])->assertSessionHasNoErrors();
    $this->put(route('team.payouts.share', [settleMember($this->anton), $job]), ['share_type' => 'percent', 'share_value' => 50]);
    settleExpect($this->anton, '$50.00', '$0.00');
});

test('all the cash of an open or partly paid job is owed until it is closed and paid', function () {
    // Paid in full, not closed: the share is typed, but the cash is owed.
    $open = settleCashJob($this->anton, closed: false);
    $open->refresh()->forceFill(['status' => JobStatus::InProgress, 'closed_at' => null, 'completed_at' => null])->save();
    settleExpect($this->anton, '$50.00', '$100.00');
    $open->forceFill(['status' => JobStatus::Paid, 'closed_at' => now()])->save();
    settleExpect($this->anton, '$0.00', '$50.00');

    // Closed, paid in part.
    $part = settleJob([$this->anton], 20000);
    settlePay($this->anton, $part, ['amount' => '120'])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->put(route('team.payouts.share', [settleMember($this->anton), $part]), ['share_type' => 'percent', 'share_value' => 50]);
    settleExpect($this->anton, '$0.00', '$170.00');
    settlePay($this->anton, $part)->assertSessionHasNoErrors();
    settleExpect($this->anton, '$0.00', '$150.00');
});

test('money back for parts and a bonus are kept from the cash too', function () {
    $job = settleCashJob($this->anton);
    settleExpense($job, $this->anton, 2000);
    $this->actingAs($this->owner)->put(route('jobs.review-received', $job), ['people' => [['user_id' => $this->anton->id, 'amount' => 40]]])->assertSessionHasNoErrors();
    // 50 + 20 + 40 = 110 due, 100 in cash.
    settleExpect($this->anton, '$10.00', '$0.00');
    settlePayOut($this->anton, [$job], ['expected' => 11000, 'expected_transfer' => 1000])->assertSessionHasNoErrors();
    expect(settleMine($this->anton)['history'][0])->toMatchArray(['share' => '$90.00', 'parts' => '$20.00', 'kept' => '$100.00', 'amount' => '$10.00']);
    settleExpect($this->anton, '$0.00', '$0.00');
});

test('a part, and more than owed, handed over; undone, all is as before', function () {
    settleCashJob($this->anton);
    settleCashJob($this->anton);
    settleHandOver($this->anton, ['amount' => '30'])->assertSessionHasNoErrors();
    settleExpect($this->anton, '$0.00', '$70.00');
    // 70 owed + 25 of what Anton kept: 25 is sent instead.
    settleHandOver($this->anton, ['amount' => '95'])->assertSessionHasNoErrors();
    settleExpect($this->anton, '$25.00', '$0.00');
    settleHandOver($this->anton, ['amount' => '75.01'])->assertSessionHasErrors('amount');
    // Nothing is owed: an empty amount hands over nothing.
    settleHandOver($this->anton)->assertSessionHasErrors('amount');

    foreach (settleOwnerPage($this->anton)['handedOver'] as $entry) {
        $this->actingAs($this->owner)->delete(route('technicians.cash.destroy', [settleMember($this->anton), $entry['id']]))->assertSessionHasNoErrors();
    }
    settleExpect($this->anton, '$0.00', '$100.00');
});

test('"Deduct cash owed" takes the debt off the transfer, at most all of it, and settles it at once', function () {
    $cash = settleCashJob($this->anton, 20000, 5000);
    $other = settleShare($this->anton, 10000);
    settleExpect($this->anton, '$100.00', '$150.00');

    settlePayOut($this->anton, [$cash, $other], ['deduct_cash' => true, 'expected_transfer' => 100])->assertSessionHasErrors('amount');
    settlePayOut($this->anton, [$cash, $other], ['deduct_cash' => true, 'expected' => 15000, 'expected_transfer' => 0])->assertSessionHasNoErrors();
    expect(settleMine($this->anton)['history'][0])->toMatchArray(['share' => '$150.00', 'kept' => '$50.00', 'deducted' => '$100.00', 'amount' => '$0.00', 'method_label' => __('payouts.methods.offset')]);
    settleExpect($this->anton, '$0.00', '$50.00');

    $next = settleShare($this->anton, 8000);
    settlePayOut($this->anton, [$next], ['deduct_cash' => true, 'expected_transfer' => 3000])->assertSessionHasNoErrors();
    expect(settleMine($this->anton)['history'][0])->toMatchArray(['deducted' => '$50.00', 'kept' => null, 'amount' => '$30.00']);
    settleExpect($this->anton, '$0.00', '$0.00');
});

test('a payout settles only the cash kept on the ticked jobs', function () {
    $first = settleCashJob($this->anton);
    $second = settleCashJob($this->anton);
    settlePayOut($this->anton, [$second])->assertSessionHasNoErrors();
    expect(settleLine($this->anton, $first))->toMatchArray(['keeps' => '$50.00', 'owes' => '$50.00', 'settled' => null])
        ->and(settleLine($this->anton, $second))->toMatchArray(['keeps' => '$0.00', 'owes' => '$50.00', 'settled' => '$50.00']);
    settleExpect($this->anton, '$0.00', '$100.00');
});

test('entries saved before are written to their jobs once: the amounts and the past payouts stay', function () {
    $first = settleCashJob($this->anton);
    $second = settleCashJob($this->anton);
    $paid = settleCashJob($this->anton, 10000, 4000);
    settlePayOut($this->anton, [$paid])->assertSessionHasNoErrors();
    // As it was saved before: cash taken off with the payout, then 100 handed over, neither with its jobs.
    CashMovement::withoutCompanyScope()->where('type', CashMovement::KEPT)->update(['type' => CashMovement::OFFSET]);
    settleHandOver($this->anton, ['amount' => '100'])->assertSessionHasNoErrors();
    CashMovementPart::withoutCompanyScope()->delete();
    $before = CashMovement::withoutCompanyScope()->orderBy('id')->get()->toArray();
    $payouts = TechnicianPayout::withoutCompanyScope()->get()->toArray();

    CashParts::record();
    CashParts::record();

    expect(CashMovement::withoutCompanyScope()->orderBy('id')->get()->toArray())->toBe($before)
        ->and(TechnicianPayout::withoutCompanyScope()->get()->toArray())->toBe($payouts)
        ->and((int) CashMovementPart::withoutCompanyScope()->sum('amount'))->toBe(14000)
        ->and(settleMine($this->anton)['history'][0])->toMatchArray(['share' => '$40.00', 'kept' => null, 'deducted' => '$40.00', 'amount' => '$0.00']);
    // 300 collected, 140 settled before: 60 is owed, 100 is kept, nothing is asked for twice.
    settleExpect($this->anton, '$0.00', '$60.00');
    expect(settleCard($this->anton)['keeps'])->toBe('$100.00');
});

test('share 370 and cash 315 of another job stay two amounts', function () {
    $cashJob = settleJob([$this->anton]);
    settlePay($this->anton, $cashJob)->assertSessionHasNoErrors();
    $shareJob = settleShare($this->anton, 37000);
    settleExpect($this->anton, '$370.00', '$315.00');
    expect(settleCard($this->anton)['lines'])->toHaveCount(2)
        ->and(settleLine($this->anton, $cashJob))->toMatchArray(['date' => '2026-12-02', 'customer' => 'Mia Roy', 'collected' => '$315.00', 'owes' => '$315.00']);

    settlePayOut($this->anton, [$shareJob], ['expected' => 37000, 'expected_transfer' => 37000])->assertSessionHasNoErrors();
    expect(settleMine($this->anton)['history'][0])->toMatchArray(['share' => '$370.00', 'kept' => null, 'deducted' => null, 'amount' => '$370.00', 'method_label' => __('payouts.methods.e_transfer')]);
    settleExpect($this->anton, '$0.00', '$315.00');
});

test('no share and some cash: the technician owes it, and there is nothing to pay out', function () {
    settlePay($this->anton, settleJob([$this->anton], closed: false));
    settleExpect($this->anton, '$0.00', '$315.00');
    settlePayOut($this->anton, [])->assertSessionHasErrors('amount');
    expect(TechnicianPayout::withoutCompanyScope()->count())->toBe(0);
});

test('a part of the cash is handed over, and a wrong entry is undone', function () {
    settlePay($this->anton, settleJob([$this->anton]));
    settleHandOver($this->anton, ['amount' => '100', 'date' => '2026-12-01', 'note' => 'At the shop'])->assertSessionHasNoErrors();
    settleExpect($this->anton, '$0.00', '$215.00');
    $entry = settleOwnerPage($this->anton)['handedOver'][0];
    expect($entry)->toMatchArray(['date' => '2026-12-01', 'amount' => '$100.00', 'note' => 'At the shop']);

    settleHandOver($this->anton, ['amount' => '215.01'])->assertSessionHasErrors('amount');
    // No fields at all: everything, today.
    settleHandOver($this->anton)->assertSessionHasNoErrors();
    settleExpect($this->anton, '$0.00', '$0.00');

    $this->actingAs($this->owner)->delete(route('technicians.cash.destroy', [settleMember($this->anton), $entry['id']]))->assertSessionHasNoErrors();
    settleExpect($this->anton, '$0.00', '$100.00');
    expect(settleOwnerPage($this->anton)['handedOver'])->toHaveCount(1);
    $this->actingAs($this->owner)->delete(route('technicians.cash.destroy', [settleMember($this->anton), $entry['id']]))->assertSessionHasErrors();
    settleExpect($this->anton, '$0.00', '$100.00');
});

test('a part paid in cash counts at once, and the rest stays unpaid', function () {
    $job = settleJob([$this->anton], closed: false);
    settlePay($this->anton, $job, ['amount' => '115'])->assertSessionHasNoErrors();
    expect(settleInvoice($job)->balance)->toBe(20000);
    settleExpect($this->anton, '$0.00', '$115.00');
});

test('the Owner closes the job for the technician: the cash is with the technician', function () {
    $job = settleJob([$this->anton], closed: false);
    $sheet = $this->actingAs($this->owner)->get(route('jobs.show', $job))->viewData('page')['props'];
    expect($sheet['closeSheet']['cash'])->toBe(['people' => [['id' => $this->anton->id, 'name' => 'Anton'], ['id' => $this->owner->id, 'name' => 'Owner']], 'holder_id' => $this->anton->id])
        ->and($sheet['closeSheet']['invoice']['balance_input'])->toBe('315.00');

    $this->post(route('jobs.close-out', $job), ['token' => 'a', 'method' => 'cash', 'cash_received' => '300', 'send_receipt' => false, 'request_review' => false])->assertSessionHasNoErrors();
    expect(settleInvoice($job)->balance)->toBe(1500);
    settleExpect($this->anton, '$0.00', '$300.00');
    expect(settleRow($this->owner, $job))->toMatchArray(['amount' => '$300.00', 'holder' => 'Anton', 'can_edit' => true]);
});

test('cash with the Owner is not in the settlement', function () {
    $job = settleJob([$this->anton], closed: false);
    $this->actingAs($this->anton)->post(route('jobs.close-out', $job), ['token' => 'a', 'method' => 'cash', 'cash_holder_id' => $this->owner->id, 'send_receipt' => false, 'request_review' => false])->assertSessionHasNoErrors();
    settleExpect($this->anton, '$0.00', '$0.00');
    expect(settleRow($this->anton, $job))->toMatchArray(['holder' => 'Owner', 'can_edit' => false]);
});

test('Take payment and Close by voice record who has the cash', function () {
    $taken = settleJob([$this->anton]);
    $this->actingAs($this->owner)->postJson(route('charges.store'), ['method' => 'cash', 'invoice_id' => settleInvoice($taken)->id, 'amount' => '100', 'cash_holder_id' => $this->anton->id])
        ->assertOk()->assertJsonPath('status', 'paid');
    settleExpect($this->anton, '$0.00', '$100.00');

    $customer = Customer::factory()->for($this->company)->create();
    $voice = ServiceJob::factory()->for(Property::factory()->for($customer))->withVisit($this->sam)->create(['brand_id' => $this->brand->id]);
    $this->actingAs($this->sam)->post(route('jobs.voice-close', $voice), [
        'note' => '', 'lines' => [['description' => 'Repair', 'amount' => 200, 'kind' => 'service', 'tax_rate_ids' => []]], 'expenses' => [],
        'amounts_include_tax' => false, 'payment' => 'cash', 'cash_received' => '150', 'status' => 'completed', 'send' => false,
    ])->assertSessionHasNoErrors();
    expect(settleInvoice($voice)->balance)->toBe(5000);
    settleExpect($this->sam, '$0.00', '$150.00');

    // Somebody who is not on the job cannot be picked.
    settlePay($this->owner, settleJob([$this->anton]), ['cash_holder_id' => $this->sam->id])->assertSessionHasErrors('cash_holder_id');
});

test('the amount and the holder are corrected, the invoice follows and the old values are in the change log', function () {
    $job = settleJob([$this->anton, $this->sam]);
    settlePay($this->anton, $job);
    $payment = settleCashPayment($job);

    $this->actingAs($this->owner)->patch(route('payments.update', $payment), ['amount' => '300', 'cash_holder_id' => $this->sam->id])->assertSessionHasNoErrors();
    expect(settleInvoice($job)->balance)->toBe(1500);
    settleExpect($this->anton, '$0.00', '$0.00');
    settleExpect($this->sam, '$0.00', '$300.00');
    // Once more: the cash is not counted twice.
    $this->actingAs($this->owner)->patch(route('payments.update', $payment), ['amount' => '315'])->assertSessionHasNoErrors();
    settleExpect($this->sam, '$0.00', '$315.00');
    $this->patch(route('payments.update', $payment), ['amount' => '316'])->assertSessionHasErrors('amount');

    $logs = AuditLog::query()->where('auditable_type', $payment->getMorphClass())->where('auditable_id', $payment->id)->get()->map(fn ($log) => json_encode($log->toArray()))->implode(' ');
    expect($logs)->toContain('31500')->toContain('30000')->toContain('"cash_holder":"Anton"')->toContain('"cash_holder":"Sam"');
});

test('another method, a cancelled payment and a deleted job take the cash off at once', function () {
    $job = settleJob([$this->anton]);
    settlePay($this->anton, $job);
    $payment = settleCashPayment($job);
    $this->actingAs($this->owner)->patch(route('payments.update', $payment), ['method' => 'bank_transfer'])->assertSessionHasNoErrors();
    settleExpect($this->anton, '$0.00', '$0.00');
    // Back to cash from the office: with the technician of the job again.
    $this->actingAs($this->owner)->patch(route('payments.update', $payment), ['method' => 'cash'])->assertSessionHasNoErrors();
    settleExpect($this->anton, '$0.00', '$315.00');
    $this->actingAs($this->owner)->post(route('payments.void', $payment))->assertSessionHasNoErrors();
    settleExpect($this->anton, '$0.00', '$0.00');
    expect(settleInvoice($job)->balance)->toBe(31500);
});

test('a payment cancelled after the payout leaves it as it is; the cash settled is paid back', function () {
    $job = settleCashJob($this->anton);
    settlePayOut($this->anton, [$job])->assertSessionHasNoErrors();
    settleHandOver($this->anton)->assertSessionHasNoErrors();
    settleExpect($this->anton, '$0.00', '$0.00');
    $this->actingAs($this->owner)->post(route('payments.void', settleCashPayment($job)))->assertSessionHasNoErrors();

    expect(settleMine($this->anton)['history'][0])->toMatchArray(['share' => '$50.00', 'kept' => '$50.00', 'amount' => '$0.00'])
        ->and(settleCard($this->anton)['returned'])->toBe('$100.00');
    settleExpect($this->anton, '$100.00', '$0.00');

    settlePayOut($this->anton, [$job], ['expected' => 0, 'expected_transfer' => 10000])->assertSessionHasNoErrors();
    expect(settleMine($this->anton)['history'][0])->toMatchArray(['returned' => '$100.00', 'amount' => '$100.00', 'method_label' => __('payouts.methods.e_transfer')]);
    settleExpect($this->anton, '$0.00', '$0.00');
});

test('a payment cancelled before the payout takes its cash and its share off', function () {
    $job = settleCashJob($this->anton);
    $this->actingAs($this->owner)->post(route('payments.void', settleCashPayment($job)))->assertSessionHasNoErrors();
    settleExpect($this->anton, '$0.00', '$0.00');
});

test('a refund in cash after the payout comes from the person giving it', function () {
    $job = settleCashJob($this->anton);
    settlePayOut($this->anton, [$job])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post(route('invoices.refund', settleInvoice($job)), ['amount' => '100.00', 'method' => 'cash'])->assertSessionHasNoErrors();
    settleExpect($this->anton, '$0.00', '$50.00');
});

test('a refund in cash comes out of the cash in hand', function () {
    $job = settleJob([$this->anton]);
    settlePay($this->anton, $job);
    $this->actingAs($this->owner)->post(route('invoices.refund', settleInvoice($job)), ['amount' => '65.00', 'method' => 'cash', 'reason' => 'Goodwill'])->assertSessionHasNoErrors();
    settleExpect($this->anton, '$0.00', '$250.00');
});

test('on a shared job the cash is only with the one who took it', function () {
    $job = settleJob([$this->anton, $this->sam]);
    settlePay($this->sam, $job);
    settleExpect($this->sam, '$0.00', '$315.00');
    settleExpect($this->anton, '$0.00', '$0.00');
    // Anton sees who has it but cannot change it.
    expect(settleRow($this->anton, $job))->toMatchArray(['holder' => 'Sam', 'can_edit' => false, 'people' => []]);
    $this->actingAs($this->anton)->patch(route('payments.update', settleCashPayment($job)), ['amount' => '10'])->assertSessionHasErrors('amount');
    $this->patch(route('payments.update', settleCashPayment($job)), ['cash_holder_id' => $this->anton->id])->assertSessionHasErrors('amount');
    settleExpect($this->sam, '$0.00', '$315.00');
});

test('a double tap pays, takes off and hands over once', function () {
    $job = settleCashJob($this->anton);
    $shareJob = settleShare($this->anton, 3000);
    foreach ([1, 2] as $tap) {
        settlePayOut($this->anton, [$job, $shareJob], ['request_key' => 'pay-1', 'deduct_cash' => true, 'expected' => 8000, 'expected_transfer' => 0])->assertSessionHasNoErrors();
    }
    settleExpect($this->anton, '$0.00', '$20.00');
    foreach ([1, 2] as $tap) {
        settleHandOver($this->anton, ['amount' => '15', 'request_key' => 'cash-1'])->assertSessionHasNoErrors();
    }
    expect(TechnicianPayout::withoutCompanyScope()->count())->toBe(1);
    settleExpect($this->anton, '$0.00', '$5.00');
});

test('a transfer that changed since the window was opened is not paid unseen', function () {
    $job = settleShare($this->anton, 37000);
    settlePayOut($this->anton, [$job], ['expected' => 37000, 'expected_transfer' => 5500])->assertSessionHasErrors('amount');
    // A window opened before the update, where the cash was taken off by itself.
    settlePayOut($this->anton, [$job], ['expected' => 37000, 'expected_cash' => 0])->assertSessionHasErrors('amount');
    expect(TechnicianPayout::withoutCompanyScope()->count())->toBe(0)
        ->and(CashMovement::withoutCompanyScope()->where('type', '!=', CashMovement::COLLECTED)->count())->toBe(0);
});

test('a technician corrects their own cash until it is handed over', function () {
    $job = settleJob([$this->anton]);
    settlePay($this->anton, $job);
    $payment = settleCashPayment($job);
    expect(settleRow($this->anton, $job)['can_edit'])->toBeTrue();
    $this->actingAs($this->anton)->patch(route('payments.update', $payment), ['amount' => '310'])->assertSessionHasNoErrors();
    settleExpect($this->anton, '$0.00', '$310.00');

    settleHandOver($this->anton, ['amount' => '10']);
    expect(settleRow($this->anton, $job)['can_edit'])->toBeFalse()->and(settleRow($this->owner, $job)['can_edit'])->toBeTrue();
    $this->actingAs($this->anton)->patch(route('payments.update', $payment), ['amount' => '300'])->assertSessionHasErrors('amount');
    $this->actingAs($this->owner)->patch(route('payments.update', $payment), ['amount' => '300'])->assertSessionHasNoErrors();
    settleExpect($this->anton, '$0.00', '$290.00');
});

test('cash recorded before without a person keeps its payment, and the Owner picks who has it', function () {
    $job = settleJob([$this->anton]);
    settlePay($this->anton, $job);
    CashMovement::withoutCompanyScope()->toBase()->delete();
    expect(settleRow($this->owner, $job))->toMatchArray(['amount' => '$315.00', 'holder' => null, 'can_edit' => true]);
    settleExpect($this->anton, '$0.00', '$0.00');
    $this->actingAs($this->owner)->patch(route('payments.update', settleCashPayment($job)), ['cash_holder_id' => $this->anton->id])->assertSessionHasNoErrors();
    settleExpect($this->anton, '$0.00', '$315.00');
});

test('the shares, records and statistics are the same with and without cash', function () {
    foreach ([[$this->anton, 'cash'], [$this->sam, 'bank_transfer']] as [$person, $method]) {
        settlePay($person, settleJob([$person]), ['method' => $method])->assertSessionHasNoErrors();
        settleShare($person, 37000);
    }
    $cash = settleMine($this->anton);
    $transfer = settleMine($this->sam);
    expect($cash['settlement']['collected'])->toBe('$315.00')->and($cash['stats'])->toBe($transfer['stats'])
        ->and($cash['ready'])->toBe($transfer['ready'])->and($cash['ready_parts'])->toBe($transfer['ready_parts']);
});

test('the technician gets only their own money and cannot press "Cash handed over"', function () {
    settlePay($this->sam, settleJob([$this->sam], 98700));
    $antonJob = settleJob([$this->anton]);
    settlePay($this->anton, $antonJob);
    $membership = settleMember($this->anton);
    $this->put(route('technicians.percent', $membership), ['percent' => 41]);

    $page = json_encode($this->actingAs($this->anton)->get(route('cabinet.index'))->viewData('page')['props']['cabinet']);
    expect($page)->not->toContain('987')->not->toContain('Sam')->not->toContain('profit')->not->toContain('percent')->not->toContain('handedOver');
    expect($this->get(route('today'))->viewData('page')['props']['mySettlement'])->toBe(['electronic' => '$0.00', 'owes' => '$315.00']);

    $this->post(route('technicians.cash.store', $membership))->assertForbidden();
    $this->post(route('technicians.cash.store', settleMember($this->sam)))->assertForbidden();
    $this->get(route('technicians.show', $membership))->assertForbidden();
    settleHandOver($this->anton, ['amount' => '10']);
    $entry = CashMovement::withoutCompanyScope()->where('type', CashMovement::DEPOSIT)->sole();
    $this->actingAs($this->anton)->delete(route('technicians.cash.destroy', [$membership, $entry->id]))->assertForbidden();
    settleExpect($this->anton, '$0.00', '$305.00');
});

test('the Technicians screen shows the two amounts of each', function () {
    settlePay($this->anton, settleJob([$this->anton]));
    settleShare($this->anton, 37000);
    $cards = collect($this->actingAs($this->owner)->get(route('technicians.index'))->viewData('page')['props']['technicians'])->keyBy('name');
    expect($cards['Anton'])->toMatchArray(['settlement' => ['electronic' => '$370.00', 'owes' => '$315.00']])
        ->and($cards['Sam'])->toMatchArray(['settlement' => ['electronic' => '$0.00', 'owes' => '$0.00']]);
});

test('another company cannot see or change the cash', function () {
    $stranger = memberOf(Company::factory()->create(['currency' => 'CAD']), UserRole::Owner);
    $job = settleJob([$this->anton]);
    settlePay($this->anton, $job);
    settleHandOver($this->anton, ['amount' => '10']);
    $membership = settleMember($this->anton);
    $entry = CashMovement::withoutCompanyScope()->where('type', CashMovement::DEPOSIT)->sole();
    $payment = settleCashPayment($job);

    $this->actingAs($stranger)->post(route('technicians.cash.store', $membership))->assertNotFound();
    $this->delete(route('technicians.cash.destroy', [$membership, $entry->id]))->assertNotFound();
    $this->patch(route('payments.update', $payment), ['amount' => '1'])->assertNotFound();
    settleExpect($this->anton, '$0.00', '$305.00');
});
