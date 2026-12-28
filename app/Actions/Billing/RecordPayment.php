<?php

namespace App\Actions\Billing;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Jobs\RetirePaymentLinks;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Support\Jobs\PaidJobCloser;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records a payment towards an invoice: by hand (cash, check, bank transfer, own terminal, other)
 * or from a payment provider (webhook). A provider payment can also be the deposit of an estimate the customer
 * approved online: it stays on the estimate until the estimate becomes an invoice. Must run in a tenant context.
 */
class RecordPayment
{
    public function __construct(private readonly SyncInvoice $syncInvoice) {}

    /**
     * A payment entered by a person. Partial payments are fine; more than the balance is not.
     */
    public function manual(
        Invoice $invoice,
        int $amount,
        PaymentMethod $method,
        ?string $reference,
        ?string $note,
        CarbonInterface $receivedAt,
        User $user,
    ): Payment {
        // Cash is refused when the company does not take cash.
        // "Other" is what a payment marked without a method is saved as.
        if ($method !== PaymentMethod::Other && ! in_array($method, PaymentMethod::manual(currentCompany()), true)) {
            throw ValidationException::withMessages(['method' => __('payments.errors.invalid_method')]);
        }

        return DB::transaction(function () use ($invoice, $amount, $method, $reference, $note, $receivedAt, $user) {
            $invoice = $this->lock($invoice);

            if ($amount > $invoice->balance) {
                throw ValidationException::withMessages(['amount' => __('payments.errors.more_than_balance')]);
            }

            return $this->create($invoice, [
                'amount' => $amount,
                'method' => $method,
                'reference' => $reference,
                'note' => $note,
                'received_at' => $receivedAt,
            ], $user);
        });
    }

    /**
     * A payment reported by a payment provider. Idempotent on the provider's payment ID,
     * so a repeated webhook does not record it twice.
     */
    public function fromProvider(
        Estimate|Invoice $document,
        string $provider,
        string $providerPaymentId,
        int $amount,
        CarbonInterface $receivedAt,
        ?string $reference = null,
        ?string $currency = null,
        int $tip = 0,
        PaymentMethod $method = PaymentMethod::Online,
        ?User $user = null,
    ): Payment {
        return DB::transaction(function () use ($document, $provider, $providerPaymentId, $amount, $receivedAt, $reference, $currency, $tip, $method, $user) {
            $estimate = null;

            if ($document instanceof Estimate) {
                $estimate = Estimate::query()->withTrashed()->lockForUpdate()->findOrFail($document->id);
                // Already invoiced: the deposit goes straight onto that invoice.
                $invoiceId = $estimate->invoice()->where('status', '!=', InvoiceStatus::Void->value)->value('id');
                $invoice = $invoiceId !== null ? $this->lock(Invoice::query()->findOrFail($invoiceId)) : null;
            } else {
                $invoice = $this->lock($document);
            }

            $expected = $invoice?->currency ?? $estimate?->currency;

            if ($currency !== null && strtoupper($currency) !== $expected) {
                throw ValidationException::withMessages(['amount' => __('payments.errors.currency_mismatch', [
                    'currency' => strtoupper($currency), 'expected' => $expected,
                ])]);
            }

            $existing = Payment::query()
                ->where('provider', $provider)
                ->where('provider_payment_id', $providerPaymentId)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $attributes = [
                'amount' => $amount,
                // A tip is the customer's extra to the company: kept on the payment, not applied to the invoice.
                'tip_amount' => max(0, $tip),
                'method' => $method,
                'reference' => $reference,
                'received_at' => $receivedAt,
                'provider' => $provider,
                'provider_payment_id' => $providerPaymentId,
            ];

            if ($invoice === null) {
                return $this->createDeposit($estimate, $attributes);
            }

            $payment = $this->create($invoice, $attributes, $user, $estimate?->id);

            // Paid online by the customer: the job is over, even with a visit still open (owner's task of November 26).
            if ($method === PaymentMethod::Online) {
                app(PaidJobCloser::class)->afterOnlinePayment($payment);
            }

            return $payment;
        });
    }

    /**
     * A refund reported by the provider for one of its payments. Stored as a payment row with a negative amount,
     * so the invoice's paid amount, balance and status follow. Idempotent on the provider's refund ID.
     * The refund is applied to the invoice up to what is left of the payment; anything beyond it refunds the tip.
     */
    public function refundFromProvider(Payment $original, string $providerRefundId, int $amount, CarbonInterface $refundedAt): Payment
    {
        return DB::transaction(function () use ($original, $providerRefundId, $amount, $refundedAt) {
            // A deposit not invoiced yet is refunded on its estimate.
            $invoice = $original->invoice_id !== null ? Invoice::query()->lockForUpdate()->findOrFail($original->invoice_id) : null;

            $existing = Payment::query()
                ->where('provider', $original->provider)
                ->where('provider_payment_id', $providerRefundId)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $earlier = Payment::query()->valid()->where('refunded_payment_id', $original->id)->get();
            $left = $original->amount + (int) $earlier->sum('amount');
            $tipLeft = $original->tip_amount + (int) $earlier->sum('tip_amount');
            $applied = min(max(0, $amount), max(0, $left));
            $tip = min(max(0, $amount - $applied), max(0, $tipLeft));

            $refund = new Payment([
                'amount' => -$applied,
                'tip_amount' => -$tip,
                'method' => PaymentMethod::Online,
                'reference' => __('payments.refund_of', ['reference' => $original->reference ?? $original->provider_payment_id]),
                'received_at' => $refundedAt,
                'provider' => $original->provider,
                'provider_payment_id' => $providerRefundId,
            ]);
            $refund->invoice_id = $invoice?->id;
            $refund->estimate_id = $original->estimate_id;
            $refund->currency = $original->currency;
            $refund->refunded_payment_id = $original->id;
            // Where the money went back: the same card (shown on the refund and its receipt).
            $refund->card_brand = $original->card_brand;
            $refund->card_last4 = $original->card_last4;
            $refund->save();

            if ($invoice !== null) {
                $this->syncInvoice->handle($invoice, null);
            }

            return $refund;
        });
    }

    private function lock(Invoice $invoice): Invoice
    {
        $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

        if ($invoice->isVoid()) {
            throw ValidationException::withMessages(['amount' => __('invoices.errors.void')]);
        }

        return $invoice;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function create(Invoice $invoice, array $attributes, ?User $user, ?int $estimateId = null): Payment
    {
        if ($attributes['amount'] <= 0) {
            throw ValidationException::withMessages(['amount' => __('payments.errors.amount_required')]);
        }

        $payment = new Payment($attributes);
        $payment->invoice_id = $invoice->id;
        $payment->estimate_id = $estimateId;
        $payment->currency = $invoice->currency;
        $payment->user_id = $user?->id;
        $payment->save();

        $this->syncInvoice->handle($invoice, $user);

        // Paid here: an online link for the old balance is over; the next one is for what is left.
        if ($payment->method !== PaymentMethod::Online) {
            RetirePaymentLinks::for($invoice);
        }

        return $payment;
    }

    /**
     * A deposit on an estimate that has no invoice yet.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function createDeposit(Estimate $estimate, array $attributes): Payment
    {
        if ($attributes['amount'] <= 0) {
            throw ValidationException::withMessages(['amount' => __('payments.errors.amount_required')]);
        }

        $payment = new Payment($attributes);
        $payment->estimate_id = $estimate->id;
        $payment->currency = $estimate->currency;
        $payment->save();

        return $payment;
    }
}
