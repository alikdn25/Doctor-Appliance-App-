<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\SaveBillingDocument;
use App\Enums\LineKind;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Charge;
use App\Models\Invoice;
use App\Models\Service;
use App\Models\ServiceJob;
use App\Models\User;
use App\Payments\PaymentProviderException;
use App\Payments\Square\SquareProvider;
use App\Support\Billing\CashHolders;
use App\Support\Billing\ChargeLines;
use App\Support\Billing\DocumentTotals;
use App\Support\Billing\Money;
use App\Support\Billing\MoneyInput;
use App\Support\Customers\PhoneMatches;
use App\Support\Locale\Currencies;
use App\Support\Payments\ChargeCheckout;
use App\Support\Payments\ChargeRecovery;
use App\Support\Payments\PaidCustomer;
use App\Support\Payments\PaymentState;
use App\Support\Reports\ServiceReport;
use App\Support\Ui\SavedToast;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Taking money on site (owner's task of November 21): the New charge screen ("+" → Charge reader), Take payment for
 * an invoice or a job (a quick invoice first when the job has none), and the charge itself: Charge reader (Square
 * Mobile Payments SDK in the Android app), Cash or E-transfer. Taxes are always worked out here.
 */
class ChargeController extends Controller
{
    public function create(): Response
    {
        Gate::authorize('takeCharges');

        return Inertia::render('charges/new', [...$this->screen(), 'job' => null, 'checking' => ChargeRecovery::present(null, request()->user())]);
    }

    /**
     * "Take payment" on a job: its open invoice, else a quick invoice first.
     */
    public function job(ServiceJob $job): Response|RedirectResponse
    {
        Gate::authorize('work', $job);

        $invoice = Invoice::query()->where('service_job_id', $job->id)->whereNull('voided_at')->where('balance', '>', 0)->latest('id')->first();
        if ($invoice !== null) {
            return to_route('invoices.take-payment', $invoice);
        }

        $job->loadMissing('customer');

        return Inertia::render('charges/new', [...$this->screen($job), 'job' => [
            'id' => $job->id,
            'number' => $job->number,
            'customer' => $job->customer?->display_name,
            'description' => $job->description,
            'store_url' => route('jobs.quick-invoice', $job),
            // "+ Add report": the job's photos to tick (December 3 task).
            'photos' => array_map(fn (array $p) => ['id' => $p['id'], 'url' => $p['url']], ServiceReport::jobPhotos($job)),
        ]]);
    }

    /**
     * The quick invoice of a job (lines; taxes by code), then the Take payment screen.
     */
    public function quickInvoice(Request $request, ServiceJob $job, SaveBillingDocument $save): RedirectResponse
    {
        Gate::authorize('work', $job);
        $data = $this->validateLines($request);
        // "+ Add report" (December 3 task): text, new photos and the job's photos ticked.
        $report = $request->validate([
            'report_text' => ['nullable', 'string', 'max:20000'],
            'report_photos' => ['nullable', 'array', 'max:20'],
            'report_photos.*' => ['file', 'mimes:jpg,jpeg,png,webp,heic,heif', 'max:15360'],
            'report_job_photo_ids' => ['nullable', 'array', 'max:40'],
            'report_job_photo_ids.*' => ['integer'],
        ]);
        $totals = ChargeCheckout::totals($data['lines'], $data['amounts_include_tax']);

        $invoice = $save->createInvoice($job, [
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
        ], $request->user());

        ServiceReport::addToInvoice(
            $invoice,
            $job,
            (string) ($report['report_text'] ?? ''),
            $request->file('report_photos', []),
            $report['report_job_photo_ids'] ?? [],
            $request->user(),
        );

        // Nothing to charge (no amount typed): the invoice is saved and opens for the prices (nothing is required).
        if ($totals['total'] <= 0) {
            SavedToast::flash(route('invoices.show', $invoice));

            return to_route('invoices.show', $invoice);
        }

        return to_route('invoices.take-payment', $invoice);
    }

    /**
     * Take payment for an invoice: the balance, which can be changed.
     */
    public function invoice(Invoice $invoice): Response|RedirectResponse
    {
        Gate::authorize('view', $invoice);

        $paid = $invoice->payments()->whereNull('voided_at')->where('amount', '>', 0)->latest('id')->first();
        if ($invoice->balance <= 0 && $paid !== null) {
            return to_route('payments.paid', $paid);
        }
        Gate::authorize('recordPayment', $invoice);
        $invoice->loadMissing('customer');

        return Inertia::render('payments/take', [
            ...$this->screen($invoice->job),
            'state' => PaymentState::of($invoice),
            // A card payment whose answer never came: checked with Square before anything else.
            'checking' => ChargeRecovery::present($invoice, request()->user()),
            'invoice' => [
                'id' => $invoice->id,
                'number' => $invoice->number,
                'customer' => $invoice->customer?->display_name,
                'balance' => $invoice->balance,
                'balance_input' => Money::input($invoice->balance, $invoice->currency),
                'balance_formatted' => Money::format($invoice->balance, $invoice->currency, currentCompany()->locale),
                'currency' => $invoice->currency,
                'url' => route('invoices.show', $invoice),
                // "+ Add report" after the payment (December 3 task): only for an invoice of a job.
                'job_photos' => $invoice->job
                    ? array_map(fn (array $p) => ['id' => $p['id'], 'url' => $p['url']], ServiceReport::jobPhotos($invoice->job))
                    : null,
            ],
        ]);
    }

    /**
     * Taxes and the total of what is typed on New charge (code only).
     */
    public function preview(Request $request): JsonResponse
    {
        Gate::authorize('takeCharges');
        $data = $this->validateLines($request);

        return response()->json($this->money(ChargeCheckout::totals($data['lines'], $data['amounts_include_tax'])));
    }

    /**
     * Charge reader / Cash / E-transfer. Cash and E-transfer come back paid; Charge reader comes back with the
     * reference and the amount the phone sends to the reader.
     */
    public function store(Request $request, ChargeCheckout $checkout, SquareProvider $square, ChargeRecovery $recovery): JsonResponse
    {
        Gate::authorize('takeCharges');
        $company = currentCompany();
        $request->replace(MoneyInput::cleanPaths($request->input(), ['amount', 'cash_received']));
        $data = $request->validate([
            'method' => ['required', Rule::in(array_map(fn (PaymentMethod $m) => $m->value, ChargeCheckout::METHODS))],
            'invoice_id' => ['nullable', 'integer'],
            'amount' => ['nullable', 'numeric', 'gt:0', 'max:1000000'],
            // Cash (December 26 task): what was received on a charge without a booking, and who has it.
            'cash_received' => ['nullable', 'numeric', 'gt:0', 'max:1000000'],
            'cash_holder_id' => ['nullable', 'integer'],
            // One per tap: a double tap or a retry is one charge.
            'request_key' => ['nullable', 'string', 'max:64'],
            'device' => ['nullable', Rule::in(['phone', 'reader'])],
            'draft' => ['required_without:invoice_id', 'nullable', 'array'],
            ...$this->lineRules('draft.'),
            ...$this->customerRules('draft.customer.'),
        ]);
        $method = PaymentMethod::from($data['method']);
        if (is_array($data['draft'] ?? null)) {
            $data['draft'] = $this->withoutForeignPick($data['draft'], $request->user());
        }

        $invoice = null;
        if (filled($data['invoice_id'] ?? null)) {
            $invoice = Invoice::query()->findOrFail($data['invoice_id']);
            Gate::authorize('recordPayment', $invoice);
        }

        if ($method === PaymentMethod::CardReader && ! $square->isConnected($company)) {
            return response()->json(['message' => __('payments.square.errors.not_connected')], 422);
        }

        $key = $data['request_key'] ?? null;
        $start = function () use ($request, $checkout, $recovery, $invoice, $data, $method, $company, $key): Charge|JsonResponse {
            $same = $key === null ? null : Charge::query()->where('request_key', $key)->first();
            if ($same !== null) {
                return $same->status === Charge::FAILED
                    ? response()->json(['message' => __('charges.errors.try_again')], 422) : $same;
            }
            // A card payment without an answer comes first: the same money is never charged twice.
            $open = $key === null ? null : ChargeRecovery::open($invoice, $request->user());
            if ($open !== null) {
                $found = $recovery->check($open, $request->user());
                if ($found['status'] !== ChargeRecovery::NONE) {
                    return response()->json(ChargeRecovery::checking($found['charge']), 409);
                }
            }

            return $checkout->start(
                $request->user(),
                $invoice,
                $invoice === null ? $data['draft'] : null,
                isset($data['amount']) ? Currencies::toMinor($data['amount'], $invoice !== null ? $invoice->currency : $company->currency) : null,
                $method,
                $invoice === null && filled($data['cash_received'] ?? null) ? Currencies::toMinor($data['cash_received'], $company->currency) : null,
                isset($data['cash_holder_id']) ? (int) $data['cash_holder_id'] : null,
                $key,
                $data['device'] ?? null,
            );
        };
        // Two taps at once wait for each other.
        $charge = $key === null ? $start() : Cache::lock('charge:'.$company->id.':'.($invoice !== null ? 'i'.$invoice->id : 'u'.$request->user()->id), 60)->block(30, $start);
        if ($charge instanceof JsonResponse) {
            return $charge;
        }

        if ($charge->isPaid()) {
            return $this->paid($charge);
        }

        return response()->json([
            'status' => 'pending',
            'reference' => $charge->reference,
            'amount' => $charge->amount,
            'currency' => $charge->currency,
            // Square: reference_id = the invoice number, note = what the job is about (no customer email or phone).
            'reference_id' => $charge->square_reference,
            'note' => ChargeCheckout::squareNote($charge),
            'complete_url' => route('charges.complete', $charge),
            'fail_url' => route('charges.fail', $charge),
            'check_url' => route('charges.check', $charge),
        ]);
    }

    /**
     * The phone reports the Square payment the reader took; it is checked with Square before it is recorded.
     */
    public function complete(Request $request, Charge $charge, ChargeCheckout $checkout, SquareProvider $square): JsonResponse
    {
        Gate::authorize('takeCharges');
        abort_unless($charge->user_id === $request->user()->id && $charge->method === PaymentMethod::CardReader, 404);
        $paymentId = (string) $request->validate(['payment_id' => ['required', 'string', 'max:100']])['payment_id'];

        if (! $charge->isPaid()) {
            try {
                $charge = $checkout->complete($charge, $square->readerPayment($charge, $paymentId));
            } catch (PaymentProviderException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        }

        return $this->paid($charge);
    }

    /**
     * What the screen goes on with: the payment, and what is paid and left (the next part, or the Paid screen).
     */
    private function paid(Charge $charge): JsonResponse
    {
        return response()->json([
            'status' => 'paid',
            'payment_id' => $charge->payment_id,
            'paid_url' => route('payments.paid', $charge->payment_id),
            'state' => PaymentState::of($charge->invoice()->firstOrFail()),
        ]);
    }

    /**
     * "Checking payment" (December 29 task): the phone lost the answer; Square is asked whether the card was charged.
     */
    public function check(Request $request, Charge $charge, ChargeRecovery $recovery): JsonResponse
    {
        Gate::authorize('takeCharges');
        if ($charge->invoice !== null) {
            Gate::authorize('view', $charge->invoice);
        } else {
            abort_unless($charge->user_id === $request->user()->id, 404);
        }
        $paymentId = $request->validate(['payment_id' => ['nullable', 'string', 'max:100']])['payment_id'] ?? null;
        $found = $recovery->check($charge, $request->user(), $paymentId);

        return $found['status'] === ChargeRecovery::PAID ? $this->paid($found['charge']) : response()->json(['status' => $found['status']]);
    }

    /**
     * "Send payment link" on New charge: the invoice is made now, unpaid, and the link is for it.
     */
    public function draftInvoice(Request $request, ChargeCheckout $checkout): JsonResponse
    {
        Gate::authorize('takeCharges');
        $data = $request->validate(['request_key' => ['required', 'string', 'max:64'], 'draft' => ['required', 'array'], ...$this->lineRules('draft.'), ...$this->customerRules('draft.customer.')]);
        $data['draft'] = $this->withoutForeignPick($data['draft'], $request->user());
        $name = 'charge-invoice:'.currentCompany()->id.':'.$request->user()->id.':'.$data['request_key'];
        $id = Cache::lock($name.':lock', 60)->block(30, function () use ($name, $checkout, $request, $data) {
            $id = Cache::get($name) ?? $checkout->invoiceToPay($request->user(), $data['draft'])->id;
            Cache::put($name, $id, now()->addDay());

            return $id;
        });

        return response()->json(['state' => PaymentState::of(Invoice::query()->findOrFail($id))]);
    }

    /**
     * A technician picks only a customer the whole phone finds; anything else is left to the phone and the name.
     *
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    private function withoutForeignPick(array $draft, User $user): array
    {
        $picked = $draft['customer']['customer_id'] ?? null;
        if ($picked !== null && $user->hasRole(UserRole::Technician) && ! PhoneMatches::includes($draft['customer']['phone'] ?? null, (int) $picked)) {
            unset($draft['customer']['customer_id']);
        }

        return $draft;
    }

    /**
     * The reader said no (declined, cancelled, no reader): kept for the record; nothing is paid.
     */
    public function fail(Request $request, Charge $charge, ChargeCheckout $checkout, SquareProvider $square): JsonResponse
    {
        Gate::authorize('takeCharges');
        abort_unless($charge->user_id === $request->user()->id, 404);
        $text = ['nullable', 'string', 'max:500'];
        $data = $request->validate([
            'error' => $text,
            'code' => $text,
            'message' => ['nullable', 'string', 'max:1000'],
            'debug_code' => $text,
            'debug_message' => ['nullable', 'string', 'max:2000'],
            'details' => ['nullable', 'array', 'max:20'],
            'details.*' => ['nullable', 'string', 'max:1000'],
            'sdk_version' => $text,
            'device' => $text,
            'android' => $text,
            'app_version' => $text,
            'app_build' => $text,
            'application_id' => $text,
            'signing_sha256' => $text,
            'nfc' => $text,
            'environment' => $text,
            'sdk_location_id' => $text,
            'sdk_location_name' => $text,
            'raw' => ['nullable', 'string', 'max:2000'],
        ]);
        $this->logCardFailure($charge, $data, $square);

        // The connection broke while the card was read: it may have been charged, so Square is asked first.
        if (self::unsure((string) ($data['code'] ?? '')) && ! $charge->isPaid()) {
            return response()->json(ChargeRecovery::checking($charge));
        }
        $checkout->fail($charge, (string) ($data['error'] ?? ''));

        return response()->json(['status' => $charge->fresh()->status]);
    }

    /** Errors after which nobody knows whether the card was charged. */
    private static function unsure(string $code): bool
    {
        return preg_match('/NETWORK|TIMEOUT|TIMED_OUT|NO_INTERNET|SERVER_ERROR|UNEXPECTED/i', $code) === 1;
    }

    /**
     * One line per failed card payment in storage/logs/card-payments.log: when, how much, which Square location,
     * the SDK's error, the SDK version, the phone and Android, the app build and environment on both sides.
     *
     * @param  array<string, mixed>  $data
     */
    private function logCardFailure(Charge $charge, array $data, SquareProvider $square): void
    {
        $company = currentCompany();
        $connection = $square->connection($company);
        $serverAppId = (string) config('services.square.application_id');

        Log::channel('card_payments')->warning('Card payment failed', [
            'time' => now()->toIso8601String(),
            'company_id' => $company->id,
            'user_id' => $charge->user_id,
            'charge' => $charge->reference,
            'amount' => Money::format($charge->amount, $charge->currency),
            'amount_minor' => $charge->amount,
            'currency' => $charge->currency,
            'location_id' => $connection?->location_id,
            'location_name' => $connection?->location_name,
            'sdk_location_id' => $data['sdk_location_id'] ?? null,
            'sdk_location_name' => $data['sdk_location_name'] ?? null,
            'error_code' => $data['code'] ?? null,
            'error_message' => $data['message'] ?? null,
            'debug_code' => $data['debug_code'] ?? null,
            'debug_message' => $data['debug_message'] ?? null,
            'details' => $data['details'] ?? [],
            'sdk_version' => $data['sdk_version'] ?? null,
            'device' => $data['device'] ?? null,
            'android' => $data['android'] ?? null,
            'app_version' => $data['app_version'] ?? null,
            'app_build' => $data['app_build'] ?? null,
            'app_signing_sha256' => $data['signing_sha256'] ?? null,
            'nfc' => $data['nfc'] ?? null,
            'app_environment' => $data['environment'] ?? null,
            'app_square_application_id' => $data['application_id'] ?? null,
            'server_environment' => config('services.square.environment'),
            'server_square_application_id' => $serverAppId,
            'application_ids_match' => filled($data['application_id'] ?? null) ? $data['application_id'] === $serverAppId : null,
            'missing_scopes' => $square->missingReaderScopes($company),
            'raw' => $data['raw'] ?? null,
        ]);
    }

    /**
     * What New charge and Take payment need: currency, taxes, quick amounts, the ways to pay.
     *
     * @return array<string, mixed>
     */
    public function screen(?ServiceJob $job = null): array
    {
        $company = currentCompany();
        $square = app(SquareProvider::class);
        $connection = $square->connection($company);
        $taxes = ChargeLines::taxes();
        $quick = [];

        if ($company->diagnostic_fee !== null && $company->diagnostic_fee > 0) {
            $quick[] = ['label' => __('charges.diagnostic'), 'amount' => Money::input($company->diagnostic_fee, $company->currency)];
        }
        foreach (Service::query()->where('is_active', true)->whereNotNull('unit_price')->where('unit_price', '>', 0)->orderBy('sort_order')->orderBy('name')->limit(8)->get() as $service) {
            $quick[] = ['label' => $service->name, 'amount' => Money::input($service->unit_price, $company->currency)];
        }

        return [
            'currency' => $company->currency,
            'taxes' => array_map(fn (array $t) => ['id' => $t['tax_rate_id'], 'name' => $t['name'], 'rate' => DocumentTotals::rateLabel($t['rate'])], $taxes),
            'default_tax_ids' => ChargeLines::defaultIds($taxes),
            // "Price includes tax" is off on every new screen (never remembered): taxes are added on top.
            'price_includes_tax' => false,
            'quick_amounts' => array_values(collect($quick)->unique('label')->take(8)->all()),
            // The "Service call" chip over the first line (December 3 task; Company → Invoices).
            'service_call' => [
                'description' => $company->serviceCall()['description'],
                'amount' => Money::input($company->serviceCall()['amount'], $company->currency),
            ],
            'methods' => [
                'cash' => $company->accepts_cash !== false,
                'e_transfer_label' => PaymentMethod::BankTransfer->label(),
            ],
            // "Cash received" and "Who has the cash".
            'cash' => CashHolders::setup($job, request()->user()),
            'reader' => [
                'connected' => $connection !== null && $connection->location_id !== null,
                'session_url' => route('payments.reader.session'),
                'settings_url' => route('company.settings.section', 'payments'),
            ],
            'urls' => [
                'preview' => route('charges.preview'),
                'lookup' => route('customers.phone-matches'),
                'store' => route('charges.store'),
                // "Send payment link" on New charge makes its invoice first.
                'invoice' => route('charges.invoice'),
                'android' => route('android.show'),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $totals
     * @return array<string, mixed>
     */
    private function money(array $totals): array
    {
        $locale = currentCompany()->locale;
        $format = fn (int $amount) => Money::format($amount, $totals['currency'], $locale);

        return [
            'subtotal' => $format($totals['subtotal']),
            'taxes' => array_map(fn (array $tax) => ['id' => $tax['tax_rate_id'], 'name' => $tax['name'], 'rate' => $tax['rate'], 'amount' => $format((int) $tax['amount'])], $totals['taxes']),
            'tax_total' => $format($totals['tax_total']),
            'total' => $format($totals['total']),
            'total_minor' => $totals['total'],
        ];
    }

    /**
     * @return array{lines: list<array{description: string|null, amount: string|null, tax_rate_ids?: list<int>}>, amounts_include_tax: bool}
     */
    private function validateLines(Request $request): array
    {
        $data = $request->validate($this->lineRules(''));

        return ['lines' => array_values($data['lines'] ?? []), 'amounts_include_tax' => (bool) ($data['amounts_include_tax'] ?? false)];
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function lineRules(string $prefix): array
    {
        // Nothing is required (owner's task of November 25): a line without an amount is left out.
        return [
            $prefix.'lines' => ['nullable', 'array', 'max:20'],
            $prefix.'lines.*.description' => ['nullable', 'string', 'max:500'],
            $prefix.'lines.*.amount' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            $prefix.'lines.*.tax_rate_ids' => ['nullable', 'array', 'max:10'],
            $prefix.'lines.*.tax_rate_ids.*' => ['integer'],
            $prefix.'amounts_include_tax' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function customerRules(string $prefix): array
    {
        $address = fn (string $p) => collect(PaidCustomer::ADDRESS_FIELDS)->mapWithKeys(fn ($f) => [$prefix.$p.'.'.$f => ['nullable', 'string', 'max:255']])->all();

        return [
            // "Use this customer" / "Different person, same phone" tapped before the payment.
            $prefix.'customer_id' => ['nullable', 'integer'],
            $prefix.'different_person' => ['nullable', 'boolean'],
            $prefix.'property_id' => ['nullable', 'integer'],
            $prefix.'phone' => ['nullable', 'string', 'max:40'],
            $prefix.'first_name' => ['nullable', 'string', 'max:255'],
            $prefix.'last_name' => ['nullable', 'string', 'max:255'],
            $prefix.'email' => ['nullable', 'email', 'max:255'],
            $prefix.'billing_same' => ['nullable', 'boolean'],
            ...$address('property'),
            ...$address('billing'),
        ];
    }
}
