<?php

namespace App\Support\Billing;

use App\Models\CashMovement;
use App\Models\CashMovementPart;
use App\Models\Payment;
use App\Models\ServiceJob;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The cash a person has now, in the company currency, payment by payment and job by job: what they collected minus what
 * was handed over, kept with a payout or taken off one. Each of those knows the payments its cash came from
 * (CashMovementPart). A payment cancelled or lowered after its cash was settled is left below zero: the person gets it
 * back. The payments of a deleted job do not count. Must run in a tenant context.
 *
 * @phpstan-type Lot array{net: int, settled: int, payment: Payment|null, source: int|null, job: int, on: string}
 * @phpstan-type JobCash array{key: int, job: ServiceJob|null, customer: string|null, on: string|null, collected: int, settled: int, left: int}
 */
class CashOnHand
{
    /** The key of cash without a job (entries from before payments were linked). */
    public const NO_JOB = 0;

    private const TAKEN = [CashMovement::DEPOSIT, CashMovement::KEPT, CashMovement::OFFSET];

    /** @var array<string, Lot> Oldest first */
    private array $lots = [];

    /** @var array<int, list<array<string, int|null>>> */
    private array $unrecorded = [];

    /**
     * @param  array<int, int>  $reserve  Job id → the most the person may keep there: entries saved before the parts were
     *                                    recorded take the other cash first (CashParts only)
     */
    public function __construct(User $holder, private readonly array $reserve = [])
    {
        $movements = CashMovement::query()->where('user_id', $holder->id)->where('currency', currentCompany()->currency)
            ->with(['payment.invoice', 'parts'])->orderBy('id')->get()->keyBy('id');
        $undone = $movements->whereNotNull('reverses_id')->pluck('reverses_id')->flip();
        $deleted = [];

        foreach ($movements as $movement) {
            $reversed = $movement->type === CashMovement::REVERSAL ? $movements->get($movement->reverses_id) : null;
            $entry = $reversed ?? $movement;

            if (in_array($entry->type, self::TAKEN, true)) {
                // An entry that was undone never happened: the cash is on hand again.
                if ($reversed === null && ! $undone->has($movement->id)) {
                    $this->settle($movement);
                }

                continue;
            }

            $key = $this->lot($entry);
            $this->lots[$key]['net'] += $movement->amount;
            if ($entry->payment?->trashed()) {
                $deleted[$key] = ($deleted[$key] ?? 0) + $movement->amount;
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

    /** Some of the cash of this payment was handed over, kept with a payout or taken off one. */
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
     * The cash of each job that still has some (or owes some back), oldest first.
     *
     * @return Collection<int, JobCash>
     */
    public function jobs(): Collection
    {
        $lots = collect($this->lots)->groupBy('job')->filter(fn (Collection $own) => $own->sum(self::left(...)) !== 0);
        (new \Illuminate\Database\Eloquent\Collection($lots->flatten(1)->pluck('payment')->filter()->all()))
            ->loadMissing(['invoice.job' => fn ($q) => $q->withTrashed(), 'invoice.job.customer' => fn ($q) => $q->withTrashed(), 'invoice.customer' => fn ($q) => $q->withTrashed()]);

        return $lots->map(function (Collection $own, int $key) {
            $invoice = $own->pluck('payment')->filter()->first()?->invoice;

            return [
                'key' => $key,
                'job' => $invoice?->job,
                'customer' => ($invoice?->job?->customer ?? $invoice?->customer)?->display_name,
                'on' => $own->pluck('on')->filter()->min(),
                'collected' => (int) $own->sum('net'),
                'settled' => (int) $own->sum('settled'),
                'left' => (int) $own->sum(self::left(...)),
            ];
        })->sortBy(fn (array $cash) => sprintf('%s-%012d', $cash['on'] ?? '', $cash['key']));
    }

    /**
     * Which payments of the job this much cash comes from, oldest first; below zero, which ones are paid back.
     *
     * @return list<array<string, int|null>> Rows for CashMovementPart
     */
    public function take(int $key, int $amount): array
    {
        $parts = [];
        $sign = $amount <=> 0;

        foreach ($this->lots as $id => $lot) {
            $left = self::left($lot);
            if ($lot['job'] !== $key || $amount === 0 || ($left <=> 0) !== $sign) {
                continue;
            }
            $part = $sign * min(abs($amount), abs($left));
            $amount -= $part;
            $this->lots[$id]['settled'] += $part;
            $parts[] = self::part($lot, $part);
        }

        return $parts;
    }

    /**
     * What the entries saved without parts took, movement id → rows for CashMovementPart.
     *
     * @return array<int, list<array<string, int|null>>>
     */
    public function unrecorded(): array
    {
        return $this->unrecorded;
    }

    /** The lot of a cash payment; a refund belongs to the payment it gives back. */
    private function lot(CashMovement $entry): string
    {
        $payment = $entry->payment;
        $key = $payment === null ? 'm'.$entry->id : 'p'.($payment->refunded_payment_id ?? $payment->id);
        $this->lots[$key] ??= [
            'net' => 0, 'settled' => 0, 'payment' => $payment, 'source' => $payment === null ? $entry->id : null,
            'job' => (int) ($payment?->invoice?->service_job_id ?? self::NO_JOB), 'on' => '',
        ];
        if ($payment?->refunded_payment_id === null) {
            $this->lots[$key]['on'] = $entry->occurred_on->toDateString();
        }
        $this->lots[$key]['on'] = $this->lots[$key]['on'] ?: $entry->occurred_on->toDateString();

        return $key;
    }

    private function settle(CashMovement $movement): void
    {
        if ($movement->parts->isEmpty()) {
            if ($movement->amount !== 0) {
                $this->unrecorded[$movement->id] = $this->settleOldest(-$movement->amount);
            }

            return;
        }

        foreach ($movement->parts as $part) {
            $key = match (true) {
                $part->payment_id !== null => 'p'.$part->payment_id,
                $part->source_movement_id !== null => 'm'.$part->source_movement_id,
                default => '',
            };
            $this->lots[$key] ??= self::emptyLot();
            $this->lots[$key]['settled'] += $part->amount;
        }
    }

    /**
     * An entry without parts evens out what is below zero, then takes the oldest cash: first what the person had to hand
     * over, then what they keep.
     *
     * @return list<array<string, int|null>>
     */
    private function settleOldest(int $amount): array
    {
        $taken = [];
        $take = function (string $key, int $part) use (&$taken, &$amount) {
            $taken[$key] = ($taken[$key] ?? 0) + $part;
            $this->lots[$key]['settled'] += $part;
            $amount -= $part;
        };

        foreach ($this->lots as $key => $lot) {
            if (self::left($lot) < 0) {
                $take($key, self::left($lot));
            }
        }
        foreach ([$this->reserve, []] as $kept) {
            foreach ($this->lots as $key => $lot) {
                $left = max(0, self::left($lot));
                $keep = min($left, $kept[$lot['job']] ?? 0);
                $kept[$lot['job']] = ($kept[$lot['job']] ?? 0) - $keep;
                if ($amount > 0 && $left > $keep) {
                    $take($key, min($amount, $left - $keep));
                }
            }
        }
        if ($amount !== 0) {
            // More than there was (older entries): kept, so that the total is right.
            $this->lots[''] ??= self::emptyLot();
            $take('', $amount);
        }

        return array_map(fn (string $key, int $part) => self::part($this->lots[$key], $part), array_map(strval(...), array_keys($taken)), $taken);
    }

    /**
     * @param  Lot  $lot
     * @return array<string, int|null>
     */
    private static function part(array $lot, int $amount): array
    {
        return [
            'payment_id' => $lot['payment'] === null ? null : ($lot['payment']->refunded_payment_id ?? $lot['payment']->id),
            'source_movement_id' => $lot['source'],
            'service_job_id' => $lot['job'] ?: null,
            'amount' => $amount,
        ];
    }

    /** @return Lot */
    private static function emptyLot(): array
    {
        return ['net' => 0, 'settled' => 0, 'payment' => null, 'source' => null, 'job' => self::NO_JOB, 'on' => ''];
    }

    /** @param  Lot  $lot */
    private static function left(array $lot): int
    {
        return $lot['net'] - $lot['settled'];
    }
}
