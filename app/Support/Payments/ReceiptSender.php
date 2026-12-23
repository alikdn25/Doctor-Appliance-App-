<?php

namespace App\Support\Payments;

use App\Enums\MessageKind;
use App\Mail\ReceiptMail;
use App\Messaging\MessageContext;
use App\Messaging\MessageTemplates;
use App\Messaging\ReviewRequests;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\ServiceJob;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Billing\Money;
use App\Support\Billing\PublicDocument;
use App\Support\Jobs\JobPresenter;
use App\Support\Messaging\SendTargets;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;

/**
 * "Send receipt" at any time (December 4 task): on any job, invoice or payment with at least one payment, as many
 * times as needed. The receipt covers everything paid, with each payment and refund. The email comes from the
 * customer (the last one a receipt went to, else the primary one); a new one typed in the window is kept on the
 * customer. Every send is in the history: "Receipt sent to {email} · {date time}". Must run in a tenant context.
 */
class ReceiptSender
{
    public const ACTION = 'invoice.receipt_sent';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * The window's setup for an invoice: null when there is nothing paid or the user may not send it.
     *
     * @return array{url: string, email: string, sent: list<array{to: string, at: string|null}>}|null
     */
    public static function forInvoice(Invoice $invoice, ?User $user): ?array
    {
        if ($user === null || ! Gate::forUser($user)->allows('sendReceipt', $invoice)) {
            return null;
        }

        $sent = self::history(collect([$invoice->id]));

        $email = self::defaultEmail($invoice, $sent);

        return [
            'url' => route('invoices.receipt', $invoice),
            'email' => $email,
            'sent' => $sent,
            'targets' => SendTargets::for($invoice->customer()->first(), $email ?: null, $invoice->job),
        ];
    }

    /**
     * The window's setup for a job: its invoices with payments, sent together.
     *
     * @return array{url: string, email: string, sent: list<array{to: string, at: string|null}>}|null
     */
    public static function forJob(ServiceJob $job, ?User $user): ?array
    {
        $invoices = $user === null ? collect() : self::jobInvoices($job, $user);

        if ($invoices->isEmpty()) {
            return null;
        }

        $sent = self::history($invoices->pluck('id'));

        $email = self::defaultEmail($invoices->first(), $sent);

        return [
            'url' => route('jobs.receipt', $job),
            'email' => $email,
            'sent' => $sent,
            'targets' => SendTargets::for($invoices->first()->customer()->first(), $email ?: null, $job),
        ];
    }

    /**
     * The job's invoices with at least one payment that the user may send a receipt for.
     *
     * @return Collection<int, Invoice>
     */
    public static function jobInvoices(ServiceJob $job, User $user): Collection
    {
        return Invoice::query()
            ->where('service_job_id', $job->id)
            ->whereHas('payments', fn ($q) => $q->whereNull('voided_at'))
            ->orderBy('id')
            ->get()
            ->filter(fn (Invoice $invoice) => Gate::forUser($user)->allows('sendReceipt', $invoice))
            ->values();
    }

    /**
     * Receipts already sent for these invoices, newest first.
     *
     * @param  Collection<int, int>  $invoiceIds
     * @return list<array{to: string, at: string|null}>
     */
    public static function history(Collection $invoiceIds): array
    {
        if ($invoiceIds->isEmpty()) {
            return [];
        }

        return AuditLog::query()
            ->where('company_id', currentCompany()->id)
            ->where('action', self::ACTION)
            ->where('auditable_type', (new Invoice)->getMorphClass())
            ->whereIn('auditable_id', $invoiceIds->all())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get(['changes', 'created_at'])
            ->map(fn (AuditLog $log) => [
                'to' => (string) ($log->changes['to'] ?? ''),
                'at' => JobPresenter::iso($log->created_at),
            ])
            ->filter(fn (array $row) => $row['to'] !== '')
            ->values()
            ->all();
    }

    /**
     * Queues the receipt and writes it into the history. The email is kept on the customer.
     */
    public function send(Invoice $invoice, string $email, User $user): void
    {
        $email = mb_strtolower(trim($email));
        $invoice->loadMissing('customer');

        if ($invoice->customer !== null) {
            ReviewRequests::keepEmail($invoice->customer, $email);
        }

        PublicDocument::token($invoice);
        $mail = new ReceiptMail($invoice);
        Mail::to($email)->queue($mail);
        $this->record($invoice, $email, self::thread($invoice, $mail));
    }

    /**
     * "Receipt sent to {to}" in the history (an email, or "SMS +16045551234"). An email keeps its Message-ID and
     * subject: a review request later goes as a reply to it (December 8 task).
     *
     * @param  array{message_id: string, subject: string}|array{}  $thread
     */
    public function record(Invoice $invoice, string $to, array $thread = []): void
    {
        $this->audit->record(self::ACTION, $invoice, ['number' => $invoice->number, 'to' => $to, ...$thread]);
    }

    /**
     * @return array{message_id: string, subject: string}
     */
    public static function thread(Invoice $invoice, ReceiptMail $mail): array
    {
        $invoice->loadMissing('brand');

        return [
            'message_id' => $mail->threadId,
            'subject' => ReceiptMail::subjectFor($invoice, $invoice->brand?->name ?? currentCompany()->name),
        ];
    }

    /**
     * The receipt SMS: what was paid in all, the link to the online page and the review line.
     *
     * @param  Collection<int, Invoice>  $invoices
     */
    public static function smsText(Collection $invoices): string
    {
        $company = currentCompany();
        $first = $invoices->first()->loadMissing(['customer', 'job']);
        $paid = $invoices->sum(fn (Invoice $invoice) => max(0, (int) $invoice->amount_paid));

        return MessageTemplates::render($company, MessageKind::Receipt, [
            ...MessageContext::for($first->customer, $first->job),
            'number' => $invoices->pluck('number')->implode(', '),
            'amount' => Money::format((int) $paid, $first->currency, $company->locale),
            'link' => PublicDocument::url($first),
            'review_link' => SendTargets::reviewLink($first->job),
        ]);
    }

    /**
     * The last address a receipt went to, while the customer still has it; else the customer's primary email.
     *
     * @param  list<array{to: string, at: string|null}>  $sent
     */
    private static function defaultEmail(Invoice $invoice, array $sent): string
    {
        $customer = $invoice->customer()->with('primaryEmail')->first();

        if ($customer === null || $customer->is_walk_in) {
            return '';
        }

        $last = $sent[0]['to'] ?? null;

        if ($last !== null && $customer->emails()->whereRaw('LOWER(email) = ?', [$last])->exists()) {
            return $last;
        }

        return (string) $customer->primaryEmail?->email;
    }
}
