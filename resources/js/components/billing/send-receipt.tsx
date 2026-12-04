import { useForm } from '@inertiajs/react';
import { Receipt, Send } from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useState } from 'react';
import { FormField } from '@/components/form-field';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useCompanyTime } from '@/lib/datetime';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';

/** The "Send receipt" window's setup: where it posts, the email to fill in, and who it already went to. */
export type ReceiptSetup = {
    url: string;
    email: string;
    sent: { to: string; at: string | null }[];
};

/**
 * "Send receipt" (December 4 task): the customer's email filled in (it can be changed or a new one typed; a new one
 * is kept on the customer) and Send, as many times as needed. Shows who the receipt already went to and when.
 */
export function SendReceiptDialog({
    setup,
    open,
    onOpenChange,
}: {
    setup: ReceiptSetup;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const t = useTrans();
    const time = useCompanyTime();
    const form = useForm({ email: setup.email });

    useEffect(() => {
        if (open) {
            form.clearErrors();
            form.setData({ email: setup.email });
        }
        // Reset only when the window opens.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(setup.url, {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        });
    };

    const typed = form.data.email.trim().toLowerCase();
    const isNew = typed !== '' && typed !== setup.email.trim().toLowerCase();

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent data-test="send-receipt-dialog">
                <DialogHeader>
                    <DialogTitle>{t('documents.receipt.title')}</DialogTitle>
                    <DialogDescription>
                        {t('documents.receipt.description')}
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="space-y-4">
                    <FormField
                        id="receipt-email"
                        label={t('documents.to')}
                        hint={
                            isNew
                                ? t('documents.receipt.email_saved')
                                : setup.email
                                  ? undefined
                                  : t('documents.no_email')
                        }
                        error={form.errors.email}
                    >
                        <Input
                            id="receipt-email"
                            type="email"
                            inputMode="email"
                            autoComplete="email"
                            value={form.data.email}
                            onChange={(e) =>
                                form.setData('email', e.target.value)
                            }
                            required
                            data-test="send-receipt-email"
                        />
                    </FormField>
                    <Button
                        type="submit"
                        className="min-h-11 w-full"
                        disabled={form.processing}
                        data-test="send-receipt-submit"
                    >
                        <Send /> {t('documents.send')}
                    </Button>
                </form>
                {setup.sent.length > 0 && (
                    <div className="space-y-1" data-test="send-receipt-history">
                        <p className="text-sm font-semibold">
                            {t('documents.receipt.already_sent')}
                        </p>
                        <ul className="max-h-40 space-y-1 overflow-y-auto text-sm text-muted-foreground">
                            {setup.sent.map((row, i) => (
                                <li key={`${row.to}-${row.at}-${i}`}>
                                    {[
                                        row.to,
                                        row.at ? time.dateTime(row.at) : null,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}

/**
 * The "Send receipt" button with its window. `header` draws it on the dark header; otherwise an outline button.
 * Nothing is drawn without a setup (nothing paid, or not allowed).
 */
export function SendReceiptButton({
    setup,
    variant = 'outline',
    className,
}: {
    setup: ReceiptSetup | null | undefined;
    variant?: 'header' | 'outline';
    className?: string;
}) {
    const t = useTrans();
    const [open, setOpen] = useState(false);

    if (!setup) {
        return null;
    }

    return (
        <>
            {variant === 'header' ? (
                <button
                    type="button"
                    className={cn(
                        'da-header-btn da-press flex h-10 shrink-0 items-center gap-1.5 rounded-[14px] px-3 text-sm font-semibold text-white [&_svg]:size-5',
                        className,
                    )}
                    onClick={() => setOpen(true)}
                    aria-label={t('documents.receipt.send')}
                    title={t('documents.receipt.send')}
                    data-test="send-receipt-open"
                >
                    <Receipt />
                    <span>{t('documents.receipt.short')}</span>
                </button>
            ) : (
                <Button
                    type="button"
                    variant="outline"
                    className={cn('min-h-12 md:min-h-11', className)}
                    onClick={() => setOpen(true)}
                    data-test="send-receipt-open"
                >
                    <Receipt /> {t('documents.receipt.send')}
                </Button>
            )}
            <SendReceiptDialog
                setup={setup}
                open={open}
                onOpenChange={setOpen}
            />
        </>
    );
}

/** "Receipt sent to {email} · {date time}" lines for a job's or invoice's history. */
export function ReceiptsSentList({
    sent,
    className,
}: {
    sent: ReceiptSetup['sent'];
    className?: string;
}) {
    const t = useTrans();
    const time = useCompanyTime();

    if (sent.length === 0) {
        return null;
    }

    return (
        <ul
            className={cn('space-y-1 text-sm', className)}
            data-test="receipts-sent"
        >
            {sent.map((row, i) => (
                <li key={`${row.to}-${row.at}-${i}`} className="flex gap-2">
                    <Receipt className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                    <span>
                        {t('documents.receipt.history_entry', {
                            email: row.to,
                        })}
                        {row.at && (
                            <span className="text-muted-foreground">
                                {' · '}
                                {time.dateTime(row.at)}
                            </span>
                        )}
                    </span>
                </li>
            ))}
        </ul>
    );
}
