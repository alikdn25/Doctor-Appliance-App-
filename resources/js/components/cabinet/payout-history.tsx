import type { PayoutHistoryRow } from '@/components/cabinet/types';
import { DateText } from '@/components/ui/date-text';
import { useTrans } from '@/lib/i18n';

/** Past payouts: date, amount, method and the jobs in each. */
export function PayoutHistory({ history }: { history: PayoutHistoryRow[] }) {
    const t = useTrans();

    if (history.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">
                {t('cabinet.history.empty')}
            </p>
        );
    }

    return (
        <ul className="space-y-2">
            {history.map((payout) => (
                <li
                    key={payout.id}
                    className="da-card"
                    data-test="payout-history"
                >
                    <details>
                        <summary className="flex min-h-14 cursor-pointer items-center justify-between gap-3 px-3 py-2">
                            <span className="min-w-0">
                                <span className="block font-semibold">
                                    <DateText
                                        value={payout.paid_on}
                                        format="date-only"
                                    />
                                </span>
                                <span className="block text-xs text-muted-foreground">
                                    {payout.method_label} ·{' '}
                                    {t('cabinet.jobs_count', {
                                        count: payout.jobs.length,
                                    })}
                                </span>
                            </span>
                            <span className="text-lg font-bold tabular-nums">
                                {payout.amount}
                            </span>
                        </summary>
                        <ul className="divide-y divide-border/60 border-t border-border/60 px-3">
                            {payout.jobs.map((job, index) => (
                                <li key={index} className="py-2 text-sm">
                                    <p className="truncate font-medium">
                                        #{job.number} {job.customer}
                                    </p>
                                    <p className="text-xs text-muted-foreground tabular-nums">
                                        {(
                                            [
                                                ['share', job.share],
                                                ['bonus', job.bonus],
                                                [
                                                    'reimbursement',
                                                    job.reimbursement,
                                                ],
                                            ] as const
                                        )
                                            .filter(([, value]) => value)
                                            .map(
                                                ([key, value]) =>
                                                    `${t(`cabinet.jobs.${key}`)} ${value}`,
                                            )
                                            .join(' · ')}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    </details>
                </li>
            ))}
        </ul>
    );
}
