import { Head, Link, router } from '@inertiajs/react';
import { Plus, Search } from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { ScreenHeader } from '@/components/screen-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useCompanyTime } from '@/lib/datetime';
import { useTrans } from '@/lib/i18n';
import { blank, create, start } from '@/routes/invoices';

type StartJob = {
    id: number;
    number: number;
    customer: string;
    description: string | null;
    created_at: string | null;
    today: boolean;
    visit_start: string | null;
    address: string | null;
    status_label: string;
    technicians: string[];
    invoices: string[];
};

/**
 * "+" → Invoice (December 18 task): the search on top looks through every job, as on My Jobs; below it the open jobs,
 * today's first. A tap on a job opens its new invoice; "New invoice — new customer" at the bottom starts one with an
 * empty customer and address (the customer and the job are made on save).
 */
export default function StartInvoice({
    jobs,
    search: initialSearch,
}: {
    jobs: StartJob[];
    search: string;
}) {
    const t = useTrans();
    const time = useCompanyTime();
    const [search, setSearch] = useState(initialSearch);
    const searching = initialSearch.trim() !== '';
    const submit = (event: FormEvent) => {
        event.preventDefault();
        router.get(start().url, search.trim() === '' ? {} : { search }, {
            preserveState: true,
            replace: true,
        });
    };

    return (
        <>
            <Head title={t('invoices.add')} />
            <ScreenHeader title={t('invoices.add')} />
            <div className="mx-auto w-full max-w-3xl space-y-4 p-4 pb-28 sm:p-6">
                <form onSubmit={submit} className="flex gap-2" role="search">
                    <Input
                        type="search"
                        value={search}
                        placeholder={t('invoices.search_jobs')}
                        aria-label={t('common.search')}
                        className="min-h-12 text-base"
                        onChange={(event) => setSearch(event.target.value)}
                        data-test="invoice-start-search"
                    />
                    <Button
                        type="submit"
                        variant="outline"
                        size="icon"
                        className="size-12 shrink-0"
                        aria-label={t('common.search')}
                    >
                        <Search />
                    </Button>
                </form>
                <h2 className="text-sm font-semibold text-muted-foreground">
                    {t(
                        searching
                            ? 'invoices.search_results'
                            : 'invoices.open_jobs',
                    )}
                </h2>
                <ul className="space-y-3" data-test="invoice-start-jobs">
                    {jobs.map((job) => (
                        <li key={job.id}>
                            <Link
                                href={create(job.id)}
                                className="da-card block p-4 focus-visible:outline-2 focus-visible:outline-ring"
                                data-test="invoice-start-job"
                            >
                                <span className="flex flex-wrap items-center justify-between gap-2">
                                    <span className="min-w-0 truncate font-semibold">
                                        #{job.number} · {job.customer}
                                    </span>
                                    <span className="flex shrink-0 items-center gap-1.5">
                                        {job.today && (
                                            <span className="rounded-md bg-primary/10 px-2 py-0.5 text-xs font-semibold text-primary">
                                                {t('invoices.today_badge', {
                                                    time: job.visit_start
                                                        ? time.time(
                                                              job.visit_start,
                                                          )
                                                        : '',
                                                })}
                                            </span>
                                        )}
                                        <span className="rounded-md bg-muted px-2 py-0.5 text-xs font-medium">
                                            {job.status_label}
                                        </span>
                                    </span>
                                </span>
                                <p className="mt-1 text-sm text-muted-foreground">
                                    {[
                                        !job.today && job.created_at
                                            ? time.date(job.created_at)
                                            : null,
                                        job.address,
                                        job.technicians.join(', ') || null,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </p>
                                {job.invoices.length > 0 && (
                                    <p className="mt-1 text-sm font-medium text-amber-700">
                                        {t('invoices.job_invoices', {
                                            numbers: job.invoices.join(', '),
                                        })}
                                    </p>
                                )}
                                {job.description && (
                                    <p className="mt-1 line-clamp-2 text-sm">
                                        {job.description}
                                    </p>
                                )}
                            </Link>
                        </li>
                    ))}
                </ul>
                {jobs.length === 0 && (
                    <p className="text-sm text-muted-foreground">
                        {t(
                            searching
                                ? 'invoices.no_jobs'
                                : 'invoices.no_open_jobs',
                        )}
                    </p>
                )}
                <Button
                    asChild
                    size="lg"
                    className="mt-2 min-h-14 w-full text-base"
                >
                    <Link href={blank()} data-test="invoice-new-customer">
                        <Plus />
                        {t('invoices.new_invoice_new_customer')}
                    </Link>
                </Button>
            </div>
        </>
    );
}
