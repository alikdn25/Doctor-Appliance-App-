import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { OwnerJobs } from '@/components/cabinet/owner-jobs';
import { OwnerPayouts } from '@/components/cabinet/owner-payouts';
import { CabinetOverview } from '@/components/cabinet/overview';
import { SettlementCard } from '@/components/cabinet/settlement-card';
import { SharePercent } from '@/components/cabinet/share-percent';
import type {
    Cabinet,
    HandedOver,
    OwnerJob,
    Payable,
} from '@/components/cabinet/types';
import { ScreenHeader } from '@/components/screen-header';
import { SwipeTabs } from '@/components/ui/swipe-tabs';
import { BookJobsSwitch } from '@/components/team/book-jobs-switch';
import { SwitchRow } from '@/components/ui/switch-row';
import { useFreshPage } from '@/hooks/use-fresh-page';
import { useTrans } from '@/lib/i18n';
import { editJobs, index, needToClose } from '@/routes/technicians';
import type { Option } from '@/types';

type Tab = 'overview' | 'jobs' | 'payouts';

type Props = {
    member: {
        id: number;
        name: string;
        percent: string | null;
        can_edit_jobs: boolean;
        can_book_jobs: boolean;
    };
    tab: Tab;
    cabinet: Cabinet;
    jobs: OwnerJob[];
    payables: Payable[];
    handedOver: HandedOver[];
    methods: Option[];
    today: string;
};

/** The Owner's view of a technician's cabinet: Overview (as the technician sees it), Jobs and Payouts. */
export default function Technician({
    member,
    tab: initialTab,
    cabinet,
    jobs,
    payables,
    handedOver,
    methods,
    today,
}: Props) {
    const t = useTrans();
    useFreshPage(cabinet.stamp);
    const [tab, setTab] = useState<Tab>(initialTab);
    // Kept in the address, so ← from a job returns to the same tab.
    const choose = (next: Tab) => {
        setTab(next);
        const url = new URL(window.location.href);
        url.searchParams.set('tab', next);
        window.history.replaceState(window.history.state, '', url);
    };
    const settlement = (
        <SettlementCard
            cabinet={cabinet}
            owner={{ member, handedOver, today }}
        />
    );
    const share = <SharePercent key={member.percent} member={member} />;

    return (
        <>
            <Head title={member.name} />
            <ScreenHeader title={member.name} back={index()} />
            <div className="mx-auto w-full max-w-2xl p-4 pb-24">
                <SwipeTabs
                    label={member.name}
                    value={tab}
                    onChange={choose}
                    tabs={[
                        {
                            value: 'overview',
                            label: t('cabinet.tabs.overview'),
                            content: (
                                <div className="space-y-4">
                                    {settlement}
                                    {share}
                                    <div className="da-card p-3">
                                        <SwitchRow
                                            checked={member.can_edit_jobs}
                                            onChange={(can_edit_jobs) =>
                                                router.put(
                                                    editJobs(member.id).url,
                                                    { can_edit_jobs },
                                                    {
                                                        preserveScroll: true,
                                                        preserveState: true,
                                                    },
                                                )
                                            }
                                            label={t('cabinet.can_edit_jobs')}
                                            testId="can-edit-jobs"
                                        />
                                        <p className="px-1 text-xs text-muted-foreground">
                                            {t('cabinet.can_edit_jobs_hint')}
                                        </p>
                                        <div className="mt-3 border-t pt-2">
                                            <BookJobsSwitch
                                                membershipId={member.id}
                                                checked={member.can_book_jobs}
                                            />
                                        </div>
                                    </div>
                                    <CabinetOverview
                                        cabinet={cabinet}
                                        needToCloseUrl={
                                            needToClose(member.id).url
                                        }
                                    />
                                </div>
                            ),
                        },
                        {
                            value: 'jobs',
                            label: t('cabinet.tabs.jobs'),
                            content: (
                                <div className="space-y-4">
                                    {member.percent === null && share}
                                    <OwnerJobs
                                        jobs={jobs}
                                        memberId={member.id}
                                        percent={member.percent}
                                    />
                                </div>
                            ),
                        },
                        {
                            value: 'payouts',
                            label: t('cabinet.tabs.payouts'),
                            content: (
                                <div className="space-y-4">
                                    {settlement}
                                    <OwnerPayouts
                                        payables={payables}
                                        missing={
                                            jobs.filter((job) => job.missing)
                                                .length
                                        }
                                        owes={cabinet.settlement.owes_minor}
                                        history={cabinet.history}
                                        member={member}
                                        methods={methods}
                                        today={today}
                                        onSetShares={() => choose('jobs')}
                                    />
                                </div>
                            ),
                        },
                    ]}
                />
            </div>
        </>
    );
}
