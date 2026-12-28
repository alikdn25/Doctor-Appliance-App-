<?php

use App\Enums\JobStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\BusinessExpense;
use App\Models\BusinessExpenseCategory;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JobCostItem;
use App\Models\JobVisit;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\Payouts\PartBuyers;

/*
 * Who paid for the part (December 28 task): the company or a technician, who gets the full amount back on top of the
 * share, whoever entered it, on any screen.
 */

beforeEach(function () {
    $this->travelTo('2026-12-02 20:00:00');
    $this->company = Company::factory()->create(['timezone' => 'America/Vancouver', 'country' => 'CA', 'currency' => 'CAD', 'works_alone' => false]);
    $this->owner = memberOf($this->company, UserRole::Owner, ['name' => 'Olga']);
    $this->anton = memberOf($this->company, UserRole::Technician, ['name' => 'Anton']);
    $this->sam = memberOf($this->company, UserRole::Technician, ['name' => 'Sam']);
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id]);
    $other = Company::factory()->create();
    $this->stranger = inCompany($other, fn () => memberOf($other, UserRole::Owner));
    foreach ([$this->anton, $this->sam] as $person) {
        $person->membershipFor($this->company)->forceFill(['payout_share_percent' => 50])->save();
    }
    $this->actingAs($this->owner);
});

/** A closed job of these technicians, its invoice of $total paid by transfer (or cash). */
function buyJob(array $people, int $total = 30000, string $method = 'bank_transfer', array $line = []): ServiceJob
{
    $customer = Customer::factory()->for(test()->company)->create();
    $job = ServiceJob::factory()->for(Property::factory()->for($customer))->create(['brand_id' => test()->brand->id]);
    $visit = JobVisit::factory()->for($job, 'job')->assignedTo($people[0])->create(['scheduled_start' => now()->subHours(3), 'scheduled_end' => now()->subHours(2)]);
    foreach (array_slice($people, 1) as $person) {
        $visit->assignees()->attach($person->id, ['company_id' => test()->company->id]);
    }
    test()->actingAs(test()->owner)->post(route('invoices.store', $job), ['issued_on' => '2026-12-02', 'tax_rate_ids' => [], 'items' => [
        ['description' => 'Repair', 'quantity' => '1', 'unit_price' => (string) ($total / 100), 'taxable' => false, 'kind' => 'part', ...$line],
    ]])->assertSessionHasNoErrors();
    test()->post(route('payments.store', buyInvoice($job)), ['method' => $method, 'cash_holder_id' => $people[0]->id])->assertSessionHasNoErrors();
    $job->refresh()->forceFill(['status' => JobStatus::Paid, 'completed_at' => now(), 'closed_at' => now()])->save();

    return $job;
}

function buyInvoice(ServiceJob $job): Invoice
{
    return Invoice::withoutCompanyScope()->where('service_job_id', $job->id)->sole();
}

/** "My expenses" of the job, entered by $by. */
function buyExpense(User $by, ServiceJob $job, string $amount, array $data = []): BusinessExpense
{
    test()->actingAs($by)->post(route('jobs.my-expenses.store', $job), ['lines' => [['description' => 'Pump', 'amount' => $amount, ...$data]]])->assertSessionHasNoErrors();

    return BusinessExpense::withoutCompanyScope()->where('service_job_id', $job->id)->latest('id')->first();
}

function buyCard(User $person): array
{
    return test()->actingAs(test()->owner)->get(route('technicians.show', $person->membershipFor(test()->company)))->assertOk()->viewData('page')['props'];
}

function buyBlock(User $viewer, ServiceJob $job): array
{
    return test()->actingAs($viewer)->get(route('jobs.show', $job))->assertOk()->viewData('page')['props']['myExpenses'];
}

function buyPayOut(User $person, ServiceJob $job): void
{
    test()->actingAs(test()->owner)->post(route('team.payouts.store', $person->membershipFor(test()->company)), [
        'job_ids' => [$job->id], 'paid_on' => '2026-12-02', 'method' => 'e_transfer',
    ])->assertSessionHasNoErrors();
}

test('an invoice of 300 with a part of 100 at 50%: 100 when the company bought it, 200 when the technician did', function () {
    $job = buyJob([$this->anton]);
    $expense = buyExpense($this->owner, $job, '100');

    expect($expense->paid_by_user_id)->toBeNull()
        ->and(buyCard($this->anton)['cabinet']['settlement'])->toMatchArray(['electronic' => '$100.00', 'share' => '$100.00', 'parts' => '$0.00']);

    // Entered by the Owner, bought by the technician: the money goes to the technician.
    $this->put(route('jobs.purchases.buyer', [$job, 'expense', $expense->id]), ['paid_by' => $this->anton->id])->assertSessionHasNoErrors();
    expect(buyCard($this->anton)['cabinet']['settlement'])->toMatchArray(['electronic' => '$200.00', 'share' => '$100.00', 'parts' => '$100.00']);

    $settlement = $this->get(route('jobs.show', $job))->viewData('page')['props']['settlement'];
    expect($settlement)->toMatchArray(['revenue' => '$300.00', 'costs' => '$100.00', 'profit' => '$200.00'])
        ->and($settlement['people'])->toBe([['name' => 'Anton', 'percent' => '50', 'share' => '$100.00', 'parts' => '$100.00', 'paid_out' => false]]);
});

test('without an answer the office means the company and a technician themselves', function () {
    $job = buyJob([$this->anton, $this->sam]);
    expect(buyExpense($this->owner, $job, '10')->paid_by_user_id)->toBeNull()
        ->and(buyExpense($this->anton, $job, '20')->paid_by_user_id)->toBe($this->anton->id)
        ->and(buyExpense($this->anton, $job, '30', ['paid_by' => 'company'])->paid_by_user_id)->toBeNull();

    // A technician chooses themselves or the company, never somebody else.
    $this->actingAs($this->anton)->post(route('jobs.my-expenses.store', $job), ['lines' => [['amount' => '5', 'paid_by' => $this->sam->id]]])->assertSessionHasErrors('paid_by');
    expect(buyBlock($this->anton, $job)['buyers'])->toBe(['default' => $this->anton->id, 'people' => [['id' => $this->anton->id, 'name' => 'Anton', 'on_job' => true]]])
        ->and(array_column(buyBlock($this->anton, $job)['lines'], 'paid_by_label'))->toBe(['Paid by Anton', 'Paid by company'])
        ->and(array_column(buyBlock($this->owner, $job)['lines'], 'paid_by_label'))->toBe(['Paid by company', 'Paid by Anton', 'Paid by company']);

    // Somebody of another company is nobody here.
    $this->actingAs($this->owner)->post(route('jobs.my-expenses.store', $job), ['lines' => [['amount' => '5', 'paid_by' => $this->stranger->id]]])->assertSessionHasErrors('paid_by');
});

test('of two technicians on the job only the one who bought the part is paid back, with the taxes', function () {
    $job = buyJob([$this->anton, $this->sam]);
    $expense = buyExpense($this->owner, $job, '100', ['paid_by' => $this->sam->id]);
    inCompany($this->company, fn () => $expense->forceFill(['tax_amount' => 500])->save());

    expect(buyCard($this->sam)['cabinet']['settlement'])->toMatchArray(['parts' => '$105.00', 'share' => '$97.50', 'electronic' => '$202.50'])
        ->and(buyCard($this->anton)['cabinet']['settlement'])->toMatchArray(['parts' => '$0.00', 'share' => '$97.50', 'electronic' => '$97.50']);
});

test('a technician who is not on the job gets the money back and no share', function () {
    $job = buyJob([$this->anton]);
    buyExpense($this->owner, $job, '40', ['paid_by' => $this->sam->id]);

    $page = buyCard($this->sam);
    expect($page['cabinet']['settlement'])->toMatchArray(['parts' => '$40.00', 'share' => '$0.00', 'electronic' => '$40.00'])
        ->and($page['jobs'][0])->toMatchArray(['number' => $job->number, 'share' => null, 'reimbursement' => '$40.00', 'can_change' => false]);

    buyPayOut($this->sam, $job);
    $page = buyCard($this->sam);
    expect($page['cabinet']['settlement']['electronic'])->toBe('$0.00')
        ->and($page['cabinet']['history'][0])->toMatchArray(['parts' => '$40.00', 'amount' => '$40.00'])
        // The other technician's money is untouched.
        ->and(buyCard($this->anton)['cabinet']['settlement'])->toMatchArray(['share' => '$130.00', 'electronic' => '$130.00']);
});

test('every line has its own buyer: the cost on the invoice, a cost on no invoice and an expense', function () {
    $job = buyJob([$this->anton], 50000, line: ['unit_cost' => '100', 'paid_by' => $this->anton->id]);
    $this->post(route('jobs.costs.store', $job), ['description' => 'Hose', 'unit_cost' => '30', 'quantity' => '2', 'paid_by' => $this->sam->id])->assertSessionHasNoErrors();
    buyExpense($this->owner, $job, '20');

    // 500 − 100 − 60 − 20 = 320.
    expect(buyCard($this->anton)['cabinet']['settlement'])->toMatchArray(['share' => '$160.00', 'parts' => '$100.00'])
        ->and(buyCard($this->sam)['cabinet']['settlement'])->toMatchArray(['share' => '$0.00', 'parts' => '$60.00']);

    $block = buyBlock($this->owner, $job);
    expect(array_column($block['other'], 'paid_by_label'))->toBe(['Paid by Anton', 'Paid by Sam'])
        ->and(array_column($block['lines'], 'paid_by_label'))->toBe(['Paid by company'])
        ->and($block['duplicates'])->toBe([]);
});

test('the buyer changes until the payout, never after it, and the change is in the history', function () {
    $job = buyJob([$this->anton, $this->sam], 50000, line: ['unit_cost' => '100', 'paid_by' => $this->anton->id]);
    $line = InvoiceItem::withoutCompanyScope()->where('invoice_id', buyInvoice($job)->id)->sole();
    $expense = buyExpense($this->owner, $job, '20', ['paid_by' => $this->anton->id]);

    $this->put(route('jobs.purchases.buyer', [$job, 'invoice', $line->id]), ['paid_by' => $this->sam->id])->assertSessionHasNoErrors();
    expect(buyCard($this->sam)['cabinet']['settlement']['parts'])->toBe('$100.00')
        ->and(buyCard($this->anton)['cabinet']['settlement']['parts'])->toBe('$20.00')
        ->and(AuditLog::query()->where('action', 'job.buyer_changed')->sole()->changes)->toMatchArray(['old' => ['paid_by_user_id' => $this->anton->id], 'new' => ['paid_by_user_id' => $this->sam->id]]);

    buyPayOut($this->sam, $job);
    buyPayOut($this->anton, $job);

    foreach ([['invoice', $line->id], ['expense', $expense->id]] as [$type, $id]) {
        $this->put(route('jobs.purchases.buyer', [$job, $type, $id]), ['paid_by' => null])->assertSessionHasErrors('paid_by');
    }
    $this->put(route('jobs.my-expenses.update', [$job, $expense]), ['description' => 'Pump', 'amount' => '500'])->assertSessionHasErrors('paid_by');
    $this->delete(route('jobs.my-expenses.destroy', [$job, $expense]))->assertSessionHasErrors('paid_by');
    expect(array_column(buyBlock($this->owner, $job)['other'], 'paid_out'))->toBe([true]);
});

test('an invoice saved again keeps the buyer and the part paid back is not paid twice', function () {
    $job = buyJob([$this->anton], 50000, line: ['unit_cost' => '100', 'paid_by' => $this->anton->id]);
    buyPayOut($this->anton, $job);
    $invoice = buyInvoice($job);
    $line = InvoiceItem::withoutCompanyScope()->where('invoice_id', $invoice->id)->sole();
    $save = fn (array $items) => $this->put(route('invoices.update', $invoice), ['issued_on' => '2026-12-02', 'tax_rate_ids' => [], 'items' => $items])->assertSessionHasNoErrors();

    $save([['id' => $line->id, 'description' => 'Repair', 'quantity' => '1', 'unit_price' => '500', 'taxable' => false, 'kind' => 'part', 'unit_cost' => '250', 'paid_by' => null]]);
    $line = InvoiceItem::withoutCompanyScope()->where('invoice_id', $invoice->id)->sole();
    expect($line->only(['unit_cost', 'paid_by_user_id', 'reimbursed_amount']))->toBe(['unit_cost' => 10000, 'paid_by_user_id' => $this->anton->id, 'reimbursed_amount' => 10000])
        ->and(buyCard($this->anton)['cabinet']['settlement']['electronic'])->toBe('$0.00');

    // The line is taken off the invoice: the part was bought all the same.
    $save([['description' => 'Work', 'quantity' => '1', 'unit_price' => '500', 'taxable' => false]]);
    expect(JobCostItem::withoutCompanyScope()->where('service_job_id', $job->id)->sole()->reimbursed_amount)->toBe(10000)
        ->and(buyCard($this->anton)['cabinet']['settlement']['electronic'])->toBe('$0.00')
        ->and(buyCard($this->anton)['cabinet']['history'][0])->toMatchArray(['parts' => '$100.00', 'amount' => '$300.00']);
});

test('the same part in the expenses and on the invoice is pointed out and one of them removed', function () {
    $job = buyJob([$this->anton], 30000, line: ['unit_cost' => '100']);
    $line = InvoiceItem::withoutCompanyScope()->where('invoice_id', buyInvoice($job)->id)->sole();
    $expense = buyExpense($this->anton, $job, '100');
    // Counted twice until somebody removes one; saving was never refused.
    expect(buyBlock($this->owner, $job)['duplicates'])->toBe([[['type' => 'expense', 'id' => $expense->id], ['type' => 'invoice', 'id' => $line->id]]])
        ->and(buyCard($this->anton)['cabinet']['settlement'])->toMatchArray(['share' => '$50.00', 'parts' => '$100.00'])
        // The Owner's cost is not shown to the technician.
        ->and(buyBlock($this->anton, $job)['duplicates'])->toBe([]);

    // The technician's money back moves to the line that stays.
    $this->actingAs($this->owner)->post(route('jobs.purchases.remove-duplicate', $job), ['type' => 'expense', 'id' => $expense->id, 'keep_type' => 'invoice', 'keep_id' => $line->id])->assertSessionHasNoErrors();
    expect(buyBlock($this->owner, $job)['duplicates'])->toBe([])
        ->and(buyCard($this->anton)['cabinet']['settlement'])->toMatchArray(['share' => '$100.00', 'parts' => '$100.00']);
});

test('a part bought by the technician of a job paid in cash comes out of the cash first', function () {
    $job = buyJob([$this->anton], 30000, 'cash');
    buyExpense($this->anton, $job, '100');

    // 100 share + 100 for the part kept out of the 300; the rest is handed over.
    expect(buyCard($this->anton)['cabinet']['settlement'])->toMatchArray(['electronic' => '$0.00', 'owes' => '$100.00', 'keeps' => '$200.00', 'parts' => '$100.00']);
});

test('old ticks get their buyer once, and the Owner is asked where it is not known', function () {
    $one = buyJob([$this->anton]);
    $two = buyJob([$this->anton, $this->sam]);
    $old = fn (ServiceJob $job, User $by, bool $ticked, int $amount) => inCompany($this->company, function () use ($job, $by, $ticked, $amount) {
        $expense = new BusinessExpense(['service_job_id' => $job->id, 'spent_on' => now()->toDateString(), 'description' => 'Old', 'amount' => $amount, 'tax_amount' => 0]);
        $expense->forceFill(['currency' => 'CAD', 'created_by' => $by->id, 'paid_by_technician' => $ticked, 'category_id' => BusinessExpenseCategory::query()->firstOrCreate(['normalized_name' => 'job'], ['name' => 'Job'])->id])->save();

        return $expense;
    });
    $own = $old($two, $this->sam, true, 1000);
    $single = $old($one, $this->owner, true, 2000);
    $unknown = $old($two, $this->owner, true, 3000);
    $company = $old($two, $this->owner, false, 4000);

    PartBuyers::record();
    PartBuyers::record();

    expect($own->refresh()->paid_by_user_id)->toBe($this->sam->id)
        ->and($single->refresh()->paid_by_user_id)->toBe($this->anton->id)
        ->and($unknown->refresh()->only(['paid_by_user_id', 'buyer_unknown']))->toBe(['paid_by_user_id' => null, 'buyer_unknown' => true])
        ->and($company->refresh()->only(['paid_by_user_id', 'buyer_unknown']))->toBe(['paid_by_user_id' => null, 'buyer_unknown' => false])
        ->and(buyCard($this->sam)['cabinet']['settlement']['parts'])->toBe('$10.00')
        ->and(collect(buyBlock($this->owner, $two)['lines'])->firstWhere('id', $unknown->id))->toMatchArray(['unknown' => true, 'paid_by_label' => null]);

    $this->put(route('jobs.purchases.buyer', [$two, 'expense', $unknown->id]), ['paid_by' => $this->sam->id])->assertSessionHasNoErrors();
    expect(buyCard($this->sam)['cabinet']['settlement']['parts'])->toBe('$40.00')
        ->and($unknown->refresh()->buyer_unknown)->toBeFalse();
});

test('an expense from a receipt photo has a buyer once it is for a job', function () {
    $job = buyJob([$this->anton]);
    $send = fn (User $by, array $data) => $this->actingAs($by)->post(route('expenses.store'), ['description' => 'Valve', 'amount' => '25', ...$data])->assertSessionHasNoErrors();
    $last = fn () => BusinessExpense::withoutCompanyScope()->latest('id')->first();

    $send($this->owner, ['service_job_id' => $job->id, 'paid_by' => $this->anton->id]);
    expect($last()->paid_by_user_id)->toBe($this->anton->id);
    $send($this->anton, ['service_job_id' => $job->id]);
    expect($last()->paid_by_user_id)->toBe($this->anton->id);
    $send($this->owner, ['paid_by' => $this->anton->id]);
    expect($last()->paid_by_user_id)->toBeNull();

    $props = $this->actingAs($this->owner)->get(route('expenses.create', ['job' => $job->id]))->viewData('page')['props'];
    expect(collect($props['jobs'])->firstWhere('id', $job->id)['technicians'])->toBe([$this->anton->id])
        ->and(array_column($props['buyers']['people'], 'name'))->toBe(['Anton', 'Sam']);
});

test('another company cannot reach the purchases of the job', function () {
    $job = buyJob([$this->anton]);
    $expense = buyExpense($this->owner, $job, '10');

    $this->actingAs($this->stranger)->put(route('jobs.purchases.buyer', [$job->id, 'expense', $expense->id]), ['paid_by' => null])->assertNotFound();
    // A technician of the company who is not on the job neither.
    $this->actingAs($this->sam)->put(route('jobs.purchases.buyer', [$job->id, 'expense', $expense->id]), ['paid_by' => null])->assertForbidden();
});
