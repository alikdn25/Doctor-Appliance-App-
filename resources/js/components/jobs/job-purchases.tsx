import { router } from '@inertiajs/react';
import { Copy } from 'lucide-react';
import { useState } from 'react';
import { useMoney } from '@/components/billing/money';
import { buyerValue, WhoPaid } from '@/components/billing/who-paid';
import type { Buyers } from '@/components/billing/who-paid';
import { Money } from '@/components/cabinet/money-row';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTrans } from '@/lib/i18n';
import { buyer as buyerRoute, removeDuplicate } from '@/routes/jobs/purchases';

type PurchaseKey = { type: 'expense' | 'invoice' | 'cost'; id: number };

/** Something bought for the job, on whatever screen it was entered, and who paid for it. */
export type Purchase = PurchaseKey & {
    description: string;
    amount: number;
    currency: string;
    /** The invoice it is on. */
    where: string | null;
    paid_by: number | null;
    paid_by_label: string | null;
    unknown: boolean;
    paid_out: boolean;
    can_change: boolean;
};

/** The job's money for the Owner: what the shares are counted from, and what each technician gets. */
export type JobSettlementData = {
    revenue: string;
    costs: string;
    profit: string;
    people: {
        name: string;
        percent: string | null;
        share: string | null;
        parts: string | null;
        paid_out: boolean;
    }[];
};

/** "Paid by Anton", "Paid by company", "Who paid?" with the answer, or "Paid out". A tap changes it until the payout. */
export function PurchaseBuyer({
    jobId,
    purchase,
    buyers,
}: {
    jobId: number;
    purchase: Purchase;
    buyers: Buyers;
}) {
    const t = useTrans();
    const [open, setOpen] = useState(false);
    const canChange = purchase.can_change && buyers.people.length > 0;
    const save = (value: number | null) =>
        router.put(
            buyerRoute({ job: jobId, type: purchase.type, id: purchase.id })
                .url,
            { paid_by: buyerValue(value) },
            { preserveScroll: true, onSuccess: () => setOpen(false) },
        );

    if (canChange && (open || purchase.unknown)) {
        return (
            <span className="block space-y-1 pt-1">
                <WhoPaid
                    id={`buyer-${purchase.type}-${purchase.id}`}
                    buyers={buyers}
                    value={purchase.paid_by}
                    ask={purchase.unknown}
                    label={false}
                    onChange={save}
                />
                {purchase.unknown && (
                    <span className="block text-xs text-muted-foreground">
                        {t('expenses.buyer.ask_hint')}
                    </span>
                )}
            </span>
        );
    }

    return (
        <span
            className="flex flex-wrap items-center gap-2 text-xs"
            data-test="purchase-buyer"
        >
            {canChange ? (
                <button
                    type="button"
                    className="min-h-9 font-semibold text-primary"
                    onClick={() => setOpen(true)}
                    data-test="purchase-buyer-change"
                >
                    {purchase.paid_by_label ?? t('expenses.buyer.ask')}
                </button>
            ) : (
                <span className="text-muted-foreground">
                    {purchase.paid_by_label ?? t('expenses.buyer.ask')}
                </span>
            )}
            {purchase.paid_out && (
                <span
                    className="da-chip rounded-full px-2 py-0.5 font-semibold"
                    data-test="purchase-paid-out"
                >
                    {t('expenses.buyer.paid_out')}
                </span>
            )}
        </span>
    );
}

/** "Same part entered twice?": the same amount on two screens. Nothing is refused; "Remove one" counts it once. */
export function DuplicatePurchases({
    jobId,
    pairs,
    purchases,
}: {
    jobId: number;
    pairs: [PurchaseKey, PurchaseKey][];
    purchases: Purchase[];
}) {
    const t = useTrans();
    const money = useMoney();
    const [open, setOpen] = useState<[Purchase, Purchase] | null>(null);
    const [busy, setBusy] = useState(false);
    const find = (key: PurchaseKey) =>
        purchases.find((p) => p.type === key.type && p.id === key.id);
    const place = (p: Purchase) =>
        p.type === 'invoice'
            ? t('expenses.duplicate.in_invoice', { number: p.where ?? '' })
            : t(
                  p.type === 'expense'
                      ? 'expenses.duplicate.in_expenses'
                      : 'expenses.duplicate.in_costs',
              );
    const remove = (gone: Purchase, kept: Purchase) =>
        router.post(
            removeDuplicate(jobId).url,
            {
                type: gone.type,
                id: gone.id,
                keep_type: kept.type,
                keep_id: kept.id,
            },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onSuccess: () => setOpen(null),
            },
        );

    return (
        <>
            {pairs.map(([a, b]) => {
                const pair = [find(a), find(b)];

                if (!pair[0] || !pair[1]) {
                    return null;
                }

                return (
                    <div
                        key={`${a.type}-${a.id}-${b.type}-${b.id}`}
                        className="da-raised space-y-2 rounded-2xl p-3 ring-2 ring-amber-400"
                        role="status"
                        data-test="purchase-duplicate"
                    >
                        <p className="flex items-center gap-2 font-semibold">
                            <Copy className="size-4 text-amber-700" />
                            {t('expenses.duplicate.title')}
                        </p>
                        <p className="text-xs text-muted-foreground">
                            {pair[0].description} ·{' '}
                            {money(pair[0].amount, pair[0].currency)}.{' '}
                            {t('expenses.duplicate.text')}
                        </p>
                        <Button
                            variant="outline"
                            className="w-full"
                            onClick={() =>
                                setOpen(pair as [Purchase, Purchase])
                            }
                            data-test="purchase-duplicate-remove"
                        >
                            {t('expenses.duplicate.action')}
                        </Button>
                    </div>
                );
            })}
            <Dialog
                open={open !== null}
                onOpenChange={(on) => !on && setOpen(null)}
            >
                <DialogContent className="sm:max-w-sm">
                    <DialogHeader>
                        <DialogTitle>
                            {t('expenses.duplicate.pick')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('expenses.duplicate.pick_hint')}
                        </DialogDescription>
                    </DialogHeader>
                    {open?.map((p, i) => (
                        <div
                            key={p.type}
                            className="da-raised flex items-center gap-3 rounded-2xl p-3 text-sm"
                        >
                            <span className="min-w-0 flex-1">
                                <span className="block font-semibold">
                                    {place(p)}
                                </span>
                                <span className="block truncate text-xs text-muted-foreground">
                                    {p.description} ·{' '}
                                    {money(p.amount, p.currency)} ·{' '}
                                    {p.paid_by_label}
                                </span>
                            </span>
                            <Button
                                variant="outline"
                                disabled={busy || !p.can_change}
                                onClick={() => remove(p, open[1 - i])}
                                data-test={`duplicate-remove-${p.type}`}
                            >
                                {t('expenses.duplicate.remove')}
                            </Button>
                        </div>
                    ))}
                </DialogContent>
            </Dialog>
        </>
    );
}

/** The job's settlement for the Owner: invoice without taxes, less the parts, profit; then each technician. */
export function JobSettlementCard({
    settlement,
}: {
    settlement: JobSettlementData;
}) {
    const t = useTrans();

    return (
        <section
            className="da-card space-y-2 p-3 text-sm"
            data-test="job-settlement"
        >
            <h3 className="font-semibold">{t('cash.job.title')}</h3>
            <dl className="grid gap-1">
                <Money
                    label={t('cash.job.revenue')}
                    value={settlement.revenue}
                />
                <Money
                    label={t('cash.job.costs')}
                    value={`− ${settlement.costs}`}
                />
                <Money
                    label={t('cash.job.profit')}
                    value={settlement.profit}
                    strong
                />
            </dl>
            {settlement.people.map((person, i) => (
                <div
                    key={i}
                    className="grid gap-1 border-t border-border/60 pt-2"
                    data-test="job-settlement-person"
                >
                    <p className="flex items-center justify-between gap-2 font-semibold">
                        {person.name}
                        {person.paid_out && (
                            <span className="da-chip rounded-full px-2 py-0.5 text-xs">
                                {t('expenses.buyer.paid_out')}
                            </span>
                        )}
                    </p>
                    <dl className="grid gap-1">
                        <Money
                            label={
                                person.percent === null
                                    ? t('cash.job.share')
                                    : t('cash.job.share_percent', {
                                          percent: person.percent,
                                      })
                            }
                            value={person.share ?? '—'}
                            strong
                        />
                        <Money
                            label={t('cash.job.parts', { name: person.name })}
                            value={person.parts ?? '—'}
                            strong={person.parts !== null}
                        />
                    </dl>
                </div>
            ))}
        </section>
    );
}
