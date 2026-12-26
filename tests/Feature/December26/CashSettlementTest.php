<?php

use App\Enums\InvoiceStatus;
use App\Enums\JobStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\CashMovement;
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
use Illuminate\Testing\TestResponse;

/*
 * Cash with the technician and the settlement (December 26 task): who has the cash of every job, what it takes off the
 * payout, "Cash handed over", and what the technician gets to see.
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

function settleExpect(User $person, string $state, string $amount, string $cash): void
{
    expect(settleCard($person))->toMatchArray(['state' => $state, 'amount' => $amount, 'cash' => $cash])
        ->and(settleMine($person)['settlement'])->toMatchArray(['state' => $state, 'amount' => $amount, 'cash' => $cash]);
}

test('share 370 and cash 315: 55 is transferred', function () {
    $cashJob = settleJob([$this->anton]);
    settlePay($this->anton, $cashJob)->assertSessionHasNoErrors();
    $shareJob = settleShare($this->anton, 37000);
    settleExpect($this->anton, 'to_technician', '$55.00', '$315.00');
    expect(settleCard($this->anton)['lines'])->toHaveCount(1)
        ->and(settleCard($this->anton)['lines'][0])->toMatchArray(['date' => '2026-12-02', 'customer' => 'Mia Roy', 'number' => $cashJob->number, 'amount' => '$315.00']);

    settlePayOut($this->anton, [$shareJob], ['expected' => 37000, 'expected_cash' => 31500])->assertSessionHasNoErrors();
    expect(settleMine($this->anton)['history'][0])->toMatchArray(['share' => '$370.00', 'cash' => '$315.00', 'amount' => '$55.00', 'method_label' => __('payouts.methods.e_transfer')]);
    settleExpect($this->anton, 'settled', '$0.00', '$0.00');
});

test('share 100 and cash 315: nothing is transferred and 215 stays', function () {
    settlePay($this->anton, settleJob([$this->anton]));
    $shareJob = settleShare($this->anton, 10000);
    settleExpect($this->anton, 'to_company', '$215.00', '$315.00');

    settlePayOut($this->anton, [$shareJob])->assertSessionHasNoErrors();
    expect(settleMine($this->anton)['history'][0])->toMatchArray(['share' => '$100.00', 'cash' => '$100.00', 'amount' => '$0.00', 'method_label' => __('payouts.methods.offset')]);
    settleExpect($this->anton, 'to_company', '$215.00', '$215.00');
    expect(settleCard($this->anton)['lines'][0]['amount'])->toBe('$215.00');
});

test('no share and some cash: the technician owes it, and there is nothing to pay out', function () {
    settlePay($this->anton, settleJob([$this->anton], closed: false));
    settleExpect($this->anton, 'to_company', '$315.00', '$315.00');
    settlePayOut($this->anton, [])->assertSessionHasErrors('amount');
    expect(TechnicianPayout::withoutCompanyScope()->count())->toBe(0);
});

test('a part of the cash is handed over, and a wrong entry is undone', function () {
    settlePay($this->anton, settleJob([$this->anton]));
    settleHandOver($this->anton, ['amount' => '100', 'date' => '2026-12-01', 'note' => 'At the shop'])->assertSessionHasNoErrors();
    settleExpect($this->anton, 'to_company', '$215.00', '$215.00');
    $entry = settleOwnerPage($this->anton)['handedOver'][0];
    expect($entry)->toMatchArray(['date' => '2026-12-01', 'amount' => '$100.00', 'note' => 'At the shop']);

    settleHandOver($this->anton, ['amount' => '215.01'])->assertSessionHasErrors('amount');
    // No fields at all: everything, today.
    settleHandOver($this->anton)->assertSessionHasNoErrors();
    settleExpect($this->anton, 'settled', '$0.00', '$0.00');

    $this->actingAs($this->owner)->delete(route('technicians.cash.destroy', [settleMember($this->anton), $entry['id']]))->assertSessionHasNoErrors();
    settleExpect($this->anton, 'to_company', '$100.00', '$100.00');
    expect(settleOwnerPage($this->anton)['handedOver'])->toHaveCount(1);
    $this->actingAs($this->owner)->delete(route('technicians.cash.destroy', [settleMember($this->anton), $entry['id']]))->assertSessionHasErrors();
    settleExpect($this->anton, 'to_company', '$100.00', '$100.00');
});

test('a part paid in cash counts at once, and the rest stays unpaid', function () {
    $job = settleJob([$this->anton], closed: false);
    settlePay($this->anton, $job, ['amount' => '115'])->assertSessionHasNoErrors();
    expect(settleInvoice($job)->balance)->toBe(20000);
    settleExpect($this->anton, 'to_company', '$115.00', '$115.00');
});

test('the Owner closes the job for the technician: the cash is with the technician', function () {
    $job = settleJob([$this->anton], closed: false);
    $sheet = $this->actingAs($this->owner)->get(route('jobs.show', $job))->viewData('page')['props'];
    expect($sheet['closeSheet']['cash'])->toBe(['people' => [['id' => $this->anton->id, 'name' => 'Anton'], ['id' => $this->owner->id, 'name' => 'Owner']], 'holder_id' => $this->anton->id])
        ->and($sheet['closeSheet']['invoice']['balance_input'])->toBe('315.00');

    $this->post(route('jobs.close-out', $job), ['token' => 'a', 'method' => 'cash', 'cash_received' => '300', 'send_receipt' => false, 'request_review' => false])->assertSessionHasNoErrors();
    expect(settleInvoice($job)->balance)->toBe(1500);
    settleExpect($this->anton, 'to_company', '$300.00', '$300.00');
    expect(settleRow($this->owner, $job))->toMatchArray(['amount' => '$300.00', 'holder' => 'Anton', 'can_edit' => true]);
});

test('cash with the Owner is not in the settlement', function () {
    $job = settleJob([$this->anton], closed: false);
    $this->actingAs($this->anton)->post(route('jobs.close-out', $job), ['token' => 'a', 'method' => 'cash', 'cash_holder_id' => $this->owner->id, 'send_receipt' => false, 'request_review' => false])->assertSessionHasNoErrors();
    settleExpect($this->anton, 'settled', '$0.00', '$0.00');
    expect(settleRow($this->anton, $job))->toMatchArray(['holder' => 'Owner', 'can_edit' => false]);
});

test('Take payment and Close by voice record who has the cash', function () {
    $taken = settleJob([$this->anton]);
    $this->actingAs($this->owner)->postJson(route('charges.store'), ['method' => 'cash', 'invoice_id' => settleInvoice($taken)->id, 'amount' => '100', 'cash_holder_id' => $this->anton->id])
        ->assertOk()->assertJsonPath('status', 'paid');
    settleExpect($this->anton, 'to_company', '$100.00', '$100.00');

    $customer = Customer::factory()->for($this->company)->create();
    $voice = ServiceJob::factory()->for(Property::factory()->for($customer))->withVisit($this->sam)->create(['brand_id' => $this->brand->id]);
    $this->actingAs($this->sam)->post(route('jobs.voice-close', $voice), [
        'note' => '', 'lines' => [['description' => 'Repair', 'amount' => 200, 'kind' => 'service', 'tax_rate_ids' => []]], 'expenses' => [],
        'amounts_include_tax' => false, 'payment' => 'cash', 'cash_received' => '150', 'status' => 'completed', 'send' => false,
    ])->assertSessionHasNoErrors();
    expect(settleInvoice($voice)->balance)->toBe(5000);
    settleExpect($this->sam, 'to_company', '$150.00', '$150.00');

    // Somebody who is not on the job cannot be picked.
    settlePay($this->owner, settleJob([$this->anton]), ['cash_holder_id' => $this->sam->id])->assertSessionHasErrors('cash_holder_id');
});

test('the amount and the holder are corrected, the invoice follows and the old values are in the change log', function () {
    $job = settleJob([$this->anton, $this->sam]);
    settlePay($this->anton, $job);
    $payment = settleCashPayment($job);

    $this->actingAs($this->owner)->patch(route('payments.update', $payment), ['amount' => '300', 'cash_holder_id' => $this->sam->id])->assertSessionHasNoErrors();
    expect(settleInvoice($job)->balance)->toBe(1500);
    settleExpect($this->anton, 'settled', '$0.00', '$0.00');
    settleExpect($this->sam, 'to_company', '$300.00', '$300.00');
    // Once more: the cash is not counted twice.
    $this->actingAs($this->owner)->patch(route('payments.update', $payment), ['amount' => '315'])->assertSessionHasNoErrors();
    settleExpect($this->sam, 'to_company', '$315.00', '$315.00');
    $this->patch(route('payments.update', $payment), ['amount' => '316'])->assertSessionHasErrors('amount');

    $logs = AuditLog::query()->where('auditable_type', $payment->getMorphClass())->where('auditable_id', $payment->id)->get()->map(fn ($log) => json_encode($log->toArray()))->implode(' ');
    expect($logs)->toContain('31500')->toContain('30000')->toContain('"cash_holder":"Anton"')->toContain('"cash_holder":"Sam"');
});

test('another method, a cancelled payment and a deleted job take the cash off at once', function () {
    $job = settleJob([$this->anton]);
    settlePay($this->anton, $job);
    $payment = settleCashPayment($job);
    $this->actingAs($this->owner)->patch(route('payments.update', $payment), ['method' => 'bank_transfer'])->assertSessionHasNoErrors();
    settleExpect($this->anton, 'settled', '$0.00', '$0.00');
    // Back to cash from the office: with the technician of the job again.
    $this->actingAs($this->owner)->patch(route('payments.update', $payment), ['method' => 'cash'])->assertSessionHasNoErrors();
    settleExpect($this->anton, 'to_company', '$315.00', '$315.00');
    $this->actingAs($this->owner)->post(route('payments.void', $payment))->assertSessionHasNoErrors();
    settleExpect($this->anton, 'settled', '$0.00', '$0.00');
    expect(settleInvoice($job)->balance)->toBe(31500);
});

test('a payment cancelled after the payout leaves it as it is; the difference goes to the next one', function () {
    $cashJob = settleJob([$this->anton]);
    settlePay($this->anton, $cashJob);
    settlePayOut($this->anton, [settleShare($this->anton, 37000)])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post(route('payments.void', settleCashPayment($cashJob)))->assertSessionHasNoErrors();

    expect(settleMine($this->anton)['history'][0])->toMatchArray(['share' => '$370.00', 'cash' => '$315.00', 'amount' => '$55.00']);
    settleExpect($this->anton, 'to_technician', '$315.00', '-$315.00');

    // Paid back with the next payout, even with no jobs in it.
    settlePayOut($this->anton, [], ['expected' => 0, 'expected_cash' => -31500])->assertSessionHasNoErrors();
    expect(settleMine($this->anton)['history'][0])->toMatchArray(['amount' => '$315.00', 'method_label' => __('payouts.methods.e_transfer')]);
    settleExpect($this->anton, 'settled', '$0.00', '$0.00');
});

test('a refund in cash comes out of the cash in hand', function () {
    $job = settleJob([$this->anton]);
    settlePay($this->anton, $job);
    $this->actingAs($this->owner)->post(route('invoices.refund', settleInvoice($job)), ['amount' => '65.00', 'method' => 'cash', 'reason' => 'Goodwill'])->assertSessionHasNoErrors();
    settleExpect($this->anton, 'to_company', '$250.00', '$250.00');
});

test('on a shared job the cash is only with the one who took it', function () {
    $job = settleJob([$this->anton, $this->sam]);
    settlePay($this->sam, $job);
    settleExpect($this->sam, 'to_company', '$315.00', '$315.00');
    settleExpect($this->anton, 'settled', '$0.00', '$0.00');
    // Anton sees who has it but cannot change it.
    expect(settleRow($this->anton, $job))->toMatchArray(['holder' => 'Sam', 'can_edit' => false, 'people' => []]);
    $this->actingAs($this->anton)->patch(route('payments.update', settleCashPayment($job)), ['amount' => '10'])->assertSessionHasErrors('amount');
    $this->patch(route('payments.update', settleCashPayment($job)), ['cash_holder_id' => $this->anton->id])->assertSessionHasErrors('amount');
    settleExpect($this->sam, 'to_company', '$315.00', '$315.00');
});

test('a double tap pays, takes off and hands over once', function () {
    settlePay($this->anton, settleJob([$this->anton]));
    $shareJob = settleShare($this->anton, 10000);
    foreach ([1, 2] as $tap) {
        settlePayOut($this->anton, [$shareJob], ['request_key' => 'pay-1', 'expected' => 10000, 'expected_cash' => 31500])->assertSessionHasNoErrors();
    }
    foreach ([1, 2] as $tap) {
        settleHandOver($this->anton, ['amount' => '15', 'request_key' => 'cash-1'])->assertSessionHasNoErrors();
    }
    expect(TechnicianPayout::withoutCompanyScope()->count())->toBe(1);
    settleExpect($this->anton, 'to_company', '$200.00', '$200.00');
});

test('"Deduct cash in hand" switched off transfers the whole share and keeps the cash', function () {
    settlePay($this->anton, settleJob([$this->anton]));
    settlePayOut($this->anton, [settleShare($this->anton, 37000)], ['deduct_cash' => false])->assertSessionHasNoErrors();
    expect(settleMine($this->anton)['history'][0])->toMatchArray(['share' => '$370.00', 'cash' => null, 'amount' => '$370.00']);
    settleExpect($this->anton, 'to_company', '$315.00', '$315.00');
});

test('cash that changed since the window was opened is not taken off unseen', function () {
    settlePay($this->anton, settleJob([$this->anton]));
    settlePayOut($this->anton, [settleShare($this->anton, 37000)], ['expected' => 37000, 'expected_cash' => 0])->assertSessionHasErrors('amount');
    expect(TechnicianPayout::withoutCompanyScope()->count())->toBe(0)
        ->and(CashMovement::withoutCompanyScope()->where('type', CashMovement::OFFSET)->count())->toBe(0);
});

test('a technician corrects their own cash until it is handed over', function () {
    $job = settleJob([$this->anton]);
    settlePay($this->anton, $job);
    $payment = settleCashPayment($job);
    expect(settleRow($this->anton, $job)['can_edit'])->toBeTrue();
    $this->actingAs($this->anton)->patch(route('payments.update', $payment), ['amount' => '310'])->assertSessionHasNoErrors();
    settleExpect($this->anton, 'to_company', '$310.00', '$310.00');

    settleHandOver($this->anton, ['amount' => '10']);
    expect(settleRow($this->anton, $job)['can_edit'])->toBeFalse()->and(settleRow($this->owner, $job)['can_edit'])->toBeTrue();
    $this->actingAs($this->anton)->patch(route('payments.update', $payment), ['amount' => '300'])->assertSessionHasErrors('amount');
    $this->actingAs($this->owner)->patch(route('payments.update', $payment), ['amount' => '300'])->assertSessionHasNoErrors();
    settleExpect($this->anton, 'to_company', '$290.00', '$290.00');
});

test('cash recorded before without a person keeps its payment, and the Owner picks who has it', function () {
    $job = settleJob([$this->anton]);
    settlePay($this->anton, $job);
    CashMovement::withoutCompanyScope()->toBase()->delete();
    expect(settleRow($this->owner, $job))->toMatchArray(['amount' => '$315.00', 'holder' => null, 'can_edit' => true]);
    settleExpect($this->anton, 'settled', '$0.00', '$0.00');
    $this->actingAs($this->owner)->patch(route('payments.update', settleCashPayment($job)), ['cash_holder_id' => $this->anton->id])->assertSessionHasNoErrors();
    settleExpect($this->anton, 'to_company', '$315.00', '$315.00');
});

test('the shares, records and statistics are the same with and without cash', function () {
    foreach ([[$this->anton, 'cash'], [$this->sam, 'bank_transfer']] as [$person, $method]) {
        settlePay($person, settleJob([$person]), ['method' => $method])->assertSessionHasNoErrors();
        settleShare($person, 37000);
    }
    $cash = settleMine($this->anton);
    $transfer = settleMine($this->sam);
    expect($cash['settlement']['cash'])->toBe('$315.00')->and($cash['stats'])->toBe($transfer['stats'])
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
    expect($this->get(route('today'))->viewData('page')['props']['mySettlement'])->toBe(['state' => 'to_company', 'amount' => '$315.00']);

    $this->post(route('technicians.cash.store', $membership))->assertForbidden();
    $this->post(route('technicians.cash.store', settleMember($this->sam)))->assertForbidden();
    $this->get(route('technicians.show', $membership))->assertForbidden();
    settleHandOver($this->anton, ['amount' => '10']);
    $entry = CashMovement::withoutCompanyScope()->where('type', CashMovement::DEPOSIT)->sole();
    $this->actingAs($this->anton)->delete(route('technicians.cash.destroy', [$membership, $entry->id]))->assertForbidden();
    settleExpect($this->anton, 'to_company', '$305.00', '$305.00');
});

test('the Technicians screen shows the cash and the result of each', function () {
    settlePay($this->anton, settleJob([$this->anton]));
    settleShare($this->anton, 37000);
    $cards = collect($this->actingAs($this->owner)->get(route('technicians.index'))->viewData('page')['props']['technicians'])->keyBy('name');
    expect($cards['Anton'])->toMatchArray(['cash' => '$315.00', 'settlement' => ['state' => 'to_technician', 'amount' => '$55.00']])
        ->and($cards['Sam'])->toMatchArray(['cash' => '$0.00', 'settlement' => ['state' => 'settled', 'amount' => '$0.00']]);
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
    settleExpect($this->anton, 'to_company', '$305.00', '$305.00');
});
