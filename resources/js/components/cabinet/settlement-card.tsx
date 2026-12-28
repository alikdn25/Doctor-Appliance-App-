import { Link, router, useForm } from '@inertiajs/react';
import { ChevronRight, HandCoins } from 'lucide-react';
import { useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { normalizeNumber } from '@/components/billing/money';
import { Money } from '@/components/cabinet/money-row';
import type {
    Cabinet,
    HandedOver,
    Settlement,
    SettlementLine,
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

/**
 * The two amounts, always both and of the same size: what goes by e-transfer and the cash to hand over. With the
 * technician's name for the Owner, without it for the technician. A debt is never red.
 */
export function SettlementAmounts({
    result,
    name,
    onOpen,
}: {
    result: SettlementResult;
    name?: string;
    /** Opens the jobs behind the amounts. */
    onOpen?: () => void;
}) {
    const t = useTrans();
    const who = name === undefined ? 'mine' : 'owner';

    return (
        <div className="grid gap-2">
            {(['electronic', 'owes'] as const).map((part) => {
                const body = (
                    <>
                        <span className="min-w-0 flex-1 text-sm leading-tight font-semibold [overflow-wrap:anywhere] text-foreground">
                            {t(`cash.settlement.${who}.${part}`, {
                                name: name ?? '',
                            })}
                            :
                        </span>
                        <span
                            className={cn(
                                'text-2xl leading-tight font-bold tabular-nums',
                                part === 'electronic'
                                    ? 'text-[#116130]'
                                    : 'text-navy',
                            )}
                        >
                            {result[part]}
                        </span>
                        {onOpen && (
                            <ChevronRight
                                className="size-5 shrink-0 text-muted-foreground"
                                aria-hidden="true"
                            />
                        )}
                    </>
                );
                const look =
                    'da-raised flex min-h-14 w-full items-center gap-2 rounded-2xl px-3 py-2 text-left';

                return onOpen ? (
                    <button
                        key={part}
                        type="button"
                        className={cn(look, 'da-press')}
                        onClick={onOpen}
                        data-test={`settlement-${part}`}
                    >
                        {body}
                    </button>
                ) : (
                    <span
                        key={part}
                        className={look}
                        data-test={`settlement-${part}`}
                    >
                        {body}
                    </span>
                );
            })}
        </div>
    );
}

/**
 * The settlement with a technician (December 28 task), the same card for the Owner (Overview and Payouts) and in My
 * cabinet: the two amounts (a tap lists the jobs) and what they are made of. The Owner also notes "Cash handed over"
 * here and undoes a wrong entry in the list.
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
    const name = owner?.member.name;
    const parts = (['shares', 'bonuses'] as const).filter(
        (part) => cabinet.ready_parts[part],
    );

    return (
        <section className="da-card space-y-3 p-4" data-test="settlement-card">
            <SettlementAmounts
                result={settlement}
                name={name}
                onOpen={() => setListOpen(true)}
            />
            <dl className="space-y-1 text-sm" data-test="settlement-parts">
                <Money
                    label={t(
                        owner
                            ? 'cash.settlement.their_share'
                            : 'cash.settlement.my_share',
                    )}
                    value={settlement.share}
                    strong
                />
                {parts.length > 1 &&
                    parts.map((part) => (
                        <div key={part} className="pl-3 text-xs">
                            <Money
                                label={t(`cabinet.ready_parts.${part}`)}
                                value={cabinet.ready_parts[part] ?? ''}
                            />
                        </div>
                    ))}
                <Money
                    label={t('cash.settlement.parts')}
                    value={settlement.parts}
                    strong
                />
                <Money
                    label={t('cash.settlement.collected')}
                    value={settlement.collected}
                    strong
                />
                {settlement.settled && (
                    <Money
                        label={t('cash.settlement.already')}
                        value={settlement.settled}
                        strong
                    />
                )}
                <Money
                    label={t(
                        `cash.settlement.${owner ? 'owner' : 'mine'}.keeps`,
                        { name: name ?? '' },
                    )}
                    value={settlement.keeps}
                    strong
                />
                {settlement.returned && (
                    <Money
                        label={t('cash.settlement.returned')}
                        value={settlement.returned}
                        strong
                    />
                )}
            </dl>
            {owner && settlement.has_cash && (
                <Button
                    variant="outline"
                    className="h-12 w-full"
                    onClick={() => setHandOver(true)}
                    data-test="cash-handed-over"
                >
                    <HandCoins /> {t('cash.handed_over.action')}
                </Button>
            )}

            <JobsSheet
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
                            member={owner.member}
                            settlement={settlement}
                            today={owner.today}
                            onDone={() => setHandOver(false)}
                        />
                    </DialogContent>
                </Dialog>
            )}
        </section>
    );
}

/** The amounts of a job, or of all of them. */
function LineSums({
    line,
}: {
    line: Omit<SettlementLine, 'date' | 'customer' | 'number' | 'url'>;
}) {
    const t = useTrans();

    return (
        <dl className="mt-2 grid gap-1 text-sm">
            <Money
                label={t('cash.settlement.line.collected')}
                value={line.collected}
            />
            {line.settled && (
                <Money
                    label={t('cash.settlement.line.already')}
                    value={line.settled}
                />
            )}
            <Money label={t('cash.settlement.line.keeps')} value={line.keeps} />
            <Money
                label={t('cash.settlement.line.owes')}
                value={line.owes}
                strong
            />
            {line.returned && (
                <Money
                    label={t('cash.settlement.line.returned')}
                    value={line.returned}
                />
            )}
            <Money
                label={t('cash.settlement.line.electronic')}
                value={line.electronic}
                strong
            />
        </dl>
    );
}

function JobsSheet({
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
                data-test="settlement-list"
            >
                <SheetHeader className="p-0 pr-8">
                    <SheetTitle>{t('cash.settlement.list')}</SheetTitle>
                </SheetHeader>
                {settlement.lines.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('cash.settlement.empty')}
                    </p>
                ) : (
                    <>
                        <div
                            className="da-raised rounded-2xl p-3"
                            data-test="settlement-total"
                        >
                            <p className="font-semibold">
                                {t('cash.settlement.total')}
                            </p>
                            <LineSums line={settlement} />
                        </div>
                        <ul className="space-y-2">
                            {settlement.lines.map((line, index) => {
                                const body = (
                                    <>
                                        <p className="truncate font-semibold">
                                            {line.customer ??
                                                (line.number === null
                                                    ? t('cash.settlement.other')
                                                    : `#${line.number}`)}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            <DateText
                                                value={line.date}
                                                format="date-only"
                                            />
                                            {line.number !== null &&
                                                ` · #${line.number}`}
                                        </p>
                                        <LineSums line={line} />
                                    </>
                                );

                                return (
                                    <li key={index} data-test="settlement-line">
                                        {line.url ? (
                                            <Link
                                                href={line.url}
                                                className="da-card da-press block p-3"
                                            >
                                                {body}
                                            </Link>
                                        ) : (
                                            <div className="da-card p-3">
                                                {body}
                                            </div>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    </>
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
    member,
    settlement,
    today,
    onDone,
}: {
    member: { id: number; name: string };
    settlement: Settlement;
    today: string;
    onDone: () => void;
}) {
    const t = useTrans();
    // One key per window: the same tap sent twice is saved once.
    const key = useRef(newKey());
    const form = useForm({
        // What the technician owes, not all the cash.
        amount: settlement.owes_input,
        date: today,
        note: '',
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            amount: normalizeNumber(data.amount),
            request_key: key.current,
        }));
        form.post(store(member.id).url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: onDone,
        });
    };

    return (
        <form onSubmit={submit} className="grid gap-3">
            <p className="text-sm text-muted-foreground">
                {t('cash.handed_over.hint', {
                    name: member.name,
                    amount: settlement.owes,
                })}
            </p>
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
