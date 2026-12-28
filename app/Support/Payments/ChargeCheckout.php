<?php

namespace App\Support\Payments;

use App\Actions\Billing\CashLedger;
use App\Actions\Billing\NextDocumentNumber;
use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\SaveBillingDocument;
use App\Actions\Jobs\ChangeJobStatus;
use App\Actions\Jobs\SaveJob;
use App\Actions\Jobs\SaveVisit;
use App\Enums\JobOutcome;
use App\Enums\JobStatus;
use App\Enums\LineKind;
use App\Enums\PaymentMethod;
use App\Enums\VisitStatus;
use App\Models\Brand;
use App\Models\Charge;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\Billing\CashHolders;
use App\Support\Billing\ChargeLines;
use App\Support\Locale\Currencies;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The Take payment screen (owner's task of November 21): Charge reader, Cash or E-transfer for an invoice's balance
 * (or part of it), or for a charge without a booking. A charge without a booking makes, once paid: the customer
 * (PaidCustomer: by phone, new, or Walk-in), a job Completed now with the person as its technician, and the invoice,
 * paid. Taxes always come from code (the company's default rates; the screen only ticks which of them each line has). Must run in a tenant
 * context.
 */
class ChargeCheckout
{
    /** The ways to pay on the screen. */
    public const METHODS = [PaymentMethod::CardReader, PaymentMethod::Cash, PaymentMethod::BankTransfer];

    public function __construct(
        private readonly RecordPayment $recordPayment,
        private readonly SaveBillingDocument $saveDocument,
        private readonly SaveJob $saveJob,
        private readonly SaveVisit $saveVisit,
        private readonly ChangeJobStatus $changeStatus,
        private readonly CashLedger $cash,
        private readonly PaidCustomer $customers,
        private readonly NextDocumentNumber $numbers,
    ) {}

    /**
     * Totals of the lines typed (amounts with or without tax; each line with its own taxes), in the company's
     * currency and tax rates. Empty lines (no description, no amount) are left out; a line with an amount and no
     * description is "Service".
     *
     * @param  list<array{description?: string|null, amount?: string|float|int|null, tax_rate_ids?: list<int>|null}>  $lines
     * @return array<string, mixed>
     */
    public static function totals(array $lines, bool $amountsIncludeTax): array
    {
        $kept = [];
        foreach ($lines as $line) {
            $description = trim((string) ($line['description'] ?? ''));
            if ((float) ($line['amount'] ?? 0) <= 0) {
                continue;
            }
            $kept[] = [
                'description' => $description !== '' ? mb_substr($description, 0, 500) : __('charges.default_line'),
                'amount' => $line['amount'],
                'kind' => 'service',
                ...(array_key_exists('tax_rate_ids', $line) ? ['tax_rate_ids' => (array) $line['tax_rate_ids']] : []),
            ];
        }

        return ChargeLines::totals($kept, $amountsIncludeTax, currentCompany());
    }

    /**
     * Starts a charge. Cash and E-transfer are paid at once; Charge reader waits for the Square payment.
     *
     * @param  array<string, mixed>|null  $draft  Without a booking: lines, amounts_include_tax, customer.
     * @param  int|null  $cash  Cash received on a charge without a booking, when it is less than the total
     * @param  int|null  $holderId  Who has the cash
     * @param  string|null  $requestKey  One per tap: sent twice, it is one charge
     * @param  string|null  $device  phone | reader
     */
    public function start(User $user, ?Invoice $invoice, ?array $draft, ?int $amount, PaymentMethod $method, ?int $cash = null, ?int $holderId = null, ?string $requestKey = null, ?string $device = null): Charge
    {
        $company = currentCompany();

        if (! in_array($method, self::METHODS, true) || ($method === PaymentMethod::Cash && $company->accepts_cash === false)) {
            throw ValidationException::withMessages(['method' => __('payments.errors.invalid_method')]);
        }

        if ($invoice !== null) {
            $invoice->refresh();
            if ($invoice->isVoid() || $invoice->balance <= 0) {
                throw ValidationException::withMessages(['amount' => __('payments.links.nothing_due')]);
            }
            $amount ??= $invoice->balance;
            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => __('payments.errors.amount_required')]);
            }
            if ($amount > $invoice->balance) {
                throw ValidationException::withMessages(['amount' => __('payments.errors.more_than_balance')]);
            }
            $currency = $invoice->currency;
        } else {
            $totals = self::totals((array) ($draft['lines'] ?? []), (bool) ($draft['amounts_include_tax'] ?? false));
            if ($totals['total'] <= 0) {
                throw ValidationException::withMessages(['amount' => __('payments.errors.amount_required')]);
            }
            // A part of it (Split payment); the invoice is made for the whole.
            $draftTotal = $totals['total'];
            $amount ??= $draftTotal;
            if ($amount > $draftTotal) {
                throw ValidationException::withMessages(['amount' => __('payments.errors.more_than_balance')]);
            }
            $currency = $company->currency;
        }

        $charge = new Charge([
            'user_id' => $user->id,
            'invoice_id' => $invoice?->id,
            'amount' => $amount,
            'currency' => $currency,
            'method' => $method,
            'draft' => $invoice === null ? $draft : null,
            'draft_total' => $draftTotal ?? null,
            'request_key' => $requestKey,
            'device' => $method === PaymentMethod::CardReader ? $device : null,
        ]);

        if ($method !== PaymentMethod::CardReader) {
            $charge->save();

            return $this->complete($charge, null, $method === PaymentMethod::Cash ? $cash : null, $holderId);
        }

        // Square reference_id = the invoice number (a charge without a booking reserves the number its invoice gets).
        $charge->square_reference = $invoice?->number ?? $this->reserveNumber($user, $draft);
        $charge->save();

        return $charge;
    }

    /**
     * The Square payment note: what the job is about (the invoice's job description, else its lines), at most 500
     * characters.
     */
    public static function squareNote(Charge $charge): string
    {
        $invoice = $charge->invoice;
        $note = $invoice !== null
            ? ($invoice->job?->description ?: $invoice->items()->orderBy('position')->pluck('description')->implode(', '))
            : collect((array) ($charge->draft['lines'] ?? []))->pluck('description')->filter(fn ($d) => trim((string) $d) !== '')->implode(', ');

        $note = trim((string) $note);
        if ($note === '') {
            $note = $invoice !== null ? __('payments.square.payment_note', ['number' => $invoice->number]) : __('charges.reader_note');
        }

        return mb_substr(preg_replace('/\s+/', ' ', $note) ?? $note, 0, 500);
    }

    /**
     * The invoice number of a charge without a booking, taken when Card is pressed. Try again after a declined card
     * keeps the same number (no gap); the number is skipped only when the card payment is never finished.
     *
     * @param  array<string, mixed>|null  $draft
     */
    private function reserveNumber(User $user, ?array $draft): string
    {
        $earlier = Charge::query()
            ->where('user_id', $user->id)
            ->where('method', PaymentMethod::CardReader->value)
            ->whereNull('invoice_id')
            ->where('status', '!=', Charge::PAID)
            ->whereNotNull('square_reference')
            ->where('created_at', '>=', now()->subHours(12))
            ->latest('id')
            ->get()
            ->first(fn (Charge $c) => $c->draft == $draft);

        if ($earlier !== null && ! Invoice::query()->withTrashed()->where('number', $earlier->square_reference)->exists()) {
            return (string) $earlier->square_reference;
        }

        return DB::transaction(fn () => $this->numbers->invoice());
    }

    /**
     * Records the payment of a charge, once (the phone and the webhook may both report the same Square payment).
     * $square is the Square payment (COMPLETED) for a card reader charge.
     *
     * @param  array<string, mixed>|null  $square
     */
    public function complete(Charge $charge, ?array $square = null, ?int $cash = null, ?int $holderId = null): Charge
    {
        return DB::transaction(function () use ($charge, $square, $cash, $holderId) {
            $charge = Charge::query()->lockForUpdate()->findOrFail($charge->id);

            if ($charge->isPaid()) {
                return $charge;
            }

            $user = $charge->user ?? throw ValidationException::withMessages(['charge' => __('charges.errors.no_user')]);

            if ($charge->method === PaymentMethod::CardReader) {
                $square ?? throw ValidationException::withMessages(['payment_id' => __('charges.errors.not_completed')]);
                // A Square payment is recorded once: the same payment ID never pays a second charge or invoice.
                $existing = Payment::query()->where('provider', 'square')->where('provider_payment_id', (string) $square['id'])->first();
                if ($existing !== null) {
                    $sibling = Charge::query()->where('payment_id', $existing->id)->where('status', Charge::PAID)->first();
                    if ($sibling !== null && $sibling->square_reference !== null && $sibling->square_reference === $charge->square_reference) {
                        // Try again after a lost answer: the earlier charge for the same invoice already has it.
                        $charge->forceFill(['status' => Charge::FAILED, 'error' => 'Recorded by charge '.$sibling->reference])->save();

                        return $sibling;
                    }

                    throw ValidationException::withMessages(['payment_id' => __('charges.errors.already_recorded')]);
                }
            }

            $invoice = $charge->invoice ?? $this->invoiceFromDraft($charge, $user);

            if ($charge->method === PaymentMethod::CardReader) {
                $card = $square['card_details']['card'] ?? null;
                $brand = is_array($card) && is_string($card['card_brand'] ?? null) ? (string) $card['card_brand'] : null;
                $last4 = is_array($card) && is_string($card['last_4'] ?? null) ? mb_substr((string) $card['last_4'], -4) : null;
                $reference = $brand !== null && $last4 !== null
                    ? self::brandLabel($brand).' •••• '.$last4
                    : ($square['receipt_number'] ?? null);

                $payment = $this->recordPayment->fromProvider(
                    $invoice,
                    'square',
                    (string) $square['id'],
                    (int) ($square['amount_money']['amount'] ?? $charge->amount),
                    CarbonImmutable::parse($square['updated_at'] ?? $square['created_at'] ?? 'now'),
                    $reference,
                    $square['amount_money']['currency'] ?? null,
                    (int) ($square['tip_money']['amount'] ?? 0),
                    PaymentMethod::CardReader,
                    $user,
                );
                $fee = collect($square['processing_fee'] ?? [])->sum(fn ($f) => (int) ($f['amount_money']['amount'] ?? 0));
                $payment->forceFill([
                    'card_brand' => $brand !== null ? mb_substr(self::brandLabel($brand), 0, 40) : null,
                    'card_last4' => $last4,
                    'card_device' => $charge->device,
                    ...($fee > 0 ? ['processing_fee' => $fee] : []),
                ])->save();
            } else {
                $payment = $this->recordPayment->manual($invoice, $cash ?? $charge->amount, $charge->method, null, null, now(), $user);
                if ($payment->method === PaymentMethod::Cash) {
                    $this->cash->collected($payment, CashHolders::resolve($invoice->job, $user, $holderId), $user);
                }
                $charge->amount = $payment->amount;
            }

            $charge->forceFill([
                'status' => Charge::PAID,
                'invoice_id' => $invoice->id,
                'payment_id' => $payment->id,
                'provider_payment_id' => $payment->provider_payment_id,
                'error' => null,
                'paid_at' => now(),
            ])->save();

            return $charge;
        });
    }

    /** "VISA" → "Visa", "AMERICAN_EXPRESS" → "American Express", "INTERAC" → "Interac". */
    public static function brandLabel(string $brand): string
    {
        return (string) Str::of($brand)->replace('_', ' ')->lower()->title();
    }

    /**
     * The reader or Square said no (declined, cancelled): nothing is recorded, the invoice stays unpaid.
     */
    public function fail(Charge $charge, string $error): void
    {
        if ($charge->isPaid()) {
            return;
        }

        $charge->forceFill(['status' => Charge::FAILED, 'error' => mb_substr($error, 0, 500)])->save();
    }

    /**
     * The unpaid invoice of a charge without a booking, when the customer pays by an online link: the same customer, job
     * and invoice, nothing recorded yet.
     *
     * @param  array<string, mixed>  $draft
     */
    public function invoiceToPay(User $user, array $draft): Invoice
    {
        $total = self::totals((array) ($draft['lines'] ?? []), (bool) ($draft['amounts_include_tax'] ?? false))['total'];
        if ($total <= 0) {
            throw ValidationException::withMessages(['amount' => __('payments.errors.amount_required')]);
        }

        return DB::transaction(fn () => $this->invoiceFromDraft(new Charge([
            'amount' => $total, 'draft_total' => $total, 'currency' => currentCompany()->currency, 'draft' => $draft,
        ]), $user));
    }

    /**
     * The customer, a job Completed now (technician: the person charging) and the invoice of a charge without a
     * booking.
     */
    private function invoiceFromDraft(Charge $charge, User $user): Invoice
    {
        $draft = (array) $charge->draft;
        $totals = self::totals((array) ($draft['lines'] ?? []), (bool) ($draft['amounts_include_tax'] ?? false));

        $whole = $charge->draft_total ?? $charge->amount;

        if ($totals['total'] !== $whole) {
            // The tax rates changed between Charge and the payment: the invoice is made for what was charged.
            $first = $totals['lines'][0] ?? [];
            $totals = self::totals([[
                'description' => $first['description'] ?? '',
                'amount' => $whole / Currencies::factor($charge->currency),
                ...(isset($first['tax_rate_ids']) ? ['tax_rate_ids' => $first['tax_rate_ids']] : []),
            ]], true);
        }

        $typed = is_array($draft['customer'] ?? null) ? $draft['customer'] : [];
        $customer = $this->customers->resolve($typed);
        $job = $this->completedJob($customer, $customer->is_walk_in ? $this->customers->siteOf($customer, []) : $this->customers->siteOf($customer, $typed), $totals, $user);

        return $this->saveDocument->createInvoice($job, [
            // The number sent to Square at Card (taken anew if another invoice got it meanwhile).
            'reserved_number' => $charge->square_reference,
            'issued_on' => CarbonImmutable::now(currentCompany()->timezone)->toDateString(),
            'due_on' => null,
            'notes' => null,
            'tax_rate_ids' => $totals['tax_rate_ids'],
            'items' => array_map(fn (array $line) => [
                'description' => $line['description'],
                'quantity' => '1',
                'unit_price' => $line['unit_price'],
                'taxable' => $line['tax_rate_ids'] !== [],
                'tax_rate_ids' => $line['tax_rate_ids'],
                'kind' => LineKind::Service->value,
            ], $totals['lines']),
        ], $user);
    }

    /**
     * A job for now, already Completed (repaired), with a finished visit of the person charging ("Me").
     *
     * @param  array<string, mixed>  $totals
     */
    private function completedJob(Customer $customer, Property $property, array $totals, User $user): ServiceJob
    {
        $limited = $user->limitedBrandIds();
        $brand = Brand::query()->where('is_active', true)
            ->when($limited !== [], fn ($q) => $q->whereIn('id', $limited))
            ->orderBy('id')->first()
            ?? throw ValidationException::withMessages(['brand' => __('assistant.invoice.no_brand')]);

        $job = $this->saveJob->create($customer, [
            'brand_id' => $brand->id,
            'property_id' => $property->id,
            'job_type' => currentCompany()->vertical->jobTypes()[0]->value,
            'description' => mb_substr(implode(', ', array_column($totals['lines'], 'description')), 0, 1000),
        ], [], [], null, null, $user);

        $now = CarbonImmutable::now(currentCompany()->timezone);
        $visit = $this->saveVisit->handle($job, null, ['scheduled_start' => $now->utc(), 'scheduled_end' => $now->addMinutes(30)->utc()], [$user->id], $user);
        $visit->forceFill(['status' => VisitStatus::Completed, 'started_at' => $now->utc(), 'finished_at' => now()])->save();

        $job->refresh();
        $job->outcome = JobOutcome::Repaired;
        $this->changeStatus->handle($job, JobStatus::Completed, $user, $visit);

        return $job->refresh();
    }
}
