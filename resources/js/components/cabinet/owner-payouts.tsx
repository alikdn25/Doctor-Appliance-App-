import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useRef, useState } from 'react';
import { useMoney } from '@/components/billing/money';
import { PayoutHistory } from '@/components/cabinet/payout-history';
import type { OwnerJob, PayoutHistoryRow } from '@/components/cabinet/types';
import { FormField } from '@/components/form-field';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { DateText } from '@/components/ui/date-text';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import { Section } from '@/components/ui/section';
import { useTrans } from '@/lib/i18n';
import { store as payOut } from '@/routes/team/payouts';
import type { Option } from '@/types';

const newKey = () =>
    `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`;

/**
 * The Owner's Payouts tab: everything not paid out yet (a period is optional), all jobs ticked, and "Paid out", which
 * freezes the amounts and moves the jobs to History.
 */
export function OwnerPayouts({
    jobs,
    history,
    memberId,
    methods,
    today,
    onSetShares,
}: {
    jobs: OwnerJob[];
    history: PayoutHistoryRow[];
    memberId: number;
    methods: Option[];
    today: string;
    /** Opens the Jobs tab, where the missing shares are typed. */
    onSetShares: () => void;
}) {
    const t = useTrans();
    const money = useMoney();
    const [period, setPeriod] = useState({ from: '', to: '' });
    const [off, setOff] = useState<number[]>([]);
    const [paying, setPaying] = useState(false);
    // One key per payout: the same tap sent twice is saved once.
    const key = useRef(newKey());
    const form = useForm({ paid_on: today, amount: '', method: 'e_transfer' });

    const inPeriod = (job: OwnerJob) =>
        (period.from === '' || (job.ready_on ?? '') >= period.from) &&
        (period.to === '' || (job.ready_on ?? '9999') <= period.to);
    const rows = jobs.filter((job) => job.payable && inPeriod(job));
    const missing = jobs.filter((job) => job.missing).length;
    const ticked = rows.filter((job) => !off.includes(job.job_id));
    const total = ticked.reduce((sum, job) => sum + job.due, 0);
    const filtered = period.from !== '' || period.to !== '';

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            amount: data.amount === '' ? null : data.amount,
            job_ids: ticked.map((job) => job.job_id),
            from: period.from || null,
            to: period.to || null,
            expected: total,
            request_key: key.current,
        }));
        form.post(payOut(memberId).url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                setPaying(false);
                setOff([]);
                form.reset('amount');
                key.current = newKey();
            },
        });
    };
    const errors = form.errors as Record<string, string | undefined>;

    return (
        <div className="space-y-4">
            <Section title={t('payouts.pending')}>
                <details className="da-card px-3">
                    <summary className="flex min-h-12 cursor-pointer items-center justify-between text-sm font-medium">
                        <span>{t('cabinet.payouts.filter')}</span>
                        <span className="text-muted-foreground">
                            {filtered ? (
                                <>
                                    <DateText
                                        value={period.from || null}
                                        format="date-only"
                                    />{' '}
                                    –{' '}
                                    <DateText
                                        value={period.to || null}
                                        format="date-only"
                                    />
                                </>
                            ) : (
                                t('cabinet.payouts.clear')
                            )}
                        </span>
                    </summary>
                    <div className="grid grid-cols-2 gap-2 pb-3">
                        {(['from', 'to'] as const).map((side) => (
                            <FormField
                                key={side}
                                id={`period-${side}`}
                                label={t(`payouts.${side}`)}
                                className="min-w-0"
                            >
                                <Input
                                    id={`period-${side}`}
                                    type="date"
                                    className="min-w-0 px-2"
                                    value={period[side]}
                                    onChange={(e) =>
                                        setPeriod({
                                            ...period,
                                            [side]: e.target.value,
                                        })
                                    }
                                />
                            </FormField>
                        ))}
                        {filtered && (
                            <Button
                                type="button"
                                variant="tertiary"
                                size="sm"
                                className="col-span-2"
                                onClick={() => setPeriod({ from: '', to: '' })}
                            >
                                {t('cabinet.payouts.clear')}
                            </Button>
                        )}
                    </div>
                </details>

                {missing > 0 && (
                    <div className="da-card space-y-2 p-3 ring-2 ring-amber-400">
                        <p className="text-sm font-medium">
                            {t('cabinet.payouts.missing', { count: missing })}
                        </p>
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={onSetShares}
                            data-test="payouts-set-share"
                        >
                            {t('cabinet.percent.set')}
                        </Button>
                    </div>
                )}

                {rows.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('cabinet.payouts.empty')}
                    </p>
                ) : (
                    <ul className="space-y-2">
                        {rows.map((job) => (
                            <li key={job.job_id}>
                                <label
                                    className="da-card flex cursor-pointer items-center gap-3 p-3"
                                    data-test="payout-row"
                                >
                                    <Checkbox
                                        className="size-6"
                                        checked={!off.includes(job.job_id)}
                                        onCheckedChange={(on) =>
                                            setOff(
                                                on === true
                                                    ? off.filter(
                                                          (id) =>
                                                              id !== job.job_id,
                                                      )
                                                    : [...off, job.job_id],
                                            )
                                        }
                                    />
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate font-semibold">
                                            {job.customer ?? `#${job.number}`}
                                        </span>
                                        <span className="block text-xs text-muted-foreground">
                                            <DateText
                                                value={job.ready_on}
                                                format="date-only"
                                            />{' '}
                                            · #{job.number}
                                        </span>
                                        <span className="block text-xs text-muted-foreground tabular-nums">
                                            {(
                                                [
                                                    ['share', job.share_due],
                                                    ['bonus', job.bonus_due],
                                                    [
                                                        'reimbursement',
                                                        job.reimbursement_due,
                                                    ],
                                                ] as const
                                            )
                                                .filter(([, value]) => value)
                                                .map(
                                                    ([name, value]) =>
                                                        `${t(`cabinet.jobs.${name}`)} ${value}`,
                                                )
                                                .join(' · ')}
                                        </span>
                                    </span>
                                    <span className="font-bold tabular-nums">
                                        {money(job.due)}
                                    </span>
                                </label>
                            </li>
                        ))}
                    </ul>
                )}

                <div className="da-card flex items-center justify-between gap-3 p-4">
                    <span className="font-semibold">{t('payouts.total')}</span>
                    <span
                        className="text-2xl font-bold tabular-nums"
                        data-test="payout-total"
                    >
                        {money(total)}
                    </span>
                </div>
                <Button
                    className="h-14 w-full text-base"
                    disabled={total === 0}
                    onClick={() => setPaying(true)}
                    data-test="payout-paid-out"
                >
                    {t('payouts.paid_out')}
                </Button>
            </Section>

            <Section title={t('payouts.history')}>
                <PayoutHistory history={history} />
            </Section>

            <Dialog open={paying} onOpenChange={setPaying}>
                <DialogContent
                    className="sm:max-w-sm"
                    aria-describedby={undefined}
                >
                    <DialogHeader>
                        <DialogTitle>{t('payouts.paid_out')}</DialogTitle>
                    </DialogHeader>
                    <form onSubmit={submit} className="grid gap-3">
                        <p className="text-sm text-muted-foreground">
                            {t('cabinet.payouts.jobs')}: {ticked.length}
                        </p>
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
                                placeholder={money(total)}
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
                                {methods.map((method) => (
                                    <option
                                        key={method.value}
                                        value={method.value}
                                    >
                                        {method.label}
                                    </option>
                                ))}
                            </NativeSelect>
                        </FormField>
                        <InputError message={errors.job_ids} />
                        <Button
                            type="submit"
                            loading={form.processing}
                            data-test="payout-confirm"
                        >
                            {form.data.amount.trim() === ''
                                ? t('cabinet.payouts.pay', {
                                      amount: money(total),
                                  })
                                : t('payouts.paid_out')}
                        </Button>
                    </form>
                </DialogContent>
            </Dialog>
        </div>
    );
}
