import { Link } from '@inertiajs/react';
import { SettlementAmounts } from '@/components/cabinet/settlement-card';
import type { SettlementResult } from '@/components/cabinet/types';
import { index as cabinet } from '@/routes/cabinet';

/** The technician's two amounts on Today: by e-transfer and in cash; opens My cabinet. */
export function SettlementTodayCard({ result }: { result: SettlementResult }) {
    return (
        <Link
            href={cabinet()}
            className="da-card da-press block p-2"
            data-test="ready-to-be-paid-card"
        >
            <SettlementAmounts result={result} />
        </Link>
    );
}
