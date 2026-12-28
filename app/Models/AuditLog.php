<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Audit trail of sensitive actions. Platform-level table (company_id is nullable),
 * so it is not tenant-scoped automatically; always filter by company_id when
 * showing it to a tenant.
 *
 * @property int $id
 * @property int|null $company_id
 * @property int|null $user_id
 * @property int|null $impersonator_id
 * @property string $action
 * @property string|null $auditable_type
 * @property int|null $auditable_id
 * @property int|null $service_job_id The job the change was made from
 * @property array<string, mixed>|null $changes
 * @property string|null $ip_address
 * @property Carbon $created_at
 */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /** The history is only added to: nobody corrects or removes an entry (December 28 task). */
    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The change log cannot be changed.'));
        static::deleting(fn () => throw new LogicException('The change log cannot be deleted.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'changes' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function impersonator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'impersonator_id')->withTrashed();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }
}
