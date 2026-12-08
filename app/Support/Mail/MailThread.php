<?php

namespace App\Support\Mail;

use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\ServiceJob;
use Illuminate\Support\Str;

/**
 * Email conversations (December 8 task): a receipt gets its own Message-ID, written into the receipt history with its
 * subject; a review request to the same address later goes as a reply in that conversation ("Re: …", In-Reply-To and
 * References), so it lands next to the receipt in the customer's inbox.
 */
class MailThread
{
    /**
     * A new Message-ID (without < >) on the domain mail is sent from.
     */
    public static function newMessageId(): string
    {
        $from = (string) config('mail.from.address');
        $domain = str_contains($from, '@') ? Str::after($from, '@') : (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost');

        return Str::uuid()->toString().'@'.$domain;
    }

    /**
     * The latest receipt emailed to this address for the job's invoices: its Message-ID and subject; null when none.
     *
     * @return array{message_id: string, subject: string}|null
     */
    public static function receipt(ServiceJob $job, string $email): ?array
    {
        $email = mb_strtolower(trim($email));
        $invoiceIds = Invoice::query()->withTrashed()->where('service_job_id', $job->id)->pluck('id');

        if ($invoiceIds->isEmpty()) {
            return null;
        }

        $log = AuditLog::query()
            ->where('company_id', currentCompany()->id)
            ->where('action', 'invoice.receipt_sent')
            ->where('auditable_type', (new Invoice)->getMorphClass())
            ->whereIn('auditable_id', $invoiceIds->all())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get(['changes'])
            ->first(fn (AuditLog $log) => mb_strtolower((string) ($log->changes['to'] ?? '')) === $email
                && filled($log->changes['message_id'] ?? null) && filled($log->changes['subject'] ?? null));

        return $log === null ? null : ['message_id' => (string) $log->changes['message_id'], 'subject' => (string) $log->changes['subject']];
    }
}
