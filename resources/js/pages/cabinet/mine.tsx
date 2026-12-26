import { Head } from '@inertiajs/react';
import { Trophy } from 'lucide-react';
import { useEffect, useState } from 'react';
import { CabinetOverview } from '@/components/cabinet/overview';
import { SettlementCard } from '@/components/cabinet/settlement-card';
import type { Cabinet } from '@/components/cabinet/types';
import { ScreenHeader } from '@/components/screen-header';
import { useFreshPage } from '@/hooks/use-fresh-page';
import { xsrfToken } from '@/lib/http';
import { useTrans } from '@/lib/i18n';
import { index, needToClose, recordsSeen } from '@/routes/cabinet';

/**
 * My cabinet (technician, view only): the share, the cash in hand and the result, Waiting for customer payment, Need to close, the statistics, My
 * jobs and Payout history. Only the technician's own amounts come from the server.
 */
export default function MyCabinet({
    cabinet,
    newRecords,
    recordsToSee,
}: {
    cabinet: Cabinet;
    newRecords: ('day' | 'week' | 'month')[];
    recordsToSee: boolean;
}) {
    const t = useTrans();
    const old = useFreshPage(cabinet.stamp);
    // Kept while the screen is open: the server congratulates once.
    const [congratulate, setCongratulate] = useState(old ? [] : newRecords);

    useEffect(() => {
        if (old || !recordsToSee) return;
        void fetch(recordsSeen().url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-XSRF-TOKEN': xsrfToken(),
            },
        }).catch(() => undefined);
    }, [old, recordsToSee]);

    useEffect(() => {
        if (congratulate.length === 0) return;
        const timer = setTimeout(() => setCongratulate([]), 8000);

        return () => clearTimeout(timer);
    }, [congratulate]);

    return (
        <>
            <Head title={t('cabinet.title')} />
            <ScreenHeader title={t('cabinet.title')} />
            <div className="mx-auto w-full max-w-2xl space-y-4 p-4 pb-24">
                {congratulate.length > 0 && (
                    <div
                        role="status"
                        className="da-success flex min-h-14 items-center gap-3 rounded-2xl px-4 py-3"
                        data-test="new-record"
                    >
                        <Trophy
                            className="size-6 shrink-0 text-amber-300"
                            aria-hidden="true"
                        />
                        <p className="font-semibold">
                            {t('cabinet.stats.new_record')}{' '}
                            {congratulate
                                .map((kind) => t(`cabinet.stats.${kind}`))
                                .join(' · ')}
                        </p>
                    </div>
                )}
                <CabinetOverview
                    cabinet={cabinet}
                    needToCloseUrl={needToClose().url}
                    settlement={<SettlementCard cabinet={cabinet} />}
                />
            </div>
        </>
    );
}

MyCabinet.layout = {
    breadcrumbs: [{ title: 'cabinet.title', href: index() }],
};
