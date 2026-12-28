<?php

namespace App\Support\Payments;

use App\Models\Invoice;
use App\Models\Payment;
use App\Support\Billing\Money;
use App\Support\Jobs\JobPresenter;
use Illuminate\Support\Collection;

/**
 * Total, Paid and Left to pay of an invoice, with its payments (December 29 task): the same numbers on Take payment,
 * Close job, New charge, the Paid screen, the job and the invoice. Must run in a tenant context.
 */
class PaymentState
{
    /**
     * @return array<string, mixed>
     */
    public static function of(Invoice $invoice): array
    {
        $locale = currentCompany()->locale;
        $format = fn (int $amount) => Money::format($amount, $invoice->currency, $locale);
        // Money refunded as settled is not owed again.
        $total = max(0, $invoice->total - $invoice->credited_amount);
        $left = $invoice->isVoid() ? 0 : max(0, $invoice->balance);

        return [
            'invoice_id' => $invoice->id,
            'number' => $invoice->number,
            'currency' => $invoice->currency,
            'total' => $total,
            'paid' => (int) $invoice->amount_paid,
            'left' => $left,
            'total_formatted' => $format($total),
            'paid_formatted' => $format((int) $invoice->amount_paid),
            'left_formatted' => $format($left),
            'left_input' => Money::input($left, $invoice->currency),
            'link_url' => route('invoices.payment-link', $invoice),
            'url' => route('invoices.show', $invoice),
        ];
    }

    /**
     * The payments of the job's invoices: when, how much, how, the card's last 4 digits and who took it. Refunds are
     * rows with a minus.
     *
     * @param  Collection<int, Invoice>  $invoices
     * @return list<array<string, mixed>>
     */
    public static function rows(Collection $invoices): array
    {
        if ($invoices->isEmpty()) {
            return [];
        }

        return Payment::query()->valid()->with('user:id,name')->whereIn('invoice_id', $invoices->pluck('id'))
            ->orderBy('received_at')->orderBy('id')->get()
            ->map(fn (Payment $payment) => self::row($payment))->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public static function row(Payment $payment): array
    {
        return [
            'id' => $payment->id,
            'at' => JobPresenter::iso($payment->received_at),
            'amount' => Money::format($payment->amount, $payment->currency, currentCompany()->locale),
            'method' => PaymentReceipt::methodLabel($payment),
            'card_last4' => $payment->card_last4,
            'by' => $payment->user?->name,
            'is_refund' => $payment->isRefund(),
        ];
    }
}
