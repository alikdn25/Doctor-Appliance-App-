<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What a technician corrected in a job, waiting to be told to the Owner in one notice (December 28 task).
 *
 * @property int $id
 * @property int $company_id
 * @property int $service_job_id
 * @property int $user_id
 * @property list<string> $fields Keys of history.corrected.*
 * @property Carbon $due_at
 * @property Carbon|null $sent_at
 * @property-read ServiceJob|null $job
 * @property-read User|null $user
 */
class JobCorrectionAlert extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['fields' => 'array', 'due_at' => 'datetime', 'sent_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<ServiceJob, $this>
     */
    public function job(): BelongsTo
    {
        return $this->belongsTo(ServiceJob::class, 'service_job_id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
