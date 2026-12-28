<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Which job (and which of its payments) the cash of an entry came from: cash handed over, kept with a payout or taken off
 * one. Written with the entry, never changed.
 *
 * @property int $id
 * @property int $company_id
 * @property int $cash_movement_id
 * @property int|null $payment_id
 * @property int|null $source_movement_id The entry itself, for cash without a payment
 * @property int|null $service_job_id
 * @property int $amount Minor units; below zero: paid back to the technician
 */
class CashMovementPart extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    protected $fillable = ['payment_id', 'source_movement_id', 'service_job_id', 'amount'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }

    /**
     * @return BelongsTo<CashMovement, $this>
     */
    public function movement(): BelongsTo
    {
        return $this->belongsTo(CashMovement::class, 'cash_movement_id');
    }
}
