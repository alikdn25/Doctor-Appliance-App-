<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\ServiceJob;
use App\Support\Audit\ActionSource;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * Records sensitive actions (role changes, settings, impersonation, suspension) and every change of the main
 * records (RecordsChanges), with who acted and from where (ActionSource).
 */
class AuditLogger
{
    public function __construct(
        private readonly CurrentCompany $currentCompany,
        private readonly Impersonation $impersonation,
        private readonly ActionSource $source,
    ) {}

    /**
     * @param  array<string, mixed>  $changes
     */
    public function record(string $action, ?Model $subject = null, array $changes = [], ?int $companyId = null): AuditLog
    {
        $companyId ??= $this->currentCompany->id()
            ?? ($subject?->getAttribute('company_id') ?? ($subject instanceof Company ? $subject->id : null));

        return AuditLog::create([
            'company_id' => $companyId,
            'user_id' => auth()->id(),
            'impersonator_id' => $this->impersonation->impersonatorId(),
            'action' => $action,
            'auditable_type' => $subject?->getMorphClass(),
            'auditable_id' => $subject?->getKey(),
            'changes' => $changes ?: null,
            'ip_address' => app()->runningInConsole() ? null : request()->ip(),
            'source' => $this->source->current(),
            'service_job_id' => $this->fromJob($companyId),
        ]);
    }

    /** The job whose page the change was made from (…/jobs/{job}/…): a phone corrected there is in that job's history. */
    private function fromJob(?int $companyId): ?int
    {
        $job = request()->route()?->parameter('job');

        return $job instanceof ServiceJob && $job->company_id === $companyId ? $job->id : null;
    }
}
