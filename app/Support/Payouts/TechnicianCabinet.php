<?php

namespace App\Support\Payouts;

use App\Models\CashMovement;
use App\Models\Membership;
use App\Models\ServiceJob;
use App\Support\Billing\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The technician's cabinet for the screens. view() is what the technician gets on their phone: only their own share,
 * bonuses and money back — never the company's profit or costs, the percent or anything of the other technicians. The
 * Owner gets the same view plus ownerJobs().
 */
class TechnicianCabinet
{
    /**
     * @return array<string, mixed>
     */
    public static function view(TechnicianLedger $ledger, bool $forOwner = false): array
    {
        $totals = $ledger->totals();

        return [
            // A new value on every load: a screen restored by "back" sees it is an old one and loads again.
            'stamp' => Str::random(12),
            'ready' => self::money($totals['ready']),
            'settlement' => self::settlement($ledger, $forOwner),
            'ready_parts' => [
                'shares' => self::amount($totals['shares']),
                'bonuses' => self::amount($totals['bonuses']),
                'reimbursements' => self::amount($totals['reimbursements']),
            ],
            'waiting' => ['amount' => self::money($totals['waiting']), 'count' => $totals['waiting_count']],
            'need_to_close' => $totals['need_to_close'],
            'stats' => TechnicianStats::for($ledger->rows()),
            'jobs' => $ledger->rows()->where('status', '!=', TechnicianLedger::OPEN)->map(fn (array $row) => self::job($row))->values()->all(),
            'history' => TechnicianPayouts::history($ledger->technician),
        ];
    }

    /**
     * The card with the two amounts, what they are made of, and the jobs behind them (the lines add up to the card).
     *
     * @return array<string, mixed>
     */
    public static function settlement(TechnicianLedger $ledger, bool $forOwner): array
    {
        $sums = $ledger->settlement();
        $lines = $ledger->lines()->filter(fn (array $line) => $line['due'] !== 0 || $line['collected'] !== 0 || $line['settled'] !== 0)->values();
        $own = $forOwner ? null : ServiceJob::query()->assignedTo($ledger->technician)->whereKey($lines->pluck('job.id')->filter())->pluck('id')->flip();

        return [
            ...self::result($sums),
            'share' => self::money($sums['share']),
            'parts' => self::money($sums['parts']),
            'collected' => self::money($sums['collected']),
            'keeps' => self::money($sums['keeps']),
            // Handed over or settled before, and paid back for a cancelled payment: only when there is some.
            'settled' => self::amount($sums['settled']),
            'returned' => self::amount($sums['returned']),
            // Minor units, for the payout window and "Cash handed over".
            'owes_minor' => $sums['owes'],
            'has_cash' => $sums['owes'] + $sums['keeps'] > 0,
            'owes_input' => $sums['owes'] === 0 ? '' : Money::input($sums['owes'], currentCompany()->currency),
            'lines' => $lines->map(fn (array $line) => [
                'date' => $line['date'],
                'customer' => $line['customer'],
                'number' => $line['job']?->number,
                'url' => $line['job'] === null || $line['job']->trashed() || ($own !== null && ! $own->has($line['job']->id)) ? null : route('jobs.show', $line['job']),
                'collected' => self::money($line['collected']),
                'settled' => self::amount($line['settled']),
                'keeps' => self::money($line['keeps']),
                'owes' => self::money($line['owes']),
                'returned' => self::amount($line['returned']),
                'electronic' => self::money($line['electronic']),
            ])->all(),
        ];
    }

    /**
     * The two amounts of every screen.
     *
     * @param  array<string, int>  $settlement
     * @return array{electronic: string, owes: string}
     */
    private static function result(array $settlement): array
    {
        return ['electronic' => self::money($settlement['electronic']), 'owes' => self::money($settlement['owes'])];
    }

    /** What a payout can close: something due (a share of $0 too), or cash to pay back. */
    public static function toPay(array $line): bool
    {
        return $line['returned'] > 0 || ($line['row'] !== null && TechnicianLedger::payable($line['row']));
    }

    /**
     * The jobs of the Payouts tab, newest first, with amounts in minor units (Owner only).
     *
     * @return list<array<string, mixed>>
     */
    public static function payables(TechnicianLedger $ledger): array
    {
        return $ledger->lines()->filter(fn (array $line) => self::toPay($line))->map(fn (array $line) => [
            'key' => $line['key'],
            'number' => $line['job']?->number,
            'customer' => $line['customer'],
            'ready_on' => $line['row'] !== null && TechnicianLedger::payable($line['row']) ? $line['row']['ready_on'] : $line['date'],
            'due' => $line['due'],
            'parts' => $line['parts'],
            'keeps' => $line['keeps'],
            'returned' => $line['returned'],
            'electronic' => $line['electronic'],
            'share_due' => self::amount($line['row']['share_due'] ?? 0),
            'bonus_due' => self::amount($line['row']['bonus_due'] ?? 0),
            'reimbursement_due' => self::amount($line['row']['reimbursement_due'] ?? 0),
        ])->sortByDesc('ready_on')->values()->all();
    }

    /**
     * "Cash handed over" entries that still count, newest first (the Owner undoes a wrong one).
     *
     * @return list<array<string, mixed>>
     */
    public static function handedOver(Membership $membership): array
    {
        return CashMovement::query()->where('user_id', $membership->user_id)->where('type', CashMovement::DEPOSIT)
            ->whereNotIn('id', CashMovement::query()->whereNotNull('reverses_id')->select('reverses_id'))
            ->orderByDesc('occurred_on')->orderByDesc('id')->get()
            ->map(fn (CashMovement $m) => [
                'id' => $m->id,
                'date' => $m->occurred_on->toDateString(),
                'amount' => Money::format(-$m->amount, $m->currency, currentCompany()->locale),
                'note' => $m->note,
            ])->all();
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function job(array $row): array
    {
        return [
            'job_id' => $row['job']->id,
            'number' => $row['job']->number,
            'date' => $row['date'],
            'customer' => $row['job']->customer?->display_name,
            'url' => $row['assigned'] && ! $row['job']->trashed() ? route('jobs.show', $row['job']) : null,
            'status' => $row['status'],
            // Null: not known yet (nothing billed, or no share set).
            'share' => $row['share'] === null || ! ($row['share_paid'] || $row['share_ready'] || $row['waiting']) ? null : self::money($row['share']),
            'bonus' => self::amount((int) $row['bonus']?->amount),
            'reimbursement' => self::amount($row['reimbursement']),
        ];
    }

    /**
     * The Owner's list: the money of every job, and what can be changed.
     *
     * @return list<array<string, mixed>>
     */
    public static function ownerJobs(TechnicianLedger $ledger): array
    {
        $rows = $ledger->rows();
        $over = TechnicianPayouts::overShared($rows->reject(fn (array $row) => $row['share_paid'])->mapWithKeys(fn (array $row) => [$row['job']->id => $row['profit']])->all());
        $reviews = ReviewBonuses::present($rows->filter(fn (array $row) => ReviewBonuses::allowed($row['job']))->map(fn (array $row) => $row['job']->id)->values()->all());

        return $rows->map(fn (array $row) => [
            ...self::job($row),
            'url' => $row['job']->trashed() ? null : route('jobs.show', $row['job']),
            'revenue' => self::money($row['revenue']),
            'expenses' => self::money($row['expenses']),
            'profit' => self::money($row['profit']),
            'share' => $row['share'] === null ? null : self::money($row['share']),
            'share_type' => $row['share_type'],
            'share_value' => $row['share_value'] === null ? null : self::number($row['share_value']),
            // Typed for this job, not the technician's percent.
            'own_share' => $row['share_row'] !== null && ! $row['share_row']->is_auto,
            'can_change' => $row['assigned'] && ! $row['share_paid'],
            'missing' => TechnicianLedger::missingShare($row),
            'over' => isset($over[$row['job']->id]) ? self::number($over[$row['job']->id]) : null,
            'review' => $reviews[$row['job']->id] ?? null,
        ])->all();
    }

    /**
     * "Need to close": each job with the one thing it misses.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function needToClose(Collection $rows): array
    {
        return $rows->whereNotNull('todo')->map(fn (array $row) => [
            'job_id' => $row['job']->id,
            'number' => $row['job']->number,
            'date' => $row['date'],
            'customer' => $row['job']->customer?->display_name,
            'reason' => $row['todo']['reason'],
            'action_url' => $row['todo']['url'],
        ])->values()->all();
    }

    /**
     * The Owner's card of a technician.
     *
     * @return array<string, mixed>
     */
    public static function card(Membership $membership): array
    {
        $ledger = new TechnicianLedger($membership);
        $totals = $ledger->totals();
        $stats = TechnicianStats::for($ledger->rows());

        return [
            'id' => $membership->id,
            'name' => $membership->user->name,
            'is_active' => $membership->is_active,
            'percent' => self::percent($membership),
            'due' => $totals['ready'],
            // Something to settle: kept in the list after the technician left.
            'open' => $ledger->lines()->isNotEmpty(),
            'settlement' => self::result($ledger->settlement()),
            'ready' => self::money($totals['ready']),
            'waiting' => self::money($totals['waiting']),
            'waiting_count' => $totals['waiting_count'],
            'need_to_close' => $totals['need_to_close'],
            'jobs' => $stats['jobs']['count'] ?? 0,
            'reviews' => $stats['reviews']['count'] ?? 0,
        ];
    }

    public static function percent(Membership $membership): ?string
    {
        return $membership->payout_share_percent === null ? null : self::number((float) $membership->payout_share_percent);
    }

    /**
     * The card on Today: the technician's own two amounts.
     *
     * @return array{electronic: string, owes: string}
     */
    public static function today(Membership $membership): array
    {
        return self::result((new TechnicianLedger($membership, unpaidOnly: true))->settlement());
    }

    public static function money(int $minor): string
    {
        return Money::format($minor, currentCompany()->currency, currentCompany()->locale);
    }

    private static function amount(int $minor): ?string
    {
        return $minor === 0 ? null : self::money($minor);
    }

    /** "42.5", "41". */
    public static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
