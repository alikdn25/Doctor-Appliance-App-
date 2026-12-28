<?php

namespace App\Actions\Billing;

use App\Enums\PaymentMethod;
use App\Models\CashMovement;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\TechnicianPayout;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Billing\CashHolders;
use App\Support\Billing\Money;
use App\Support\Payouts\TechnicianLedger;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The one record of cash (SPEC §7.33): a cash payment adds to what its holder has, cash handed to the Owner and cash
 * settled with a payout take from it, job by job (CashMovementPart). Nothing is deleted: a wrong entry is reversed with a reason. What a person has now is
 * worked out by CashOnHand. Must run in a tenant context.
 */
class CashLedger
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function collected(Payment $payment, User $holder, ?User $by = null): CashMovement
    {
        return CashMovement::query()->create([
            'user_id' => $holder->id,
            'type' => CashMovement::COLLECTED,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'occurred_on' => $payment->received_at->copy()->setTimezone(currentCompany()->timezone)->toDateString(),
            'payment_id' => $payment->id,
            'created_by' => ($by ?? $holder)->id,
        ]);
    }

    /** The entry that says who has the cash of a payment now; null when nobody was recorded. */
    public static function current(Payment $payment): ?CashMovement
    {
        return CashMovement::query()->where('payment_id', $payment->id)->where('type', CashMovement::COLLECTED)
            ->whereNotIn('id', CashMovement::query()->whereNotNull('reverses_id')->select('reverses_id'))
            ->with('user')->latest('id')->first();
    }

    /**
     * Cash follows a payment that was corrected: another amount, day, method or holder. Nothing is written when
     * nothing changed; another holder goes to the change log.
     */
    public function follow(Payment $payment, ?User $holder, User $by): void
    {
        DB::transaction(function () use ($payment, $holder, $by) {
            Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $current = self::current($payment);
            $holder = $payment->method === PaymentMethod::Cash && ! $payment->isVoid() ? $holder : null;

            if ($current !== null && $holder !== null && $current->user_id === $holder->id && $current->amount === $payment->amount
                && $current->occurred_on->toDateString() === $payment->received_at->copy()->setTimezone(currentCompany()->timezone)->toDateString()) {
                return;
            }

            if ($current !== null) {
                $this->reverse($current, (string) ($payment->void_reason ?: __($payment->isVoid() ? 'cash.payment_voided' : 'cash.payment_changed')), $by);
            }
            if ($holder !== null) {
                $this->collected($payment, $holder, $by);
            }

            if ($holder !== null && $current?->user_id !== $holder->id) {
                $this->audit->record('payment.updated', $payment, [
                    'old' => ['cash_holder' => $current === null ? null : CashHolders::label($current->user)],
                    'new' => ['cash_holder' => CashHolders::label($holder)],
                    'label' => $payment->auditLabel(),
                ]);
            }
        });
    }

    /**
     * A voided cash payment takes the cash back off the person who held it.
     */
    public function paymentVoided(Payment $payment, User $by): void
    {
        $this->follow($payment, null, $by);
    }

    /**
     * "Cash handed over": the technician gave the Owner this much; null is all they owe. What they owe goes first, the
     * oldest jobs first; more than that comes off what they keep for their share. The same tap sent twice ($key) is saved
     * once.
     */
    public function deposit(Membership $technician, ?int $amount, CarbonInterface $on, ?string $note, User $by, ?string $key = null): CashMovement
    {
        return DB::transaction(function () use ($technician, $amount, $on, $note, $by, $key) {
            $holder = $technician->user;
            self::lock($holder);
            $done = $key === null ? null : CashMovement::query()->where('request_key', $key)->where('user_id', $holder->id)->first();

            if ($done !== null) {
                return $done;
            }

            $currency = currentCompany()->currency;
            $ledger = new TechnicianLedger($technician, unpaidOnly: true);
            $settlement = $ledger->settlement();
            $has = $settlement['owes'] + $settlement['keeps'];
            $amount ??= $settlement['owes'];

            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => __('payments.errors.amount_required')]);
            }
            if ($amount > $has) {
                throw ValidationException::withMessages(['amount' => __('cash.more_than_has', ['amount' => Money::format($has, $currency, currentCompany()->locale)])]);
            }

            $movement = CashMovement::query()->create([
                'user_id' => $holder->id,
                'type' => CashMovement::DEPOSIT,
                'amount' => -$amount,
                'currency' => $currency,
                'occurred_on' => $on->toDateString(),
                'note' => $note,
                'created_by' => $by->id,
                'request_key' => $key,
            ]);
            $movement->parts()->createMany($ledger->takeCash($amount));
            $this->audit->record('cash.deposit', $movement, ['name' => $holder->name, 'amount' => $amount, 'currency' => $currency]);

            return $movement;
        });
    }

    /**
     * Cash settled with a payout, saved with it: kept by the technician for the share, a debt taken off the transfer
     * (offset), or, as an offset below zero, cash paid back to the technician (its payment was cancelled after it was
     * settled).
     *
     * @param  list<array<string, int|null>>  $parts  Rows for CashMovementPart
     */
    public function settle(TechnicianPayout $payout, string $type, array $parts, User $by): void
    {
        $amount = array_sum(array_column($parts, 'amount'));

        if ($amount === 0) {
            return;
        }

        CashMovement::query()->create([
            'user_id' => $payout->user_id,
            'type' => $type,
            'amount' => -$amount,
            'currency' => $payout->currency,
            'occurred_on' => $payout->paid_on->toDateString(),
            'created_by' => $by->id,
            'technician_payout_id' => $payout->id,
        ])->parts()->createMany($parts);
    }

    public function reverse(CashMovement $movement, string $reason, User $by): CashMovement
    {
        return DB::transaction(function () use ($movement, $reason, $by) {
            $movement = CashMovement::query()->with('user')->lockForUpdate()->findOrFail($movement->id);

            if ($movement->type === CashMovement::REVERSAL || CashMovement::query()->where('reverses_id', $movement->id)->exists()) {
                throw ValidationException::withMessages(['reason' => __('cash.already_reversed')]);
            }

            $reversal = CashMovement::query()->create([
                'user_id' => $movement->user_id,
                'type' => CashMovement::REVERSAL,
                'amount' => -$movement->amount,
                'currency' => $movement->currency,
                'occurred_on' => now(currentCompany()->timezone)->toDateString(),
                'reverses_id' => $movement->id,
                'note' => mb_substr($reason, 0, 500),
                'created_by' => $by->id,
            ]);
            $this->audit->record('cash.reversed', $movement, ['name' => $movement->user->name, 'reason' => $reason, 'amount' => abs($movement->amount), 'currency' => $movement->currency]);

            return $reversal;
        });
    }

    /** Payouts, cash handed over and a technician's own corrections run one after another for one person. */
    public static function lock(User $holder): void
    {
        Membership::query()->where('user_id', $holder->id)->lockForUpdate()->first();
    }
}
