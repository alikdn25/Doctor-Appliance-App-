<?php

use App\Enums\InvoiceStatus;
use App\Enums\JobStatus;
use App\Enums\UserRole;
use App\Mail\ReceiptMail;
use App\Models\Brand;
use App\Models\CashMovement;
use App\Models\Charge;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoicePaymentLink;
use App\Models\Payment;
use App\Models\PaymentProviderConnection;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Support\Payouts\TechnicianLedger;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Payment in parts and by a tap on the phone (December 29 task): 500 in three parts, each its own way; a lost answer is
 * asked of Square; the job closes at $0 only.
 */

const SPLIT_SQUARE = 'https://connect.squareupsandbox.com';

beforeEach(function () {
    config([
        'services.square' => [
            'environment' => 'sandbox', 'application_id' => 'sandbox-sq0idb-app', 'application_secret' => 'secret',
            'webhook_signature_key' => 'whsec', 'webhook_url' => 'https://app.example.test/webhooks/payments/square', 'api_version' => '2025-10-16',
        ],
    ]);
    Mail::fake();
    Storage::fake('local');

    $this->company = Company::factory()->create(['country' => 'CA', 'currency' => 'CAD', 'locale' => 'en-CA', 'timezone' => 'America/Vancouver', 'prices_include_tax' => false]);
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id]);
    $this->owner = memberOf($this->company, UserRole::Owner, ['name' => 'Alex Owner']);
    $this->tech = memberOf($this->company, UserRole::Technician, ['name' => 'Anton']);
    $this->tech->membershipFor($this->company)->forceFill(['payout_share_percent' => 50])->save();
    inCompany($this->company, fn () => PaymentProviderConnection::create([
        'provider' => 'square', 'account_id' => 'MLR1', 'account_name' => 'DA', 'location_id' => 'LOC1', 'location_name' => 'Surrey',
        'currency' => 'CAD', 'access_token' => 'token', 'refresh_token' => 'refresh', 'token_expires_at' => now()->addDays(30),
    ]));
    $this->company->update(['payment_provider' => 'square']);

    $this->customer = Customer::factory()->for($this->company)->withPhone('604-555-0142')->withEmail('shez@example.com')->create(['first_name' => 'Shez']);
    $property = Property::factory()->for($this->customer)->create(['line1' => '12 Main St', 'city' => 'Surrey']);
    $this->job = ServiceJob::factory()->for($property)->create(['brand_id' => $this->brand->id, 'description' => 'No heat', 'assignment_is_explicit' => true]);
    inCompany($this->company, fn () => $this->job->assignees()->attach($this->tech->id, ['company_id' => $this->company->id]));
    $this->actingAs($this->owner)->post(route('invoices.store', $this->job), documentPayload([
        'items' => [['description' => 'Repair', 'quantity' => '1', 'unit_price' => '500.00', 'taxable' => false]],
    ]))->assertSessionHasNoErrors();
    $this->invoice = Invoice::withoutCompanyScope()->sole();
    squareHas([]);
});

/** What Square has now: payments by id, listed and read one by one. */
function squareHas(array $payments, ?int $status = null): void
{
    Http::swap(new HttpFactory);
    Http::fake(function (HttpRequest $request) use ($payments, $status) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if ($status !== null) {
            return Http::response([], $status);
        }
        if ($path === '/v2/payments') {
            return Http::response(['payments' => array_values($payments)]);
        }
        if (str_starts_with($path, '/v2/payments/')) {
            $payment = $payments[basename($path)] ?? null;

            return $payment === null ? Http::response([], 404) : Http::response(['payment' => $payment]);
        }
        if ($path === '/v2/online-checkout/payment-links') {
            return Http::response(['payment_link' => ['id' => 'PL'.uniqid(), 'url' => 'https://sandbox.square.link/u/x', 'order_id' => 'O'.uniqid(), 'version' => 1]]);
        }
        if ($path === '/v2/refunds') {
            return Http::response(['refund' => ['id' => 'REF1', 'status' => 'COMPLETED']]);
        }

        return Http::response([]);
    });
}

function splitSquarePayment(Charge $charge, string $id, array $more = []): array
{
    return [
        'id' => $id, 'status' => 'COMPLETED', 'location_id' => 'LOC1', 'reference_id' => $charge->square_reference ?? $charge->reference,
        'amount_money' => ['amount' => $charge->amount, 'currency' => 'CAD'], 'total_money' => ['amount' => $charge->amount, 'currency' => 'CAD'],
        'card_details' => ['status' => 'CAPTURED', 'entry_method' => 'CONTACTLESS', 'card' => ['card_brand' => 'VISA', 'last_4' => '4242']],
        'created_at' => now()->toIso8601String(), 'updated_at' => now()->toIso8601String(), ...$more,
    ];
}

function takePart(string $method, ?string $amount, array $more = [])
{
    return test()->postJson(route('charges.store'), ['method' => $method, 'invoice_id' => test()->invoice->id, 'amount' => $amount, 'request_key' => uniqid('k', true), ...$more]);
}

function newestCharge(): Charge
{
    return Charge::withoutCompanyScope()->latest('id')->firstOrFail();
}

/** A card tapped on the phone and answered by Square. */
function tapPart(string $amount, string $id)
{
    takePart('card_reader', $amount, ['device' => 'phone'])->assertOk()->assertJsonPath('status', 'pending');
    $charge = newestCharge();
    squareHas([$id => splitSquarePayment($charge, $id)]);

    return test()->postJson(route('charges.complete', $charge), ['payment_id' => $id]);
}

test('500 as 200 + 200 + 100, each its own way: recorded at once, closed at zero only', function () {
    $this->actingAs($this->tech);

    tapPart('200.00', 'PAY1')->assertOk()->assertJsonPath('state.paid', 20000)->assertJsonPath('state.left', 30000);
    $this->invoice->refresh();
    expect($this->invoice->status)->toBe(InvoiceStatus::PartiallyPaid)
        ->and($this->invoice->lockedForCustomer())->toBeTrue()
        ->and($this->job->fresh()->status)->not->toBe(JobStatus::Paid)
        ->and($this->job->fresh()->closed_at)->toBeNull();

    takePart('cash', '200.00', ['cash_holder_id' => $this->tech->id])->assertOk()->assertJsonPath('state.left', 10000);
    $this->get(route('invoices.take-payment', $this->invoice))->assertInertia(fn (Assert $page) => $page
        ->component('payments/take')->where('state.total', 50000)->where('state.paid', 40000)->where('state.left', 10000));
    expect($this->job->fresh()->status)->not->toBe(JobStatus::Paid);

    $last = takePart('bank_transfer', '100.00')->assertOk()->assertJsonPath('state.left', 0)->json('payment_id');
    expect($this->invoice->fresh()->status)->toBe(InvoiceStatus::Paid)->and($this->invoice->fresh()->lockedForCustomer())->toBeFalse();

    // Receipt & review: one receipt with every payment.
    $this->get(route('payments.paid', $last))->assertInertia(fn (Assert $page) => $page
        ->where('state.left', 0)->has('payments', 3)->whereNot('close_step', null)
        ->where('payments.0.card_last4', '4242')->where('payments.0.method', 'Tap on phone')->where('payments.0.by', 'Anton'));
    Mail::assertNothingOutgoing();
    $this->post(route('payments.done', $last), ['token' => 't1', 'send_receipt' => true, 'request_review' => false])->assertSessionHasNoErrors();
    expect($this->job->fresh()->status)->toBe(JobStatus::Paid)->and($this->job->fresh()->closed_at)->not->toBeNull();
    Mail::assertQueuedCount(1);

    // The cash part is with the person who took it, once.
    expect(CashMovement::withoutCompanyScope()->where('user_id', $this->tech->id)->sum('amount'))->toEqual(20000)
        ->and(Payment::withoutCompanyScope()->sum('amount'))->toEqual(50000);
});

test('the technician\'s share waits for the last part and counts the invoice once', function () {
    $share = fn () => inCompany($this->company, fn () => (new TechnicianLedger($this->tech->fresh()->membershipFor($this->company)))->rows()->firstWhere('job.id', $this->job->id));

    takePart('cash', '200.00', ['cash_holder_id' => $this->tech->id])->assertOk();
    expect($share()['share_due'])->toBe(0);
    takePart('bank_transfer', '300.00')->assertOk();
    $this->post(route('payments.done', Payment::withoutCompanyScope()->latest('id')->value('id')), ['token' => 't2', 'send_receipt' => false])->assertSessionHasNoErrors();
    expect($share()['revenue'])->toBe(50000)->and($share()['share_due'])->toBe(25000);
});

test('more than what is left is refused for every way', function () {
    takePart('cash', '450.00')->assertOk();
    foreach (['cash', 'bank_transfer', 'card_reader'] as $method) {
        takePart($method, '50.01')->assertStatus(422);
    }
    expect($this->invoice->fresh()->balance)->toBe(5000);
});

test('a declined second part leaves the first one, and another way follows at once', function () {
    tapPart('200.00', 'PAY1')->assertOk();
    takePart('card_reader', '300.00', ['device' => 'phone'])->assertOk();
    $this->postJson(route('charges.fail', newestCharge()), ['code' => 'CARD_DECLINED', 'error' => 'Declined'])->assertOk()->assertJsonPath('status', Charge::FAILED);
    expect($this->invoice->fresh()->amount_paid)->toBe(20000);

    takePart('bank_transfer', '300.00')->assertOk()->assertJsonPath('state.left', 0);
});

test('a double tap is one charge', function () {
    foreach ([1, 2] as $tap) {
        takePart('cash', '200.00', ['request_key' => 'same'])->assertOk()->assertJsonPath('state.left', 30000);
    }
    $first = takePart('card_reader', '100.00', ['request_key' => 'card'])->assertOk()->json('reference');
    takePart('card_reader', '100.00', ['request_key' => 'card'])->assertOk()->assertJsonPath('reference', $first);
    expect(Payment::withoutCompanyScope()->count())->toBe(1)->and(Charge::withoutCompanyScope()->count())->toBe(2);
});

test('the answer was lost after the card was charged: found at Square on the next opening, never charged again', function () {
    takePart('card_reader', '200.00', ['device' => 'phone'])->assertOk();
    $charge = newestCharge();
    // Square cannot be reached yet: nothing else is taken on this invoice.
    squareHas([], 503);
    $this->get(route('invoices.take-payment', $this->invoice))->assertInertia(fn (Assert $page) => $page
        ->where('checking.status', 'checking')->where('checking.check_url', route('charges.check', $charge)));
    takePart('card_reader', '200.00')->assertStatus(409)->assertJsonPath('status', 'checking');
    $this->postJson(route('charges.check', $charge))->assertJsonPath('status', 'checking');

    squareHas(['PAY9' => splitSquarePayment($charge, 'PAY9')]);
    $this->postJson(route('charges.check', $charge))->assertOk()->assertJsonPath('status', 'paid')->assertJsonPath('state.left', 30000);
    $this->postJson(route('charges.check', $charge))->assertJsonPath('status', 'paid');
    // The phone reports it late as well.
    $this->postJson(route('charges.complete', $charge), ['payment_id' => 'PAY9'])->assertOk();
    expect(Payment::withoutCompanyScope()->count())->toBe(1)->and($this->invoice->fresh()->amount_paid)->toBe(20000);
});

test('Square has no such payment: after a short wait the part can be taken again', function () {
    takePart('card_reader', '200.00')->assertOk();
    $charge = newestCharge();
    $this->postJson(route('charges.fail', $charge), ['code' => 'NETWORK_ERROR'])->assertJsonPath('status', 'checking');
    $this->postJson(route('charges.check', $charge))->assertJsonPath('status', 'checking');
    $this->travel(15)->seconds();
    $this->postJson(route('charges.check', $charge))->assertJsonPath('status', 'none');
    takePart('cash', '200.00')->assertOk()->assertJsonPath('state.left', 30000);
});

test('two parts of the same amount are two payments; a found one is not taken for the other', function () {
    tapPart('200.00', 'PAY1')->assertOk();
    $first = newestCharge();
    takePart('card_reader', '200.00')->assertOk();
    $second = newestCharge();
    squareHas(['PAY1' => splitSquarePayment($first, 'PAY1')]);
    $this->postJson(route('charges.check', $second))->assertJsonPath('status', 'checking');
    expect(Payment::withoutCompanyScope()->count())->toBe(1);
});

test('the payment link is always for what is left now', function () {
    takePart('cash', '200.00')->assertOk();
    $this->postJson(route('invoices.payment-link', $this->invoice))->assertOk()->assertJsonPath('phone', '+16045550142')->assertJsonPath('amount', fn ($a) => str_contains($a, '300.00'));
    takePart('cash', '100.00')->assertOk();
    // The old link is not offered any more.
    expect(InvoicePaymentLink::withoutCompanyScope()->where('status', 'active')->count())->toBe(0);
    $this->postJson(route('invoices.payment-link', $this->invoice))->assertJsonPath('amount', fn ($a) => str_contains($a, '200.00'));
});

test('a refund names its payment and is never more than it', function () {
    tapPart('200.00', 'PAY1')->assertOk();
    takePart('cash', '300.00')->assertOk();
    [$card, $cash] = Payment::withoutCompanyScope()->orderBy('id')->get()->all();
    $this->get(route('invoices.show', $this->invoice))->assertInertia(fn (Assert $page) => $page->has('refund.payments', 2));

    $this->post(route('invoices.refund', $this->invoice), ['mode' => 'partial', 'amount' => '250.00', 'payment_id' => $card->id])->assertSessionHasErrors();
    $this->post(route('invoices.refund', $this->invoice), ['mode' => 'full', 'payment_id' => $card->id])->assertSessionHasNoErrors();
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v2/refunds') && $r['payment_id'] === 'PAY1' && $r['amount_money']['amount'] === 20000);
    expect($this->invoice->fresh()->amount_paid)->toBe(30000);
    // Nothing is left of the card payment; the cash one still has all of it.
    $this->post(route('invoices.refund', $this->invoice), ['mode' => 'partial', 'amount' => '1.00', 'payment_id' => $card->id])->assertSessionHasErrors();
    $this->get(route('invoices.show', $this->invoice))->assertInertia(fn (Assert $page) => $page
        ->has('refund.payments', 1)->where('refund.payments.0.id', $cash->id)->where('refund.payments.0.left', 30000));
});

test('Close job with a part: not closed as paid, among the unpaid, no receipt; the last part closes it', function () {
    $this->actingAs($this->tech)->post(route('jobs.close-out', $this->job), ['token' => 'c1', 'method' => 'cash', 'cash_received' => '200.00', 'send_receipt' => true])
        ->assertRedirect(route('invoices.take-payment', ['invoice' => $this->invoice, 'part' => 1]));
    expect($this->job->fresh()->status)->toBe(JobStatus::AwaitingPayment)->and($this->invoice->fresh()->balance)->toBe(30000);
    Mail::assertNothingOutgoing();
    // Sent twice: one payment.
    $this->post(route('jobs.close-out', $this->job), ['token' => 'c1', 'method' => 'cash', 'cash_received' => '200.00']);
    expect(Payment::withoutCompanyScope()->count())->toBe(1);

    $this->get(route('jobs.show', $this->job))->assertInertia(fn (Assert $page) => $page
        ->has('jobPayments.rows', 1)->where('jobPayments.open', true)->where('jobPayments.left', fn ($left) => str_contains($left, '300.00')));
    $id = takePart('bank_transfer', '300.00')->json('payment_id');
    $this->post(route('payments.done', $id), ['token' => 'c2', 'send_receipt' => true])->assertSessionHasNoErrors();
    expect($this->job->fresh()->status)->toBe(JobStatus::Paid);
    Mail::assertQueued(ReceiptMail::class, 1);
});

test('New charge in parts makes one invoice for the whole and asks who the customer is after the payment', function () {
    $draft = ['lines' => [['description' => 'Dryer', 'amount' => '500.00']], 'amounts_include_tax' => true, 'customer' => ['first_name' => 'Bob', 'phone' => '6045550142']];
    $paid = $this->postJson(route('charges.store'), ['method' => 'cash', 'amount' => '200.00', 'draft' => $draft, 'request_key' => 'n1'])
        ->assertOk()->assertJsonPath('state.total', 50000)->assertJsonPath('state.left', 30000)->json();
    $this->postJson(route('charges.store'), ['method' => 'cash', 'amount' => '200.00', 'draft' => $draft, 'request_key' => 'n1'])->assertOk();
    expect(Invoice::withoutCompanyScope()->count())->toBe(2)->and(Payment::withoutCompanyScope()->count())->toBe(1);

    $this->get(route('payments.paid', $paid['payment_id']))->assertInertia(fn (Assert $page) => $page->where('customer_matches.0.id', $this->customer->id));
    $this->post(route('payments.customer', $paid['payment_id']), ['customer_id' => $this->customer->id])->assertSessionHasNoErrors();
    expect(Invoice::withoutCompanyScope()->findOrFail($paid['state']['invoice_id'])->customer_id)->toBe($this->customer->id);
    $this->get(route('payments.paid', $paid['payment_id']))->assertInertia(fn (Assert $page) => $page->where('customer_matches', []));
});

test('Owner, Admin and Technician take payments; Sales and another company do not', function () {
    foreach ([UserRole::Owner, UserRole::Admin] as $role) {
        $this->actingAs(memberOf($this->company, $role));
        takePart('cash', '10.00')->assertOk();
        $this->get(route('android.show'))->assertOk();
    }
    $charge = tap(takePart('card_reader', '10.00'), fn ($r) => $r->assertOk());
    $open = newestCharge();
    $payment = Payment::withoutCompanyScope()->latest('id')->first();

    $this->actingAs(memberOf($this->company, UserRole::Sales));
    takePart('cash', '10.00')->assertForbidden();
    $this->get(route('android.show'))->assertForbidden();

    app(CurrentCompany::class)->forget();
    $this->actingAs(memberOf(Company::factory()->create()));
    takePart('cash', '10.00')->assertNotFound();
    $this->postJson(route('charges.check', $open))->assertNotFound();
    $this->get(route('invoices.take-payment', $this->invoice))->assertNotFound();
    $this->get(route('payments.paid', $payment))->assertNotFound();
    $this->postJson(route('invoices.payment-link', $this->invoice))->assertNotFound();
    $this->post(route('payments.customer', $payment), ['different_person' => true])->assertNotFound();
});
