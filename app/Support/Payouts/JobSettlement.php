<?php

namespace App\Support\Payouts;

use App\Models\ServiceJob;
use App\Models\TechnicianPayoutShare;
use App\Models\User;
use App\Support\Billing\JobProfit;
use Illuminate\Database\Eloquent\Model;

/**
 * The money of one job for the Owner (December 28 task): the invoice without taxes, less the parts, the profit, and for
 * each technician the percent, the share and what is paid back for parts. The amounts are counted by JobProfit,
 * TechnicianLedger and JobPurchases, like everywhere else. Must run in a tenant context.
 */
class JobSettlement
{
    /**
     * @return array<string, mixed>|null Null when no technician has anything to do with the job
     */
    public static function present(ServiceJob $job): ?array
    {
        $crew = JobCrew::technicians((int) $job->company_id, [$job->id])[$job->id] ?? [];
        $shares = TechnicianPayoutShare::query()->where('service_job_id', $job->id)->get()->keyBy('user_id');
        $parts = JobPurchases::on($job, auth()->user())->filter(fn (Model $p) => $p->paid_by_user_id !== null)->groupBy('paid_by_user_id');
        $ids = collect(array_keys($crew))->merge($shares->whereNotNull('technician_payout_id')->keys())->merge($parts->keys())->unique();

        if ($ids->isEmpty()) {
            return null;
        }

        $money = JobProfit::many([$job->id])[$job->id];
        $profit = $money['revenue'] - $money['cost'];
        $names = User::withTrashed()->whereIn('id', $ids)->pluck('name', 'id');

        return [
            'revenue' => TechnicianCabinet::money($money['revenue']),
            'costs' => TechnicianCabinet::money($money['cost']),
            'profit' => TechnicianCabinet::money($profit),
            'people' => $ids->map(function (int $id) use ($crew, $shares, $parts, $names, $profit) {
                $share = $shares->get($id);
                $paid = $share?->technician_payout_id !== null;
                $percent = $crew[$id]['percent'] ?? null;
                $type = $share?->share_type ?? ($percent !== null ? TechnicianPayoutShare::PERCENT : null);
                $value = $share !== null ? (float) $share->share_value : $percent;
                $amount = $paid ? (int) $share->share_amount : (isset($crew[$id]) ? TechnicianLedger::shareAmount($type, $value, $profit) : null);
                $back = (int) ($parts->get($id) ?? collect())->sum(fn (Model $p) => $p->reimbursed_amount ?? $p->totalPaid());

                return [
                    'name' => $names[$id] ?? '—',
                    'percent' => $type === TechnicianPayoutShare::PERCENT ? TechnicianCabinet::number((float) $value) : null,
                    'share' => $amount === null ? null : TechnicianCabinet::money($amount),
                    'parts' => $back === 0 ? null : TechnicianCabinet::money($back),
                    'paid_out' => $paid,
                ];
            })->sortBy('name')->values()->all(),
        ];
    }
}
