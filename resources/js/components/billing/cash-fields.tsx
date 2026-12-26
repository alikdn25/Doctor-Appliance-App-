import {
    currencySymbol,
    fromMinor,
    toMinor,
    useMoney,
} from '@/components/billing/money';
import { usePage } from '@inertiajs/react';
import { FormField } from '@/components/form-field';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import { useTrans } from '@/lib/i18n';

/** Who may have the cash of a job, and who is picked when nobody touches the field. */
export type CashSetup = {
    people: { id: number; name: string }[];
    holder_id: number | null;
};

/** What was typed; null = not touched, so the default shows and the server uses it. */
export type CashValue = { amount: string | null; holderId: number | null };

export const emptyCash: CashValue = { amount: null, holderId: null };

/**
 * "Cash received" (the balance with taxes, can be changed) and "Who has the cash" (December 26 task): the same two
 * fields in every window where Cash is picked. Less than the balance says how much stays unpaid.
 */
export function CashFields({
    idPrefix,
    setup,
    value,
    onChange,
    currency,
    balance,
    errors = {},
}: {
    idPrefix: string;
    setup: CashSetup;
    value: CashValue;
    onChange: (value: CashValue) => void;
    currency: string;
    /** What is owed, minor units. */
    balance: number;
    errors?: { amount?: string; holder?: string };
}) {
    const t = useTrans();
    const money = useMoney(currency);
    const { auth } = usePage().props;
    const symbol = currencySymbol(currency, auth.company?.locale);
    const text = value.amount ?? fromMinor(balance, currency);
    const left = text.trim() === '' ? 0 : balance - toMinor(text, currency);

    return (
        <div className="grid gap-3" data-test="cash-fields">
            <FormField
                id={`${idPrefix}-cash-received`}
                label={t('cash.received')}
                error={
                    errors.amount ??
                    (left < 0
                        ? t('payments.errors.more_than_balance')
                        : undefined)
                }
                hint={
                    left > 0
                        ? t('cash.received_hint', { amount: money(left) })
                        : undefined
                }
            >
                <div className="relative">
                    <span className="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-sm text-muted-foreground">
                        {symbol}
                    </span>
                    <Input
                        id={`${idPrefix}-cash-received`}
                        inputMode="decimal"
                        className="text-lg font-bold tabular-nums"
                        style={{ paddingLeft: `${symbol.length * 0.6 + 1}rem` }}
                        value={text}
                        onChange={(e) =>
                            onChange({ ...value, amount: e.target.value })
                        }
                        data-test="cash-received"
                    />
                </div>
            </FormField>
            <CashHolderField
                id={`${idPrefix}-cash-holder`}
                people={setup.people}
                value={value.holderId ?? setup.holder_id}
                onChange={(holderId) => onChange({ ...value, holderId })}
                error={errors.holder}
            />
        </div>
    );
}

export function CashHolderField({
    id,
    people,
    value,
    onChange,
    error,
}: {
    id: string;
    people: CashSetup['people'];
    /** null = cash recorded before without a person. */
    value: number | null;
    onChange: (id: number | null) => void;
    error?: string;
}) {
    const t = useTrans();

    return (
        <FormField id={id} label={t('cash.holder')} error={error}>
            <NativeSelect
                id={id}
                value={value ?? ''}
                onChange={(e) =>
                    onChange(e.target.value ? Number(e.target.value) : null)
                }
                data-test="cash-holder"
            >
                {value === null && (
                    <option value="">{t('cash.no_holder')}</option>
                )}
                {people.map((person) => (
                    <option key={person.id} value={person.id}>
                        {person.name}
                    </option>
                ))}
            </NativeSelect>
        </FormField>
    );
}
