<?php

namespace App\Support\Customers;

use App\Enums\InvoiceStatus;
use App\Enums\JobStatus;
use App\Enums\UserRole;
use App\Models\Appliance;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JobReport;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\Billing\Money;
use App\Support\Jobs\JobPresenter;
use Carbon\CarbonImmutable;

/**
 * "Previous jobs" of a customer (December 29 task), in the booking form and on the job page: day, address, appliance,
 * brand, problem and what was done. A technician reads all of them, only to look at: no link to a job that is not theirs
 * and no money at all, neither shown nor sent (amounts typed in the texts are left out too).
 */
class PreviousJobs
{
    public const LIMIT = 30;

    /**
     * Newest first; the jobs at the chosen address go on top in the form (it knows the address picked).
     *
     * @return list<array<string, mixed>>
     */
    public static function of(int $customerId, User $user, ?ServiceJob $before = null): array
    {
        $technician = ! $user->hasRole(UserRole::Owner, UserRole::Admin);
        $money = ! $technician && $user->can('viewAny', Invoice::class);

        $jobs = ServiceJob::query()
            ->where('customer_id', $customerId)
            ->where('status', '!=', JobStatus::Draft)
            ->when(! $technician, fn ($q) => $q->visibleTo($user))
            ->when($before !== null, fn ($q) => $q->where('id', '<', $before->id))
            ->with(['property', 'appliances', 'visits', 'invoices.items'])
            ->orderByDesc('id')->limit(self::LIMIT)->get();
        if ($before !== null) {
            $jobs = $jobs->sortBy(fn (ServiceJob $job) => $job->property_id === $before->property_id ? 0 : 1)->values();
        }
        $reports = JobReport::query()->whereIn('service_job_id', $jobs->pluck('id'))->orderBy('id')->pluck('description', 'service_job_id');
        $own = $technician ? ServiceJob::query()->visibleTo($user)->whereKey($jobs->pluck('id'))->pluck('id')->all() : null;

        return $jobs->map(fn (ServiceJob $job) => [
            'id' => $job->id,
            'number' => $job->number,
            'date' => self::day($job),
            'property_id' => $job->property_id,
            'address' => $job->property?->hasAddress() ? $job->property->fullAddress() : null,
            'appliance' => $job->appliances->map(fn (Appliance $a) => $a->typeName())->unique()->implode(', ') ?: null,
            'brand' => $job->appliances->pluck('manufacturer')->filter()->unique()->implode(', ') ?: $job->appliance_brand,
            'problem' => self::text($job->description, $user),
            'done' => $job->isFinished() ? self::text(self::done($job, $reports[$job->id] ?? null), $user) : null,
            'status_label' => $job->status->label(),
            'url' => $own === null || in_array($job->id, $own, true) ? route('jobs.show', $job) : null,
            ...($money ? ['total' => self::total($job)] : []),
        ])->values()->all();
    }

    /** The day of the work: its last visit, the planned day, or the day it was booked. */
    public static function day(ServiceJob $job): string
    {
        $visit = JobPresenter::currentVisit($job);
        $timezone = currentCompany()->timezone;

        return $visit !== null
            ? CarbonImmutable::instance($visit->scheduled_start)->setTimezone($timezone)->toDateString()
            : ($job->planned_date?->toDateString() ?? CarbonImmutable::instance($job->created_at)->setTimezone($timezone)->toDateString());
    }

    /** A free text for this person: a technician gets it without the amounts typed in it. */
    public static function text(?string $text, User $user): ?string
    {
        $text = trim((string) $text);
        if (! $user->hasRole(UserRole::Owner, UserRole::Admin)) {
            $code = preg_quote(currentCompany()->currency, '/');
            $number = '\d(?:[\d.,\x{00A0}]*\d)?';
            $text = trim((string) preg_replace("/\p{Sc}\s*{$number}|{$number}\s*(?:\p{Sc}|{$code}\b|dollars?\b|bucks\b)|\b{$code}\s*{$number}/iu", '…', $text));
        }

        return $text === '' ? null : mb_substr($text, 0, 500);
    }

    /** What was done: the technician's notes, else the job's report, else the lines of its invoice (words only). */
    private static function done(ServiceJob $job, ?string $report): ?string
    {
        $lines = $job->invoices->reject(fn (Invoice $invoice) => $invoice->isVoid())
            ->flatMap(fn (Invoice $invoice) => $invoice->items)->map(fn (InvoiceItem $item) => trim((string) $item->description))
            ->filter()->unique()->implode(', ');

        return collect([$job->tech_notes, $report, $lines, $job->outcome?->label()])
            ->first(fn ($text) => filled($text));
    }

    private static function total(ServiceJob $job): ?string
    {
        $invoices = $job->invoices->filter(fn (Invoice $invoice) => $invoice->status !== InvoiceStatus::Void);
        if ($invoices->isEmpty()) {
            return null;
        }
        $currency = $invoices->first()->currency;

        return Money::format((int) $invoices->where('currency', $currency)->sum('total'), $currency, currentCompany()->locale);
    }
}
