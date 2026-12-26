<?php

namespace App\Support\Billing;

use App\Models\CashMovement;
use App\Models\Payment;
use App\Models\ServiceJob;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The cash a person has now, in the company currency, payment by payment: what they collected minus what was handed over
 * and taken off payouts. Those take the oldest cash first. A payment cancelled or lowered after its cash was settled is
 * left below zero until the next settlement evens it out. The payments of a deleted job do not count. Must run in a
 * tenant context.
 *
 * @phpstan-type Lot array{net: int, settled: int, payment: Payment|null, on: string}
 */
class CashOnHand
{
    /** @var array<string, Lot> */
    private array $lots = [];

    public function __construct(User $holder)
    {
        $movements = CashMovement::query()->where('user_id', $holder->id)->where('currency', currentCompany()->currency)
            ->with('payment')->orderBy('id')->get()->keyBy('id');
        $taken = [];
        $deleted = [];

        foreach ($movements as $movement) {
            $reversed = $movement->type === CashMovement::REVERSAL ? $movements->get($movement->reverses_id) : null;
            $entry = $reversed ?? $movement;

            if (in_array($movement->type, [CashMovement::DEPOSIT, CashMovement::OFFSET], true)) {
                $taken[$movement->id] = $this->settle(-$movement->amount);
            } elseif (in_array($entry->type, [CashMovement::DEPOSIT, CashMovement::OFFSET], true)) {
                // The entry was undone: the cash it settled is on hand again.
                foreach ($taken[$entry->id] ?? [] as $key => $amount) {
                    $this->lots[$key]['settled'] -= $amount;
                }
            } else {
                $key = $this->lot($entry);
                $this->lots[$key]['net'] += $movement->amount;
                if ($entry->payment?->trashed()) {
                    $deleted[$key] = ($deleted[$key] ?? 0) + $movement->amount;
                }
            }
        }

        foreach ($deleted as $key => $amount) {
            $this->lots[$key]['net'] -= $amount;
        }
    }

    public function total(): int
    {
        return array_sum(array_map(self::left(...), $this->lots));
    }

    /** Some of the cash of this payment was handed over or taken off a payout. */
    public function settled(Payment $payment): bool
    {
        return ($this->lots['p'.$payment->id]['settled'] ?? 0) !== 0;
    }

    /** What is left on hand of this payment's cash. */
    public function leftOf(Payment $payment): int
    {
        return isset($this->lots['p'.$payment->id]) ? self::left($this->lots['p'.$payment->id]) : 0;
    }

    /**
     * What the total is made of, newest first; the lines add up to it.
     *
     * @return Collection<int, array{on: string|null, job: ServiceJob|null, customer: string|null, amount: int}>
     */
    public function lines(): Collection
    {
        $lots = collect($this->lots)->filter(fn (array $lot) => self::left($lot) !== 0);
        (new \Illuminate\Database\Eloquent\Collection($lots->pluck('payment')->filter()->all()))
            ->loadMissing(['invoice.job' => fn ($q) => $q->withTrashed(), 'invoice.job.customer' => fn ($q) => $q->withTrashed(), 'invoice.customer' => fn ($q) => $q->withTrashed()]);

        return $lots->map(fn (array $lot) => [
            'on' => $lot['on'] ?: null,
            'job' => $lot['payment']?->invoice?->job,
            'customer' => ($lot['payment']?->invoice?->job?->customer ?? $lot['payment']?->invoice?->customer)?->display_name,
            'amount' => self::left($lot),
        ])->sortByDesc('on')->values();
    }

    /** The lot of a cash payment; a refund belongs to the payment it gives back. */
    private function lot(CashMovement $entry): string
    {
        $payment = $entry->payment;
        $key = $payment === null ? 'm'.$entry->id : 'p'.($payment->refunded_payment_id ?? $payment->id);
        $this->lots[$key] ??= ['net' => 0, 'settled' => 0, 'payment' => $payment, 'on' => ''];
        if ($payment?->refunded_payment_id === null) {
            $this->lots[$key]['on'] = $entry->occurred_on->toDateString();
        }
        $this->lots[$key]['on'] = $this->lots[$key]['on'] ?: $entry->occurred_on->toDateString();

        return $key;
    }

    /**
     * @return array<string, int> What was settled of each lot
     */
    private function settle(int $amount): array
    {
        $taken = [];

        foreach ($this->lots as $key => $lot) {
            if (self::left($lot) < 0) {
                $taken[$key] = self::left($lot);
                $amount -= $taken[$key];
            }
        }
        foreach ($this->lots as $key => $lot) {
            if ($amount > 0 && self::left($lot) > 0) {
                $taken[$key] = min($amount, self::left($lot));
                $amount -= $taken[$key];
            }
        }
        if ($amount !== 0) {
            // More than there was (older entries): kept, so that the total is right.
            $this->lots[''] ??= ['net' => 0, 'settled' => 0, 'payment' => null, 'on' => ''];
            $taken[''] = ($taken[''] ?? 0) + $amount;
        }
        foreach ($taken as $key => $part) {
            $this->lots[$key]['settled'] += $part;
        }

        return $taken;
    }

    /** @param  Lot  $lot */
    private static function left(array $lot): int
    {
        return $lot['net'] - $lot['settled'];
    }
}
