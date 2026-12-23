<?php

namespace App\Support\Payouts;

use App\Enums\JobStatus;
use App\Enums\UserRole;
use App\Models\Membership;
use App\Models\ServiceJob;
use App\Models\TechnicianReviewBonus;
use App\Models\User;
use App\Notifications\Alerts;
use App\Notifications\AppAlert;
use App\Support\Billing\Money;
use App\Support\Locale\Currencies;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Review received" on a closed job (Owner only): who of the job's technicians gets the credit and an optional bonus.
 * A bonus can change or go away until it is paid out. The technician gets a push once per review.
 */
class ReviewBonuses
{
    public static function allowed(ServiceJob $job): bool
    {
        return $job->isFinished() && ! $job->trashed() && $job->status !== JobStatus::Cancelled;
    }

    /**
     * What the "Review received" window needs for each job.
     *
     * @param  list<int>  $jobIds
     * @return array<int, array{received: bool, received_on: string|null, note: string|null, people: list<array{user_id: int, name: string, received: bool, amount: string, locked: bool}>}>
     */
    public static function present(array $jobIds): array
    {
        $company = currentCompany();
        $crews = JobCrew::technicians($company->id, $jobIds);
        $bonuses = TechnicianReviewBonus::query()->whereIn('service_job_id', $jobIds)->with('user')->orderBy('id')->get()->groupBy('service_job_id');
        $result = [];

        foreach ($jobIds as $jobId) {
            /** @var Collection<int, TechnicianReviewBonus> $rows */
            $rows = ($bonuses->get($jobId) ?? collect())->keyBy('user_id');
            $names = collect($crews[$jobId] ?? [])->map(fn (array $person) => $person['name'])
                // Credited before the job was given to somebody else.
                ->union($rows->map(fn (TechnicianReviewBonus $b) => (string) $b->user?->name));

            if ($names->isEmpty()) {
                continue;
            }

            $result[$jobId] = [
                'received' => $rows->isNotEmpty(),
                'received_on' => $rows->first()?->received_on?->toDateString(),
                'note' => $rows->first()?->note,
                'people' => $names->map(fn (string $name, int $id) => [
                    'user_id' => $id,
                    'name' => $name,
                    'received' => $rows->has($id),
                    'amount' => $rows->get($id)?->amount === null ? '' : Money::input($rows->get($id)->amount, $rows->get($id)->currency),
                    'locked' => $rows->get($id)?->technician_payout_id !== null,
                ])->values()->all(),
            ];
        }

        return $result;
    }

    /**
     * Saves who the review is for; people left out lose a bonus that is not paid out yet.
     *
     * @param  array<int, int|null>  $amounts  user id → bonus in minor units, null without one
     */
    public static function save(ServiceJob $job, User $owner, ?string $receivedOn, ?string $note, array $amounts): void
    {
        $company = currentCompany();

        $added = DB::transaction(function () use ($job, $owner, $receivedOn, $note, $amounts, $company) {
            ServiceJob::query()->whereKey($job->id)->lockForUpdate()->first();
            // A payout of one of them runs before or after, never in between.
            Membership::query()->where('role', UserRole::Technician->value)->orderBy('id')->lockForUpdate()->pluck('id');
            $saved = TechnicianReviewBonus::query()->where('service_job_id', $job->id)->lockForUpdate()->get()->keyBy('user_id');
            $crew = JobCrew::technicians($company->id, [$job->id])[$job->id] ?? [];
            $added = [];

            $saved->whereNull('technician_payout_id')->reject(fn (TechnicianReviewBonus $b) => array_key_exists($b->user_id, $amounts))->each->delete();

            foreach ($amounts as $userId => $amount) {
                $bonus = $saved->get($userId);

                if ($bonus?->technician_payout_id !== null || ($bonus === null && ! isset($crew[$userId]))) {
                    continue;
                }

                $new = $bonus === null;
                $bonus ??= (new TechnicianReviewBonus(['service_job_id' => $job->id, 'user_id' => $userId]))->forceFill(['created_by' => $owner->id]);
                $bonus->fill([
                    'received_on' => $receivedOn,
                    'note' => $note,
                    'amount' => $amount !== null && $amount > 0 ? $amount : null,
                    'currency' => $company->currency,
                ])->save();

                if ($new) {
                    $added[] = $bonus;
                }
            }

            return $added;
        });

        foreach ($added as $bonus) {
            self::tell($job, $bonus);
        }
    }

    private static function tell(ServiceJob $job, TechnicianReviewBonus $bonus): void
    {
        $person = User::query()->where('is_active', true)->find($bonus->user_id);

        if ($person === null) {
            return;
        }

        Alerts::send([$person], new AppAlert(
            kind: 'review_received',
            title: $bonus->amount === null ? __('cabinet.push.review') : __('cabinet.push.review_bonus', ['amount' => self::short($bonus->amount, $bonus->currency)]),
            body: collect([$job->displayNumber(), $job->customer?->display_name])->filter()->implode(' · '),
            url: route('cabinet.index'),
            mail: false,
        ));
    }

    /** "$20" for a whole amount, "$20.50" otherwise. */
    private static function short(int $minor, string $currency): string
    {
        $text = Money::format($minor, $currency);

        return $minor % Currencies::factor($currency) === 0 ? (string) preg_replace('/[.,]0+(?=\D*$)/u', '', $text) : $text;
    }
}
