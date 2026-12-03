import { Wrench } from 'lucide-react';
import { useTrans } from '@/lib/i18n';
import type { ServiceCall } from '@/lib/service-call';

/**
 * "Service call" over the first line of New invoice, Invoice for …, Charge reader and New charge (December 3 task):
 * one tap adds the company's service call line (Company → Invoices), or fills the first line when it is empty.
 */
export function ServiceCallChip({
    serviceCall,
    onAdd,
}: {
    serviceCall: ServiceCall;
    onAdd: () => void;
}) {
    const t = useTrans();

    return (
        <div className="flex">
            <button
                type="button"
                className="da-chip da-press inline-flex min-h-11 items-center gap-2 rounded-full px-4 text-sm font-semibold text-primary"
                onClick={onAdd}
                data-test="service-call-chip"
            >
                <Wrench className="size-4" />
                {t('billing.service_call.chip')}
                <span className="text-muted-foreground">
                    {serviceCall.amount}
                </span>
            </button>
        </div>
    );
}
