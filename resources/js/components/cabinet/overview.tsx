import { Link } from '@inertiajs/react';
import { CheckCircle2, ChevronRight, ListChecks } from 'lucide-react';
import { useState } from 'react';
import { PayoutHistory } from '@/components/cabinet/payout-history';
import { Stats } from '@/components/cabinet/stats';
import type { Cabinet, CabinetJob } from '@/components/cabinet/types';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { DateText } from '@/components/ui/date-text';
import { FilterChips } from '@/components/ui/filter-chips';
import { Section } from '@/components/ui/section';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';

const PAGE = 20;

const FILTERS = ['all', 'waiting', 'ready', 'paid_out'] as const;

/** The technician's cabinet from top to bottom; the Owner sees the same on Overview. */
export function CabinetOverview({
    cabinet,
    needToCloseUrl,
}: {
    cabinet: Cabinet;
    needToCloseUrl: string;
}) {
    const t = useTrans();
    const parts = (['shares', 'bonuses', 'reimbursements'] as const).filter(
        (part) => cabinet.ready_parts[part],
    );

    return (
        <>
            <section className="da-card space-y-3 p-4">
                <div>
                    <h2 className="text-sm font-medium text-muted-foreground">
                        {t('cabinet.ready')}
                    </h2>
                    <p
                        className="text-4xl font-bold [overflow-wrap:anywhere] text-[#116130] tabular-nums"
                        data-test="cabinet-ready"
                    >
                        {cabinet.ready}
                    </p>
                </div>
                {parts.length > 0 && (
                    <dl className="space-y-1 text-sm">
                        {parts.map((part) => (
                            <div key={part} className="flex justify-between">
                                <dt className="text-muted-foreground">
                                    {t(`cabinet.ready_parts.${part}`)}
                                </dt>
                                <dd className="font-medium tabular-nums">
                                    {cabinet.ready_parts[part]}
                                </dd>
                            </div>
                        ))}
                    </dl>
                )}
            </section>

            <section
                className="da-card flex items-center justify-between gap-3 px-4 py-3"
                data-test="cabinet-waiting"
            >
                <div className="min-w-0">
                    <h2 className="text-sm font-medium">
                        {t('cabinet.waiting')}
                    </h2>
                    <p className="text-xs text-muted-foreground">
                        {t('cabinet.jobs_count', {
                            count: cabinet.waiting.count,
                        })}
                        {cabinet.waiting.count > 0 &&
                            ` · ${t('cabinet.waiting_hint')}`}
                    </p>
                </div>
                <span className="text-lg font-bold tabular-nums">
                    {cabinet.waiting.amount}
                </span>
            </section>

            {cabinet.need_to_close > 0 ? (
                <Button
                    asChild
                    className="h-14 w-full justify-between text-base"
                    data-test="need-to-close"
                >
                    <Link href={needToCloseUrl}>
                        <ListChecks />
                        <span className="flex-1 text-left">
                            {t('cabinet.need.button', {
                                count: cabinet.need_to_close,
                            })}
                        </span>
                        <ChevronRight />
                    </Link>
                </Button>
            ) : (
                <p
                    className="da-raised flex h-14 items-center gap-2 rounded-2xl px-4 font-semibold text-[#116130]"
                    data-test="all-done"
                >
                    <CheckCircle2 className="size-5" aria-hidden="true" />
                    {t('cabinet.need.all_done')}
                </p>
            )}

            <Stats stats={cabinet.stats} />
            <JobsList jobs={cabinet.jobs} />
            <Section title={t('cabinet.history.title')}>
                <PayoutHistory history={cabinet.history} />
            </Section>
        </>
    );
}

function JobsList({ jobs }: { jobs: CabinetJob[] }) {
    const t = useTrans();
    const [filter, setFilter] = useState<string>('all');
    const [limit, setLimit] = useState(PAGE);
    const shown =
        filter === 'all' ? jobs : jobs.filter((job) => job.status === filter);

    return (
        <Section title={t('cabinet.jobs.title')}>
            <FilterChips
                label={t('cabinet.jobs.title')}
                selected={[filter]}
                onChange={(next) => {
                    setFilter(next);
                    setLimit(PAGE);
                }}
                chips={FILTERS.map((value) => ({
                    value,
                    label: t(`cabinet.jobs.filters.${value}`),
                }))}
            />
            {shown.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t('cabinet.jobs.empty')}
                </p>
            ) : (
                <ul className="space-y-2">
                    {shown.slice(0, limit).map((job) => (
                        <li
                            key={job.job_id}
                            className="da-card"
                            data-test="cabinet-job"
                        >
                            <JobLine job={job} />
                        </li>
                    ))}
                </ul>
            )}
            {shown.length > limit && (
                <Button
                    variant="outline"
                    className="w-full"
                    onClick={() => setLimit(limit + PAGE)}
                >
                    {t('cabinet.jobs.more')}
                </Button>
            )}
        </Section>
    );
}

function JobLine({ job }: { job: CabinetJob }) {
    const t = useTrans();
    const settled = ['ready', 'waiting', 'paid_out'].includes(job.status);
    const body = (
        <>
            <JobHead job={job} />
            <dl className="mt-2 grid gap-1 text-sm">
                {(job.share || settled) && (
                    <Money
                        label={t('cabinet.jobs.share')}
                        value={job.share ?? t('cabinet.jobs.not_set')}
                        strong={job.share !== null}
                    />
                )}
                {job.bonus && (
                    <Money
                        label={t('cabinet.jobs.bonus')}
                        value={job.bonus}
                        strong
                    />
                )}
                {job.reimbursement && (
                    <Money
                        label={t('cabinet.jobs.reimbursement')}
                        value={job.reimbursement}
                        strong
                    />
                )}
            </dl>
        </>
    );

    return job.url ? (
        <Link href={job.url} className="da-press block p-3">
            {body}
        </Link>
    ) : (
        <div className="p-3">{body}</div>
    );
}

/** Date, customer, number and status of a job in the cabinet. */
export function JobHead({ job }: { job: CabinetJob }) {
    const t = useTrans();

    return (
        <div className="flex items-start justify-between gap-2">
            <div className="min-w-0">
                <p className="truncate font-semibold">
                    {job.customer ?? `#${job.number}`}
                </p>
                <p className="text-xs text-muted-foreground">
                    <DateText value={job.date} format="date-only" /> · #
                    {job.number}
                </p>
            </div>
            <Badge
                variant="outline"
                className={cn(
                    'rounded-full border-transparent',
                    {
                        ready: 'bg-emerald-100 text-emerald-800',
                        waiting: 'bg-amber-100 text-amber-900',
                        todo: 'bg-sky-100 text-sky-900',
                        paid_out: 'bg-slate-200 text-slate-700',
                        no_charge: 'bg-slate-100 text-slate-700',
                        open: 'bg-slate-100 text-slate-700',
                    }[job.status],
                )}
                data-test="cabinet-job-status"
            >
                {t(`cabinet.jobs.status.${job.status}`)}
            </Badge>
        </div>
    );
}

export function Money({
    label,
    value,
    strong = false,
}: {
    label: string;
    value: string;
    strong?: boolean;
}) {
    return (
        <div className="flex justify-between gap-3">
            <dt className="text-muted-foreground">{label}</dt>
            <dd
                className={cn(
                    'tabular-nums',
                    strong ? 'font-semibold' : 'text-muted-foreground',
                )}
            >
                {value}
            </dd>
        </div>
    );
}
