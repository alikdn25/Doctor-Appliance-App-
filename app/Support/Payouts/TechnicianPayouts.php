<?php

namespace App\Support\Payouts;

use App\Actions\Billing\CashLedger;
use App\Enums\JobStatus;
use App\Models\BusinessExpense;
use App\Models\Membership;
use App\Models\ServiceJob;
use App\Models\TechnicianPayout;
use App\Models\TechnicianPayoutShare;
use App\Models\User;
use App\Support\Billing\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changes to the technicians' shares and payouts (December 3 and 24 tasks). Payments all go to the company; the
 * technician gets a percent of each job's profit, set by the Owner for the technician and changed for one job when
 * needed. The amounts are counted by TechnicianLedger.
 */
class TechnicianPayouts
{
    /**
     * The job was closed or opened again: closed, each of its technicians gets a share with their percent of this
     * moment (a share already there stays); opened again, a share that came from the percent goes away.
     */
    public static function syncClosed(ServiceJob $job): void
    {
        if (! $job->isFinished()) {
            TechnicianPayoutShare::withoutCompanyScope()->where('company_id', $job->company_id)->where('service_job_id', $job->id)
                ->where('is_auto', true)->whereNull('technician_payout_id')->delete();

            return;
        }

        if ($job->status === JobStatus::Cancelled) {
            return;
        }

        foreach (JobCrew::technicians((int) $job->company_id, [$job->id])[$job->id] ?? [] as $userId => $person) {
            if ($person['percent'] !== null) {
                self::insertShares((int) $job->company_id, $userId, [$job->id], (string) $person['percent']);
            }
        }
    }

    /**
     * "Share, %" of the technician. Jobs closed before keep the percent they had; jobs without any get the new one.
     */
    public static function setPercent(Membership $membership, ?string $percent): void
    {
        DB::transaction(function () use ($membership, $percent) {
            $membership = Membership::query()->lockForUpdate()->findOrFail($membership->id);
            $first = $membership->payout_share_percent ?? $percent;

            if ($first !== null) {
                self::fillMissing($membership->user, $first);
            }

            $membership->forceFill(['payout_share_percent' => $percent])->save();
        });
    }

    /**
     * "Apply to all unpaid jobs": every job not paid out yet gets the technician's percent, typed shares too.
     */
    public static function applyToUnpaid(Membership $membership): void
    {
        DB::transaction(function () use ($membership) {
            $membership = Membership::query()->lockForUpdate()->findOrFail($membership->id);
            $percent = $membership->payout_share_percent ?? throw ValidationException::withMessages(['percent' => __('cabinet.errors.no_percent')]);

            self::fillMissing($membership->user, $percent);
            TechnicianPayoutShare::query()->where('user_id', $membership->user_id)->whereNull('technician_payout_id')
                ->update(['share_type' => TechnicianPayoutShare::PERCENT, 'share_value' => $percent, 'is_auto' => true]);
        });
    }

    private static function fillMissing(User $technician, string $percent): void
    {
        $jobIds = ServiceJob::query()->finished()->assignedTo($technician)
            ->whereNotIn('id', TechnicianPayoutShare::query()->where('user_id', $technician->id)->select('service_job_id'))
            ->pluck('id')->all();

        self::insertShares(currentCompany()->id, $technician->id, $jobIds, $percent);
    }

    /**
     * @param  list<int>  $jobIds
     */
    private static function insertShares(int $companyId, int $userId, array $jobIds, string $percent): void
    {
        foreach (array_chunk($jobIds, 500) as $chunk) {
            DB::table('technician_payout_shares')->insertOrIgnore(array_map(fn (int $jobId) => [
                'company_id' => $companyId, 'service_job_id' => $jobId, 'user_id' => $userId,
                'share_type' => TechnicianPayoutShare::PERCENT, 'share_value' => $percent, 'is_auto' => true,
                'created_at' => now(), 'updated_at' => now(),
            ], $chunk));
        }
    }

    /**
     * Another percent or amount for one job not paid out yet; cleared, the job goes back to the technician's percent.
     */
    public static function setShare(Membership $membership, ServiceJob $job, string $type, ?string $value): void
    {
        DB::transaction(function () use ($membership, $job, $type, $value) {
            $membership = Membership::query()->lockForUpdate()->findOrFail($membership->id);
            $existing = TechnicianPayoutShare::query()->where('user_id', $membership->user_id)->where('service_job_id', $job->id)->lockForUpdate()->first();

            if ($existing?->technician_payout_id !== null) {
                throw ValidationException::withMessages(['share_value' => __('payouts.errors.paid_out')]);
            }

            if ($value === null || trim($value) === '') {
                $existing?->delete();
                if ($membership->payout_share_percent !== null && $job->isFinished()) {
                    self::insertShares(currentCompany()->id, $membership->user_id, [$job->id], $membership->payout_share_percent);
                }

                return;
            }

            $share = $existing ?? new TechnicianPayoutShare(['service_job_id' => $job->id, 'user_id' => $membership->user_id]);
            $share->fill(['share_type' => $type, 'share_value' => $value, 'is_auto' => false])->save();
        });
    }

    /**
     * Of the shared jobs given, those where the technicians' shares together take more than the whole profit, with the
     * percent they add up to.
     *
     * @param  array<int, int>  $profits  job id → profit
     * @return array<int, float>
     */
    public static function overShared(array $profits): array
    {
        $crews = array_filter(JobCrew::technicians(currentCompany()->id, array_keys($profits)), fn (array $crew) => count($crew) > 1);
        $shares = TechnicianPayoutShare::query()->whereIn('service_job_id', array_keys($crews))->get()->groupBy('service_job_id');
        $over = [];

        foreach ($crews as $jobId => $crew) {
            $own = ($shares->get($jobId) ?? collect())->keyBy('user_id');
            $total = 0.0;
            foreach ($crew as $userId => $person) {
                $share = $own->get($userId);
                $total += match (true) {
                    $share === null => $person['percent'] ?? 0,
                    $share->share_type === TechnicianPayoutShare::PERCENT => (float) $share->share_value,
                    $profits[$jobId] > 0 => TechnicianLedger::shareAmount($share->share_type, (float) $share->share_value, 0) / $profits[$jobId] * 100,
                    default => 0,
                };
            }
            if (round($total, 2) > 100) {
                $over[$jobId] = round($total, 1);
            }
        }

        return $over;
    }

    /**
     * "Paid out": the ticked jobs go to the history with their amounts frozen — the share, the bonus and the money back for
     * parts, whatever of them is ready. The cash the technician has is taken off at once, up to the whole amount
     * ($deduct); the rest of it stays for the next payout. Payouts of one technician run one after another, and the same
     * tap sent twice ($key) is saved once.
     *
     * @param  list<int>  $jobIds
     * @param  int|null  $amount  What was transferred; null = the total minus the cash
     * @param  int|null  $expected  The total the Owner saw; a different one now is refused
     * @param  int|null  $expectedCash  The same for the cash on hand
     */
    public static function payOut(Membership $membership, User $owner, array $jobIds, string $paidOn, ?int $amount, string $method, ?string $from = null, ?string $to = null, ?string $key = null, ?int $expected = null, bool $deduct = true, ?int $expectedCash = null): TechnicianPayout
    {
        return DB::transaction(function () use ($membership, $owner, $jobIds, $paidOn, $amount, $method, $from, $to, $key, $expected, $deduct, $expectedCash) {
            $membership = Membership::query()->lockForUpdate()->findOrFail($membership->id);
            $done = $key === null ? null : TechnicianPayout::query()->where('request_key', $key)->where('user_id', $membership->user_id)->first();

            if ($done !== null) {
                return $done;
            }

            $ledger = new TechnicianLedger($membership, unpaidOnly: true);
            $rows = $ledger->rows()
                ->filter(fn (array $row) => TechnicianCabinet::payable($row) && in_array($row['job']->id, $jobIds, true));
            $total = (int) $rows->sum('due');

            $cash = $deduct ? $ledger->cash()->total() : 0;
            // Below zero: cash taken off before for a payment cancelled since, paid back now.
            $offset = min($cash, $total);

            if ($total === 0 && $offset === 0) {
                throw ValidationException::withMessages(['amount' => __('payouts.errors.nothing')]);
            }
            if (($expected !== null && $expected !== $total) || ($deduct && $expectedCash !== null && $expectedCash !== $cash)) {
                throw ValidationException::withMessages(['amount' => __('cabinet.errors.changed')]);
            }

            $payout = TechnicianPayout::create([
                'user_id' => $membership->user_id,
                'paid_on' => $paidOn,
                'amount' => $amount ??= $total - $offset,
                'currency' => currentCompany()->currency,
                // Nothing to transfer: the technician keeps the cash instead.
                'method' => $amount === 0 && $offset > 0 ? TechnicianPayout::OFFSET : $method,
                'period_start' => $from,
                'period_end' => $to,
                'created_by' => $owner->id,
                'request_key' => $key,
            ]);

            if ($offset !== 0) {
                app(CashLedger::class)->offset($payout, $offset, $owner);
            }

            foreach ($rows as $row) {
                if ($row['share_ready'] && $row['share'] !== null) {
                    $share = $row['share_row'] ?? new TechnicianPayoutShare(['service_job_id' => $row['job']->id, 'user_id' => $membership->user_id,
                        'share_type' => $row['share_type'], 'share_value' => (string) $row['share_value'], 'is_auto' => true]);
                    $share->forceFill([
                        'technician_payout_id' => $payout->id,
                        'revenue' => $row['revenue'],
                        'expenses' => $row['expenses'],
                        'share_amount' => $row['share'],
                        'reimbursement' => $row['reimbursement_due'],
                        'earned_on' => $row['earned_on'],
                    ])->save();
                }
                if ($row['bonus_due'] > 0) {
                    $row['bonus']->forceFill(['technician_payout_id' => $payout->id])->save();
                }
                foreach ($row['due_expenses'] as $expense) {
                    // Bookkeeping of the payout, not a correction of the expense: no change log entry.
                    BusinessExpense::query()->whereKey($expense->id)->toBase()->update(['technician_payout_id' => $payout->id, 'reimbursed_amount' => $expense->total()]);
                }
            }

            return $payout;
        });
    }

    /**
     * Past payouts with their jobs. Safe for the technician: only their own amounts.
     *
     * @return list<array<string, mixed>>
     */
    public static function history(User $technician): array
    {
        $company = currentCompany();

        return TechnicianPayout::query()->where('user_id', $technician->id)
            ->with(['shares.job.customer', 'bonuses.job.customer', 'expenses.job.customer', 'cashOffsets'])
            ->orderByDesc('paid_on')->orderByDesc('id')->get()
            ->map(function (TechnicianPayout $payout) use ($company) {
                $format = fn (int $minor) => $minor === 0 ? null : Money::format($minor, $payout->currency, $company->locale);
                $jobs = [];

                foreach ($payout->shares as $share) {
                    $jobs[$share->service_job_id] = ['job' => $share->job, 'share' => (int) $share->share_amount, 'bonus' => 0, 'reimbursement' => (int) $share->reimbursement];
                }
                foreach ($payout->bonuses as $bonus) {
                    $jobs[$bonus->service_job_id] ??= ['job' => $bonus->job, 'share' => 0, 'bonus' => 0, 'reimbursement' => 0];
                    $jobs[$bonus->service_job_id]['bonus'] = (int) $bonus->amount;
                }
                // With a share in the same payout the money back is already frozen on it.
                foreach ($payout->expenses->whereNotIn('service_job_id', $payout->shares->pluck('service_job_id'))->groupBy('service_job_id') as $jobId => $expenses) {
                    $jobs[$jobId] ??= ['job' => $expenses->first()->job, 'share' => 0, 'bonus' => 0, 'reimbursement' => 0];
                    $jobs[$jobId]['reimbursement'] = (int) $expenses->sum('reimbursed_amount');
                }

                $total = (int) collect($jobs)->sum(fn (array $line) => $line['share'] + $line['bonus'] + $line['reimbursement']);

                return [
                    'id' => $payout->id,
                    'share' => Money::format($total, $payout->currency, $company->locale),
                    // Taken off for cash; null when nothing was.
                    'cash' => $format(-1 * (int) $payout->cashOffsets->sum('amount')),
                    'paid_on' => $payout->paid_on->toDateString(),
                    'amount' => Money::format($payout->amount, $payout->currency, $company->locale),
                    'method' => $payout->method,
                    'method_label' => __("payouts.methods.{$payout->method}"),
                    'jobs' => array_values(array_map(fn (array $line) => [
                        'number' => $line['job']?->number,
                        'customer' => $line['job']?->customer?->display_name,
                        'share' => $format($line['share']),
                        'bonus' => $format($line['bonus']),
                        'reimbursement' => $format($line['reimbursement']),
                    ], $jobs)),
                ];
            })->values()->all();
    }
}
