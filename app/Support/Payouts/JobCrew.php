<?php

namespace App\Support\Payouts;

use App\Enums\UserRole;
use Illuminate\Support\Facades\DB;

/**
 * The technicians of a job (its own people, or those of its visits), with their "Share, %". Owners and the office who go
 * on calls have no share and are left out. Works on any company's jobs: the company comes from the job.
 */
class JobCrew
{
    /**
     * @param  list<int>  $jobIds
     * @return array<int, array<int, array{name: string, percent: float|null}>> job id → user id → person
     */
    public static function technicians(int $companyId, array $jobIds): array
    {
        if ($jobIds === []) {
            return [];
        }

        $direct = DB::table('service_job_user as a')->join('service_jobs as j', 'j.id', '=', 'a.service_job_id')
            ->where('a.company_id', $companyId)->select('a.service_job_id', 'a.user_id');
        $visits = DB::table('job_visit_user as a')->join('job_visits as v', 'v.id', '=', 'a.job_visit_id')
            ->join('service_jobs as j', 'j.id', '=', 'v.service_job_id')
            ->where('j.assignment_is_explicit', false)->select('v.service_job_id', 'a.user_id');

        $people = [];
        foreach (DB::query()->fromSub($direct->whereIn('j.id', $jobIds)->union($visits->whereIn('j.id', $jobIds)), 'crew')
            ->join('company_user as m', 'm.user_id', '=', 'crew.user_id')
            ->join('users as u', 'u.id', '=', 'crew.user_id')
            ->where('m.company_id', $companyId)->where('m.role', UserRole::Technician->value)
            ->orderBy('u.name')->get(['crew.service_job_id', 'crew.user_id', 'u.name', 'm.payout_share_percent']) as $row) {
            $people[(int) $row->service_job_id][(int) $row->user_id] = [
                'name' => (string) $row->name,
                'percent' => $row->payout_share_percent === null ? null : (float) $row->payout_share_percent,
            ];
        }

        return $people;
    }
}
