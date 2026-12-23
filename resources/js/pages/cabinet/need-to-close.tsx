import { Head, Link } from '@inertiajs/react';
import { CheckCircle2 } from 'lucide-react';
import { ScreenHeader } from '@/components/screen-header';
import { Button } from '@/components/ui/button';
import { DateText } from '@/components/ui/date-text';
import { EmptyState } from '@/components/ui/empty-state';
import { useFreshPage } from '@/hooks/use-fresh-page';
import { useTrans } from '@/lib/i18n';

type Props = {
    jobs: {
        job_id: number;
        number: number;
        date: string | null;
        customer: string | null;
        reason: 'close_job' | 'create_invoice' | 'send_invoice' | 'add_amount';
        action_url: string;
    }[];
    stamp: string;
    back: string;
    /** The technician's name on the Owner's screen. */
    name: string | null;
};

/** "Need to close": what each job misses and the one button that does it. */
export default function NeedToClose({ jobs, stamp, back, name }: Props) {
    const t = useTrans();
    useFreshPage(stamp);

    return (
        <>
            <Head title={t('cabinet.need.title')} />
            <ScreenHeader
                title={t('cabinet.need.title')}
                subtitle={name ?? undefined}
                back={back}
            />
            <div className="mx-auto w-full max-w-2xl p-4 pb-24">
                {jobs.length === 0 ? (
                    <EmptyState
                        icon={CheckCircle2}
                        title={t('cabinet.need.all_done')}
                        description={t('cabinet.need.all_done_hint')}
                    />
                ) : (
                    <ul className="space-y-3">
                        {jobs.map((job) => (
                            <li
                                key={job.job_id}
                                className="da-card space-y-3 p-3"
                                data-test="need-row"
                            >
                                <div>
                                    <p className="truncate font-semibold">
                                        {job.customer ?? `#${job.number}`}
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        <DateText
                                            value={job.date}
                                            format="date-only"
                                        />{' '}
                                        · #{job.number}
                                    </p>
                                    <p className="mt-1 text-sm">
                                        {t(
                                            `cabinet.need.reasons.${job.reason}`,
                                        )}
                                    </p>
                                </div>
                                <Button
                                    asChild
                                    variant="outline"
                                    className="h-12 w-full"
                                    data-test="need-action"
                                >
                                    <Link href={job.action_url}>
                                        {t(
                                            `cabinet.need.actions.${job.reason}`,
                                        )}
                                    </Link>
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}
