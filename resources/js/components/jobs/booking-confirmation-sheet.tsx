import { Link, router } from '@inertiajs/react';
import { CheckCircle2, MessageSquare, Send, TriangleAlert } from 'lucide-react';
import { useEffect, useState, useSyncExternalStore } from 'react';
import { ContactLines } from '@/components/jobs/contact-lines';
import type { JobContact } from '@/components/jobs/contact-lines';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Spinner } from '@/components/ui/spinner';
import { useCompanyTime } from '@/lib/datetime';
import { useTrans } from '@/lib/i18n';
import { usePhone } from '@/lib/phone';
import { smsUrl } from '@/lib/sms';
import {
    send as sendRoute,
    show as showRoute,
} from '@/routes/jobs/booking-confirmation';
import { opened } from '@/routes/jobs/messages';

/** How the confirmation goes, as the company's SMS setting says (null channel = it does not go). */
export type ConfirmationPlan = {
    channel: 'sms' | 'phone' | 'email' | null;
    to: string | null;
    reason: string | null;
};

/** What happened to it after Finish booking. */
export type ConfirmationSent = ConfirmationPlan & {
    body: string;
    status: string | null;
    send_after: string | null;
    /** sent / failed / none / off / phone */
    sms?: string | null;
    email?: string | null;
    email_to?: string | null;
};

/** "SMS ✓, Email ✓" for what went. */
export function sentChannels(
    t: ReturnType<typeof useTrans>,
    sent: { sms?: string | null; email?: string | null },
): string[] {
    const ok = t('booking_confirmation.status.ok');

    return [
        sent.sms === 'sent'
            ? `${t('booking_confirmation.status.sms')} ${ok}`
            : null,
        sent.email === 'sent'
            ? `${t('booking_confirmation.status.email')} ${ok}`
            : null,
    ].filter((v): v is string => v !== null);
}

type Booked = {
    job_id: number;
    number: number;
    message: string;
    url: string;
    draft: boolean;
    sent: ConfirmationSent | null;
    address?: string | null;
    contacts?: JobContact[];
};

/** From technician's phone: the phone's messages app opens with the text ready (within the tap). */
function textFromPhone(jobId: number, to: string, body: string) {
    window.location.href = smsUrl(to, body);
    router.post(
        opened(jobId).url,
        { kind: 'booking_confirmation', to, body },
        { preserveScroll: true, preserveState: true },
    );
}

/** "By text to (604) 555-0142", "By email to …" or "Not sent: …". */
function usePlanLine() {
    const t = useTrans();
    const phone = usePhone();

    return (plan: ConfirmationPlan) => {
        const to =
            plan.channel === 'email' ? (plan.to ?? '') : phone(plan.to ?? '');

        switch (plan.channel) {
            case 'sms':
                return t('jobs.confirmation.will_sms', { to });
            case 'phone':
                return t('jobs.confirmation.will_phone', { to });
            case 'email':
                return plan.reason
                    ? t('jobs.confirmation.will_email_because', {
                          to,
                          reason: plan.reason,
                      })
                    : t('jobs.confirmation.will_email', { to });
            default:
                return t('jobs.confirmation.wont_send', {
                    reason: plan.reason ?? '',
                });
        }
    };
}

/*
 * The last "Booked" sheet, kept outside React: the flash event is caught from the moment the app loads, and the sheet
 * survives the layout mounting again (a flash that arrived while it was mounting was lost before).
 */
let current: Booked | null = null;
const listeners = new Set<() => void>();

function subscribeBooked(listener: () => void): () => void {
    listeners.add(listener);

    return () => listeners.delete(listener);
}

if (typeof window !== 'undefined') {
    router.on('flash', (event) => {
        const data = (event as CustomEvent).detail?.flash
            ?.booking_confirmation as Booked | undefined;
        if (data) {
            current = data;
            listeners.forEach((listener) => listener());
        }
    });
}

/**
 * After a booking is saved (the "booking_confirmation" flash), on whatever screen it lands: "Booked #1005 ·
 * Tomorrow 9–11" and what happened to the confirmation — texted, emailed, queued for the end of quiet hours, not sent
 * (and why), or "Text from my phone" when the company texts from the technician's phone. A draft says nothing went.
 */
export function BookingConfirmationPrompt() {
    const t = useTrans();
    const phone = usePhone();
    const booked = useSyncExternalStore(subscribeBooked, () => current);
    const setBooked = (value: Booked | null) => {
        current = value;
        listeners.forEach((listener) => listener());
    };

    const sent = booked?.sent ?? null;
    const went = sent ? sentChannels(t, sent) : [];
    const failed =
        sent !== null &&
        went.length === 0 &&
        (sent.channel === null || sent.status === 'blocked');
    // "SMS not sent: check the phone number" is a sentence of its own, also next to an email that went.
    const badPhone =
        sent?.reason?.includes(t('booking_confirmation.status.bad_phone')) ??
        false;
    const line =
        booked === null
            ? ''
            : booked.draft || sent === null
              ? t('jobs.confirmation.draft_not_sent')
              : went.length > 0
                ? t('booking_confirmation.status.sent', {
                      channels: went.join(', '),
                      time: t('booking_confirmation.status.now'),
                  }) +
                  (badPhone ? `. ${sent.reason}` : '') +
                  (sent.send_after
                      ? ` ${t('messages.sms_queued', { time: sent.send_after })}`
                      : '')
                : failed
                  ? badPhone
                      ? (sent.reason ?? '')
                      : t('jobs.confirmation.wont_send', {
                            reason: sent.reason ?? '',
                        })
                  : sent.channel === 'email'
                    ? t('jobs.confirmation.sent_email', { to: sent.to ?? '' })
                    : sent.channel === 'phone'
                      ? t('jobs.confirmation.will_phone', {
                            to: phone(sent.to ?? ''),
                        })
                      : sent.send_after
                        ? t('jobs.confirmation.queued_sms', {
                              to: phone(sent.to ?? ''),
                              time: sent.send_after,
                          })
                        : t('jobs.confirmation.sent_sms', {
                              to: phone(sent.to ?? ''),
                          });
    const close = () => setBooked(null);

    return (
        <Sheet open={booked !== null} onOpenChange={(open) => !open && close()}>
            <SheetContent
                side="bottom"
                className="mx-auto flex max-h-[85dvh] max-w-xl flex-col gap-3 rounded-t-3xl p-4 pb-[calc(1rem+env(safe-area-inset-bottom))]"
                data-test="booking-confirmation"
            >
                <SheetHeader className="p-0 pr-8">
                    <SheetTitle>{booked?.message}</SheetTitle>
                    <SheetDescription
                        className="flex items-start gap-2"
                        data-test="booking-confirmation-result"
                    >
                        {failed || booked?.draft ? (
                            <TriangleAlert className="mt-0.5 size-4 shrink-0 text-warning" />
                        ) : (
                            <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-success" />
                        )}
                        <span>{line}</span>
                    </SheetDescription>
                </SheetHeader>
                {booked && (booked.contacts?.length ?? 0) > 0 && (
                    <div
                        className="da-card px-3 py-2"
                        data-test="booked-contacts"
                    >
                        {booked.address && (
                            <p className="text-sm">{booked.address}</p>
                        )}
                        <ContactLines contacts={booked.contacts} />
                    </div>
                )}
                {booked && sent?.channel === 'phone' && sent.to && (
                    <Button
                        type="button"
                        size="lg"
                        onClick={() => {
                            textFromPhone(booked.job_id, sent.to!, sent.body);
                            close();
                        }}
                        data-test="confirmation-phone"
                    >
                        <MessageSquare />{' '}
                        {t('jobs.confirmation.text_from_phone')}
                    </Button>
                )}
                <div className="grid grid-cols-2 gap-2">
                    <Button type="button" variant="ghost" onClick={close}>
                        {t('ui.done')}
                    </Button>
                    {booked && (
                        <Button asChild variant="tertiary">
                            <Link
                                href={booked.url}
                                onClick={close}
                                data-test="confirmation-open-job"
                            >
                                {t('jobs.quick.open_job')}
                            </Link>
                        </Button>
                    )}
                </div>
            </SheetContent>
        </Sheet>
    );
}

/**
 * "Resend confirmation" from the job's "…" menu: the text and how it goes, then Yes / No. Yes sends it as the
 * company's SMS setting says.
 */
export function ConfirmationSendSheet({
    jobId,
    open,
    onOpenChange,
    title,
    hint,
}: {
    jobId: number | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    hint?: string;
}) {
    const t = useTrans();
    const planLine = usePlanLine();
    const [preview, setPreview] = useState<
        (ConfirmationPlan & { body: string }) | null
    >(null);
    const [sending, setSending] = useState(false);

    useEffect(() => {
        if (!open || jobId === null) return;
        setPreview(null);
        const controller = new AbortController();
        fetch(showRoute(jobId).url, {
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        })
            .then((response) => (response.ok ? response.json() : null))
            .then((data) => setPreview(data))
            .catch(() => undefined);

        return () => controller.abort();
    }, [open, jobId]);

    const send = () => {
        if (jobId === null || preview === null) return;
        if (preview.channel === 'phone' && preview.to) {
            textFromPhone(jobId, preview.to, preview.body);
            onOpenChange(false);

            return;
        }
        setSending(true);
        router.post(
            sendRoute(jobId).url,
            {},
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => onOpenChange(false),
                onFinish: () => setSending(false),
            },
        );
    };

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent
                side="bottom"
                className="mx-auto flex max-h-[85dvh] max-w-xl flex-col gap-3 rounded-t-3xl p-4 pb-[calc(1rem+env(safe-area-inset-bottom))]"
                data-test="confirmation-send"
            >
                <SheetHeader className="p-0 pr-8">
                    <SheetTitle>{title}</SheetTitle>
                    <SheetDescription>
                        {hint ?? t('jobs.confirmation.title')}
                    </SheetDescription>
                </SheetHeader>
                {preview === null ? (
                    <div className="flex justify-center p-6">
                        <Spinner />
                    </div>
                ) : (
                    <>
                        <p className="da-card p-3 text-sm whitespace-pre-line">
                            {preview.body}
                        </p>
                        <p
                            className="text-sm text-muted-foreground"
                            data-test="confirmation-plan"
                        >
                            {planLine(preview)}
                        </p>
                        <div className="da-sheet-actions grid grid-cols-2 gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                size="lg"
                                onClick={() => onOpenChange(false)}
                                data-test="confirmation-no"
                            >
                                {t('jobs.confirmation.no')}
                            </Button>
                            <Button
                                type="button"
                                size="lg"
                                disabled={preview.channel === null}
                                loading={sending}
                                onClick={send}
                                data-test="confirmation-yes"
                            >
                                {t('jobs.confirmation.yes')}
                            </Button>
                        </div>
                    </>
                )}
            </SheetContent>
        </Sheet>
    );
}

/**
 * On the job page (owner's task of November 25): "Confirmation sent: SMS ✓, Email ✓, Nov 25, 3:10 p.m." with
 * "Resend confirmation"; a red line with the reason when it did not go.
 */
export function ConfirmationLine({
    confirmation,
    canSend,
    onResend,
}: {
    confirmation: {
        at: string | null;
        sms: string | null;
        email: string | null;
        error: string | null;
    } | null;
    canSend: boolean;
    onResend: () => void;
}) {
    const t = useTrans();
    const time = useCompanyTime();
    const went = confirmation ? sentChannels(t, confirmation) : [];
    const failed =
        confirmation !== null &&
        confirmation.error !== null &&
        confirmation.sms !== 'phone';

    return (
        <div
            className="flex flex-wrap items-center justify-between gap-2"
            data-test="confirmation-line"
        >
            <p
                className={
                    failed
                        ? 'text-sm font-semibold text-red-600'
                        : 'text-sm text-muted-foreground'
                }
                data-test="confirmation-status"
            >
                {confirmation === null
                    ? t('booking_confirmation.status.none')
                    : went.length > 0
                      ? t('booking_confirmation.status.sent', {
                            channels: went.join(', '),
                            time: confirmation.at
                                ? time.dateTime(confirmation.at)
                                : '',
                        })
                      : confirmation.sms === 'phone'
                        ? t('booking_confirmation.status.phone')
                        : ''}
                {failed && (
                    <span className="block">
                        {confirmation.error?.includes(
                            t('booking_confirmation.status.bad_phone'),
                        )
                            ? confirmation.error
                            : t('booking_confirmation.status.failed', {
                                  reason: confirmation.error ?? '',
                              })}
                    </span>
                )}
            </p>
            {canSend && (
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={onResend}
                    data-test="confirmation-resend"
                >
                    <Send /> {t('booking_confirmation.status.resend')}
                </Button>
            )}
        </div>
    );
}
