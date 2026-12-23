<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * "Review received" on a closed job: a good review of the technician's work, with an optional bonus. It can change
 * until the bonus is paid out. One row per technician of the job.
 *
 * @property int $id
 * @property int $company_id
 * @property int $service_job_id
 * @property int $user_id
 * @property Carbon|null $received_on
 * @property int|null $amount Minor units
 * @property string $currency
 * @property string|null $note
 * @property int|null $technician_payout_id
 * @property int|null $created_by
 * @property Carbon|null $created_at
 */
class TechnicianReviewBonus extends Model
{
    use BelongsToCompany;

    protected $fillable = ['service_job_id', 'user_id', 'received_on', 'amount', 'currency', 'note'];

    protected function casts(): array
    {
        return ['received_on' => 'date:Y-m-d', 'amount' => 'integer'];
    }

    /** @return BelongsTo<ServiceJob, $this> */
    public function job(): BelongsTo
    {
        return $this->belongsTo(ServiceJob::class, 'service_job_id')->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
