import { Link } from '@inertiajs/react';
import { ChevronDown, History } from 'lucide-react';
import { DateText } from '@/components/ui/date-text';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';

export type PreviousJob = {
    id: number;
    number: number;
    date: string;
    property_id: number | null;
    address: string | null;
    appliance: string | null;
    brand: string | null;
    problem: string | null;
    done: string | null;
    status_label: string;
    /** Null: a technician reads somebody else's job here only. */
    url: string | null;
    /** The office only; a technician never receives any amount. */
    total?: string | null;
};

/**
 * "Previous jobs" of the customer (December 29 task), folded: day, address, appliance, brand, problem, what was done.
 * The jobs at the address picked come first.
 */
export function PreviousJobs({
    jobs,
    propertyId = null,
    className,
}: {
    jobs: PreviousJob[];
    propertyId?: number | null;
    className?: string;
}) {
    const t = useTrans();

    if (jobs.length === 0) return null;

    const here = (job: PreviousJob) =>
        propertyId !== null && job.property_id === propertyId;
    const sorted = [...jobs].sort((a, b) => Number(here(b)) - Number(here(a)));

    return (
        <details
            className={cn('da-card group', className)}
            data-test="previous-jobs"
        >
            <summary className="flex min-h-12 cursor-pointer list-none items-center gap-2 px-4 text-sm font-semibold [&::-webkit-details-marker]:hidden">
                <History className="size-5 text-muted-foreground" />
                <span className="flex-1">
                    {t('customers.previous_jobs.title')}
                </span>
                <span className="da-soft rounded-full px-2 py-0.5 text-xs">
                    {jobs.length}
                </span>
                <ChevronDown className="size-5 transition-transform group-open:rotate-180" />
            </summary>
            <ul className="divide-y border-t">
                {sorted.map((job) => (
                    <li
                        key={job.id}
                        className="space-y-0.5 px-4 py-3 text-sm"
                        data-test={`previous-job-${job.id}`}
                    >
                        <p className="flex flex-wrap items-baseline gap-x-2 font-semibold">
                            <DateText value={job.date} format="date-only" />
                            {job.url ? (
                                <Link
                                    href={job.url}
                                    className="font-medium text-link"
                                >
                                    #{job.number}
                                </Link>
                            ) : (
                                <span className="font-medium text-muted-foreground">
                                    #{job.number}
                                </span>
                            )}
                            {here(job) && (
                                <span className="da-soft rounded-full px-2 py-0.5 text-xs font-medium">
                                    {t('customers.previous_jobs.at_address')}
                                </span>
                            )}
                            {job.total && (
                                <span className="ml-auto">{job.total}</span>
                            )}
                        </p>
                        {job.address && !here(job) && (
                            <p className="text-muted-foreground">
                                {job.address}
                            </p>
                        )}
                        {(job.appliance || job.brand) && (
                            <p>
                                {[job.appliance, job.brand]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </p>
                        )}
                        {job.problem && (
                            <p className="break-words">
                                <span className="text-muted-foreground">
                                    {t('customers.previous_jobs.problem')}:{' '}
                                </span>
                                {job.problem}
                            </p>
                        )}
                        <p className="break-words">
                            <span className="text-muted-foreground">
                                {t('customers.previous_jobs.done')}:{' '}
                            </span>
                            {job.done ?? job.status_label}
                        </p>
                    </li>
                ))}
            </ul>
        </details>
    );
}
