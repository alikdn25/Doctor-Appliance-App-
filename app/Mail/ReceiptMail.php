<?php

namespace App\Mail;

use App\Enums\PaymentMethod;
use App\Models\Brand;
use App\Models\Company;
use App\Models\GoogleProfile;
use App\Models\Invoice;
use App\Models\Payment;
use App\Support\Billing\DocumentPdf;
use App\Support\Billing\DocumentPrint;
use App\Support\Billing\Money;
use App\Support\Billing\PublicDocument;
use App\Support\Mail\MailSender;
use App\Support\Mail\MailThread;
use App\Support\Payments\PaymentReceipt;
use App\Support\Reviews\ReviewImage;
use App\Support\Reviews\ReviewText;
use App\Support\Reviews\ReviewTracking;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * Receipt after payment, in the style of a card-terminal receipt (UX-REDESIGN §19): the brand banner, the amount
 * and "Paid", the date and the way it was paid, the lines and totals, the brand's contacts, "View receipt online"
 * and the PDF (attached and as a button). Sent only when someone taps "Send receipt" (queued).
 */
class ReceiptMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public int $invoiceId;

    public int $companyId;

    /**
     * Only ids are queued: tenant-scoped models cannot be restored outside their company.
     */
    /**
     * The receipt's own Message-ID (without < >), kept in the history: a later review request to the same address
     * goes as a reply in this conversation (December 8 task).
     */
    public string $threadId;

    public function __construct(Invoice $invoice, public ?int $reviewProfileId = null, public ?string $reviewText = null)
    {
        $this->invoiceId = $invoice->id;
        $this->companyId = $invoice->company_id;
        $this->threadId = MailThread::newMessageId();
    }

    /** The subject of the receipt of this invoice. */
    public static function subjectFor(Invoice $invoice, string $brandName): string
    {
        return __('documents.receipt.subject', ['brand' => $brandName, 'number' => $invoice->number]);
    }

    public function headers(): Headers
    {
        return new Headers(messageId: $this->threadId);
    }

    public function invoice(): Invoice
    {
        return $this->inCompany(fn () => Invoice::query()->withTrashed()->with(['brand', 'payments'])->findOrFail($this->invoiceId));
    }

    public function envelope(): Envelope
    {
        return $this->inCompany(function () {
            $invoice = $this->invoice();
            $brand = $invoice->brand;
            $brandName = $brand?->name ?? $this->company()->name;

            return new Envelope(
                from: MailSender::from($brand, $this->company()),
                replyTo: MailSender::replyTo($brand, $this->company()),
                subject: self::subjectFor($invoice, $brandName),
            );
        });
    }

    public function content(): Content
    {
        return $this->inCompany(function () {
            $invoice = $this->invoice();
            $company = $this->company();
            $payment = $this->lastPayment($invoice);

            return new Content(view: 'mail.receipt', with: [
                'print' => $invoice->lockedForCustomer() ? DocumentPrint::withoutPartNumbers($invoice) : DocumentPrint::data($invoice),
                'paidAmount' => Money::format($invoice->amount_paid, $invoice->currency, $company->locale),
                'paidOn' => DocumentPrint::date($payment?->received_at ?? $invoice->paid_at ?? now()),
                'method' => $payment ? ($payment->provider && $payment->method === PaymentMethod::Online ? __('payments.online', ['provider' => $payment->provider]) : $payment->method->label()) : null,
                'reference' => $payment?->reference,
                'url' => PublicDocument::url($invoice),
                // Locked and not paid in full: no PDF yet (December 28 task).
                'pdfUrl' => $invoice->lockedForCustomer() ? null : route('documents.public.pdf', PublicDocument::token($invoice)),
                'review' => $this->review($invoice),
                // Everything paid (December 4 task): each payment, refunds taken off.
                'payments' => $this->paymentLines($invoice, $company),
                'refunded' => ($refunded = (int) -$invoice->payments->whereNull('voided_at')->where('amount', '<', 0)->sum('amount')) > 0
                    ? Money::format($refunded, $invoice->currency, $company->locale) : null,
            ]);
        });
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        if ($this->inCompany(fn () => $this->invoice()->lockedForCustomer())) {
            return [];
        }

        return [
            Attachment::fromData(
                fn () => $this->inCompany(fn () => DocumentPdf::render($this->invoice())),
                $this->inCompany(fn () => DocumentPdf::filename($this->invoice())),
            )->withMime('application/pdf'),
        ];
    }

    /**
     * "Request review" ticked on the Paid screen: the review block (picture, stars, link) with the review request
     * text sent from there and the chosen location's link.
     *
     * @return array{url: string, image: string|null, text: string|null}|null
     */
    private function review(Invoice $invoice): ?array
    {
        $profile = $this->reviewProfileId === null ? null : GoogleProfile::query()->find($this->reviewProfileId);
        // Through our address, so a click is seen on the job (no review reminder after it).
        $job = $invoice->job()->first();
        $url = $profile === null ? null : ReviewTracking::link($job, $profile);
        $text = filled($this->reviewText) && $profile !== null ? ReviewTracking::inText($this->reviewText, $job, $profile) : null;

        return filled($url) ? [
            'url' => $url,
            'image' => ReviewImage::url($this->company()),
            'text' => $text !== null ? ReviewText::html($text, Brand::readableColor($invoice->brand?->primary_color)) : null,
        ] : null;
    }

    /**
     * @return list<array{date: string, method: string, amount: string, refund: bool}>
     */
    private function paymentLines(Invoice $invoice, Company $company): array
    {
        return $invoice->payments
            ->whereNull('voided_at')
            ->where('amount', '!=', 0)
            ->sortBy([['received_at', 'asc'], ['id', 'asc']])
            ->map(fn (Payment $payment) => [
                'date' => DocumentPrint::date($payment->received_at),
                'method' => $payment->amount < 0 ? __('documents.receipt.refund') : PaymentReceipt::methodLabel($payment),
                'amount' => Money::format($payment->amount, $payment->currency, $company->locale),
                'refund' => $payment->amount < 0,
            ])
            ->values()
            ->all();
    }

    private function lastPayment(Invoice $invoice): ?Payment
    {
        return $invoice->payments
            ->whereNull('voided_at')
            ->where('amount', '>', 0)
            ->sortByDesc('received_at')
            ->first();
    }

    private function company(): Company
    {
        return Company::query()->findOrFail($this->companyId);
    }

    /**
     * Queued mail runs without a tenant: everything is rendered inside the invoice's company.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function inCompany(callable $callback): mixed
    {
        return app(CurrentCompany::class)->runAs($this->company(), $callback(...));
    }
}
