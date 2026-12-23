<?php

namespace App\Support\Payouts;

use App\Models\Membership;
use App\Support\Billing\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The technician's statistics (December 24 task): only good news — records, reviews, jobs done with medals and the total
 * earned. The technician and the Owner see the same numbers. A block without data is null and is not shown.
 */
class TechnicianStats
{
    public const MEDALS = [10, 25, 50, 100, 250, 500, 1000];

    /**
     * @param  Collection<int, array<string, mixed>>  $rows  Rows of TechnicianLedger
     * @return array{records: list<array{kind: string, from: string, to: string, amount: string}>|null, reviews: array{count: int, earned: string|null}|null, jobs: array{count: int, medals: list<int>, next: int|null, left: int|null}|null, total_earned: string|null}
     */
    public static function for(Collection $rows): array
    {
        $records = self::records($rows);
        $reviews = $rows->pluck('bonus')->filter();
        $bonuses = (int) $reviews->sum('amount');
        $done = $rows->filter(fn (array $row) => $row['share_paid'] || ($row['assigned'] && $row['job']->isFinished() && $row['job']->cancelled_at === null))->count();
        $next = collect(self::MEDALS)->first(fn (int $medal) => $medal > $done);
        $total = (int) self::earned($rows)->sum('share') + $bonuses;

        return [
            'records' => $records === [] ? null : array_values(array_map(fn (string $kind, array $best) => [
                'kind' => $kind,
                'from' => $best['key'],
                'to' => self::end($kind, $best['key']),
                'amount' => self::money($best['amount']),
            ], array_keys($records), $records)),
            'reviews' => $reviews->isEmpty() ? null : ['count' => $reviews->count(), 'earned' => $bonuses > 0 ? self::money($bonuses) : null],
            'jobs' => $done === 0 ? null : [
                'count' => $done,
                'medals' => array_values(array_filter(self::MEDALS, fn (int $medal) => $medal <= $done)),
                'next' => $next,
                'left' => $next === null ? null : $next - $done,
            ],
            'total_earned' => $total > 0 ? self::money($total) : null,
        ];
    }

    /**
     * Best day, week (Monday–Sunday) and month by the day the jobs were closed: shares of jobs the customer has paid.
     * Bonuses and money back for parts do not count. The first of two equal days stays the record.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, array{key: string, amount: int}>
     */
    public static function records(Collection $rows): array
    {
        $earned = self::earned($rows)->filter(fn (array $row) => $row['earned_on'] !== null);
        $records = [];

        foreach (['day', 'week', 'month'] as $kind) {
            $best = $earned->groupBy(fn (array $row) => self::start($kind, $row['earned_on']))
                ->map(fn (Collection $group) => (int) $group->sum('share'))
                ->filter(fn (int $amount) => $amount > 0)->sortKeys()->sortDesc();

            if ($best->isNotEmpty()) {
                $records[$kind] = ['key' => (string) $best->keys()->first(), 'amount' => $best->first()];
            }
        }

        return $records;
    }

    /**
     * Records to congratulate on now, each once: a new best day, week or month, better than the last one seen. The first
     * look at the cabinet only remembers what is already there.
     *
     * @param  array<string, array{key: string, amount: int}>  $records
     * @return list<string>
     */
    public static function fresh(array $records, Membership $membership): array
    {
        $seen = $membership->payout_records;

        return $seen === null ? [] : array_keys(array_filter($records, fn (array $best, string $kind) => ! isset($seen[$kind])
            || ($best['key'] !== $seen[$kind]['key'] && $best['amount'] > $seen[$kind]['amount']), ARRAY_FILTER_USE_BOTH));
    }

    /**
     * What to remember as seen: the best ever shown stays, even when an amount is lowered later.
     *
     * @param  array<string, array{key: string, amount: int}>  $records
     * @return array<string, array{key: string, amount: int}>
     */
    public static function seen(array $records, Membership $membership): array
    {
        $seen = $membership->payout_records ?? [];

        foreach ($records as $kind => $best) {
            if (! isset($seen[$kind]) || $best['amount'] > $seen[$kind]['amount']) {
                $seen[$kind] = $best;
            }
        }

        return $seen;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private static function earned(Collection $rows): Collection
    {
        return $rows->filter(fn (array $row) => $row['share_paid'] || $row['share_ready']);
    }

    private static function start(string $kind, string $day): string
    {
        $date = CarbonImmutable::parse($day);

        return (match ($kind) {
            'week' => $date->startOfWeek(CarbonImmutable::MONDAY),
            'month' => $date->startOfMonth(),
            default => $date,
        })->toDateString();
    }

    private static function end(string $kind, string $start): string
    {
        $date = CarbonImmutable::parse($start);

        return (match ($kind) {
            'week' => $date->addDays(6),
            'month' => $date->endOfMonth(),
            default => $date,
        })->toDateString();
    }

    private static function money(int $minor): string
    {
        return Money::format($minor, currentCompany()->currency, currentCompany()->locale);
    }
}
