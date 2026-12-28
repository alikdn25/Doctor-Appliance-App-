<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Money paid to a technician for their share of jobs plus the expenses they paid themselves (Team → Payouts).
 *
 * @property int $id
 * @property int $company_id
 * @property int $user_id
 * @property Carbon $paid_on
 * @property int $amount Minor units; what was transferred (after the cash taken off)
 * @property string $currency
 * @property string $method
 * @property Carbon|null $period_start
 * @property Carbon|null $period_end
 * @property int|null $created_by
 * @property string|null $request_key The same tap sent twice is saved once
 */
class TechnicianPayout extends Model
{
    use BelongsToCompany;

    /** Method of a payout covered by the technician's cash in full: nothing was transferred. */
    public const OFFSET = 'offset';

    protected $fillable = ['user_id', 'paid_on', 'amount', 'currency', 'method', 'period_start', 'period_end', 'created_by', 'request_key'];

    protected function casts(): array
    {
        return ['paid_on' => 'date:Y-m-d', 'period_start' => 'date:Y-m-d', 'period_end' => 'date:Y-m-d', 'amount' => 'integer'];
    }

    /** @return HasMany<TechnicianPayoutShare, $this> */
    public function shares(): HasMany
    {
        return $this->hasMany(TechnicianPayoutShare::class);
    }

    /** @return HasMany<TechnicianReviewBonus, $this> */
    public function bonuses(): HasMany
    {
        return $this->hasMany(TechnicianReviewBonus::class);
    }

    /** @return HasMany<BusinessExpense, $this> */
    public function expenses(): HasMany
    {
        return $this->hasMany(BusinessExpense::class)->withTrashed();
    }

    /** @return HasMany<InvoiceItem, $this> */
    public function invoiceItems(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    /** @return HasMany<JobCostItem, $this> */
    public function costItems(): HasMany
    {
        return $this->hasMany(JobCostItem::class)->withTrashed();
    }

    /**
     * The technician's cash settled with this payout: kept for the share, a debt taken off (offset) or paid back.
     *
     * @return HasMany<CashMovement, $this>
     */
    public function cashEntries(): HasMany
    {
        return $this->hasMany(CashMovement::class)->whereIn('type', [CashMovement::KEPT, CashMovement::OFFSET]);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
