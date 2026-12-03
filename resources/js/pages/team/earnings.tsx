import { Head } from '@inertiajs/react';
import { ScreenHeader } from '@/components/screen-header';
import { Badge } from '@/components/ui/badge';
import { useTrans } from '@/lib/i18n';

type Props = {
    rows: {
        job_id: number;
        number: number;
        paid_on: string;
        customer: string | null;
        share: string | null;
        reimbursement: string | null;
        status: 'pending' | 'paid_out';
    }[];
    payouts: {
        id: number;
        paid_on: string;
        amount: string;
        method_label: string;
        jobs: { number: number | null }[];
    }[];
};

/**
 * My earnings (technician, view only): paid jobs with the share, Pending / Paid out, and the payouts.
 */
export default function Earnings({ rows, payouts }: Props) {
    const t = useTrans();

    return (
        <>
            <Head title={t('payouts.earnings.title')} />
            <ScreenHeader title={t('payouts.earnings.title')} />
            <div className="space-y-4 p-4">
                <p className="text-sm text-muted-foreground">
                    {t('payouts.earnings.description')}
                </p>
                {rows.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('payouts.earnings.empty')}
                    </p>
                ) : (
                    <ul className="space-y-2">
                        {rows.map((row) => (
                            <li
                                key={row.job_id}
                                className="da-card flex items-center justify-between gap-2 p-3 text-sm"
                                data-test="earning-row"
                            >
                                <div className="min-w-0">
                                    <span className="font-semibold">
                                        #{row.number}
                                    </span>{' '}
                                    <span className="text-muted-foreground">
                                        {row.paid_on}
                                    </span>
                                    <p className="truncate">{row.customer}</p>
                                </div>
                                <div className="text-right">
                                    <div className="font-semibold tabular-nums">
                                        {row.share ??
                                            t('payouts.earnings.share_pending')}
                                    </div>
                                    <Badge
                                        variant={
                                            row.status === 'paid_out'
                                                ? 'secondary'
                                                : 'outline'
                                        }
                                    >
                                        {t(`payouts.status.${row.status}`)}
                                    </Badge>
                                </div>
                            </li>
                        ))}
                    </ul>
                )}

                <h2 className="pt-2 font-semibold">{t('payouts.history')}</h2>
                {payouts.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('payouts.history_empty')}
                    </p>
                ) : (
                    <ul className="space-y-2">
                        {payouts.map((p) => (
                            <li
                                key={p.id}
                                className="da-card flex justify-between p-3 text-sm"
                            >
                                <span>
                                    {p.paid_on} · {p.method_label} ·{' '}
                                    {t('payouts.jobs_count', {
                                        count: p.jobs.length,
                                    })}
                                </span>
                                <span className="font-semibold tabular-nums">
                                    {p.amount}
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}
