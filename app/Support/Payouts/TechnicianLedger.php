<?php

namespace App\Support\Payouts;

use App\Enums\InvoiceStatus;
use App\Enums\JobStatus;
use App\Enums\VisitStatus;
use App\Models\BusinessExpense;
use App\Models\Invoice;
use App\Models\JobVisit;
use App\Models\Membership;
use App\Models\ServiceJob;
use App\Models\TechnicianPayoutShare;
use App\Models\TechnicianReviewBonus;
use App\Models\User;
use App\Support\Billing\CashOnHand;
use App\Support\Billing\JobProfit;
use App\Support\Locale\Currencies;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Every job of one technician with its money: the one source of the technician's cabinet, the Owner's cabinet, the
 * payouts and the statistics, so they never disagree. Amounts are in minor units of the company currency.
 *
 * - Share = the percent of the job's profit (invoices without taxes − costs), or an amount typed by the Owner. Without a
 *   share of its own a job counts with the technician's percent. A paid-out job keeps its frozen amounts.
 * - The share and the money back for parts are ready once the customer has paid and the job is closed (or the Owner typed
 *   its share). A job closed with nothing to charge gives back the parts at once. A bonus is ready at once.
 * - What is paid out is marked piece by piece (share, bonus, expenses), so a bonus or a receipt added after the payout
 *   goes into the next one.
 *
 * Must run in a tenant context.
 *
 * @phpstan-type Row array{
 *     job: ServiceJob, assigned: bool, finished: bool, status: string, date: string|null, earned_on: string|null,
 *     ready_on: string|null, customer_paid: bool, waiting: bool, todo: array{reason: string, url: string}|null,
 *     revenue: int, expenses: int, profit: int, share_row: TechnicianPayoutShare|null, share_paid: bool,
 *     share_type: string|null, share_value: float|null, share: int|null, share_due: int, share_ready: bool,
 *     bonus: TechnicianReviewBonus|null, bonus_due: int, reimbursement: int, reimbursement_due: int,
 *     due_expenses: Collection<int, BusinessExpense>, due: int
 * }
 */
class TechnicianLedger
{
    public const READY = 'ready';

    public const PAID_OUT = 'paid_out';

    public const WAITING = 'waiting';

    public const TODO = 'todo';

    public const NO_CHARGE = 'no_charge';

    public const OPEN = 'open';

    /** @var Collection<int, array<string, mixed>>|null */
    private ?Collection $rows = null;

    private ?CashOnHand $cash = null;

    public readonly User $technician;

    /**
     * @param  bool  $unpaidOnly  Leaves out the jobs paid out in full (Today's card needs only the open ones).
     */
    public function __construct(public readonly Membership $membership, private readonly bool $unpaidOnly = false)
    {
        $this->technician = $membership->user;
    }

    /**
     * @return Collection<int, array<string, mixed>> Newest first
     */
    public function rows(): Collection
    {
        return $this->rows ??= $this->build();
    }

    /**
     * What the payout would pay now, and what is on its way.
     *
     * @return array{ready: int, shares: int, bonuses: int, reimbursements: int, waiting: int, waiting_count: int, need_to_close: int, missing: int}
     */
    public function totals(): array
    {
        $rows = $this->rows();
        $waiting = $rows->where('waiting', true);

        return [
            'ready' => (int) $rows->sum('due'),
            'shares' => (int) $rows->sum('share_due'),
            'bonuses' => (int) $rows->sum('bonus_due'),
            'reimbursements' => (int) $rows->sum('reimbursement_due'),
            'waiting' => (int) $waiting->sum('share'),
            'waiting_count' => $waiting->count(),
            'need_to_close' => $rows->whereNotNull('todo')->count(),
            'missing' => $rows->filter(fn (array $row) => self::missingShare($row))->count(),
        ];
    }

    public function cash(): CashOnHand
    {
        return $this->cash ??= new CashOnHand($this->technician);
    }

    /**
     * The settlement (December 26 task), the one calculation of every screen and of the payout: to pay out minus the cash
     * the technician has. Above zero the company owes the technician, below zero the technician owes the company.
     *
     * @return array{share: int, cash: int, balance: int}
     */
    public function settlement(): array
    {
        $share = (int) $this->rows()->sum('due');
        $cash = $this->cash()->total();

        return ['share' => $share, 'cash' => $cash, 'balance' => $share - $cash];
    }

    /** Paid by the customer and closed, but there is no share to count. */
    public static function missingShare(array $row): bool
    {
        return $row['share_ready'] && $row['share'] === null && $row['assigned'];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function build(): Collection
    {
        $company = currentCompany();
        $userId = $this->technician->id;
        $today = CarbonImmutable::now($company->timezone)->startOfDay();

        $shares = TechnicianPayoutShare::query()->where('user_id', $userId)->with('payout')->get()->keyBy('service_job_id');
        $bonuses = TechnicianReviewBonus::query()->where('user_id', $userId)->where('currency', $company->currency)->get()->keyBy('service_job_id');
        $expenses = BusinessExpense::query()->where('created_by', $userId)->whereNotNull('service_job_id')->where('currency', $company->currency)
            ->where(fn (Builder $q) => $q->where('paid_by_technician', true)->orWhereNotNull('technician_payout_id'))->get()->groupBy('service_job_id');

        $paidOut = $shares->whereNotNull('technician_payout_id')->keys();
        $openBonuses = $bonuses->filter(fn (TechnicianReviewBonus $b) => $b->technician_payout_id === null && (int) $b->amount > 0)->keys();
        $openExpenses = $expenses->filter(fn (Collection $list) => $list->contains(fn (BusinessExpense $e) => $e->technician_payout_id === null))->keys();
        $assigned = ServiceJob::query()->assignedTo($this->technician)->pluck('id')->flip();

        $jobs = ServiceJob::withTrashed()
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $own) => $own->whereNull('deleted_at')->whereIn('id', $assigned->keys())
                    ->where(fn (Builder $s) => $s->whereNotIn('status', [JobStatus::Cancelled->value, JobStatus::Draft->value])->orWhereIn('id', $openExpenses)))
                // Paid out before, or with a bonus: kept even when the job was given to somebody else or deleted.
                ->orWhereIn('id', $paidOut)
                ->orWhereIn('id', $bonuses->keys()))
            ->when($this->unpaidOnly, fn (Builder $q) => $q->whereNotIn('id', $paidOut->diff($openBonuses)->diff($openExpenses)))
            ->with(['customer', 'visits', 'invoices' => fn ($q) => $q->where('status', '!=', InvoiceStatus::Void->value)])
            ->get();

        $money = JobProfit::many($jobs->reject(fn (ServiceJob $job) => $paidOut->contains($job->id))->modelKeys());

        return $jobs->map(fn (ServiceJob $job) => $this->row(
            $job, $assigned->has($job->id), $money[$job->id] ?? null, $shares->get($job->id), $bonuses->get($job->id),
            $expenses->get($job->id) ?? collect(), $today,
        ))->sortByDesc(fn (array $row) => sprintf('%s-%010d', $row['date'] ?? '0000-00-00', $row['job']->id))->values();
    }

    /**
     * @param  array{revenue: int, cost: int}|null  $money
     * @param  Collection<int, BusinessExpense>  $expenses
     * @return array<string, mixed>
     */
    private function row(ServiceJob $job, bool $assigned, ?array $money, ?TechnicianPayoutShare $share, ?TechnicianReviewBonus $bonus, Collection $expenses, CarbonImmutable $today): array
    {
        // Paid out before (even if the job was given to someone else since); otherwise only for the job's own people.
        $sharePaid = $share?->technician_payout_id !== null;
        $share = $sharePaid || $assigned ? $share : null;
        $finished = $job->isFinished() || $job->status === JobStatus::Cancelled;

        // An empty draft invoice bills nothing.
        $billed = $job->invoices->filter(fn (Invoice $i) => $i->total > 0);
        $owed = $billed->contains(fn (Invoice $i) => $i->balance > 0 && $i->status !== InvoiceStatus::Refunded);
        $customerPaid = ! $owed && $billed->contains(fn (Invoice $i) => $i->amount_paid > 0);
        $paidAt = $customerPaid ? ($billed->max('paid_at') ?? $job->closed_at ?? $billed->max('updated_at')) : null;

        $revenue = $sharePaid ? (int) $share->revenue : (int) ($money['revenue'] ?? 0);
        $cost = $sharePaid ? (int) $share->expenses : (int) ($money['cost'] ?? 0);

        $percent = $this->membership->payout_share_percent;
        $type = $share?->share_type ?? ($assigned && $percent !== null ? TechnicianPayoutShare::PERCENT : null);
        $value = $share !== null ? (float) $share->share_value : ($type !== null ? (float) $percent : null);
        $amount = $sharePaid ? (int) $share->share_amount : self::shareAmount($type, $value, $revenue - $cost);

        $shareReady = ! $sharePaid && $customerPaid && ($finished || $share !== null);
        $shareDue = $shareReady ? (int) $amount : 0;
        $bonusDue = $bonus !== null && $bonus->technician_payout_id === null ? (int) $bonus->amount : 0;

        $todo = $assigned ? NeedToClose::for($job, $today) : null;
        $nothingToPay = $finished && ! $owed && ! $customerPaid && $todo === null;
        [$back, $paidBack] = $expenses->partition(fn (BusinessExpense $e) => $e->technician_payout_id === null);
        $openBack = (int) $back->sum(fn (BusinessExpense $e) => $e->total());
        $backDue = $sharePaid || $shareReady || $nothingToPay ? $openBack : 0;
        $due = $shareDue + $bonusDue + $backDue;

        $status = match (true) {
            $sharePaid => $due > 0 ? self::READY : self::PAID_OUT,
            $shareReady => self::READY,
            $todo !== null => self::TODO,
            $owed => self::WAITING,
            $nothingToPay => match (true) {
                $due > 0 => self::READY,
                $paidBack->isNotEmpty() || $bonus?->technician_payout_id !== null => self::PAID_OUT,
                default => self::NO_CHARGE,
            },
            default => self::OPEN,
        };

        $closedOn = self::day($job->closed_at ?? $job->completed_at, $today);
        $visitOn = self::day($job->visits->reject(fn (JobVisit $v) => $v->status === VisitStatus::Cancelled)->max('scheduled_start'), $today);
        $bonusOn = $bonus === null ? null : ($bonus->received_on?->toDateString() ?? self::day($bonus->created_at, $today));

        return [
            'job' => $job,
            'assigned' => $assigned,
            'finished' => $finished,
            'status' => $status,
            'date' => $closedOn ?? $visitOn ?? $job->planned_date?->toDateString() ?? self::day($job->created_at, $today),
            // The day the job was closed, for the records.
            'earned_on' => $share?->earned_on?->toDateString() ?? $closedOn ?? self::day($paidAt, $today) ?? $share?->payout?->paid_on->toDateString(),
            // The day the money became ready, for the period filter of Payouts.
            'ready_on' => match (true) {
                $shareReady => self::day($paidAt, $today),
                $bonusDue > 0 => $bonusOn,
                default => $back->max('spent_on')?->toDateString() ?? $closedOn,
            },
            'customer_paid' => $customerPaid,
            'waiting' => $owed && ! $sharePaid && $status === self::WAITING,
            'todo' => $todo,
            'revenue' => $revenue,
            'expenses' => $cost,
            'profit' => $revenue - $cost,
            'share_row' => $share,
            'share_paid' => $sharePaid,
            'share_type' => $type,
            'share_value' => $value,
            'share' => $amount,
            'share_ready' => $shareReady,
            'share_due' => $shareDue,
            'bonus' => $bonus,
            'bonus_due' => $bonusDue,
            'reimbursement' => $openBack + (int) $paidBack->sum(fn (BusinessExpense $e) => $e->reimbursed_amount ?? $e->total()),
            'reimbursement_due' => $backDue,
            'due_expenses' => $backDue > 0 ? $back->values() : collect(),
            'due' => $due,
        ];
    }

    /**
     * A percent of the profit (never below zero) or the amount typed, in minor units.
     */
    public static function shareAmount(?string $type, ?float $value, int $profit): ?int
    {
        return match ($type) {
            null => null,
            TechnicianPayoutShare::PERCENT => max(0, (int) round($profit * (float) $value / 100)),
            default => (int) round((float) $value * Currencies::factor(currentCompany()->currency)),
        };
    }

    private static function day(mixed $at, CarbonImmutable $today): ?string
    {
        return $at instanceof CarbonInterface ? $at->setTimezone($today->timezone)->toDateString() : null;
    }
}
