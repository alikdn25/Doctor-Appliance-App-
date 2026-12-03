import { Head, Link, router, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useEffect, useState } from 'react';
import { FormField } from '@/components/form-field';
import { ScreenHeader } from '@/components/screen-header';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import { SegmentedControl } from '@/components/ui/segmented-control';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { index as teamIndex, payouts } from '@/routes/team';
import { share as saveShare, store as payOut } from '@/routes/team/payouts';
import type { Option } from '@/types';

type Row = {
    job_id: number;
    number: number;
    url: string;
    paid_on: string;
    customer: string | null;
    revenue_formatted: string;
    expenses_formatted: string;
    profit_formatted: string;
    has_share: boolean;
    share_type: 'percent' | 'amount' | null;
    share_value: string | null;
    share_amount_formatted: string | null;
    reimbursement: number;
    reimbursement_formatted: string;
};

type HistoryRow = {
    id: number;
    paid_on: string;
    amount: string;
    method_label: string;
    jobs: { number: number | null; share: string; reimbursement: string }[];
};

type Props = {
    member: { id: number; name: string };
    period: { from: string; to: string };
    pending: {
        rows: Row[];
        total: number;
        total_formatted: string;
        missing: number;
    };
    history: HistoryRow[];
    methods: Option[];
    currency: string;
    today: string;
};

/**
 * Team → technician → Payouts (Owner only): paid jobs not paid out yet, the share typed per job (% of profit or an
 * amount), "To pay out" = shares + the expenses the technician paid, and "Paid out", which moves them to History.
 */
export default function Payouts({
    member,
    period,
    pending,
    history,
    methods,
    today,
}: Props) {
    const t = useTrans();
    const [tab, setTab] = useState<'pending' | 'history'>('pending');
    const [paying, setPaying] = useState(false);
    const withShare = pending.rows.filter((r) => r.has_share);
    const form = useForm({
        paid_on: today,
        amount: '',
        method: 'e_transfer',
    });

    const changePeriod = (from: string, to: string) =>
        router.get(
            payouts(member.id).url,
            { from, to },
            { preserveScroll: true, preserveState: true },
        );

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            amount: data.amount === '' ? null : data.amount,
            job_ids: withShare.map((r) => r.job_id),
            from: period.from,
            to: period.to,
        }));
        form.post(payOut(member.id).url, {
            preserveScroll: true,
            onSuccess: () => {
                setPaying(false);
                form.reset('amount');
            },
        });
    };

    return (
        <>
            <Head title={t('payouts.title')} />
            <ScreenHeader
                title={`${t('payouts.title')} · ${member.name}`}
                back={teamIndex()}
            />
            <div className="space-y-4 p-4">
                <SegmentedControl
                    label={t('payouts.title')}
                    value={tab}
                    onChange={setTab}
                    options={[
                        { value: 'pending', label: t('payouts.pending') },
                        { value: 'history', label: t('payouts.history') },
                    ]}
                />

                {tab === 'pending' ? (
                    <>
                        <div className="grid grid-cols-2 gap-2">
                            <FormField id="from" label={t('payouts.from')}>
                                <Input
                                    id="from"
                                    type="date"
                                    value={period.from}
                                    onChange={(e) =>
                                        changePeriod(e.target.value, period.to)
                                    }
                                />
                            </FormField>
                            <FormField id="to" label={t('payouts.to')}>
                                <Input
                                    id="to"
                                    type="date"
                                    value={period.to}
                                    onChange={(e) =>
                                        changePeriod(
                                            period.from,
                                            e.target.value,
                                        )
                                    }
                                />
                            </FormField>
                        </div>

                        {pending.rows.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {t('payouts.empty')}
                            </p>
                        ) : (
                            <ul className="space-y-2">
                                {pending.rows.map((row) => (
                                    <ShareRow
                                        key={row.job_id}
                                        row={row}
                                        memberId={member.id}
                                    />
                                ))}
                            </ul>
                        )}

                        {pending.missing > 0 && (
                            <p className="text-sm text-amber-700 dark:text-amber-400">
                                {t('payouts.missing', {
                                    count: pending.missing,
                                })}
                            </p>
                        )}

                        <div className="da-card flex items-center justify-between gap-3 p-4">
                            <span className="font-semibold">
                                {t('payouts.total')}
                            </span>
                            <span
                                className="text-xl font-bold tabular-nums"
                                data-test="payout-total"
                            >
                                {pending.total_formatted}
                            </span>
                        </div>
                        <Button
                            className="h-12 w-full"
                            disabled={withShare.length === 0}
                            onClick={() => setPaying(true)}
                            data-test="payout-paid-out"
                        >
                            {t('payouts.paid_out')}
                        </Button>
                    </>
                ) : history.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('payouts.history_empty')}
                    </p>
                ) : (
                    <ul className="space-y-2">
                        {history.map((p) => (
                            <li key={p.id} className="da-card p-3 text-sm">
                                <div className="flex justify-between font-semibold">
                                    <span>
                                        {p.paid_on} · {p.method_label}
                                    </span>
                                    <span className="tabular-nums">
                                        {p.amount}
                                    </span>
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    {p.jobs
                                        .map(
                                            (j) =>
                                                `#${j.number} ${j.share} + ${j.reimbursement}`,
                                        )
                                        .join(' · ')}
                                </p>
                            </li>
                        ))}
                    </ul>
                )}
            </div>

            <Dialog open={paying} onOpenChange={setPaying}>
                <DialogContent className="sm:max-w-sm">
                    <DialogHeader>
                        <DialogTitle>{t('payouts.pay_title')}</DialogTitle>
                    </DialogHeader>
                    <form onSubmit={submit} className="grid gap-3">
                        <FormField
                            id="paid_on"
                            label={t('payouts.paid_on')}
                            error={form.errors.paid_on}
                        >
                            <Input
                                id="paid_on"
                                type="date"
                                value={form.data.paid_on}
                                onChange={(e) =>
                                    form.setData('paid_on', e.target.value)
                                }
                            />
                        </FormField>
                        <FormField
                            id="amount"
                            label={t('payouts.pay_amount')}
                            error={form.errors.amount}
                        >
                            <Input
                                id="amount"
                                inputMode="decimal"
                                placeholder={pending.total_formatted}
                                value={form.data.amount}
                                onChange={(e) =>
                                    form.setData('amount', e.target.value)
                                }
                            />
                        </FormField>
                        <FormField id="method" label={t('payouts.method')}>
                            <NativeSelect
                                id="method"
                                value={form.data.method}
                                onChange={(e) =>
                                    form.setData('method', e.target.value)
                                }
                            >
                                {methods.map((m) => (
                                    <option key={m.value} value={m.value}>
                                        {m.label}
                                    </option>
                                ))}
                            </NativeSelect>
                        </FormField>
                        <Button type="submit" disabled={form.processing}>
                            {t('payouts.paid_out')}
                        </Button>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}

function ShareRow({ row, memberId }: { row: Row; memberId: number }) {
    const t = useTrans();
    const [type, setType] = useState<'percent' | 'amount'>(
        row.share_type ?? 'percent',
    );
    const [value, setValue] = useState(row.share_value ?? '');

    useEffect(() => {
        setType(row.share_type ?? 'percent');
        setValue(row.share_value ?? '');
    }, [row.share_type, row.share_value]);

    const save = (nextType = type, nextValue = value) =>
        router.put(
            saveShare({ membership: memberId, job: row.job_id }).url,
            {
                share_type: nextType,
                share_value: nextValue === '' ? null : nextValue,
            },
            { preserveScroll: true, preserveState: true },
        );

    return (
        <li
            className={cn(
                'da-card space-y-2 p-3 text-sm',
                !row.has_share && 'ring-2 ring-amber-400',
            )}
            data-test="payout-row"
        >
            <div className="flex items-start justify-between gap-2">
                <div className="min-w-0">
                    <Link href={row.url} className="font-semibold underline">
                        #{row.number}
                    </Link>{' '}
                    <span className="text-muted-foreground">{row.paid_on}</span>
                    <p className="truncate">{row.customer}</p>
                </div>
                <div className="text-right text-xs tabular-nums">
                    <div>
                        {t('payouts.columns.revenue')}: {row.revenue_formatted}
                    </div>
                    <div>
                        {t('payouts.columns.expenses')}:{' '}
                        {row.expenses_formatted}
                    </div>
                    <div className="font-semibold">
                        {t('payouts.columns.profit')}: {row.profit_formatted}
                    </div>
                </div>
            </div>
            <div className="flex items-center gap-2">
                <span className="text-xs font-medium">
                    {t('payouts.columns.share')}
                </span>
                <SegmentedControl
                    label={t('payouts.columns.share')}
                    value={type}
                    onChange={(next) => {
                        setType(next);
                        if (value !== '') save(next, value);
                    }}
                    options={[
                        { value: 'percent', label: t('payouts.percent') },
                        { value: 'amount', label: t('payouts.amount') },
                    ]}
                />
                <Input
                    inputMode="decimal"
                    className="h-11 w-24 text-right tabular-nums"
                    value={value}
                    onChange={(e) => setValue(e.target.value)}
                    onBlur={() => {
                        if (value !== (row.share_value ?? '')) save();
                    }}
                    aria-label={t('payouts.columns.share')}
                    data-test="payout-share-input"
                />
            </div>
            {row.has_share ? (
                <p className="flex justify-between tabular-nums">
                    <span>
                        {t('payouts.columns.technician_share')}:{' '}
                        <b>{row.share_amount_formatted}</b>
                    </span>
                    <span>
                        {t('payouts.columns.reimbursement')}:{' '}
                        {row.reimbursement_formatted}
                    </span>
                </p>
            ) : (
                <p className="text-xs text-amber-700 dark:text-amber-400">
                    {t('payouts.no_share')}
                </p>
            )}
        </li>
    );
}
