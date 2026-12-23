<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The technician's share of one job: a percent of the job's profit or a fixed amount. It is written with the
 * technician's own percent when the job is closed (is_auto) or typed by the Owner, and can change until the payout;
 * then the amounts are frozen on the row.
 *
 * @property int $id
 * @property int $company_id
 * @property int $service_job_id
 * @property int $user_id
 * @property string $share_type percent | amount
 * @property string $share_value
 * @property int|null $technician_payout_id
 * @property int|null $revenue
 * @property int|null $expenses
 * @property int|null $share_amount
 * @property int|null $reimbursement
 * @property bool $is_auto From the technician's percent, not typed for this job
 * @property Carbon|null $earned_on The day the job was closed, frozen with the payout
 */
class TechnicianPayoutShare extends Model
{
    use BelongsToCompany;

    public const PERCENT = 'percent';

    public const AMOUNT = 'amount';

    protected $fillable = ['service_job_id', 'user_id', 'share_type', 'share_value', 'is_auto'];

    protected function casts(): array
    {
        return ['revenue' => 'integer', 'expenses' => 'integer', 'share_amount' => 'integer', 'reimbursement' => 'integer', 'is_auto' => 'boolean', 'earned_on' => 'date:Y-m-d'];
    }

    /** @return BelongsTo<ServiceJob, $this> */
    public function job(): BelongsTo
    {
        return $this->belongsTo(ServiceJob::class, 'service_job_id')->withTrashed();
    }

    /** @return BelongsTo<TechnicianPayout, $this> */
    public function payout(): BelongsTo
    {
        return $this->belongsTo(TechnicianPayout::class, 'technician_payout_id');
    }
}
