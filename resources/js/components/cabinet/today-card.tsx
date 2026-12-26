import { Link } from '@inertiajs/react';
import { BadgeDollarSign, ChevronRight } from 'lucide-react';
import { ResultText } from '@/components/cabinet/settlement-card';
import type { SettlementResult } from '@/components/cabinet/types';
import { index as cabinet } from '@/routes/cabinet';

/** "You will receive $55.00" / "You owe the company $80.00" on the technician's Today; opens My cabinet. */
export function SettlementTodayCard({ result }: { result: SettlementResult }) {
    return (
        <Link
            href={cabinet()}
            className="da-card da-press flex min-h-14 items-center gap-3 px-3 py-2.5"
            data-test="ready-to-be-paid-card"
        >
            <span className="da-paid flex size-10 shrink-0 items-center justify-center rounded-xl text-white">
                <BadgeDollarSign className="size-5" aria-hidden="true" />
            </span>
            <span className="min-w-0 flex-1 text-base font-bold [overflow-wrap:anywhere]">
                <ResultText result={result} />
            </span>
            <ChevronRight
                className="size-5 shrink-0 text-muted-foreground"
                aria-hidden="true"
            />
        </Link>
    );
}
