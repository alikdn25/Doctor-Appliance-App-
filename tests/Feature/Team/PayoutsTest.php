<?php

use App\Enums\InvoiceStatus;
use App\Enums\UserRole;
use App\Models\Brand;
use App\Models\BusinessExpense;
use App\Models\BusinessExpenseCategory;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JobVisit;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\TechnicianPayout;
use App\Models\TechnicianPayoutShare;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Technician share and payouts (December 3 task, section 2): profit = paid invoices without taxes − job costs; the
 * Owner types a % or $ share per job; "To pay out" = shares + expenses the technician paid; unpaid jobs never count.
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

    return $job;
}

function techExpense(ServiceJob $job, User $by, int $amount, bool $paidByTech): void
{
    inCompany(test()->company, function () use ($job, $by, $amount, $paidByTech) {
        $expense = new BusinessExpense(['service_job_id' => $job->id, 'spent_on' => now()->toDateString(), 'description' => 'Part', 'amount' => $amount, 'tax_amount' => 0, 'paid_by_technician' => $paidByTech]);
        $expense->forceFill(['currency' => 'CAD', 'created_by' => $by->id, 'category_id' => BusinessExpenseCategory::query()->firstOrCreate(['normalized_name' => 'job'], ['name' => 'Job'])->id])->save();
    });
}

test('the payouts tab sums % and $ shares with the expenses the technician paid; jobs without a share stay out', function () {
    // $560 with $60 taxes, $100 of costs paid by the technician: profit $400.
    $a = techJob($this->tech, 56000, 6000);
    techExpense($a, $this->tech, 10000, true);
    // $300 with no taxes, $50 paid by the company: profit $250.
    $b = techJob($this->tech, 30000, 0);
    techExpense($b, $this->owner, 5000, false);
    // No share typed.
    $c = techJob($this->tech, 20000, 0);
    // Not paid: never in the list.
    $unpaid = techJob($this->tech, 99900, 0, paid: false);

    $this->actingAs($this->owner);
    $this->put(route('team.payouts.share', [$this->membership, $a]), ['share_type' => 'percent', 'share_value' => 50])->assertRedirect();
    $this->put(route('team.payouts.share', [$this->membership, $b]), ['share_type' => 'amount', 'share_value' => '80.50'])->assertRedirect();

    $this->get(route('team.payouts', $this->membership))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('team/payouts')
        ->where('period.from', '2026-11-30')->where('period.to', '2026-12-06')
        ->has('pending.rows', 3)
        ->where('pending.missing', 1)
        // 50% of $400 = $200 + $100 back; $80.50 + $0 back.
        ->where('pending.total', 20000 + 10000 + 8050));

    $ids = collect(test()->get(route('team.payouts', $this->membership))->viewData('page')['props']['pending']['rows'])->pluck('job_id');
    expect($ids->all())->not->toContain($unpaid->id);

    $this->post(route('team.payouts.store', $this->membership), [
        'job_ids' => [$a->id, $b->id, $c->id, $unpaid->id], 'paid_on' => '2026-12-02', 'method' => 'e_transfer',
    ])->assertRedirect();

    $payout = TechnicianPayout::query()->withoutGlobalScopes()->sole();
    expect($payout->amount)->toBe(38050)->and($payout->method)->toBe('e_transfer');
    // Paid out: frozen, gone from the list, the share can no longer change.
    $this->get(route('team.payouts', $this->membership))->assertInertia(fn (Assert $page) => $page
        ->has('pending.rows', 1)->where('pending.rows.0.job_id', $c->id)->has('history', 1));
    $this->put(route('team.payouts.share', [$this->membership, $a]), ['share_type' => 'percent', 'share_value' => 10])->assertSessionHasErrors('share_value');
    expect(TechnicianPayoutShare::query()->withoutGlobalScopes()->where('service_job_id', $a->id)->value('share_amount'))->toBe(20000);
});

test('the share can change until paid out and a cleared share leaves the total', function () {
    $a = techJob($this->tech, 10000, 0);
    $this->actingAs($this->owner);
    $this->put(route('team.payouts.share', [$this->membership, $a]), ['share_type' => 'percent', 'share_value' => 30]);
    $this->put(route('team.payouts.share', [$this->membership, $a]), ['share_type' => 'percent', 'share_value' => 40]);
    $this->get(route('team.payouts', $this->membership))->assertInertia(fn (Assert $page) => $page->where('pending.total', 4000));
    $this->put(route('team.payouts.share', [$this->membership, $a]), ['share_type' => 'percent', 'share_value' => null]);
    $this->get(route('team.payouts', $this->membership))->assertInertia(fn (Assert $page) => $page->where('pending.total', 0)->where('pending.missing', 1));
});

test('jobs paid outside the period are not listed', function () {
    $this->travelTo('2026-11-20 20:00:00');
    techJob($this->tech, 10000, 0);
    $this->travelTo('2026-12-02 20:00:00');
    $this->actingAs($this->owner)->get(route('team.payouts', $this->membership))->assertInertia(fn (Assert $page) => $page->has('pending.rows', 0));
    $this->get(route('team.payouts', ['membership' => $this->membership, 'from' => '2026-11-16', 'to' => '2026-11-22']))->assertInertia(fn (Assert $page) => $page->has('pending.rows', 1));
});

test('payouts are for the owner only; the technician sees My earnings', function () {
    $a = techJob($this->tech, 10000, 0);
    $admin = memberOf($this->company, UserRole::Admin);
    $this->actingAs($admin)->get(route('team.payouts', $this->membership))->assertForbidden();
    $this->actingAs($this->tech)->get(route('team.payouts', $this->membership))->assertForbidden();
    $this->actingAs($this->tech)->put(route('team.payouts.share', [$this->membership, $a]), ['share_type' => 'percent', 'share_value' => 90])->assertForbidden();

    $this->actingAs($this->owner)->put(route('team.payouts.share', [$this->membership, $a]), ['share_type' => 'amount', 'share_value' => 25]);
    $this->actingAs($this->tech)->get(route('earnings.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('team/earnings')->has('rows', 1)->where('rows.0.status', 'pending')->where('rows.0.share', '$25.00'));
    $this->actingAs($this->owner)->get(route('earnings.index'))->assertForbidden();
});

test('another company cannot see or pay this technician', function () {
    techJob($this->tech, 10000, 0);
    $other = memberOf(Company::factory()->create(), UserRole::Owner);
    $this->actingAs($other)->get(route('team.payouts', $this->membership))->assertNotFound();
});

test('expenses can be marked paid by technician', function () {
    $job = techJob($this->tech, 10000, 0);
    $this->actingAs($this->tech)->post(route('jobs.my-expenses.store', $job), ['lines' => [['description' => 'Fuse', 'amount' => '12.00', 'paid_by_technician' => true]]])->assertRedirect();
    expect(BusinessExpense::query()->withoutGlobalScopes()->where('service_job_id', $job->id)->sole()->paid_by_technician)->toBeTrue();
});
