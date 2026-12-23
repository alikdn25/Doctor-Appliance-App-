<?php

namespace App\Models;

use App\Enums\ApplianceCategory;
use App\Enums\ApplianceType;
use App\Enums\JobOutcome;
use App\Enums\JobStatus;
use App\Enums\JobType;
use App\Enums\LeadSource;
use App\Enums\UserRole;
use App\Enums\VisitType;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\RecordsChanges;
use App\Support\Jobs\JobPayer;
use App\Support\Payouts\TechnicianPayouts;
use App\Support\PhoneNumber;
use App\Support\Statistics\ApplianceGuess;
use Database\Factories\ServiceJobFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A job (work order). Stored in "service_jobs" because "jobs" is Laravel's queue table.
 *
 * @property int $id
 * @property int $company_id
 * @property int $number
 * @property int $brand_id
 * @property int $customer_id
 * @property Carbon|null $reopened_at Reopened after it was closed (owner's task of November 26)
 * @property int $property_id
 * @property JobType $job_type
 * @property LeadSource|null $lead_source
 * @property JobStatus $status
 * @property string|null $description
 * @property string|null $notes
 * @property string|null $tech_notes
 * @property string|null $signature_path
 * @property string|null $signature_name
 * @property Carbon|null $signed_at
 * @property int|null $signed_by
 * @property Carbon|null $completed_at
 * @property Carbon|null $cancelled_at
 * @property int|null $created_by
 * @property int|null $deleted_by
 * @property VisitType $visit_type
 * @property int|null $previous_job_id Return visit / callback: the job it follows up
 * @property JobOutcome|null $outcome
 * @property string|null $outcome_reason
 * @property string|null $outcome_note
 * @property Carbon|null $closed_at
 * @property string|null $review_token Key of the job's Google review links (/r/{token}/{location})
 * @property Carbon|null $review_clicked_at The customer first followed one of them
 * @property string|null $part_name The part the job waits for
 * @property string|null $part_number
 * @property string|null $part_supplier
 * @property string|null $handed_to "Handed to: {name}" (Hand to technician)
 * @property Carbon|null $handed_at
 * @property bool $self_booked Booked by the customer from a self-booking link
 * @property Carbon|null $part_ordered_on
 * @property array<string, mixed>|null $part_suggestion The AI's possible part number ("check")
 * @property int|null $closed_by
 * @property ApplianceCategory|null $appliance_category Statistics: the appliance type
 * @property string|null $appliance_brand Statistics: the appliance brand (manufacturer)
 * @property bool $only_diagnostic Diagnosed only, not repaired
 * @property string $customer_role Who booked: "owner" (owner / landlord) or "tenant"
 * @property string|null $bill_to_kind Who pays: customer, landlord, company or tenant; null = not chosen
 * @property int|null $bill_to_customer_id The landlord or company that pays
 * @property bool|null $billing_same_as_site "Same as job site address"; null = a job booked before this choice
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Brand $brand
 * @property-read Customer $customer
 * @property-read Property $property
 */
class ServiceJob extends Model
{
    use BelongsToCompany, RecordsChanges;

    /** @use HasFactory<ServiceJobFactory> */
    use HasFactory, SoftDeletes;

    public const AUDIT_TYPE = 'job';

    protected $fillable = [
        'brand_id',
        'property_id',
        'job_type',
        'lead_source',
        'description',
        'notes',
        'tech_notes',
        'visit_type',
        'previous_job_id',
        'planned_date',
    ];

    protected $attributes = [
        'only_diagnostic' => false,
        'customer_role' => 'owner',
        'status' => 'new',
        'job_type' => 'repair',
        'visit_type' => 'new_diagnosis',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'job_type' => JobType::class,
            'lead_source' => LeadSource::class,
            'status' => JobStatus::class,
            'assignment_is_explicit' => 'boolean',
            'completed_at' => 'datetime',
            'part_ordered_on' => 'date',
            // The day of a job booked without a time ("No time"); null once a visit has a time, or for "No date".
            'planned_date' => 'date',
            'handed_at' => 'datetime',
            'self_booked' => 'boolean',
            'billing_same_as_site' => 'boolean',
            'part_suggestion' => 'array',
            'cancelled_at' => 'datetime',
            'signed_at' => 'datetime',
            'outcome' => JobOutcome::class,
            'visit_type' => VisitType::class,
            'closed_at' => 'datetime',
            'reopened_at' => 'datetime',
            'confirmation_sent_at' => 'datetime',
            'review_clicked_at' => 'datetime',
            'appliance_category' => ApplianceCategory::class,
            'only_diagnostic' => 'boolean',
        ];
    }

    private const FINISHED = [JobStatus::Completed, JobStatus::Invoiced, JobStatus::AwaitingPayment, JobStatus::Paid];

    /** Days a deleted job can still be restored. */
    public const RESTORE_DAYS = 30;

    public function isRestorable(): bool
    {
        return $this->deleted_at !== null && $this->deleted_at->isAfter(now()->subDays(self::RESTORE_DAYS));
    }

    /** Set while restoring: the moment the job was deleted, to bring back what went with it. */
    private ?string $deletedTogetherAt = null;

    /**
     * A job in any status can be deleted (owner's task of November 24). Its estimates, invoices, payments, costs,
     * parts, trips, tasks and job expenses go to the trash with it at the same moment and come back with it.
     * Texts stay in the customer's conversation (they belong to the thread, not the job).
     */
    protected static function booted(): void
    {
        // A customer with an earlier job is a repeat customer (when no source was chosen).
        static::created(function (ServiceJob $job) {
            if ($job->customer_id === null) {
                return;
            }

            $earlier = self::withoutCompanyScope()->where('company_id', $job->company_id)->where('customer_id', $job->customer_id)->whereKeyNot($job->id)->exists();

            if (! $earlier) {
                return;
            }

            if ($job->lead_source === null) {
                $job->forceFill(['lead_source' => LeadSource::RepeatCustomer])->saveQuietly();
            }

            Customer::withoutCompanyScope()->where('company_id', $job->company_id)->whereKey($job->customer_id)->whereNull('lead_source')
                ->update(['lead_source' => LeadSource::RepeatCustomer->value]);
        });

        // Closed: every technician of the job gets their share by their own percent; reopened: it goes away.
        static::updated(function (ServiceJob $job) {
            if ($job->wasChanged(['closed_at', 'status'])) {
                TechnicianPayouts::syncClosed($job);
            }
        });

        static::deleted(function (ServiceJob $job) {
            if (! $job->isForceDeleting() && $job->deleted_at !== null) {
                $at = $job->getRawOriginal('deleted_at') ?? $job->deleted_at->toDateTimeString();
                foreach ($job->dependentQueries() as $query) {
                    $query->whereNull('deleted_at')->update(['deleted_at' => $at]);
                }
            }
        });

        static::restoring(function (ServiceJob $job) {
            $job->deletedTogetherAt = $job->getRawOriginal('deleted_at');
        });

        static::restored(function (ServiceJob $job) {
            if ($job->deletedTogetherAt !== null) {
                foreach ($job->dependentQueries() as $query) {
                    $query->where('deleted_at', $job->deletedTogetherAt)->update(['deleted_at' => null]);
                }
                $job->deletedTogetherAt = null;
            }
        });
    }

    /**
     * Queries (with trashed rows, without events) of the records deleted and restored with the job.
     *
     * @return list<Builder<Model>>
     */
    private function dependentQueries(): array
    {
        $scoped = fn (string $class) => $class::withoutCompanyScope()->withTrashed()->where('company_id', $this->company_id);
        $estimateIds = $scoped(Estimate::class)->where('service_job_id', $this->id)->pluck('id');
        $invoiceIds = $scoped(Invoice::class)->where('service_job_id', $this->id)->pluck('id');

        return [
            $scoped(Payment::class)->where(fn (Builder $q) => $q->whereIn('invoice_id', $invoiceIds)->orWhereIn('estimate_id', $estimateIds)),
            $scoped(Invoice::class)->whereKey($invoiceIds),
            $scoped(Estimate::class)->whereKey($estimateIds),
            $scoped(JobCostItem::class)->where('service_job_id', $this->id),
            $scoped(JobPart::class)->where('service_job_id', $this->id),
            $scoped(Trip::class)->where('service_job_id', $this->id),
            $scoped(Task::class)->where('service_job_id', $this->id),
            $scoped(BusinessExpense::class)->where('service_job_id', $this->id),
        ];
    }

    /**
     * Fills the Statistics type and brand from an appliance: an empty field, or one that still holds what the
     * appliance had before ($before) — never what a person chose by hand.
     */
    public function takeApplianceInfo(Appliance $appliance, ?Appliance $before = null): void
    {
        $category = ApplianceCategory::fromApplianceType($appliance->type);
        $brand = ApplianceGuess::normalizeBrand($appliance->manufacturer);
        $oldCategory = $before ? ApplianceCategory::fromApplianceType($before->type) : null;
        $oldBrand = $before ? ApplianceGuess::normalizeBrand($before->manufacturer) : null;

        if ($category !== null && ($this->appliance_category === null || ($oldCategory !== null && $this->appliance_category === $oldCategory))) {
            $this->appliance_category = $category;
        }

        if ($brand !== null && ($this->appliance_brand === null || ($oldBrand !== null && $this->appliance_brand === $oldBrand))) {
            $this->appliance_brand = $brand;
        }

        if ($this->isDirty(['appliance_category', 'appliance_brand'])) {
            $this->save();
        }
    }

    /** The work is over: closed, or completed / invoiced / awaiting payment / paid. */
    public function isFinished(): bool
    {
        return $this->closed_at !== null || in_array($this->status, self::FINISHED, true);
    }

    /**
     * Jobs whose work is over (isFinished), cancelled ones left out.
     *
     * @param  Builder<ServiceJob>  $query
     */
    public function scopeFinished(Builder $query): void
    {
        $query->where('service_jobs.status', '!=', JobStatus::Cancelled->value)
            ->where(fn (Builder $q) => $q->whereNotNull('service_jobs.closed_at')->orWhereIn('service_jobs.status', self::FINISHED));
    }

    public function displayNumber(): string
    {
        return "#{$this->number}";
    }

    /**
     * @return BelongsTo<Brand, $this>
     */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    /**
     * The landlord or company that pays for the job (null: its own customer, or nobody chosen yet).
     *
     * @return BelongsTo<Customer, $this>
     */
    public function billToCustomer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'bill_to_customer_id')->withTrashed();
    }

    /** Whether a tenant booked the job (the customer lives at the address and does not own it). */
    public function bookedByTenant(): bool
    {
        return $this->customer_role === JobPayer::TENANT;
    }

    /**
     * @return BelongsTo<Property, $this>
     */
    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class)->withTrashed();
    }

    /**
     * @return BelongsToMany<Appliance, $this, JobAppliance>
     */
    public function appliances(): BelongsToMany
    {
        return $this->belongsToMany(Appliance::class, 'job_appliance')
            ->using(JobAppliance::class)
            ->withPivot(['problem', 'position'])
            ->withTimestamps()
            ->withTrashed()
            // In the order they were picked (December 18 task: several appliances in one booking).
            ->orderBy('job_appliance.position')
            ->orderBy('job_appliance.id');
    }

    /**
     * @return HasMany<JobVisit, $this>
     */
    public function visits(): HasMany
    {
        return $this->hasMany(JobVisit::class)->orderBy('scheduled_start')->orderBy('id');
    }

    /**
     * The parts the job needs (Parts page).
     *
     * @return HasMany<JobPart, $this>
     */
    public function parts(): HasMany
    {
        return $this->hasMany(JobPart::class)->orderBy('id');
    }

    /**
     * @return HasMany<JobStatusChange, $this>
     */
    public function statusChanges(): HasMany
    {
        return $this->hasMany(JobStatusChange::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * @return HasMany<JobPhoto, $this>
     */
    public function photos(): HasMany
    {
        return $this->hasMany(JobPhoto::class)->orderBy('taken_at')->orderBy('id');
    }

    /**
     * The team's notes on the job (the Notes tab), newest first.
     *
     * @return HasMany<JobNote, $this>
     */
    public function teamNotes(): HasMany
    {
        return $this->hasMany(JobNote::class)->latest()->orderByDesc('id');
    }

    /**
     * @return HasMany<Estimate, $this>
     */
    public function estimates(): HasMany
    {
        return $this->hasMany(Estimate::class)->orderBy('id');
    }

    /**
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class)->orderBy('id');
    }

    /**
     * @return HasMany<JobBringItem, $this>
     */
    public function bringItems(): HasMany
    {
        return $this->hasMany(JobBringItem::class)->orderBy('position')->orderBy('id');
    }

    /**
     * The earlier job this return visit / callback follows up.
     *
     * @return BelongsTo<ServiceJob, $this>
     */
    public function previousJob(): BelongsTo
    {
        return $this->belongsTo(ServiceJob::class, 'previous_job_id')->withTrashed();
    }

    /**
     * Return visits and callbacks made for this job.
     *
     * @return HasMany<ServiceJob, $this>
     */
    public function followUps(): HasMany
    {
        return $this->hasMany(ServiceJob::class, 'previous_job_id')->orderBy('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function deleter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function signer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isAssigned(User $user): bool
    {
        if ($this->assignment_is_explicit) {
            return $this->assignees()->where('users.id', $user->id)->exists();
        }

        return $this->visits()
            ->whereHas('assignees', fn (Builder $q) => $q->where('users.id', $user->id))
            ->exists();
    }

    public function assignees(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'service_job_user')->using(JobAssignee::class)->withPivot('company_id')->withTimestamps()->wherePivot('company_id', currentCompany()->id);
    }

    /**
     * Jobs the person is assigned to (any visit, or the job's own technicians), whatever their role.
     *
     * @param  Builder<ServiceJob>  $query
     */
    public function scopeAssignedTo(Builder $query, User $user): void
    {
        $query->where(fn (Builder $q) => $q->whereHas('assignees', fn (Builder $a) => $a->where('users.id', $user->id))
            ->orWhere(fn (Builder $legacy) => $legacy->where('assignment_is_explicit', false)->whereHas('visits.assignees', fn (Builder $a) => $a->where('users.id', $user->id))));
    }

    /**
     * Jobs the user may see: jobs they are assigned to (any visit), plus every job of their
     * brands for the office (Owner, Admin). An office user limited to some brands sees only those.
     *
     * @param  Builder<ServiceJob>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $office = $user->hasRole(UserRole::Owner, UserRole::Admin);
        $brandIds = $office ? $user->limitedBrandIds() : [];

        // Sales: only the jobs that hold their own estimates and invoices (made by them).
        if ($user->hasRole(UserRole::Sales)) {
            $query->where('service_jobs.created_by', $user->id);

            return;
        }

        $query->where(function (Builder $q) use ($user, $office, $brandIds) {
            $q->whereHas('assignees', fn (Builder $a) => $a->where('users.id', $user->id))
                ->orWhere(fn (Builder $legacy) => $legacy->where('assignment_is_explicit', false)->whereHas('visits.assignees', fn (Builder $a) => $a->where('users.id', $user->id)));

            if ($office) {
                $q->orWhere(fn (Builder $b) => $brandIds === []
                    ? $b->whereNotNull('service_jobs.id')
                    : $b->whereIn('service_jobs.brand_id', $brandIds));
            }
        });
    }

    /**
     * Search (owner's task of November 25): part of a word, any letter case, from the first letter or digit. Finds by
     * job number, customer name, phone (any format: spaces, brackets, +1 or none), address and city, problem, notes,
     * appliance type, brand and model (and serial), invoice and estimate number.
     *
     * @param  Builder<ServiceJob>  $query
     */
    public function scopeSearch(Builder $query, string $term, bool $documents = true): void
    {
        $term = trim($term);

        if ($term === '') {
            return;
        }

        $number = ltrim($term, '#');
        $like = '%'.addcslashes($term, '%_\\').'%';
        $numberLike = '%'.addcslashes($number, '%_\\').'%';
        $digits = PhoneNumber::searchDigits($term);
        // Only digits and phone punctuation: a phone number (or a job / invoice number) being typed.
        $phoneLike = preg_match('/^[\d\s().+\-]+$/', $term) === 1;
        $types = ApplianceType::matching($term);

        $query->where(function (Builder $q) use ($number, $like, $numberLike, $digits, $phoneLike, $types, $documents) {
            if (ctype_digit($number) && strlen($number) <= 9) {
                $q->orWhere('service_jobs.number', (int) $number)
                    ->orWhereRaw('cast(service_jobs.number as text) like ?', [$numberLike]);
            }

            $q->orWhereHas('customer', fn (Builder $c) => $c->withTrashed()->where(fn (Builder $n) => $n
                ->where('display_name', 'ilike', $like)
                ->orWhere('first_name', 'ilike', $like)
                ->orWhere('last_name', 'ilike', $like)
                ->orWhere('company_name', 'ilike', $like)
                ->orWhereRaw("concat_ws(' ', first_name, last_name) ilike ?", [$like])
                ->orWhereHas('emails', fn (Builder $e) => $e->where('email', 'ilike', $like))))
                ->orWhereHas('property', fn (Builder $p) => $p->withTrashed()->where(fn (Builder $a) => $a
                    ->where('line1', 'ilike', $like)
                    ->orWhere('line2', 'ilike', $like)
                    ->orWhere('unit', 'ilike', $like)
                    ->orWhere('city', 'ilike', $like)
                    ->orWhere('region', 'ilike', $like)
                    ->orWhere('postal_code', 'ilike', $like)
                    ->orWhereRaw("concat_ws(' ', line1, city) ilike ?", [$like])
                    ->orWhereRaw("concat_ws(' ', unit, line1) ilike ?", [$like])
                    ->orWhereRaw("concat_ws('-', unit, line1) ilike ?", [$like])
                    // The tenant of the address (December 7 task).
                    ->orWhere('site_contact_name', 'ilike', $like)
                    ->orWhere('site_contact_email', 'ilike', $like)))
                ->orWhere('service_jobs.description', 'ilike', $like)
                ->orWhere('service_jobs.notes', 'ilike', $like)
                ->orWhere('service_jobs.tech_notes', 'ilike', $like)
                ->orWhere('service_jobs.appliance_brand', 'ilike', $like)
                ->orWhereHas('teamNotes', fn (Builder $n) => $n->where('body', 'ilike', $like))
                ->orWhereHas('appliances', fn (Builder $a) => $a->withTrashed()->where(fn (Builder $m) => $m
                    ->where('model_number', 'ilike', $like)
                    ->orWhere('serial_number', 'ilike', $like)
                    ->orWhere('manufacturer', 'ilike', $like)
                    ->when($types !== [], fn (Builder $t) => $t->orWhereIn('type', $types))))
                ->when($types !== [], fn (Builder $t) => $t->orWhereIn('service_jobs.appliance_category', $types))
                // The invoice list matches its own numbers (a job's other invoices are not hits there).
                ->when($documents, fn (Builder $d) => $d
                    ->orWhereHas('invoices', fn (Builder $i) => $i->withTrashed()->where('number', 'ilike', $numberLike))
                    ->orWhereHas('estimates', fn (Builder $e) => $e->withTrashed()->where('number', 'ilike', $numberLike)));

            if ($digits !== '' && ($phoneLike || strlen($digits) >= 3)) {
                $q->orWhereHas('customer.phones', fn (Builder $p) => $p->where('number_normalized', 'like', "%{$digits}%"))
                    ->orWhereRaw("regexp_replace(coalesce((select p.site_contact_phone from properties p where p.id = service_jobs.property_id), ''), '\\D', '', 'g') like ?", ["%{$digits}%"]);
            }
        });
    }
}
