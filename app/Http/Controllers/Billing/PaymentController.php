<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\CashLedger;
use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\RefundInvoice;
use App\Actions\Billing\SyncInvoice;
use App\Actions\Billing\VoidBillingRecord;
use App\Enums\JobStatus;
use App\Enums\PaymentMethod;
use App\Enums\VisitStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\DocumentRequest;
use App\Http\Requests\Billing\PaymentRequest;
use App\Mail\RefundReceiptMail;
use App\Messaging\ReviewRequests;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Billing\CashHolders;
use App\Support\Billing\Money;
use App\Support\Billing\MoneyInput;
use App\Support\Billing\RefundAmounts;
use App\Support\Locale\Currencies;
use App\Support\Payments\ChargeRecovery;
use App\Support\PrivateMedia;
use App\Support\Ui\SavedToast;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PaymentController extends Controller
{
    public function store(PaymentRequest $request, Invoice $invoice, RecordPayment $record, CashLedger $cash, ChargeRecovery $recovery): RedirectResponse
    {
        // Nothing left to pay and no amount typed: nothing to record.
        if ($request->amount() <= 0) {
            SavedToast::flash(route('invoices.show', $invoice));

            return back();
        }

        $recovery->guard($invoice, $request->user());

        $payment = DB::transaction(function () use ($request, $invoice, $record, $cash) {
            $payment = $record->manual(
                $invoice,
                $request->amount(),
                $request->paymentMethod(),
                $request->validated('reference'),
                $request->validated('note'),
                $request->receivedAt(),
                $request->user(),
            );

            // Optional photo of the receipt given to the customer.
            if ($request->hasFile('receipt')) {
                $payment->forceFill(['receipt_path' => $request->file('receipt')->store(
                    "companies/{$invoice->company_id}/payments", PrivateMedia::diskName(),
                )])->save();
            }

            // Cash is now on hand with the person who has it.
            if ($payment->method === PaymentMethod::Cash) {
                $cash->collected($payment, CashHolders::resolve($invoice->job, $request->user(), $request->validated('cash_holder_id')), $request->user());
            }

            return $payment;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('payments.recorded', [
            'amount' => Money::format($payment->amount, $payment->currency),
            'method' => $payment->method->label(),
        ])]);

        $invoice->refresh();
        if ($invoice->balance <= 0) {
            Inertia::flash('paid_in_full', $this->paidInFull($invoice, $request->user()));
        }

        return back();
    }

    /**
     * After an invoice is paid in full: ask whether to send the Google review request, then offer to close the job
     * in one tap (or to finish the visit still under way).
     *
     * @return array<string, mixed>
     */
    private function paidInFull(Invoice $invoice, User $user): array
    {
        $job = $invoice->job()->firstOrFail();
        $open = $job->closed_at === null && $job->outcome === null && Gate::forUser($user)->allows('work', $job)
            && ! in_array($job->status, [JobStatus::Completed, JobStatus::Invoiced, JobStatus::AwaitingPayment, JobStatus::Paid, JobStatus::Cancelled], true);
        $visit = $open ? $job->visits()->whereIn('status', [VisitStatus::OnTheWay->value, VisitStatus::InProgress->value])->first() : null;

        return [
            'invoice_id' => $invoice->id,
            'number' => $invoice->number,
            'job_id' => $job->id,
            'complete' => match (true) {
                ! $open => null,
                $visit !== null => ['finish_url' => route('visits.finish-screen', $visit)],
                default => ['close_url' => route('jobs.close', $job)],
            },
            'review' => app(ReviewRequests::class)->prompt($invoice),
        ];
    }

    /**
     * A refund as settled (the customer does not owe it again; owner's task of November 26): Full refund (what is left
     * to refund, its taxes in proportion) or Partial refund (an amount without taxes plus the ticked taxes on top);
     * the reason is optional. A card paid through Square is refunded there; if Square says no, record_only records
     * it as given back by hand (Cash / E-transfer / Card). Without a mode, amount is the refund's total.
     */
    public function refund(Request $request, Invoice $invoice, RefundInvoice $refund): RedirectResponse
    {
        Gate::authorize('refund', $invoice);

        $data = $request->validate([
            'mode' => ['nullable', Rule::in(['full', 'partial'])],
            // The payment to give back (December 29 task); never more than it.
            'payment_id' => ['nullable', 'integer'],
            'amount' => [Rule::requiredIf(fn () => $request->input('mode') !== 'full'), 'nullable', 'numeric', 'gt:0', DocumentRequest::moneyRule($invoice->currency)],
            'taxes' => ['array'],
            'taxes.*' => ['string', 'max:60'],
            'method' => ['nullable', Rule::in(['cash', 'e_transfer', 'card'])],
            'record_only' => ['boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
        ], [], ['amount' => __('payments.fields.amount'), 'reason' => __('payments.refunds.reason')]);

        $mode = $data['mode'] ?? null;
        $payment = isset($data['payment_id'])
            ? ($invoice->payments()->valid()->whereNull('refunded_payment_id')->where('amount', '>', 0)->find($data['payment_id'])
                ?? throw ValidationException::withMessages(['payment_id' => __('payments.refunds.choose_payment')]))
            : null;
        $options = [
            'payment' => $payment,
            'method' => match ($data['method'] ?? null) {
                'cash' => PaymentMethod::Cash,
                'e_transfer' => PaymentMethod::BankTransfer,
                'card' => PaymentMethod::CardTerminal,
                default => null,
            },
            'record_only' => (bool) ($data['record_only'] ?? false),
        ];

        if ($mode === null) {
            $amount = Currencies::toMinor($data['amount'], $invoice->currency);
        } else {
            $amounts = RefundAmounts::calculate($invoice, $mode, $mode === 'partial' ? Currencies::toMinor($data['amount'], $invoice->currency) : 0, array_values($data['taxes'] ?? []), $payment);
            RefundAmounts::check($invoice, $amounts, $payment);
            $amount = $amounts['total'];
            $options['taxes'] = $amounts['taxes'];
        }

        $refund->handle($invoice, $amount, $data['reason'] ?? null, $request->user(), $options);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('payments.refunds.done')]);

        return back();
    }

    /**
     * "Send refund receipt": the refund by email to the customer, in the style of our receipt (only on the button).
     */
    public function refundReceipt(Request $request, Payment $payment): RedirectResponse
    {
        abort_unless($payment->isRefund() && $payment->invoice !== null, 404);
        Gate::authorize('view', $payment->invoice);

        $data = $request->validate(['email' => ['nullable', 'email:rfc', 'max:254']]);
        $invoice = $payment->invoice()->with('customer.primaryEmail')->firstOrFail();
        $email = $data['email'] ?? $invoice->customer?->primaryEmail?->email;

        if (blank($email)) {
            throw ValidationException::withMessages(['email' => __('charges.receipt.errors.email')]);
        }

        Mail::to($email)->queue(new RefundReceiptMail($payment));
        app(AuditLogger::class)->record('invoice.refund_receipt_sent', $invoice, ['number' => $invoice->number, 'to' => $email]);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('payments.refunds.receipt_sent', ['email' => $email])]);

        return back();
    }

    /**
     * The photo of a cash receipt (staff who can see the invoice).
     */
    public function receipt(Payment $payment): StreamedResponse
    {
        Gate::authorize('view', $payment->invoice);
        abort_if($payment->receipt_path === null, 404);

        return PrivateMedia::response($payment->receipt_path);
    }

    public function void(Request $request, Payment $payment, VoidBillingRecord $void): RedirectResponse
    {
        Gate::authorize('void', $payment);

        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;
        $void->payment($payment, $request->user(), $reason);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('payments.voided')]);

        return back();
    }

    /**
     * Corrects a saved payment at any time (owner's task of November 25): amount, method, date, reference and note.
     * What came from the payment provider (a Square card payment: its amount, method and transaction) stays as it
     * came; its date and note can still be corrected. The invoice's balance is worked out again. The cash of a cash
     * payment follows it, and "Who has the cash" can be changed; a technician corrects only their own cash, until it is
     * handed over or taken off a payout.
     */
    public function update(Request $request, Payment $payment, SyncInvoice $sync, CashLedger $cash): RedirectResponse
    {
        Gate::authorize('edit', $payment);
        $invoice = $payment->invoice()->firstOrFail();
        $fromProvider = $payment->provider !== null;

        $request->replace(MoneyInput::cleanPaths($request->input(), ['amount']));
        $data = $request->validate([
            'amount' => ['nullable', 'numeric', DocumentRequest::moneyRule($payment->currency)],
            'method' => ['nullable', Rule::in(array_map(fn (PaymentMethod $m) => $m->value, PaymentMethod::cases()))],
            'received_on' => ['nullable', 'date_format:Y-m-d'],
            'reference' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:1000'],
            'cash_holder_id' => ['nullable', 'integer'],
        ], [], [
            'amount' => __('payments.fields.amount'),
            'method' => __('payments.fields.method'),
            'received_on' => __('payments.fields.received_on'),
        ]);

        DB::transaction(function () use ($request, $data, $payment, $invoice, $fromProvider, $sync, $cash) {
            $user = $request->user();
            $wasCash = $payment->method === PaymentMethod::Cash;
            $holder = $wasCash ? CashLedger::current($payment)?->user : null;
            $before = $payment->amount;

            if ($wasCash && ! Gate::allows('managePayouts')) {
                // One after another with payouts and "Cash handed over".
                CashLedger::lock($user);
            }
            $canEditCash = ! $wasCash || Gate::allows('editCash', $payment);

            if (! $fromProvider) {
                if ($request->has('amount') && filled($data['amount'] ?? null)) {
                    $payment->amount = Currencies::toMinor($data['amount'], $payment->currency);
                }
                if ($request->has('method')) {
                    $payment->method = PaymentMethod::tryFrom((string) ($data['method'] ?? '')) ?? PaymentMethod::Other;
                }
                if ($request->has('reference')) {
                    $payment->reference = filled($data['reference'] ?? null) ? trim($data['reference']) : null;
                }
            }
            if ($request->has('note')) {
                $payment->note = filled($data['note'] ?? null) ? trim($data['note']) : null;
            }
            if (filled($data['received_on'] ?? null)) {
                $timezone = currentCompany()->timezone;
                $time = $payment->received_at->copy()->setTimezone($timezone)->format('H:i:s');
                $payment->received_at = CarbonImmutable::parse($data['received_on'].' '.$time, $timezone)->utc();
            }

            $isCash = $payment->method === PaymentMethod::Cash;
            $picked = $isCash && ! $payment->isRefund() ? ($data['cash_holder_id'] ?? null) : null;
            $newHolder = filled($picked) && (int) $picked !== $holder?->id;

            if (! $canEditCash && ($newHolder || $payment->isDirty(['amount', 'method', 'received_at']))) {
                throw ValidationException::withMessages(['amount' => __('cash.locked')]);
            }
            if ($isCash && ! $payment->isRefund() && $payment->isDirty('amount')) {
                if ($payment->amount <= 0) {
                    throw ValidationException::withMessages(['amount' => __('payments.errors.amount_required')]);
                }
                if ($payment->amount - $before > max(0, $invoice->balance)) {
                    throw ValidationException::withMessages(['amount' => __('payments.errors.more_than_balance')]);
                }
            }
            if (! $payment->isDirty() && ! $newHolder) {
                return;
            }
            $moneyChanged = $payment->isDirty(['amount', 'method', 'received_at']);
            $payment->save();

            // Cash on hand follows the corrected payment. Cash recorded before without a holder stays so until one is picked.
            if (($wasCash || $isCash) && ($moneyChanged || $newHolder)) {
                $cash->follow($payment, match (true) {
                    ! $isCash => null,
                    $newHolder || ! $wasCash => CashHolders::resolve($invoice->job, $user, $picked, $holder),
                    default => $holder,
                }, $user);
            }

            $sync->handle($invoice->refresh(), $request->user());
        });

        SavedToast::flash(route('invoices.show', $invoice), __('payments.updated'));

        return back();
    }
}
