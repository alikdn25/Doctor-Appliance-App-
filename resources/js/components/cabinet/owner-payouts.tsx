import { useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useRef, useState } from 'react';
import { normalizeNumber, toMinor, useMoney } from '@/components/billing/money';
import { Money } from '@/components/cabinet/money-row';
import { PayoutHistory } from '@/components/cabinet/payout-history';
import type { Payable, PayoutHistoryRow } from '@/components/cabinet/types';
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
import { SwitchRow } from '@/components/ui/switch-row';
import { useTrans } from '@/lib/i18n';
import { newKey } from '@/lib/request-key';
import { store as payOut } from '@/routes/team/payouts';
import type { Option } from '@/types';

/**
 * The Owner's Payouts tab: everything not paid out yet (a period is optional), all jobs ticked, and "Paid out", which
 * freezes the amounts, settles the cash the technician kept on those jobs and moves them to History. Cash the technician
 * owes is not taken off the transfer unless the Owner switches it on.
 */
export function OwnerPayouts({
    payables,
    missing,
    owes,
    history,
    member,
    methods,
    today,
    onSetShares,
}: {
    payables: Payable[];
    /** Jobs without a share to count. */
    missing: number;
    /** The cash the technician owes, minor units. */
    owes: number;
    history: PayoutHistoryRow[];
    member: { id: number; name: string };
    methods: Option[];
    today: string;
    /** Opens the Jobs tab, where the missing shares are typed. */
    onSetShares: () => void;
}) {
    const t = useTrans();
    const money = useMoney();
    const currency = usePage().props.auth.company?.currency ?? 'USD';
    const [period, setPeriod] = useState({ from: '', to: '' });
    const [off, setOff] = useState<number[]>([]);
    const [paying, setPaying] = useState(false);
    const [deduct, setDeduct] = useState(false);
    // One key per payout: the same tap sent twice is saved once.
    const key = useRef(newKey());
    const form = useForm({ paid_on: today, amount: '', method: 'e_transfer' });

    const inPeriod = (job: Payable) =>
        (period.from === '' || (job.ready_on ?? '') >= period.from) &&
        (period.to === '' || (job.ready_on ?? '9999') <= period.to);
    const rows = payables.filter(inPeriod);
    const ticked = rows.filter((job) => !off.includes(job.key));
    const sum = (part: 'due' | 'parts' | 'keeps' | 'returned' | 'electronic') =>
        ticked.reduce((total, job) => total + job[part], 0);
    const total = sum('due');
    const debt = deduct ? Math.min(owes, sum('electronic')) : 0;
    const transfer = sum('electronic') - debt;
    const filtered = period.from !== '' || period.to !== '';

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            // Nothing to transfer: the fields are hidden.
            amount:
                transfer === 0 || data.amount.trim() === ''
                    ? null
                    : normalizeNumber(data.amount),
            job_ids: ticked.map((job) => job.key),
            from: period.from || null,
            to: period.to || null,
            expected: total,
            deduct_cash: deduct,
            expected_transfer: transfer,
            request_key: key.current,
        }));
        form.post(payOut(member.id).url, {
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
                            <li key={job.key}>
                                <label
                                    className="da-card flex cursor-pointer items-center gap-3 p-3"
                                    data-test="payout-row"
                                >
                                    <Checkbox
                                        className="size-6"
                                        checked={!off.includes(job.key)}
                                        onCheckedChange={(on) =>
                                            setOff(
                                                on === true
                                                    ? off.filter(
                                                          (id) =>
                                                              id !== job.key,
                                                      )
                                                    : [...off, job.key],
                                            )
                                        }
                                    />
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate font-semibold">
                                            {job.customer ??
                                                (job.number === null
                                                    ? t('cash.settlement.other')
                                                    : `#${job.number}`)}
                                        </span>
                                        <span className="block text-xs text-muted-foreground">
                                            <DateText
                                                value={job.ready_on}
                                                format="date-only"
                                            />
                                            {job.number !== null &&
                                                ` · #${job.number}`}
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
                                        {(job.keeps > 0 ||
                                            job.returned > 0) && (
                                            <span className="block text-xs text-muted-foreground tabular-nums">
                                                {job.keeps > 0
                                                    ? `${t('cash.payout.keeps')} ${money(job.keeps)}`
                                                    : `${t('cash.payout.returned')} ${money(job.returned)}`}
                                            </span>
                                        )}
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
                    disabled={ticked.length === 0}
                    onClick={() => {
                        setDeduct(false);
                        form.clearErrors();
                        setPaying(true);
                    }}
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
                        <div
                            className="da-raised grid gap-2 rounded-2xl p-3 text-sm"
                            data-test="payout-sums"
                        >
                            <dl className="grid gap-1">
                                <Money
                                    label={t('cash.payout.share')}
                                    value={money(total - sum('parts'))}
                                    strong
                                />
                                <Money
                                    label={t('cash.payout.parts')}
                                    value={money(sum('parts'))}
                                    strong
                                />
                                <Money
                                    label={t('cash.payout.keeps')}
                                    value={money(sum('keeps'))}
                                    strong
                                />
                                {sum('returned') > 0 && (
                                    <Money
                                        label={t('cash.payout.returned')}
                                        value={money(sum('returned'))}
                                        strong
                                    />
                                )}
                                {debt > 0 && (
                                    <Money
                                        label={t('cash.payout.debt')}
                                        value={money(debt)}
                                        strong
                                    />
                                )}
                            </dl>
                            <p className="flex items-baseline justify-between gap-3 border-t border-border/60 pt-2 font-semibold">
                                <span>{t('cash.payout.transfer')}</span>
                                <span
                                    className="text-2xl font-bold tabular-nums"
                                    data-test="payout-transfer"
                                >
                                    {money(transfer)}
                                </span>
                            </p>
                        </div>
                        <p
                            className="text-sm font-semibold text-navy"
                            data-test="payout-still-owes"
                        >
                            {t('cash.payout.still_owes', {
                                name: member.name,
                                amount: money(owes - debt),
                            })}
                        </p>
                        {owes > 0 && sum('electronic') > 0 && (
                            <SwitchRow
                                checked={deduct}
                                onChange={setDeduct}
                                label={t('cash.payout.deduct')}
                                testId="deduct-cash"
                            />
                        )}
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
                        {transfer > 0 && (
                            <>
                                <FormField
                                    id="amount"
                                    label={t('payouts.pay_amount')}
                                    error={form.errors.amount}
                                >
                                    <Input
                                        id="amount"
                                        inputMode="decimal"
                                        placeholder={money(transfer)}
                                        value={form.data.amount}
                                        onChange={(e) =>
                                            form.setData(
                                                'amount',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </FormField>
                                <FormField
                                    id="method"
                                    label={t('payouts.method')}
                                >
                                    <NativeSelect
                                        id="method"
                                        value={form.data.method}
                                        onChange={(e) =>
                                            form.setData(
                                                'method',
                                                e.target.value,
                                            )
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
                            </>
                        )}
                        <InputError
                            message={
                                errors.job_ids ??
                                (transfer === 0 ? errors.amount : undefined)
                            }
                        />
                        <Button
                            type="submit"
                            loading={form.processing}
                            data-test="payout-confirm"
                        >
                            {t('cabinet.payouts.pay', {
                                amount: money(
                                    transfer === 0 ||
                                        form.data.amount.trim() === ''
                                        ? transfer
                                        : toMinor(form.data.amount, currency),
                                ),
                            })}
                        </Button>
                    </form>
                </DialogContent>
            </Dialog>
        </div>
    );
}
