<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

/**
 * Something bought for a job, with who paid for it: the company (paid_by_user_id null) or a technician, who gets the full
 * amount back. Once paid back it does not change any more.
 *
 * @mixin Model
 *
 * @property int|null $paid_by_user_id
 * @property int|null $technician_payout_id
 * @property int|null $reimbursed_amount
 */
trait IsPurchase
{
    /** What was really paid, all taxes included, in minor units: the amount the buyer gets back. */
    abstract public function totalPaid(): int;

    /** @return BelongsTo<User, $this> */
    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by_user_id')->withTrashed();
    }

    public function paidBack(): bool
    {
        return $this->technician_payout_id !== null;
    }

    public function assertNotPaidBack(): void
    {
        if ($this->paidBack()) {
            throw ValidationException::withMessages(['paid_by' => __('expenses.buyer.locked')]);
        }
    }
}
