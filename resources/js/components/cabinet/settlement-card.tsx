import { Link, router, useForm } from '@inertiajs/react';
import { Banknote, ChevronRight, HandCoins } from 'lucide-react';
import { useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { normalizeNumber } from '@/components/billing/money';
import { Money } from '@/components/cabinet/money-row';
import type {
    Cabinet,
    HandedOver,
    Settlement,
    SettlementResult,
} from '@/components/cabinet/types';
import { FormField } from '@/components/form-field';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DateText } from '@/components/ui/date-text';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import {
    Sheet,
    SheetContent,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useTrans } from '@/lib/i18n';
import { newKey } from '@/lib/request-key';
import { cn } from '@/lib/utils';
import { destroy, store } from '@/routes/technicians/cash';

type OwnerView = {
    member: { id: number; name: string };
    handedOver: HandedOver[];
    today: string;
};

/** The result in words, for the Owner (with the technician's name) or for the technician. Never red. */
export function ResultText({
    result,
    name,
}: {
    result: SettlementResult;
    name?: string;
}) {
    const t = useTrans();

    return (
        <span
            className={cn(
                {
                    to_technician: 'text-[#116130]',
                    to_company: 'text-navy',
                    settled: 'text-muted-foreground',
                }[result.state],
            )}
        >
            {result.state === 'settled'
                ? t('cash.settlement.settled')
                : t(
                      `cash.settlement.${name === undefined ? 'mine' : 'owner'}.${result.state}`,
                      { name: name ?? '', amount: result.amount },
                  )}
        </span>
    );
}

/**
 * The settlement with a technician (December 26 task), the same card for the Owner (Overview and Payouts) and in My
 * cabinet: the share to pay out, the cash in hand (a tap lists the jobs) and the result. The Owner also notes "Cash
 * handed over" here and undoes a wrong entry in the list.
 */
export function SettlementCard({
    cabinet,
    owner,
}: {
    cabinet: Cabinet;
    owner?: OwnerView;
}) {
    const t = useTrans();
    const { settlement } = cabinet;
    const [listOpen, setListOpen] = useState(false);
    const [handOver, setHandOver] = useState(false);
    const parts = (['shares', 'bonuses', 'reimbursements'] as const).filter(
        (part) => cabinet.ready_parts[part],
    );

    return (
        <section className="da-card space-y-3 p-4" data-test="settlement-card">
            <p
                className="text-2xl leading-tight font-bold [overflow-wrap:anywhere]"
                data-test="settlement-result"
            >
                <ResultText result={settlement} name={owner?.member.name} />
            </p>
            <div className="space-y-1">
                <div className="flex items-baseline justify-between gap-3">
                    <h2 className="text-sm font-medium">
                        {t(
                            owner
                                ? 'cash.settlement.their_share'
                                : 'cash.settlement.my_share',
                        )}
                    </h2>
                    <span
                        className="text-lg font-bold tabular-nums"
                        data-test="cabinet-ready"
                    >
                        {settlement.share}
                    </span>
                </div>
                {parts.length > 1 && (
                    <dl className="space-y-1 text-sm">
                        {parts.map((part) => (
                            <Money
                                key={part}
                                label={t(`cabinet.ready_parts.${part}`)}
                                value={cabinet.ready_parts[part] ?? ''}
                            />
                        ))}
                    </dl>
                )}
            </div>
            <button
                type="button"
                className="da-raised da-press flex min-h-14 w-full items-center gap-3 rounded-2xl px-3 text-left"
                onClick={() => setListOpen(true)}
                data-test="cash-in-hand"
            >
                <Banknote
                    className="size-5 shrink-0 text-[#116130]"
                    aria-hidden="true"
                />
                <span className="min-w-0 flex-1 text-sm font-medium">
                    {t('cash.settlement.in_hand')}
                </span>
                <span className="text-lg font-bold tabular-nums">
                    {settlement.cash}
                </span>
                <ChevronRight
                    className="size-5 shrink-0 text-muted-foreground"
                    aria-hidden="true"
                />
            </button>
            {owner && settlement.cash_minor > 0 && (
                <Button
                    variant="outline"
                    className="h-12 w-full"
                    onClick={() => setHandOver(true)}
                    data-test="cash-handed-over"
                >
                    <HandCoins /> {t('cash.handed_over.action')}
                </Button>
            )}

            <CashList
                open={listOpen}
                onOpenChange={setListOpen}
                settlement={settlement}
                owner={owner}
            />
            {owner && (
                <Dialog open={handOver} onOpenChange={setHandOver}>
                    <DialogContent
                        className="sm:max-w-sm"
                        aria-describedby={undefined}
                    >
                        <DialogHeader>
                            <DialogTitle>
                                {t('cash.handed_over.action')}
                            </DialogTitle>
                        </DialogHeader>
                        <HandOverForm
                            memberId={owner.member.id}
                            amount={settlement.cash_input}
                            today={owner.today}
                            onDone={() => setHandOver(false)}
                        />
                    </DialogContent>
                </Dialog>
            )}
        </section>
    );
}

function CashList({
    open,
    onOpenChange,
    settlement,
    owner,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    settlement: Settlement;
    owner?: OwnerView;
}) {
    const t = useTrans();
    const [undo, setUndo] = useState<HandedOver | null>(null);
    const [busy, setBusy] = useState(false);

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent
                side="bottom"
                className="mx-auto flex max-h-[85dvh] max-w-xl flex-col gap-3 overflow-y-auto rounded-t-3xl p-4 pb-[calc(1rem+env(safe-area-inset-bottom))]"
                aria-describedby={undefined}
                data-test="cash-list"
            >
                <SheetHeader className="p-0 pr-8">
                    <SheetTitle>
                        {t('cash.settlement.in_hand')} · {settlement.cash}
                    </SheetTitle>
                </SheetHeader>
                {settlement.lines.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('cash.settlement.empty')}
                    </p>
                ) : (
                    <ul className="space-y-2">
                        {settlement.lines.map((line, index) => {
                            const body = (
                                <>
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate font-semibold">
                                            {line.customer ??
                                                (line.number === null
                                                    ? t('cash.settlement.other')
                                                    : `#${line.number}`)}
                                        </span>
                                        <span className="block text-xs text-muted-foreground">
                                            <DateText
                                                value={line.date}
                                                format="date-only"
                                            />
                                            {line.number !== null &&
                                                ` · #${line.number}`}
                                        </span>
                                    </span>
                                    <span className="font-bold tabular-nums">
                                        {line.amount}
                                    </span>
                                </>
                            );
                            const look =
                                'da-card flex min-h-14 items-center gap-3 p-3';

                            return (
                                <li key={index} data-test="cash-line">
                                    {line.url ? (
                                        <Link
                                            href={line.url}
                                            className={`${look} da-press`}
                                        >
                                            {body}
                                        </Link>
                                    ) : (
                                        <div className={look}>{body}</div>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                )}
                {owner && owner.handedOver.length > 0 && (
                    <>
                        <h3 className="text-sm font-semibold">
                            {t('cash.handed_over.list')}
                        </h3>
                        <ul className="space-y-2">
                            {owner.handedOver.map((entry) => (
                                <li
                                    key={entry.id}
                                    className="da-card flex min-h-14 items-center gap-3 p-3"
                                    data-test="handed-over-row"
                                >
                                    <span className="min-w-0 flex-1">
                                        <span className="block font-semibold tabular-nums">
                                            {entry.amount}
                                        </span>
                                        <span className="block text-xs [overflow-wrap:anywhere] text-muted-foreground">
                                            <DateText
                                                value={entry.date}
                                                format="date-only"
                                            />
                                            {entry.note && ` · ${entry.note}`}
                                        </span>
                                    </span>
                                    <Button
                                        variant="tertiary"
                                        size="sm"
                                        onClick={() => setUndo(entry)}
                                        data-test="handed-over-undo"
                                    >
                                        {t('cash.handed_over.undo')}
                                    </Button>
                                </li>
                            ))}
                        </ul>
                        <ConfirmDialog
                            open={undo !== null}
                            onOpenChange={(on) => !on && setUndo(null)}
                            title={t('cash.handed_over.undo_title', {
                                amount: undo?.amount ?? '',
                            })}
                            description={t('cash.handed_over.undo_text', {
                                name: owner.member.name,
                            })}
                            confirmLabel={t('cash.handed_over.undo')}
                            processing={busy}
                            onConfirm={() =>
                                undo &&
                                router.delete(
                                    destroy([owner.member.id, undo.id]).url,
                                    {
                                        preserveScroll: true,
                                        preserveState: true,
                                        onStart: () => setBusy(true),
                                        onFinish: () => {
                                            setBusy(false);
                                            setUndo(null);
                                        },
                                    },
                                )
                            }
                        />
                    </>
                )}
            </SheetContent>
        </Sheet>
    );
}

function HandOverForm({
    memberId,
    amount,
    today,
    onDone,
}: {
    memberId: number;
    /** Everything in hand. */
    amount: string;
    today: string;
    onDone: () => void;
}) {
    const t = useTrans();
    // One key per window: the same tap sent twice is saved once.
    const key = useRef(newKey());
    const form = useForm({ amount, date: today, note: '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            amount: normalizeNumber(data.amount),
            request_key: key.current,
        }));
        form.post(store(memberId).url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: onDone,
        });
    };

    return (
        <form onSubmit={submit} className="grid gap-3">
            <FormField
                id="handed-amount"
                label={t('cash.handed_over.amount')}
                error={form.errors.amount}
            >
                <Input
                    id="handed-amount"
                    inputMode="decimal"
                    className="text-lg font-bold tabular-nums"
                    value={form.data.amount}
                    onChange={(e) => form.setData('amount', e.target.value)}
                />
            </FormField>
            <FormField
                id="handed-date"
                label={t('cash.handed_over.date')}
                error={form.errors.date}
            >
                <Input
                    id="handed-date"
                    type="date"
                    max={today}
                    value={form.data.date}
                    onChange={(e) => form.setData('date', e.target.value)}
                />
            </FormField>
            <FormField
                id="handed-note"
                label={t('cash.handed_over.note')}
                error={form.errors.note}
            >
                <Input
                    id="handed-note"
                    maxLength={500}
                    value={form.data.note}
                    onChange={(e) => form.setData('note', e.target.value)}
                />
            </FormField>
            <Button
                type="submit"
                size="lg"
                loading={form.processing}
                disabled={form.processing}
                data-test="handed-over-save"
            >
                {t('cash.handed_over.action')}
            </Button>
        </form>
    );
}
