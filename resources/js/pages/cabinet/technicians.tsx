import { Head, Link } from '@inertiajs/react';
import { ChevronRight, Users } from 'lucide-react';
import { ResultText } from '@/components/cabinet/settlement-card';
import type { SettlementResult } from '@/components/cabinet/types';
import { ScreenHeader } from '@/components/screen-header';
import { EmptyState } from '@/components/ui/empty-state';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { index, show } from '@/routes/technicians';

type Card = {
    id: number;
    name: string;
    is_active: boolean;
    percent: string | null;
    ready: string;
    cash: string;
    settlement: SettlementResult;
    waiting: string;
    waiting_count: number;
    need_to_close: number;
    jobs: number;
    reviews: number;
};

/** More → Technicians (Owner only): the total to pay out and a card of each technician. */
export default function Technicians({
    total,
    technicians,
}: {
    total: string;
    technicians: Card[];
}) {
    const t = useTrans();

    return (
        <>
            <Head title={t('cabinet.technicians.title')} />
            <ScreenHeader title={t('cabinet.technicians.title')} />
            <div className="mx-auto w-full max-w-2xl space-y-4 p-4 pb-24">
                <section className="da-card p-4">
                    <h2 className="text-sm font-medium text-muted-foreground">
                        {t('cabinet.technicians.total')}
                    </h2>
                    <p
                        className="text-4xl font-bold [overflow-wrap:anywhere] text-[#116130] tabular-nums"
                        data-test="technicians-total"
                    >
                        {total}
                    </p>
                </section>
                {technicians.length === 0 && (
                    <EmptyState
                        icon={Users}
                        title={t('cabinet.technicians.empty')}
                    />
                )}
                {technicians.map((technician) => (
                    <Link
                        key={technician.id}
                        href={show(technician.id)}
                        className="da-card da-press block space-y-3 p-4"
                        data-test="technician-card"
                    >
                        <div className="flex items-center gap-2">
                            <span className="min-w-0 flex-1 truncate text-base font-semibold">
                                {technician.name}
                            </span>
                            {!technician.is_active && (
                                <span className="rounded-full bg-slate-200 px-2 py-0.5 text-xs font-medium text-slate-700">
                                    {t('cabinet.technicians.inactive')}
                                </span>
                            )}
                            <span
                                className={cn(
                                    'rounded-full px-2.5 py-0.5 text-xs font-semibold',
                                    technician.percent === null
                                        ? 'bg-amber-200 text-amber-900'
                                        : 'bg-sky-100 text-sky-900',
                                )}
                            >
                                {technician.percent === null
                                    ? t('cabinet.percent.set')
                                    : `${technician.percent}%`}
                            </span>
                            <ChevronRight
                                className="size-5 shrink-0 text-muted-foreground"
                                aria-hidden="true"
                            />
                        </div>
                        <dl className="grid grid-cols-2 gap-x-3 gap-y-2 text-sm">
                            <Fact
                                label={t('cabinet.technicians.ready')}
                                value={technician.ready}
                                large
                            />
                            <Fact
                                label={t('cabinet.technicians.waiting')}
                                value={technician.waiting}
                                large
                            />
                            <Fact
                                label={t('cash.settlement.in_hand')}
                                value={technician.cash}
                                large
                            />
                        </dl>
                        <p
                            className="da-raised rounded-2xl px-3 py-2.5 text-base font-bold [overflow-wrap:anywhere]"
                            data-test="technician-result"
                        >
                            <ResultText
                                result={technician.settlement}
                                name={technician.name}
                            />
                        </p>
                        <dl className="grid grid-cols-3 gap-x-3 text-sm">
                            <Fact
                                label={t('cabinet.technicians.need')}
                                value={technician.need_to_close}
                            />
                            <Fact
                                label={t('cabinet.technicians.jobs')}
                                value={technician.jobs}
                            />
                            <Fact
                                label={t('cabinet.technicians.reviews')}
                                value={technician.reviews}
                            />
                        </dl>
                    </Link>
                ))}
            </div>
        </>
    );
}

function Fact({
    label,
    value,
    large = false,
}: {
    label: string;
    value: string | number;
    large?: boolean;
}) {
    return (
        <div className="flex min-w-0 flex-col">
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd
                className={cn(
                    'mt-auto font-bold tabular-nums',
                    large && 'text-lg [overflow-wrap:anywhere]',
                )}
            >
                {value}
            </dd>
        </div>
    );
}

Technicians.layout = {
    breadcrumbs: [{ title: 'cabinet.technicians.title', href: index() }],
};
