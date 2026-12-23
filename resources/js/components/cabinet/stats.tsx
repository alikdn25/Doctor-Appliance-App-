import { Medal, Star, Trophy } from 'lucide-react';
import type { CabinetStats } from '@/components/cabinet/types';
import { DateText } from '@/components/ui/date-text';
import { Section } from '@/components/ui/section';
import { useTrans } from '@/lib/i18n';

/** Only good news: records, reviews, jobs done with medals, total earned. A block without data is not shown. */
export function Stats({ stats }: { stats: CabinetStats }) {
    const t = useTrans();
    const { records, reviews, jobs, total_earned: total } = stats;

    return (
        <>
            {records && (
                <Section title={t('cabinet.stats.records')}>
                    <ul
                        className="da-card divide-y divide-border/60"
                        data-test="stats-records"
                    >
                        {records.map((record) => (
                            <li
                                key={record.kind}
                                className="flex min-h-14 items-center gap-3 px-3 py-2"
                            >
                                <Medallion>
                                    <Trophy className="size-5 text-amber-600" />
                                </Medallion>
                                <span className="min-w-0 flex-1">
                                    <span className="block text-sm font-semibold">
                                        {t(`cabinet.stats.${record.kind}`)}
                                    </span>
                                    <span className="block text-xs text-muted-foreground">
                                        <DateText
                                            value={record.from}
                                            format="date-only"
                                        />
                                        {record.to !== record.from && (
                                            <>
                                                {' – '}
                                                <DateText
                                                    value={record.to}
                                                    format="date-only"
                                                />
                                            </>
                                        )}
                                    </span>
                                </span>
                                <span className="text-lg font-bold tabular-nums">
                                    {record.amount}
                                </span>
                            </li>
                        ))}
                    </ul>
                </Section>
            )}

            {reviews && (
                <Section title={t('cabinet.stats.reviews')}>
                    <div
                        className="da-card flex min-h-14 items-center gap-3 px-3 py-2"
                        data-test="stats-reviews"
                    >
                        <Medallion>
                            <Star className="size-5 fill-amber-400 text-amber-500" />
                        </Medallion>
                        <span className="min-w-0 flex-1">
                            <span className="block font-semibold">
                                {t('cabinet.stats.good_reviews', {
                                    count: reviews.count,
                                })}
                            </span>
                            {reviews.earned && (
                                <span className="block text-sm text-muted-foreground">
                                    {t('cabinet.stats.earned_from_reviews', {
                                        amount: reviews.earned,
                                    })}
                                </span>
                            )}
                        </span>
                    </div>
                </Section>
            )}

            {jobs && (
                <Section title={t('cabinet.stats.jobs_done')}>
                    <div
                        className="da-card space-y-3 p-3"
                        data-test="stats-jobs"
                    >
                        <div className="flex items-baseline justify-between gap-3">
                            <span className="text-3xl font-bold tabular-nums">
                                {jobs.count}
                            </span>
                            {jobs.next !== null && (
                                <span className="text-sm font-medium text-muted-foreground">
                                    {t('cabinet.stats.to_next', {
                                        left: jobs.left,
                                        next: jobs.next,
                                    })}
                                </span>
                            )}
                        </div>
                        {jobs.medals.length > 0 && (
                            <ul className="flex flex-wrap gap-2">
                                {jobs.medals.map((medal) => (
                                    <li
                                        key={medal}
                                        className="da-raised flex items-center gap-1.5 rounded-full py-1.5 pr-3 pl-2 text-sm font-bold tabular-nums"
                                        aria-label={t('cabinet.stats.medal', {
                                            count: medal,
                                        })}
                                    >
                                        <Medal
                                            className="size-5 text-amber-600"
                                            aria-hidden="true"
                                        />
                                        {medal}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                </Section>
            )}

            {total && (
                <div
                    className="da-card flex min-h-14 items-center justify-between gap-3 px-4 py-2"
                    data-test="stats-total"
                >
                    <span className="font-semibold">
                        {t('cabinet.stats.total_earned')}
                    </span>
                    <span className="text-xl font-bold tabular-nums">
                        {total}
                    </span>
                </div>
            )}
        </>
    );
}

function Medallion({ children }: { children: React.ReactNode }) {
    return (
        <span
            className="da-soft flex size-10 shrink-0 items-center justify-center rounded-xl"
            aria-hidden="true"
        >
            {children}
        </span>
    );
}
