<?php

use App\Enums\InvoiceStatus;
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
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Technician share and payouts (December 3 and 24 tasks): profit = invoices without taxes − job costs; the technician's
 * percent or a share typed for one job; "To pay out" = shares + bonuses + expenses the technician paid.
 */

beforeEach(function () {
    // Wednesday, December 2, 2026 in Vancouver.
    $this->travelTo('2026-12-02 20:00:00');
    $this->company = Company::factory()->create(['timezone' => 'America/Vancouver', 'country' => 'CA', 'currency' => 'CAD', 'works_alone' => false]);
    $this->owner = memberOf($this->company, UserRole::Owner);
    $this->tech = memberOf($this->company, UserRole::Technician, ['name' => 'Tom']);
    $this->membership = $this->tech->membershipFor($this->company);
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id]);
});

/** A job of the technician with an invoice: $total with $tax, paid or not. */
function techJob(User $tech, int $total, int $tax, bool $paid = true): ServiceJob
{
    $company = test()->company;
    $customer = Customer::factory()->for($company)->create();
    $job = ServiceJob::factory()->for(Property::factory()->for($customer))->create(['brand_id' => test()->brand->id]);
    JobVisit::factory()->for($job, 'job')->assignedTo($tech)->create(['scheduled_start' => now()->subHours(3), 'scheduled_end' => now()->subHours(2)]);
    $invoice = Invoice::factory()->create(['service_job_id' => $job->id, 'currency' => 'CAD']);
    $invoice->forceFill([
        'subtotal' => $total - $tax, 'tax_total' => $tax, 'total' => $total,
        'amount_paid' => $paid ? $total : 0, 'balance' => $paid ? 0 : $total,
        'status' => $paid ? InvoiceStatus::Paid : InvoiceStatus::Unpaid, 'paid_at' => $paid ? now() : null,
    ])->save();

    // Closed on the day of the work.
    $job->forceFill(['status' => $paid ? JobStatus::Paid : JobStatus::AwaitingPayment, 'completed_at' => now(), 'closed_at' => now()])->save();

    return $job;
}

function techPercent(int|float|string|null $percent, ?Membership $membership = null): void
{
    test()->actingAs(test()->owner)->put(route('technicians.percent', $membership ?? test()->membership), ['percent' => $percent])->assertSessionHasNoErrors();
}

function techExpense(ServiceJob $job, User $by, int $amount, bool $paidByTech): void
{
    inCompany(test()->company, function () use ($job, $by, $amount, $paidByTech) {
        $expense = new BusinessExpense(['service_job_id' => $job->id, 'spent_on' => now()->toDateString(), 'description' => 'Part', 'amount' => $amount, 'tax_amount' => 0, 'paid_by_user_id' => $paidByTech ? $by->id : null]);
        $expense->forceFill(['currency' => 'CAD', 'created_by' => $by->id, 'category_id' => BusinessExpenseCategory::query()->firstOrCreate(['normalized_name' => 'job'], ['name' => 'Job'])->id])->save();
    });
}

/** The Owner's screen of the technician. */
function techPage(array $query = []): array
{
    return test()->actingAs(test()->owner)->get(route('technicians.show', ['membership' => test()->membership, ...$query]))->assertOk()->viewData('page')['props'];
}

test('payouts sum % and $ shares with the expenses the technician paid; jobs without a share stay out', function () {
    // $560 with $60 taxes, $100 of costs paid by the technician: profit $400.
    $a = techJob($this->tech, 56000, 6000);
    techExpense($a, $this->tech, 10000, true);
    // $300 with no taxes, $50 paid by the company: profit $250.
    $b = techJob($this->tech, 30000, 0);
    techExpense($b, $this->owner, 5000, false);
    // No share.
    $c = techJob($this->tech, 20000, 0);
    // Not paid: never paid out.
    $unpaid = techJob($this->tech, 99900, 0, paid: false);

    $this->actingAs($this->owner);
    $this->put(route('team.payouts.share', [$this->membership, $a]), ['share_type' => 'percent', 'share_value' => 50])->assertRedirect();
    $this->put(route('team.payouts.share', [$this->membership, $b]), ['share_type' => 'amount', 'share_value' => '80.50'])->assertRedirect();

    $jobs = collect(techPage()['jobs'])->keyBy('job_id');
    $payables = collect(techPage()['payables'])->keyBy('key');
    // 50% of $400 = $200 + $100 back; $80.50 + $0 back.
    expect($payables[$a->id]['due'])->toBe(30000)->and($payables[$b->id]['due'])->toBe(8050)
        ->and($jobs[$a->id]['revenue'])->toBe('$500.00')->and($jobs[$a->id]['expenses'])->toBe('$100.00')->and($jobs[$a->id]['profit'])->toBe('$400.00')
        ->and($jobs[$c->id]['missing'])->toBeTrue()->and($payables->keys()->sort()->values()->all())->toBe([$a->id, $b->id]);

    $this->post(route('team.payouts.store', $this->membership), [
        'job_ids' => [$a->id, $b->id, $c->id, $unpaid->id], 'paid_on' => '2026-12-02', 'method' => 'e_transfer',
    ])->assertSessionHasNoErrors();

    $payout = TechnicianPayout::query()->withoutGlobalScopes()->sole();
    expect($payout->amount)->toBe(38050)->and($payout->method)->toBe('e_transfer');

    // Paid out: in the history and frozen, whatever happens to the job.
    techExpense($a, $this->owner, 9900, false);
    $this->put(route('team.payouts.share', [$this->membership, $a]), ['share_type' => 'percent', 'share_value' => 10])->assertSessionHasErrors('share_value');
    $page = techPage();
    $jobs = collect($page['jobs'])->keyBy('job_id');
    expect($page['cabinet']['ready'])->toBe('$0.00')->and($page['cabinet']['history'])->toHaveCount(1)
        ->and($page['cabinet']['history'][0]['jobs'])->toHaveCount(2)
        ->and($jobs[$a->id]['status'])->toBe('paid_out')->and($jobs[$a->id]['share'])->toBe('$200.00')->and($jobs[$a->id]['can_change'])->toBeFalse();
});

test('the share of a job can change until paid out and a cleared share leaves the total', function () {
    $a = techJob($this->tech, 10000, 0);
    $this->actingAs($this->owner);
    $this->put(route('team.payouts.share', [$this->membership, $a]), ['share_type' => 'percent', 'share_value' => 30]);
    $this->put(route('team.payouts.share', [$this->membership, $a]), ['share_type' => 'percent', 'share_value' => 40]);
    expect(techPage()['cabinet']['ready'])->toBe('$40.00');
    $this->put(route('team.payouts.share', [$this->membership, $a]), ['share_type' => 'percent', 'share_value' => null]);
    expect(techPage()['cabinet']['ready'])->toBe('$0.00')->and(techPage()['jobs'][0]['missing'])->toBeTrue();
});

test('unpaid jobs of past weeks are in the payout without choosing a period', function () {
    techPercent(40);
    $this->travelTo('2026-08-20 20:00:00');
    $old = techJob($this->tech, 10000, 0);
    $this->travelTo('2026-12-02 20:00:00');

    $page = techPage(['tab' => 'payouts']);
    expect($page['tab'])->toBe('payouts')->and($page['cabinet']['ready'])->toBe('$40.00')
        ->and($page['payables'][0]['ready_on'])->toBe('2026-08-20');
    $this->post(route('team.payouts.store', $this->membership), ['job_ids' => [$old->id], 'paid_on' => '2026-12-02', 'method' => 'cash'])->assertSessionHasNoErrors();
    expect(TechnicianPayout::query()->withoutGlobalScopes()->sole()->amount)->toBe(4000);
});

test('shares and payouts are for the Owner only, Team → Payouts opens the cabinet', function () {
    $a = techJob($this->tech, 10000, 0);
    foreach ([memberOf($this->company, UserRole::Admin), $this->tech] as $person) {
        $this->actingAs($person);
        $this->get(route('technicians.index'))->assertForbidden();
        $this->get(route('technicians.show', $this->membership))->assertForbidden();
        $this->get(route('technicians.need-to-close', $this->membership))->assertForbidden();
        $this->get(route('team.payouts', $this->membership))->assertForbidden();
        $this->put(route('technicians.percent', $this->membership), ['percent' => 90])->assertForbidden();
        $this->post(route('technicians.percent.apply', $this->membership))->assertForbidden();
        $this->put(route('team.payouts.share', [$this->membership, $a]), ['share_type' => 'percent', 'share_value' => 90])->assertForbidden();
        $this->post(route('team.payouts.store', $this->membership), ['job_ids' => [$a->id], 'paid_on' => '2026-12-02', 'method' => 'cash'])->assertForbidden();
        $this->put(route('jobs.review-received', $a), ['people' => [['user_id' => $this->tech->id, 'amount' => 50]]])->assertForbidden();
        $this->delete(route('jobs.review-received.destroy', $a))->assertForbidden();
    }

    $this->actingAs($this->owner);
    $this->get(route('team.payouts', $this->membership))->assertRedirect(route('technicians.show', ['membership' => $this->membership, 'tab' => 'payouts']));
    $this->get(route('cabinet.index'))->assertForbidden();
    // Only technicians have a cabinet.
    $this->get(route('technicians.show', $this->owner->membershipFor($this->company)))->assertNotFound();
});

test('another company cannot see, change or pay this technician', function () {
    $job = techJob($this->tech, 10000, 0);
    $this->actingAs(memberOf(Company::factory()->create(), UserRole::Owner));
    $this->get(route('technicians.show', $this->membership))->assertNotFound();
    $this->put(route('technicians.percent', $this->membership), ['percent' => 10])->assertNotFound();
    $this->post(route('team.payouts.store', $this->membership), ['job_ids' => [$job->id], 'paid_on' => '2026-12-02', 'method' => 'cash'])->assertNotFound();
    $this->put(route('jobs.review-received', $job), ['people' => []])->assertNotFound();
    $this->get(route('technicians.index'))->assertInertia(fn (Assert $page) => $page->has('technicians', 0));
});

test('expenses can be marked paid by technician', function () {
    $job = techJob($this->tech, 10000, 0);
    $this->actingAs($this->tech)->post(route('jobs.my-expenses.store', $job), ['lines' => [['description' => 'Fuse', 'amount' => '12.00', 'paid_by' => $this->tech->id]]])->assertRedirect();
    expect(BusinessExpense::query()->withoutGlobalScopes()->where('service_job_id', $job->id)->sole()->paid_by_user_id)->toBe($this->tech->id);
});
