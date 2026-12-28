import { Link, router, usePage } from '@inertiajs/react';
import { ChevronRight, TriangleAlert } from 'lucide-react';
import { useEffect, useState } from 'react';
import { currencySymbol } from '@/components/billing/money';
import { Money } from '@/components/cabinet/money-row';
import { JobHead } from '@/components/cabinet/overview';
import { ReviewReceivedButton } from '@/components/cabinet/review-received';
import type { OwnerJob } from '@/components/cabinet/types';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { SegmentedControl } from '@/components/ui/segmented-control';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { share as saveShare } from '@/routes/team/payouts';

const PAGE = 20;

/** The Owner's Jobs tab: the money of every job, the share and the bonus that can still change. */
export function OwnerJobs({
    jobs,
    memberId,
    percent,
}: {
    jobs: OwnerJob[];
    memberId: number;
    percent: string | null;
}) {
    const t = useTrans();
    const [limit, setLimit] = useState(PAGE);

    if (jobs.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">
                {t('cabinet.jobs.empty')}
            </p>
        );
    }

    return (
        <div className="space-y-3">
            <ul className="space-y-3">
                {jobs.slice(0, limit).map((job) => (
                    <li
                        key={job.job_id}
                        className={cn(
                            'da-card space-y-3 p-3',
                            job.missing && 'ring-2 ring-amber-400',
                        )}
                        data-test="owner-job"
                    >
                        <JobMoney job={job} />
                        {job.can_change && (
                            <ShareEditor
                                job={job}
                                memberId={memberId}
                                percent={percent}
                            />
                        )}
                        {job.review && (
                            <ReviewReceivedButton
                                jobId={job.job_id}
                                review={job.review}
                                className="w-full"
                            />
                        )}
                    </li>
                ))}
            </ul>
            {jobs.length > limit && (
                <Button
                    variant="outline"
                    className="w-full"
                    onClick={() => setLimit(limit + PAGE)}
                >
                    {t('cabinet.jobs.more')}
                </Button>
            )}
        </div>
    );
}

function JobMoney({ job }: { job: OwnerJob }) {
    const t = useTrans();
    const body = (
        <>
            <JobHead job={job} />
            <dl className="mt-2 grid gap-1 text-sm">
                <Money label={t('cash.job.revenue')} value={job.revenue} />
                <Money
                    label={t('cash.job.costs')}
                    value={`− ${job.expenses}`}
                />
                <Money
                    label={t('payouts.columns.profit')}
                    value={job.profit}
                    strong
                />
                <Money
                    label={
                        job.share_type === 'percent' && job.share_value
                            ? t('cash.job.share_percent', {
                                  percent: job.share_value,
                              })
                            : t('cabinet.jobs.share')
                    }
                    value={job.share ?? t('cabinet.jobs.not_set')}
                    strong={job.share !== null}
                />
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
            {job.url && (
                <span className="mt-2 flex items-center justify-end text-sm font-medium text-link">
                    {t('cabinet.jobs.open_job')}
                    <ChevronRight className="size-4" aria-hidden="true" />
                </span>
            )}
        </>
    );

    return job.url ? (
        <Link
            href={job.url}
            className="da-press block"
            data-test="owner-job-link"
        >
            {body}
        </Link>
    ) : (
        <div>{body}</div>
    );
}

/** Another percent or amount for this job, saved on leaving the field. */
function ShareEditor({
    job,
    memberId,
    percent,
}: {
    job: OwnerJob;
    memberId: number;
    percent: string | null;
}) {
    const t = useTrans();
    const { auth } = usePage().props;
    const [type, setType] = useState(job.share_type ?? 'percent');
    const [value, setValue] = useState(job.share_value ?? '');
    const [error, setError] = useState<string>();

    useEffect(() => {
        setType(job.share_type ?? 'percent');
        setValue(job.share_value ?? '');
    }, [job.share_type, job.share_value]);

    const save = (nextType: 'percent' | 'amount', nextValue: string) =>
        router.put(
            saveShare({ membership: memberId, job: job.job_id }).url,
            {
                share_type: nextType,
                share_value: nextValue.trim() === '' ? null : nextValue,
            },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => setError(undefined),
                onError: (errors) => setError(Object.values(errors)[0]),
            },
        );

    return (
        <div className="space-y-2">
            <div className="flex items-center gap-2">
                <SegmentedControl
                    label={t('cabinet.jobs.share')}
                    value={type}
                    // The other unit needs another number: the field is cleared, nothing is saved until it is typed.
                    onChange={(next) => {
                        setType(next);
                        setValue(
                            next === job.share_type
                                ? (job.share_value ?? '')
                                : '',
                        );
                    }}
                    options={[
                        { value: 'percent', label: t('payouts.percent') },
                        {
                            value: 'amount',
                            label: currencySymbol(
                                auth.company?.currency ?? 'USD',
                                auth.company?.locale,
                            ),
                        },
                    ]}
                />
                <Input
                    inputMode="decimal"
                    className="min-w-0 flex-1 text-right tabular-nums"
                    value={value}
                    onChange={(e) => setValue(e.target.value)}
                    onKeyDown={(e) =>
                        e.key === 'Enter' && e.currentTarget.blur()
                    }
                    onBlur={() => {
                        const same =
                            type === (job.share_type ?? 'percent') &&
                            value === (job.share_value ?? '');
                        // Left empty after switching % / $: nothing was typed.
                        const untouched =
                            value === '' &&
                            type !== (job.share_type ?? 'percent');
                        if (!same && !untouched) save(type, value);
                    }}
                    aria-label={t('cabinet.jobs.share')}
                    data-test="share-input"
                />
            </div>
            <InputError message={error} />
            {job.missing && (
                <p className="text-sm font-medium text-amber-800">
                    {t('payouts.no_share')}
                </p>
            )}
            {job.over && (
                <p
                    className="flex items-center gap-1.5 text-sm font-medium text-amber-800"
                    data-test="over-shared"
                >
                    <TriangleAlert className="size-4" aria-hidden="true" />
                    {t('cabinet.over.row', { percent: job.over })}
                </p>
            )}
            {job.own_share && percent !== null && (
                <Button
                    type="button"
                    variant="tertiary"
                    size="sm"
                    onClick={() => save('percent', '')}
                    data-test="share-reset"
                >
                    {t('cabinet.percent.reset', { percent })}
                </Button>
            )}
        </div>
    );
}
