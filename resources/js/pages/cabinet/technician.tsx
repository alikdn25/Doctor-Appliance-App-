import { Head } from '@inertiajs/react';
import { useState } from 'react';
import { OwnerJobs } from '@/components/cabinet/owner-jobs';
import { OwnerPayouts } from '@/components/cabinet/owner-payouts';
import { CabinetOverview } from '@/components/cabinet/overview';
import { SettlementCard } from '@/components/cabinet/settlement-card';
import { SharePercent } from '@/components/cabinet/share-percent';
import type { Cabinet, HandedOver, OwnerJob } from '@/components/cabinet/types';
import { ScreenHeader } from '@/components/screen-header';
import { SwipeTabs } from '@/components/ui/swipe-tabs';
import { useFreshPage } from '@/hooks/use-fresh-page';
import { useTrans } from '@/lib/i18n';
import { index, needToClose } from '@/routes/technicians';
import type { Option } from '@/types';

type Tab = 'overview' | 'jobs' | 'payouts';

type Props = {
    member: { id: number; name: string; percent: string | null };
    tab: Tab;
    cabinet: Cabinet;
    jobs: OwnerJob[];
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
                                        cash={cabinet.settlement.cash_minor}
                                        jobs={jobs}
                                        history={cabinet.history}
                                        memberId={member.id}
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
