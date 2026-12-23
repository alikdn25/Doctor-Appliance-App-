import { Link } from '@inertiajs/react';
import { BadgeDollarSign, ChevronRight } from 'lucide-react';
import { useTrans } from '@/lib/i18n';
import { index as cabinet } from '@/routes/cabinet';

/** "Ready to be paid" on the technician's Today; opens My cabinet. */
export function ReadyToBePaidCard({ amount }: { amount: string }) {
    const t = useTrans();

    return (
        <Link
            href={cabinet()}
            className="da-card da-press flex min-h-14 items-center gap-3 px-3 py-2.5"
            data-test="ready-to-be-paid-card"
        >
            <span className="da-paid flex size-10 shrink-0 items-center justify-center rounded-xl text-white">
                <BadgeDollarSign className="size-5" aria-hidden="true" />
            </span>
            <span className="min-w-0 flex-1 text-sm font-medium">
                {t('cabinet.ready')}
            </span>
            <span className="text-lg font-bold tabular-nums">{amount}</span>
            <ChevronRight
                className="size-5 shrink-0 text-muted-foreground"
                aria-hidden="true"
            />
        </Link>
    );
}
