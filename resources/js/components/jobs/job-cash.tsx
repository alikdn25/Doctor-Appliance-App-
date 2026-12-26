import { router } from '@inertiajs/react';
import { Banknote, Check, ChevronRight } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { CashHolderField } from '@/components/billing/cash-fields';
import type { CashSetup } from '@/components/billing/cash-fields';
import { normalizeNumber } from '@/components/billing/money';
import { FormField } from '@/components/form-field';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import { update } from '@/routes/payments';

/** A cash payment of the job: how much and who has it. */
export type CashPayment = {
    payment_id: number;
    amount: string;
    amount_input: string;
    /** null = recorded before December 26 without a person. */
    holder: string | null;
    holder_id: number | null;
    can_edit: boolean;
    people: CashSetup['people'];
};

/**
 * "Cash: $315 · Anton" on the job (December 26 task), a row per cash payment; a tap corrects the amount and who has
 * the cash. A technician can correct only their own cash, until it is handed over or taken off a payout.
 */
export function JobCash({ payments }: { payments: CashPayment[] }) {
    const t = useTrans();
    const [editing, setEditing] = useState<CashPayment | null>(null);

    if (payments.length === 0) return null;

    return (
        <div className="grid gap-2" data-test="job-cash">
            {payments.map((payment) => {
                const text = (
                    <>
                        <Banknote
                            className="size-5 shrink-0 text-[#116130]"
                            aria-hidden="true"
                        />
                        <span className="min-w-0 flex-1 truncate text-left">
                            {t('cash.on_job', { amount: payment.amount })}
                            {payment.holder && ` · ${payment.holder}`}
                            {!payment.holder && payment.can_edit && (
                                <span className="font-normal text-link">
                                    {' '}
                                    · {t('cash.no_holder')}
                                </span>
                            )}
                        </span>
                    </>
                );
                const look =
                    'da-raised flex min-h-12 w-full items-center gap-2 rounded-2xl px-3 text-sm font-semibold';

                return payment.can_edit ? (
                    <button
                        key={payment.payment_id}
                        type="button"
                        className={`${look} da-press`}
                        onClick={() => setEditing(payment)}
                        data-test="job-cash-row"
                    >
                        {text}
                        <ChevronRight
                            className="size-5 shrink-0 text-muted-foreground"
                            aria-hidden="true"
                        />
                    </button>
                ) : (
                    <p
                        key={payment.payment_id}
                        className={look}
                        data-test="job-cash-row"
                    >
                        {text}
                    </p>
                );
            })}
            <Dialog
                open={editing !== null}
                onOpenChange={(open) => !open && setEditing(null)}
            >
                <DialogContent
                    className="sm:max-w-sm"
                    aria-describedby={undefined}
                    data-test="edit-cash-dialog"
                >
                    <DialogHeader>
                        <DialogTitle>{t('cash.edit')}</DialogTitle>
                    </DialogHeader>
                    {editing && (
                        <EditCash
                            key={editing.payment_id}
                            payment={editing}
                            onDone={() => setEditing(null)}
                        />
                    )}
                </DialogContent>
            </Dialog>
        </div>
    );
}

function EditCash({
    payment,
    onDone,
}: {
    payment: CashPayment;
    onDone: () => void;
}) {
    const t = useTrans();
    const [amount, setAmount] = useState(payment.amount_input);
    const [holderId, setHolderId] = useState(payment.holder_id);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        router.patch(
            update(payment.payment_id).url,
            { amount: normalizeNumber(amount), cash_holder_id: holderId },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onSuccess: onDone,
                onError: setErrors,
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <form onSubmit={submit} className="grid gap-3">
            <FormField
                id="edit-cash-amount"
                label={t('cash.received')}
                error={errors.amount ?? errors.payment}
            >
                <Input
                    id="edit-cash-amount"
                    inputMode="decimal"
                    className="text-lg font-bold tabular-nums"
                    value={amount}
                    onChange={(e) => setAmount(e.target.value)}
                    data-test="cash-received"
                />
            </FormField>
            <CashHolderField
                id="edit-cash-holder"
                people={payment.people}
                value={holderId}
                onChange={setHolderId}
                error={errors.cash_holder_id}
            />
            <Button
                type="submit"
                size="lg"
                loading={busy}
                data-test="edit-cash-save"
            >
                <Check /> {t('common.save')}
            </Button>
        </form>
    );
}
