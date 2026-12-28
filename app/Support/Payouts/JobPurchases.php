<?php

namespace App\Support\Payouts;

use App\Enums\InvoiceStatus;
use App\Enums\UserRole;
use App\Models\BusinessExpense;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JobCostItem;
use App\Models\ServiceJob;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Billing\CostAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Everything bought for a job, whatever screen it was entered on: "My expenses", the cost of an invoice line and the
 * costs on no invoice. The one source of who paid, of the money back to technicians and of "Same part entered twice?".
 *
 * Must run in a tenant context.
 */
class JobPurchases
{
    public const EXPENSE = 'expense';

    public const INVOICE = 'invoice';

    public const COST = 'cost';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * What a technician paid themselves, job by job (paid back already included).
     *
     * @return Collection<int, Collection<int, BusinessExpense|InvoiceItem|JobCostItem>> job id → purchases
     */
    public static function of(User $technician): Collection
    {
        $currency = currentCompany()->currency;
        $own = fn (Builder $q) => $q->where('paid_by_user_id', $technician->id);

        return collect()
            ->concat(BusinessExpense::query()->tap($own)->whereNotNull('service_job_id')->where('currency', $currency)->get())
            ->concat(JobCostItem::query()->tap($own)->where('currency', $currency)->get())
            ->concat(self::invoiceLines()->tap($own)->where('invoices.currency', $currency)->get())
            ->filter(fn (Model $p) => $p->technician_payout_id !== null || $p->totalPaid() > 0)
            ->groupBy('service_job_id');
    }

    /**
     * The job's purchases this person may see: the office every line, a technician what they entered or paid.
     *
     * @return Collection<int, BusinessExpense|InvoiceItem|JobCostItem>
     */
    public static function on(ServiceJob $job, User $user): Collection
    {
        $all = $user->hasRole(UserRole::Owner);
        $mine = fn (string $author) => fn (Builder $q) => $q->unless($all, fn (Builder $w) => $w->where(fn (Builder $x) => $x->where($author, $user->id)->orWhere('paid_by_user_id', $user->id)));

        return collect()
            ->concat(BusinessExpense::query()->where('service_job_id', $job->id)->tap($mine('created_by'))->with(['creator', 'buyer'])->orderBy('spent_on')->orderBy('id')->get())
            ->concat(self::invoiceLines()->where('invoices.service_job_id', $job->id)->where('unit_cost', '>', 0)->tap($mine('cost_owner_id'))->with(['buyer', 'invoice'])->orderBy('invoice_items.id')->get())
            ->concat(JobCostItem::query()->where('service_job_id', $job->id)->tap($mine('created_by'))->with('buyer')->orderBy('id')->get());
    }

    /**
     * @return Builder<InvoiceItem>
     */
    private static function invoiceLines(): Builder
    {
        return InvoiceItem::query()->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->whereNull('invoices.deleted_at')->whereNotNull('invoices.service_job_id')
            ->where(fn (Builder $q) => $q->where('invoices.status', '!=', InvoiceStatus::Void->value)->orWhereNotNull('technician_payout_id'))
            ->select('invoice_items.*', 'invoices.service_job_id', 'invoices.currency');
    }

    public static function type(Model $purchase): string
    {
        return match (true) {
            $purchase instanceof BusinessExpense => self::EXPENSE,
            $purchase instanceof InvoiceItem => self::INVOICE,
            default => self::COST,
        };
    }

    /**
     * One purchase with who paid for it, for the job page.
     *
     * @return array<string, mixed>
     */
    public static function present(Model $purchase, User $user): array
    {
        $unknown = $purchase instanceof BusinessExpense && $purchase->buyer_unknown;

        return [
            'type' => self::type($purchase),
            'id' => $purchase->id,
            'description' => (string) $purchase->description,
            'amount' => $purchase->totalPaid(),
            'currency' => $purchase->currency,
            'where' => $purchase instanceof InvoiceItem ? $purchase->invoice?->number : null,
            'paid_by' => $purchase->paid_by_user_id,
            'paid_by_label' => match (true) {
                $unknown => null,
                $purchase->paid_by_user_id === null => __('expenses.buyer.by_company'),
                default => __('expenses.buyer.by', ['name' => $purchase->buyer?->name ?? '—']),
            },
            'unknown' => $unknown,
            'paid_out' => $purchase->paidBack(),
            'can_change' => ! $purchase->paidBack() && self::canChange($user, $purchase),
        ];
    }

    /** The office changes any buyer; a technician only on what they entered. */
    private static function canChange(User $user, Model $purchase): bool
    {
        return $user->hasRole(UserRole::Owner, UserRole::Admin) || match (true) {
            $purchase instanceof InvoiceItem => CostAccess::owns($user, $purchase),
            default => $purchase->created_by === $user->id,
        };
    }

    public function setBuyer(ServiceJob $job, string $type, int $id, ?int $buyerId, User $user): void
    {
        DB::transaction(function () use ($job, $type, $id, $buyerId, $user) {
            $purchase = $this->find($job, $type, $id, $user);
            $this->write($job, $purchase, $buyerId);
        });
    }

    /**
     * "Remove one" of a part entered twice. A technician who paid for the removed one stays the buyer of the other, so
     * the money back is never lost with it.
     */
    public function removeDuplicate(ServiceJob $job, string $type, int $id, string $keepType, int $keepId, User $user): void
    {
        DB::transaction(function () use ($job, $type, $id, $keepType, $keepId, $user) {
            $removed = $this->find($job, $type, $id, $user);
            $kept = $this->find($job, $keepType, $keepId, $user, locked: false);
            abort_if($type === $keepType && $id === $keepId, 404);

            if ($removed->paid_by_user_id !== null && $kept->paid_by_user_id === null && ! $kept->paidBack()) {
                $this->write($job, $kept, $removed->paid_by_user_id);
            }
            if ($removed instanceof InvoiceItem) {
                // The line stays on the invoice; only its purchase cost goes.
                InvoiceItem::query()->whereKey($removed->id)->toBase()->update(['unit_cost' => null, 'supplier_taxes' => null, 'paid_by_user_id' => null]);
                $this->audit->record('job.cost_deleted', $job, ['description' => $removed->description, 'amount' => $removed->totalPaid(), 'currency' => $removed->currency]);
            } else {
                $removed->delete();
            }
        });
    }

    private function write(ServiceJob $job, Model $purchase, ?int $buyerId): void
    {
        $before = $purchase->paid_by_user_id;

        if ($purchase instanceof InvoiceItem) {
            if ($before !== $buyerId) {
                InvoiceItem::query()->whereKey($purchase->id)->toBase()->update(['paid_by_user_id' => $buyerId]);
                $this->logBuyer($job, (string) $purchase->description, $before, $buyerId);
            }

            return;
        }

        $purchase->paid_by_user_id = $buyerId;
        if ($purchase instanceof BusinessExpense) {
            $purchase->buyer_unknown = false;
        }
        $purchase->save();
    }

    /** Lines of an invoice are written again on every save, so their buyer is logged on the job. */
    public function logBuyer(ServiceJob $job, string $label, ?int $before, ?int $after): void
    {
        $this->audit->record('job.buyer_changed', $job, ['label' => $label, 'old' => ['paid_by_user_id' => $before], 'new' => ['paid_by_user_id' => $after]]);
    }

    private function find(ServiceJob $job, string $type, int $id, User $user, bool $locked = true): BusinessExpense|InvoiceItem|JobCostItem
    {
        $purchase = match ($type) {
            self::EXPENSE => BusinessExpense::query()->where('service_job_id', $job->id)->lockForUpdate()->findOrFail($id),
            self::COST => JobCostItem::query()->where('service_job_id', $job->id)->lockForUpdate()->findOrFail($id),
            self::INVOICE => InvoiceItem::query()->whereIn('invoice_id', Invoice::query()->where('service_job_id', $job->id)->select('id'))->with('invoice')->lockForUpdate()->findOrFail($id),
            default => abort(404),
        };
        abort_unless(self::canChange($user, $purchase), 403);
        if ($purchase instanceof InvoiceItem) {
            $purchase->currency = $purchase->invoice->currency;
        }
        if ($locked) {
            $purchase->assertNotPaidBack();
        }

        return $purchase;
    }

    /**
     * "Same part entered twice?": the same amount entered on two different screens. Only pointed out, never refused.
     *
     * @param  Collection<int, BusinessExpense|InvoiceItem|JobCostItem>  $purchases
     * @return list<array{0: array{type: string, id: int}, 1: array{type: string, id: int}}>
     */
    public static function duplicates(Collection $purchases): array
    {
        $pairs = [];
        $used = [];
        $list = $purchases->filter(fn (Model $p) => $p->totalPaid() > 0)->values();

        foreach ($list as $i => $a) {
            foreach ($list->slice($i + 1) as $j => $b) {
                if (isset($used[$i]) || isset($used[$j]) || self::type($a) === self::type($b) || $a->currency !== $b->currency
                    || ($a->paidBack() && $b->paidBack())
                    || array_intersect(self::amounts($a), self::amounts($b)) === []) {
                    continue;
                }
                $used[$i] = $used[$j] = true;
                $pairs[] = array_map(fn (Model $p) => ['type' => self::type($p), 'id' => $p->id], [$a, $b]);
            }
        }

        return $pairs;
    }

    /**
     * The amount with and without its taxes: one entry may have the tax split off and the other not.
     *
     * @return list<int>
     */
    private static function amounts(Model $purchase): array
    {
        return array_values(array_unique([
            $purchase->totalPaid(),
            $purchase instanceof BusinessExpense ? (int) $purchase->amount : (int) round((float) $purchase->quantity * (int) $purchase->unit_cost),
        ]));
    }
}
