<?php

namespace App\Support\Payouts;

use App\Models\Membership;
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
    public static function view(TechnicianLedger $ledger): array
    {
        $totals = $ledger->totals();

        return [
            // A new value on every load: a screen restored by "back" sees it is an old one and loads again.
            'stamp' => Str::random(12),
            'ready' => self::money($totals['ready']),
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
     * The Owner's list: the money of every job, what can be changed, and what is ready for a payout.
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
            // The payout: what is ready now, in minor units, and since when.
            'payable' => self::payable($row),
            'due' => $row['due'],
            'share_due' => self::amount($row['share_due']),
            'bonus_due' => self::amount($row['bonus_due']),
            'reimbursement_due' => self::amount($row['reimbursement_due']),
            'ready_on' => $row['ready_on'],
        ])->all();
    }

    /** Ready for a payout; a share of $0 goes to the history with the others. */
    public static function payable(array $row): bool
    {
        return $row['due'] > 0 || ($row['share_ready'] && $row['share'] !== null);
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

    /** "Ready to be paid" on Today: the technician's own. */
    public static function readyToday(Membership $membership): string
    {
        return self::money((new TechnicianLedger($membership, unpaidOnly: true))->totals()['ready']);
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
    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
