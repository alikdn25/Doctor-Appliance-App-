import { router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import {
    billToOfJob,
    billToForRole,
    emptyBillTo,
    PayerFields,
    RoleSwitch,
} from '@/components/jobs/payer-fields';
import type {
    CustomerRole,
    JobBillTo,
    PayerKind,
    SavedJobPayer,
} from '@/components/jobs/payer-fields';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useTrans } from '@/lib/i18n';

/**
 * "Bill to" of a saved job (December 23 task): opened by the Bill to line, by "+ Add landlord or company" and by the
 * question before a document is sent. Saves only who called, who pays and the billing address.
 */
export function PayerSheet({
    saved,
    siteAddress,
    open,
    onOpenChange,
    startWith,
    onSaved,
}: {
    saved: SavedJobPayer;
    siteAddress?: string | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Chosen on opening: "Add landlord" or "Add company". */
    startWith?: PayerKind;
    onSaved?: () => void;
}) {
    const t = useTrans();
    const country = usePage().props.auth.company?.country ?? 'US';
    const [role, setRole] = useState<CustomerRole>(saved.role ?? 'owner');
    const [value, setValue] = useState<JobBillTo>(() =>
        billToOfJob(saved, country),
    );
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        if (!open) return;
        setRole(saved.role ?? 'owner');
        setValue(
            startWith && startWith !== saved.kind
                ? emptyBillTo(startWith, country, saved.customer_billing)
                : billToOfJob(saved, country),
        );
        setErrors({});
        // Reset only when the sheet opens.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, startWith]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        // The sheet may stand inside another form (sending a document).
        event.stopPropagation();
        setBusy(true);
        router.put(
            saved.url,
            {
                ...(role !== (saved.role ?? 'owner')
                    ? { customer_role: role }
                    : {}),
                bill_to: value,
            },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => {
                    onOpenChange(false);
                    onSaved?.();
                },
                onError: (e) => setErrors(e),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent
                side="bottom"
                className="mx-auto flex max-h-[90dvh] max-w-xl flex-col gap-3 overflow-y-auto rounded-t-3xl p-4 pb-[calc(1rem+env(safe-area-inset-bottom))]"
                data-test="payer-sheet"
                onOpenAutoFocus={(event) => event.preventDefault()}
            >
                <SheetHeader className="p-0 pr-8">
                    <SheetTitle>{t('jobs.payer.who_pays')}</SheetTitle>
                    <SheetDescription className="sr-only">
                        {t('jobs.payer.bill_to')}
                    </SheetDescription>
                </SheetHeader>
                <form onSubmit={submit} className="space-y-4">
                    <RoleSwitch
                        value={role}
                        onChange={(next) => {
                            setRole(next);
                            setValue((v) =>
                                billToForRole(
                                    v,
                                    next,
                                    country,
                                    saved.customer_billing,
                                ),
                            );
                        }}
                    />
                    <PayerFields
                        id="payer"
                        role={role}
                        value={value}
                        onChange={setValue}
                        siteAddress={siteAddress}
                        customerBilling={saved.customer_billing}
                        errors={errors}
                    />
                    <div className="da-sheet-actions">
                        <Button
                            type="submit"
                            size="lg"
                            className="w-full"
                            loading={busy}
                            data-test="payer-save"
                        >
                            {t('common.save')}
                        </Button>
                    </div>
                </form>
            </SheetContent>
        </Sheet>
    );
}
