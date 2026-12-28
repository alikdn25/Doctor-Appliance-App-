<?php

namespace App\Support\Payouts;

use App\Enums\UserRole;
use App\Models\Membership;
use App\Models\ServiceJob;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Who paid" for a part or another cost of a job (December 28 task): the company (null) or one technician, who gets the
 * full amount back on top of the share. The office picks anybody, a technician themselves or the company; without an
 * answer it is the company for the office and the technician for their own entries.
 *
 * Must run in a tenant context, except record().
 */
class PartBuyers
{
    public static function default(?User $user): ?int
    {
        return $user !== null && $user->hasRole(UserRole::Technician) ? $user->id : null;
    }

    /**
     * The buyer sent with a line: a user id, or "company" / null for the company.
     */
    public static function resolve(User $user, mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === 'company') {
            return null;
        }

        $id = (int) $value;
        $allowed = $user->hasRole(UserRole::Owner, UserRole::Admin)
            ? Membership::query()->where('role', UserRole::Technician->value)->where('user_id', $id)->exists()
            : $user->id === $id && $user->hasRole(UserRole::Technician);

        return $allowed ? $id : throw ValidationException::withMessages(['paid_by' => __('expenses.buyer.invalid')]);
    }

    /**
     * What the "Who paid" field offers: the job's technicians first, then the others. Nothing to choose = no field.
     *
     * @param  list<int>  $keep  Buyers already saved (somebody who left the team since)
     * @return array{default: int|null, people: list<array{id: int, name: string, on_job: bool}>}
     */
    public static function options(User $user, ?ServiceJob $job = null, array $keep = []): array
    {
        if (! $user->hasRole(UserRole::Owner, UserRole::Admin)) {
            $people = $user->hasRole(UserRole::Technician) ? [['id' => $user->id, 'name' => $user->name, 'on_job' => true]] : [];

            return ['default' => self::default($user), 'people' => $people];
        }

        $crew = $job === null ? [] : JobCrew::technicians((int) $job->company_id, [$job->id])[$job->id] ?? [];
        $people = Membership::query()->where('role', UserRole::Technician->value)
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('user_id', [...array_keys($crew), ...$keep]))
            ->with('user')->get()->filter(fn (Membership $m) => $m->user !== null)
            ->map(fn (Membership $m) => ['id' => $m->user_id, 'name' => $m->user->name, 'on_job' => isset($crew[$m->user_id])])
            ->sortBy([['on_job', 'desc'], ['name', 'asc']])->values()->all();

        return ['default' => null, 'people' => $people];
    }

    /**
     * Once, from the migration: the buyer of the expenses ticked "Paid by technician" before. Paid back already = the
     * technician of that payout; entered by a technician = that technician; entered by the office = the only technician of
     * the job, otherwise the Owner is asked. Works on every company; nothing else changes.
     */
    public static function record(): void
    {
        DB::statement('update business_expenses e set paid_by_user_id = p.user_id from technician_payouts p
            where p.id = e.technician_payout_id and e.paid_by_user_id is null');

        $office = DB::table('company_user')->whereIn('role', [UserRole::Owner->value, UserRole::Admin->value])
            ->get(['company_id', 'user_id'])->mapWithKeys(fn ($m) => ["{$m->company_id}-{$m->user_id}" => true]);

        DB::table('business_expenses')->where('paid_by_technician', true)->whereNull('paid_by_user_id')->where('buyer_unknown', false)
            ->orderBy('id')->chunkById(500, function ($expenses) use ($office) {
                foreach ($expenses->groupBy('company_id') as $companyId => $own) {
                    $crews = JobCrew::technicians((int) $companyId, $own->pluck('service_job_id')->filter()->unique()->values()->all());

                    foreach ($own as $expense) {
                        $crew = array_keys($crews[$expense->service_job_id] ?? []);
                        $buyer = match (true) {
                            $expense->created_by !== null && ! $office->has("{$companyId}-{$expense->created_by}") => $expense->created_by,
                            count($crew) === 1 => $crew[0],
                            default => null,
                        };
                        // Without a job nothing is ever paid back: it stays the company's.
                        if ($buyer !== null || $expense->service_job_id !== null) {
                            DB::table('business_expenses')->where('id', $expense->id)->update(['paid_by_user_id' => $buyer, 'buyer_unknown' => $buyer === null]);
                        }
                    }
                }
            });
    }
}
