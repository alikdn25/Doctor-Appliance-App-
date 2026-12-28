import { usePage } from '@inertiajs/react';
import { useCompanyTime } from '@/lib/datetime';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';

/** Total, Paid and Left to pay of an invoice (minor units), as the server counts them. */
export type PaymentState = {
    /** Null on New charge until the first part is paid: the invoice is made then. */
    invoice_id: number | null;
    currency: string;
    total: number;
    paid: number;
    left: number;
    total_formatted: string;
    paid_formatted: string;
    left_formatted: string;
    link_url?: string;
    url?: string;
};

/** "Total · Paid · Left to pay" on every payment screen (December 29 task). */
export function PaymentTotals({
    state,
    className,
}: {
    state: PaymentState;
    className?: string;
}) {
    const t = useTrans();
    const cell = (key: 'total' | 'paid' | 'left', value: string) => (
        <div className="min-w-0">
            <dt className="text-xs text-muted-foreground">
                {t(`charges.split.${key}`)}
            </dt>
            <dd
                className={cn(
                    'text-base font-bold tabular-nums',
                    key === 'paid' && state.paid > 0 && 'text-green-700',
                    key === 'left' && state.left > 0 && 'text-amber-700',
                )}
                data-test={`payment-${key}`}
            >
                {value}
            </dd>
        </div>
    );

    return (
        <dl
            className={cn(
                'da-card grid grid-cols-3 gap-2 rounded-[18px] p-3 text-center',
                className,
            )}
            data-test="payment-totals"
        >
            {cell('total', state.total_formatted)}
            {cell('paid', state.paid_formatted)}
            {cell('left', state.left_formatted)}
        </dl>
    );
}

export type PaymentRow = {
    id: number;
    at: string | null;
    amount: string;
    method: string;
    card_last4: string | null;
    by: string | null;
    is_refund: boolean;
};

/** Every payment: date and time, amount, way, the card's last 4 digits, who took it; Paid and Left to pay below. */
export function PaymentsList({
    rows,
    paid,
    left,
    title = true,
}: {
    rows: PaymentRow[];
    paid: string;
    left: string;
    title?: boolean;
}) {
    const t = useTrans();
    const time = useCompanyTime();

    return (
        <section
            className="da-card space-y-2 rounded-[18px] p-4"
            data-test="payments-list"
        >
            {title && (
                <h2 className="text-base font-semibold">
                    {t('charges.split.payments')}
                </h2>
            )}
            <ul className="divide-y">
                {rows.map((row) => (
                    <li
                        key={row.id}
                        className="flex items-start justify-between gap-3 py-2 text-sm"
                        data-test="payment-row"
                    >
                        <span className="min-w-0">
                            <span className="block font-medium">
                                {[
                                    row.is_refund
                                        ? t('charges.split.refund')
                                        : null,
                                    row.method,
                                    row.card_last4
                                        ? `•••• ${row.card_last4}`
                                        : null,
                                ]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </span>
                            <span className="block text-xs text-muted-foreground">
                                {[
                                    row.at ? time.dateTime(row.at) : null,
                                    row.by
                                        ? t('charges.split.taken_by', {
                                              name: row.by,
                                          })
                                        : null,
                                ]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </span>
                        </span>
                        <span className="shrink-0 font-semibold tabular-nums">
                            {row.amount}
                        </span>
                    </li>
                ))}
            </ul>
            <dl className="space-y-1 border-t pt-2 text-sm">
                <div className="flex justify-between font-semibold">
                    <dt>{t('charges.split.paid')}</dt>
                    <dd className="tabular-nums" data-test="payments-paid">
                        {paid}
                    </dd>
                </div>
                <div className="flex justify-between font-semibold">
                    <dt>{t('charges.split.left')}</dt>
                    <dd className="tabular-nums" data-test="payments-left">
                        {left}
                    </dd>
                </div>
            </dl>
        </section>
    );
}

/** The role that takes payments (everyone but Sales). */
export function useTakesPayments(): boolean {
    const role = usePage().props.auth.role?.value;

    return role === 'owner' || role === 'admin' || role === 'technician';
}
