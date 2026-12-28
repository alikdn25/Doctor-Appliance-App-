<?php

namespace App\Support\Jobs;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\JobCorrectionAlert;
use App\Models\ServiceJob;
use App\Models\User;
use App\Notifications\Alerts;
use App\Notifications\AppAlert;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A technician corrected a job (December 28 task): the Owner gets one notice, "Anton changed job #1107 (Shez): phone,
 * address". What changed is read from the change log of that request; corrections of one job by one person within five
 * minutes go together. The office's own corrections are only in the history.
 */
class JobCorrections
{
    public const MINUTES = 5;

    /** type of the log entry => [changed column => what it is called in the notice]. */
    private const FIELDS = [
        'customer' => ['first_name' => 'name', 'last_name' => 'name', 'company_name' => 'name'],
        'phone' => ['number' => 'phone'],
        'email' => ['email' => 'email'],
        'property' => [
            'line1' => 'address', 'line2' => 'address', 'unit' => 'unit', 'city' => 'address', 'region' => 'address', 'postal_code' => 'address', 'country' => 'address',
            'gate_code' => 'gate_code', 'site_contact_name' => 'tenant', 'site_contact_phone' => 'tenant', 'site_contact_email' => 'tenant', 'access_notes' => 'tenant',
        ],
        'job' => ['property_id' => 'address', 'description' => 'problem', 'notes' => 'notes', 'planned_date' => 'time', 'bill_to_kind' => 'payer', 'bill_to_customer_id' => 'payer', 'customer_role' => 'payer'],
        'visit' => ['scheduled_start' => 'time', 'scheduled_end' => 'time'],
        'appliance' => ['type' => 'appliance', 'name' => 'appliance', 'manufacturer' => 'brand', 'model_number' => 'model', 'serial_number' => 'serial'],
    ];

    /**
     * Runs a correction of the job and notes what a technician changed in it.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    public static function track(ServiceJob $job, User $user, callable $change): mixed
    {
        if (! $user->hasRole(UserRole::Technician)) {
            return $change();
        }

        $last = (int) self::logs($job, $user)->max('id');
        $result = $change();
        self::note($job, $user, self::changed(self::logs($job, $user)->where('id', '>', $last)->orderBy('id')->get()));

        return $result;
    }

    /** Sends the notices whose five minutes are over. */
    public static function send(CurrentCompany $tenancy): int
    {
        $sent = 0;
        $due = JobCorrectionAlert::withoutCompanyScope()->whereNull('sent_at')->where('due_at', '<=', now())->distinct()->pluck('company_id');

        foreach (Company::query()->whereIn('id', $due)->get() as $company) {
            $tenancy->runAs($company, function () use ($company, &$sent) {
                foreach (JobCorrectionAlert::query()->whereNull('sent_at')->where('due_at', '<=', now())->orderBy('id')->pluck('id') as $id) {
                    // Taken before it is sent: two runs at once send it once.
                    if (JobCorrectionAlert::query()->whereKey($id)->whereNull('sent_at')->update(['sent_at' => now()]) === 0) {
                        continue;
                    }
                    $row = JobCorrectionAlert::query()->with(['job.customer', 'user'])->findOrFail($id);
                    if ($row->job === null || $row->user === null) {
                        continue;
                    }
                    Alerts::owners($company, new AppAlert('job_corrected',
                        __('history.corrected.title'),
                        __('history.corrected.body', [
                            'name' => $row->user->name,
                            'number' => $row->job->number,
                            'customer' => $row->job->customer?->display_name ?? '—',
                            'fields' => implode(', ', array_map(fn (string $field) => __("history.corrected.fields.{$field}"), $row->fields)),
                        ]),
                        route('jobs.show', ['job' => $row->job, 'tab' => 'history']),
                        mail: false,
                    ));
                    $sent++;
                }
            });
        }

        return $sent;
    }

    /**
     * @param  iterable<AuditLog>  $logs
     * @return list<string>
     */
    private static function changed(iterable $logs): array
    {
        $fields = [];
        foreach ($logs as $log) {
            [$type, $event] = explode('.', $log->action, 2) + [1 => ''];
            $names = self::FIELDS[$type] ?? null;
            if ($names === null || ($type === 'job' && $event !== 'updated')) {
                continue;
            }
            if (in_array($event, ['deleted', 'force_deleted'], true)) {
                $fields[] = array_values($names)[0];

                continue;
            }
            foreach ($log->changes['new'] ?? [] as $column => $value) {
                $before = $log->changes['old'][$column] ?? null;
                // An empty brand, model or serial filled in on site is the usual field work, not a correction.
                $filledIn = $type === 'appliance' && blank($before);
                if (isset($names[$column]) && (filled($value) || filled($before)) && ! $filledIn) {
                    $fields[] = $names[$column];
                }
            }
        }

        return array_values(array_unique($fields));
    }

    /**
     * @param  list<string>  $fields
     */
    private static function note(ServiceJob $job, User $user, array $fields): void
    {
        if ($fields === []) {
            return;
        }

        DB::transaction(function () use ($job, $user, $fields) {
            JobCorrectionAlert::query()->insertOrIgnore([
                'company_id' => $job->company_id, 'service_job_id' => $job->id, 'user_id' => $user->id,
                'fields' => '[]', 'due_at' => now()->addMinutes(self::MINUTES), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $row = JobCorrectionAlert::query()->where('service_job_id', $job->id)->where('user_id', $user->id)->whereNull('sent_at')->lockForUpdate()->first();
            $row?->update(['fields' => array_values(array_unique([...$row->fields, ...$fields]))]);
        });
    }

    /**
     * @return Builder<AuditLog>
     */
    private static function logs(ServiceJob $job, User $user): Builder
    {
        return AuditLog::query()->where('company_id', $job->company_id)->where('service_job_id', $job->id)->where('user_id', $user->id);
    }
}
