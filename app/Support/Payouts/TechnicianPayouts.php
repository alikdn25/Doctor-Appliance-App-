<?php

namespace App\Support\Payouts;

use App\Enums\InvoiceStatus;
use App\Models\BusinessExpense;
use App\Models\Invoice;
use App\Models\ServiceJob;
use App\Models\TechnicianPayout;
use App\Models\TechnicianPayoutShare;
use App\Models\User;
use App\Support\Billing\JobProfit;
use App\Support\Billing\Money;
use App\Support\Locale\Currencies;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The technician's share and payouts (December 3 task, section 2). Payments all go to the company; the Owner types
 * a share per paid job (a percent of the job's profit or an amount), and pays it out with the expenses the technician
 * paid themselves.
 *
 * Profit of a job = paid invoices without taxes − the job's costs (My expenses, parts, materials).
 * Only fully paid jobs count; a job without a share typed is highlighted and stays out of the total.
 */
class TechnicianPayouts
{
    /**
     * Monday–Sunday of the week of $day (company time), as Y-m-d strings.
     *
     * @return array{0: string, 1: string}
     */
    public static function currentWeek(?CarbonImmutable $day = null): array
    {
        $day ??= CarbonImmutable::now(currentCompany()->timezone);

        return [$day->startOfWeek(CarbonImmutable::MONDAY)->toDateString(), $day->endOfWeek(CarbonImmutable::SUNDAY)->toDateString()];
    }

    /**
     * The technician's fully paid jobs (paid date in the period, when given), with when each was paid.
     *
     * @return Collection<int, array{job: ServiceJob, paid_at: CarbonImmutable}>
     */
    public static function paidJobs(User $technician, ?string $from = null, ?string $to = null): Collection
    {
        $timezone = currentCompany()->timezone;
        $jobs = ServiceJob::query()->assignedTo($technician)
            ->whereHas('invoices', fn ($q) => $q->where('status', '!=', InvoiceStatus::Void->value))
            ->with(['customer', 'invoices' => fn ($q) => $q->where('status', '!=', InvoiceStatus::Void->value)])
            ->get();

        return $jobs->map(function (ServiceJob $job) {
            $invoices = $job->invoices;
            $paid = $invoices->isNotEmpty() && $invoices->sum('total') > 0
                && $invoices->every(fn (Invoice $i) => $i->status === InvoiceStatus::Paid || ($i->balance <= 0 && $i->amount_paid > 0));
            $paidAt = $invoices->max('paid_at');

            return $paid && $paidAt !== null ? ['job' => $job, 'paid_at' => CarbonImmutable::parse($paidAt)] : null;
        })->filter()
            ->filter(function (array $row) use ($from, $to, $timezone) {
                $day = $row['paid_at']->setTimezone($timezone)->toDateString();

                return ($from === null || $day >= $from) && ($to === null || $day <= $to);
            })
            ->sortBy(fn (array $row) => $row['paid_at'])->values();
    }

    /**
     * What the technician paid themselves for the job ("Paid by technician" in My expenses).
     */
    public static function reimbursement(ServiceJob $job, User $technician): int
    {
        return (int) BusinessExpense::query()->where('service_job_id', $job->id)->where('created_by', $technician->id)
            ->where('paid_by_technician', true)->where('currency', currentCompany()->currency)->get()
            ->sum(fn (BusinessExpense $e) => $e->total());
    }

    /**
     * The share in minor units: a percent of the profit (never below zero) or the amount typed.
     */
    public static function shareAmount(?TechnicianPayoutShare $share, int $profit): ?int
    {
        if ($share === null) {
            return null;
        }

        return $share->share_type === TechnicianPayoutShare::PERCENT
            ? max(0, (int) round($profit * (float) $share->share_value / 100))
            : Currencies::toMinor((string) $share->share_value, currentCompany()->currency);
    }

    /**
     * Rows of the Payouts tab: paid jobs of the period not paid out yet.
     *
     * @return array{rows: list<array<string, mixed>>, total: int, total_formatted: string, missing: int}
     */
    public static function pending(User $technician, ?string $from, ?string $to): array
    {
        $company = currentCompany();
        $paidOut = TechnicianPayoutShare::query()->where('user_id', $technician->id)->whereNotNull('technician_payout_id')->pluck('service_job_id')->all();
        $shares = TechnicianPayoutShare::query()->where('user_id', $technician->id)->whereNull('technician_payout_id')->get()->keyBy('service_job_id');

        $rows = self::paidJobs($technician, $from, $to)
            ->reject(fn (array $row) => in_array($row['job']->id, $paidOut, true))
            ->map(fn (array $row) => self::row($row['job'], $row['paid_at'], $technician, $shares->get($row['job']->id)))
            ->values()->all();

        $total = (int) collect($rows)->where('has_share', true)->sum(fn (array $row) => $row['share_amount'] + $row['reimbursement']);

        return [
            'rows' => $rows,
            'total' => $total,
            'total_formatted' => Money::format($total, $company->currency, $company->locale),
            'missing' => collect($rows)->where('has_share', false)->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function row(ServiceJob $job, CarbonImmutable $paidAt, User $technician, ?TechnicianPayoutShare $share): array
    {
        $company = currentCompany();
        $money = JobProfit::for($job, true);
        $revenue = (int) $money['revenue'];
        $expenses = (int) ($money['cost'] ?? 0);
        $profit = $revenue - $expenses;
        $shareAmount = self::shareAmount($share, $profit);
        $reimbursement = self::reimbursement($job, $technician);
        $format = fn (int $minor) => Money::format($minor, $company->currency, $company->locale);

        return [
            'job_id' => $job->id,
            'number' => $job->number,
            'url' => route('jobs.show', $job),
            'paid_on' => $paidAt->setTimezone($company->timezone)->toDateString(),
            'customer' => $job->customer?->display_name,
            'revenue' => $revenue,
            'revenue_formatted' => $format($revenue),
            'expenses' => $expenses,
            'expenses_formatted' => $format($expenses),
            'profit' => $profit,
            'profit_formatted' => $format($profit),
            'has_share' => $share !== null,
            'share_type' => $share?->share_type,
            'share_value' => $share === null ? null : rtrim(rtrim((string) $share->share_value, '0'), '.'),
            'share_amount' => (int) $shareAmount,
            'share_amount_formatted' => $shareAmount === null ? null : $format($shareAmount),
            'reimbursement' => $reimbursement,
            'reimbursement_formatted' => $format($reimbursement),
        ];
    }

    /**
     * Sets (or clears, with a null value) the share of a job not paid out yet.
     */
    public static function setShare(User $technician, ServiceJob $job, ?string $type, ?string $value): void
    {
        $existing = TechnicianPayoutShare::query()->where('user_id', $technician->id)->where('service_job_id', $job->id)->first();

        if ($existing?->technician_payout_id !== null) {
            throw ValidationException::withMessages(['share_value' => __('payouts.errors.paid_out')]);
        }

        if ($value === null || trim($value) === '') {
            $existing?->delete();

            return;
        }

        $share = $existing ?? new TechnicianPayoutShare(['service_job_id' => $job->id, 'user_id' => $technician->id]);
        $share->fill(['share_type' => $type, 'share_value' => $value])->save();
    }

    /**
     * "Paid out": the jobs with a share go to History; the amounts are frozen.
     *
     * @param  list<int>  $jobIds
     */
    public static function payOut(User $technician, User $owner, array $jobIds, string $paidOn, ?int $amount, string $method, ?string $from, ?string $to): TechnicianPayout
    {
        return DB::transaction(function () use ($technician, $owner, $jobIds, $paidOn, $amount, $method, $from, $to) {
            $company = currentCompany();
            $paid = self::paidJobs($technician)->keyBy(fn (array $row) => $row['job']->id);
            $shares = TechnicianPayoutShare::query()->where('user_id', $technician->id)->whereNull('technician_payout_id')
                ->whereIn('service_job_id', $jobIds)->lockForUpdate()->get()
                // Unpaid jobs never go into a payout.
                ->filter(fn (TechnicianPayoutShare $s) => $paid->has($s->service_job_id));

            if ($shares->isEmpty()) {
                throw ValidationException::withMessages(['amount' => __('payouts.errors.nothing')]);
            }

            $frozen = $shares->map(function (TechnicianPayoutShare $share) use ($paid, $technician) {
                $row = self::row($paid[$share->service_job_id]['job'], $paid[$share->service_job_id]['paid_at'], $technician, $share);

                return [$share, $row];
            });
            $computed = (int) $frozen->sum(fn (array $pair) => $pair[1]['share_amount'] + $pair[1]['reimbursement']);

            $payout = TechnicianPayout::create([
                'user_id' => $technician->id,
                'paid_on' => $paidOn,
                'amount' => $amount ?? $computed,
                'currency' => $company->currency,
                'method' => $method,
                'period_start' => $from,
                'period_end' => $to,
                'created_by' => $owner->id,
            ]);

            foreach ($frozen as [$share, $row]) {
                $share->forceFill([
                    'technician_payout_id' => $payout->id,
                    'revenue' => $row['revenue'],
                    'expenses' => $row['expenses'],
                    'share_amount' => $row['share_amount'],
                    'reimbursement' => $row['reimbursement'],
                ])->save();
            }

            return $payout;
        });
    }

    /**
     * Past payouts with their jobs.
     *
     * @return list<array<string, mixed>>
     */
    public static function history(User $technician): array
    {
        $company = currentCompany();
        $format = fn (int $minor, ?string $currency = null) => Money::format($minor, $currency ?? $company->currency, $company->locale);

        return TechnicianPayout::query()->where('user_id', $technician->id)->with('shares.job')
            ->orderByDesc('paid_on')->orderByDesc('id')->get()
            ->map(fn (TechnicianPayout $p) => [
                'id' => $p->id,
                'paid_on' => $p->paid_on->toDateString(),
                'amount' => $format($p->amount, $p->currency),
                'method' => $p->method,
                'method_label' => __("payouts.methods.{$p->method}"),
                'jobs' => $p->shares->map(fn (TechnicianPayoutShare $s) => [
                    'number' => $s->job?->number,
                    'share' => $format((int) $s->share_amount, $p->currency),
                    'reimbursement' => $format((int) $s->reimbursement, $p->currency),
                ])->values()->all(),
            ])->values()->all();
    }

    /**
     * The technician's own view (My earnings): every paid job with its share and status, and the payouts.
     *
     * @return array<string, mixed>
     */
    public static function earnings(User $technician): array
    {
        $company = currentCompany();
        $shares = TechnicianPayoutShare::query()->where('user_id', $technician->id)->get()->keyBy('service_job_id');
        $format = fn (?int $minor) => $minor === null ? null : Money::format($minor, $company->currency, $company->locale);

        $rows = self::paidJobs($technician)->sortByDesc(fn (array $row) => $row['paid_at'])->values()
            ->map(function (array $row) use ($technician, $shares, $format, $company) {
                $share = $shares->get($row['job']->id);
                $paidOut = $share?->technician_payout_id !== null;
                $live = $paidOut ? null : self::row($row['job'], $row['paid_at'], $technician, $share);

                return [
                    'job_id' => $row['job']->id,
                    'number' => $row['job']->number,
                    'paid_on' => $row['paid_at']->setTimezone($company->timezone)->toDateString(),
                    'customer' => $row['job']->customer?->display_name,
                    'share' => $paidOut ? $format($share->share_amount) : ($share === null ? null : $live['share_amount_formatted']),
                    'reimbursement' => $paidOut ? $format($share->reimbursement) : $live['reimbursement_formatted'],
                    'status' => $paidOut ? 'paid_out' : 'pending',
                ];
            })->all();

        return ['rows' => $rows, 'payouts' => self::history($technician)];
    }
}
