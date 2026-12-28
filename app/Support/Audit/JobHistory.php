<?php

namespace App\Support\Audit;

use App\Enums\UserRole;
use App\Models\Appliance;
use App\Models\AuditLog;
use App\Models\BusinessExpense;
use App\Models\Customer;
use App\Models\CustomerEmail;
use App\Models\CustomerPhone;
use App\Models\JobCostItem;
use App\Models\JobNote;
use App\Models\JobPart;
use App\Models\JobReport;
use App\Models\JobVisit;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\Billing\CostAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The history of a job for everyone who can open it (December 28 task): its own changes, those of its visits, parts,
 * notes and reports, and the corrections of the customer, phones, emails, address, tenant and appliances made from this
 * job (not those made from another one). Only the Owner sees what the company spends and earns; a technician sees their
 * own expenses. What a person may not see is left out here, on the server.
 */
class JobHistory
{
    /** Records of the job, by the column pointing at it. */
    private const RECORDS = [JobVisit::class, JobPart::class, JobNote::class, JobReport::class];

    /** Money of the company: the Owner; a technician only what they bought themselves. */
    private const COSTS = [JobCostItem::class, BusinessExpense::class];

    /** Shared records: shown when the change was made from this job. */
    private const FROM_JOB = [Customer::class, CustomerPhone::class, CustomerEmail::class, Property::class, Appliance::class];

    /** Changes of the job itself everyone may read. */
    private const OPEN_ACTIONS = ['job.created', 'job.updated', 'job.deleted', 'job.restored', 'job.assigned', 'job.handed_off', 'job.reopened'];

    /**
     * @return list<array<string, mixed>>
     */
    public static function entries(ServiceJob $job, User $viewer): array
    {
        $owner = $viewer->hasRole(UserRole::Owner);

        $logs = AuditLog::query()
            ->where('company_id', $job->company_id)
            ->where(function (Builder $query) use ($job, $viewer, $owner) {
                $query->where(fn (Builder $q) => $q->where('auditable_type', $job->getMorphClass())->where('auditable_id', $job->id)
                    ->when(! $owner, fn (Builder $open) => $open->whereIn('action', self::OPEN_ACTIONS)));

                foreach (self::RECORDS as $class) {
                    self::of($query, $class, self::ids($class, $job));
                }
                foreach (self::COSTS as $class) {
                    self::of($query, $class, $owner ? self::ids($class, $job) : self::ownCosts($class, $job, $viewer));
                }
                $query->orWhere(fn (Builder $q) => $q->where('service_job_id', $job->id)
                    ->whereIn('auditable_type', array_map(fn (string $class) => (new $class)->getMorphClass(), self::FROM_JOB)));
            })
            // Each saved expense is also written under this older name, for the Owner's log.
            ->where('action', 'not like', 'business_expense.%')
            ->with(['user', 'impersonator'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(200)->get();

        return $logs->map(fn (AuditLog $log) => HistoryPresenter::entry($log, moneyOf: $owner || in_array($log->auditable_type, array_map(fn (string $class) => (new $class)->getMorphClass(), self::COSTS), true)))
            // A change of hidden fields only says nothing.
            ->reject(fn (array $entry) => ($entry['hidden'] ?? false) && $entry['fields'] === [])
            ->map(fn (array $entry) => collect($entry)->except('hidden')->all())
            ->values()->all();
    }

    /**
     * @param  Builder<AuditLog>  $query
     * @param  class-string  $class
     * @param  list<int>  $ids
     */
    private static function of(Builder $query, string $class, array $ids): void
    {
        if ($ids !== []) {
            $query->orWhere(fn (Builder $q) => $q->where('auditable_type', (new $class)->getMorphClass())->whereIn('auditable_id', $ids));
        }
    }

    /**
     * @param  class-string  $class
     * @return list<int>
     */
    private static function ids(string $class, ServiceJob $job): array
    {
        return self::records($class, $job)->pluck('id')->map(intval(...))->all();
    }

    /**
     * @param  class-string  $class
     * @return list<int>
     */
    private static function ownCosts(string $class, ServiceJob $job, User $viewer): array
    {
        if (! $viewer->hasRole(UserRole::Technician)) {
            return [];
        }

        return self::records($class, $job)->get()
            ->filter(fn ($record) => $record->paid_by_user_id === $viewer->id
                || ($record instanceof BusinessExpense ? (int) $record->created_by === $viewer->id : CostAccess::owns($viewer, $record)))
            ->map(fn ($record) => (int) $record->id)->values()->all();
    }

    /**
     * @param  class-string  $class
     * @return Builder<Model>
     */
    private static function records(string $class, ServiceJob $job): Builder
    {
        return $class::query()->when(method_exists($class, 'bootSoftDeletes'), fn ($q) => $q->withTrashed())->where('service_job_id', $job->id);
    }
}
