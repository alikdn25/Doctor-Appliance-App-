<?php

namespace App\Support\Payouts;

use App\Enums\InvoiceStatus;
use App\Enums\JobOutcome;
use App\Enums\JobStatus;
use App\Enums\VisitStatus;
use App\Models\Invoice;
use App\Models\JobVisit;
use App\Models\ServiceJob;
use Carbon\CarbonImmutable;

/**
 * "Need to close": what a job still misses before its money can come, one thing at a time — not closed though its day
 * has passed, finished without an invoice, an invoice without an amount, an invoice not sent.
 */
class NeedToClose
{
    public const CLOSE_JOB = 'close_job';

    public const CREATE_INVOICE = 'create_invoice';

    public const ADD_AMOUNT = 'add_amount';

    public const SEND_INVOICE = 'send_invoice';

    /** Jobs that are open for a reason: they wait for a part, the customer or a decision. */
    private const WAITING = [JobStatus::NeedToOrderParts, JobStatus::WaitingForParts, JobStatus::PartsReady,
        JobStatus::WaitingForCustomer, JobStatus::OnHold];

    /**
     * Expects visits and the invoices that are not void loaded.
     *
     * @return array{reason: string, url: string}|null
     */
    public static function for(ServiceJob $job, CarbonImmutable $today): ?array
    {
        if ($job->trashed() || in_array($job->status, [JobStatus::Cancelled, JobStatus::Draft], true)) {
            return null;
        }

        if (! $job->isFinished() && ! in_array($job->status, self::WAITING, true) && self::dayPassed($job, $today)) {
            return ['reason' => self::CLOSE_JOB, 'url' => route('jobs.show', ['job' => $job, 'close' => 1])];
        }

        $invoices = $job->invoices->reject(fn (Invoice $i) => $i->isVoid());

        // Emailed, texted, opened by its link or already partly paid: the customer has it.
        $unsent = $invoices->first(fn (Invoice $i) => $i->total > 0 && $i->balance > 0 && $i->amount_paid <= 0
            && $i->status !== InvoiceStatus::Refunded && $i->sent_at === null && $i->first_opened_at === null);
        if ($unsent !== null) {
            return ['reason' => self::SEND_INVOICE, 'url' => route('invoices.show', ['invoice' => $unsent, 'send' => 1])];
        }

        if (! $job->isFinished() || ($job->outcome !== null && $job->outcome !== JobOutcome::Repaired) || $invoices->contains(fn (Invoice $i) => $i->total > 0)) {
            return null;
        }

        $empty = $invoices->first();

        return $empty !== null
            ? ['reason' => self::ADD_AMOUNT, 'url' => route('invoices.edit', $empty)]
            : ['reason' => self::CREATE_INVOICE, 'url' => route('invoices.create', $job)];
    }

    /** Every day the job was booked for is over (company time). */
    private static function dayPassed(ServiceJob $job, CarbonImmutable $today): bool
    {
        $days = $job->visits->reject(fn (JobVisit $v) => $v->status === VisitStatus::Cancelled)
            ->map(fn (JobVisit $v) => $v->scheduled_start->setTimezone($today->timezone)->toDateString());
        $last = $days->max() ?? $job->planned_date?->toDateString();

        return $last !== null && $last < $today->toDateString();
    }
}
