<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A movement of the cash a person holds: collected from a customer (+), handed to the office (−), kept by the
 * technician with a payout (kept, −), a debt taken off a payout (offset, −; + pays cash back), or a reversal of an earlier movement (with the reason). Never deleted or edited.
 *
 * @property int $id
 * @property int $company_id
 * @property int $user_id The technician holding the cash
 * @property string $type collected, deposit, kept, offset or reversal
 * @property int $amount Signed, minor units
 * @property string $currency
 * @property Carbon $occurred_on
 * @property int|null $payment_id
 * @property int|null $reverses_id
 * @property string|null $note
 * @property int|null $created_by
 * @property int|null $technician_payout_id The payout a kept or offset entry belongs to
 * @property string|null $request_key The same tap sent twice is saved once
 * @property-read User $user
 * @property-read User|null $creator
 * @property-read Payment|null $payment
 * @property-read Collection<int, CashMovementPart> $parts
 */
class CashMovement extends Model
{
    use BelongsToCompany;

    public const COLLECTED = 'collected';

    public const DEPOSIT = 'deposit';

    public const KEPT = 'kept';

    public const OFFSET = 'offset';

    public const REVERSAL = 'reversal';

    protected $fillable = ['user_id', 'type', 'amount', 'currency', 'occurred_on', 'payment_id', 'reverses_id', 'note', 'created_by', 'technician_payout_id', 'request_key'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => 'integer', 'occurred_on' => 'date:Y-m-d'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        // The payment of a deleted job too: CashOnHand leaves it out.
        return $this->belongsTo(Payment::class)->withTrashed();
    }

    /**
     * The jobs the cash of this entry came from.
     *
     * @return HasMany<CashMovementPart, $this>
     */
    public function parts(): HasMany
    {
        return $this->hasMany(CashMovementPart::class);
    }
}
