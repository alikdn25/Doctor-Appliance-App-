import { usePage } from '@inertiajs/react';
import { useRef } from 'react';
import type { MouseEvent, SVGProps } from 'react';
import { telUrl } from '@/components/customers/types';
import { useTrans } from '@/lib/i18n';
import { hasAppShell, openWhatsApp } from '@/lib/native-shell';
import { formatPhone, whatsAppNumber } from '@/lib/phone';
import { toast } from '@/lib/toast';
import { cn } from '@/lib/utils';

/** A person of the job with their phone (JobPayer::contacts). */
export type JobContact = {
    role: 'tenant' | 'landlord' | 'customer' | 'company';
    name: string | null;
    phone: string | null;
};

/** The WhatsApp mark: a speech bubble with a handset. */
function WhatsAppIcon(props: SVGProps<SVGSVGElement>) {
    return (
        <svg viewBox="0 0 24 24" fill="currentColor" {...props}>
            <path d="M17.47 14.38c-.3-.15-1.76-.87-2.03-.97-.27-.1-.47-.15-.67.15-.2.3-.77.97-.94 1.16-.17.2-.35.22-.64.08-.3-.15-1.26-.46-2.39-1.48-.88-.79-1.48-1.76-1.65-2.06-.17-.3-.02-.46.13-.6.13-.14.3-.35.45-.53.15-.17.2-.3.3-.5.1-.2.05-.37-.03-.52-.07-.15-.67-1.61-.91-2.2-.24-.58-.49-.5-.67-.51l-.57-.01c-.2 0-.52.07-.8.37-.27.3-1.04 1.02-1.04 2.48 0 1.46 1.07 2.87 1.22 3.07.15.2 2.1 3.2 5.08 4.49.71.3 1.26.49 1.7.63.71.22 1.36.19 1.87.12.57-.09 1.76-.72 2-1.42.25-.69.25-1.29.18-1.41-.07-.13-.27-.2-.57-.35m-5.42 7.4h-.01a9.87 9.87 0 0 1-5.03-1.38l-.36-.21-3.74.98 1-3.65-.24-.37a9.86 9.86 0 0 1-1.51-5.26c0-5.45 4.44-9.88 9.89-9.88 2.64 0 5.12 1.03 6.99 2.9a9.82 9.82 0 0 1 2.89 6.99c0 5.45-4.44 9.88-9.88 9.88m8.41-18.3A11.82 11.82 0 0 0 12.05 0C5.5 0 .16 5.34.16 11.89c0 2.1.55 4.14 1.59 5.95L.06 24l6.3-1.65a11.88 11.88 0 0 0 5.68 1.45h.01c6.55 0 11.89-5.34 11.89-11.9 0-3.17-1.23-6.16-3.48-8.41" />
        </svg>
    );
}

/**
 * The green WhatsApp button beside a phone number (December 23 task): an empty chat with that number. In the Android
 * app the phone's own WhatsApp opens (our page stays); in a browser the link opens in a new tab. No button without a
 * whole number.
 */
export function WhatsAppButton({
    phone,
    name,
    className,
}: {
    phone: string | null | undefined;
    name: string | null | undefined;
    className?: string;
}) {
    const t = useTrans();
    const { auth } = usePage().props;
    const number = whatsAppNumber(phone, auth.company?.country ?? 'US');

    if (!number) {
        return null;
    }

    const open = (event: MouseEvent) => {
        event.stopPropagation();
        if (!hasAppShell()) return;
        event.preventDefault();
        void openWhatsApp(number).then((result) => {
            if (result === 'missing') {
                toast.error(t('jobs.contacts.whatsapp_missing'));
            }
        });
    };

    return (
        <a
            href={`https://wa.me/${number}`}
            target="_blank"
            rel="noreferrer"
            aria-label={t('jobs.contacts.whatsapp', { name: name || number })}
            onClick={open}
            data-test="whatsapp"
            className={cn(
                'da-press flex size-11 shrink-0 items-center justify-center',
                className,
            )}
        >
            <span className="flex size-8 items-center justify-center rounded-full bg-[linear-gradient(135deg,#4ADE80,#16A34A_60%,#15803D)] text-white shadow-[inset_0_1px_1px_rgba(255,255,255,.45),0_3px_6px_-2px_rgba(21,128,61,.6)]">
                <WhatsAppIcon className="size-[1.125rem]" aria-hidden="true" />
            </span>
        </a>
    );
}

/** A phone number in full: a tap calls, a long press copies it. */
export function PhoneLink({
    phone,
    className,
}: {
    phone: string;
    className?: string;
}) {
    const t = useTrans();
    const { auth } = usePage().props;
    const shown = formatPhone(phone, auth.company?.country ?? 'US');
    const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
    const copied = useRef(false);
    const stop = () => {
        if (timer.current) clearTimeout(timer.current);
        timer.current = null;
    };
    const copy = () => {
        copied.current = true;
        void navigator.clipboard
            ?.writeText(phone)
            .then(() => toast.success(t('jobs.contacts.copied')))
            .catch(() => undefined);
    };

    return (
        <a
            href={telUrl(phone)}
            data-test="contact-phone"
            className={cn(
                'font-semibold whitespace-nowrap text-link tabular-nums underline-offset-4 select-none [-webkit-touch-callout:none] hover:underline',
                className,
            )}
            onPointerDown={(event) => {
                copied.current = false;
                if (event.pointerType === 'mouse' && event.button !== 0) return;
                stop();
                timer.current = setTimeout(copy, 550);
            }}
            onPointerUp={stop}
            onPointerLeave={stop}
            onPointerCancel={stop}
            onContextMenu={(event) => {
                // A long press on a phone: the number is copied, the browser's own menu stays closed.
                if (timer.current || copied.current) event.preventDefault();
            }}
            onClick={(event) => {
                event.stopPropagation();
                // The press that copied the number does not call as well.
                if (copied.current) event.preventDefault();
            }}
        >
            {shown}
        </a>
    );
}

/**
 * Everyone's phone right under the address (December 23 task): "(604) 555-1234", or with a tenant and a landlord
 * "Tenant: Anna · (604) 555-1234" and "Landlord: Bob · …" on two lines, each with its own WhatsApp button.
 */
export function ContactLines({
    contacts,
    className,
}: {
    contacts: JobContact[] | null | undefined;
    className?: string;
}) {
    const t = useTrans();
    const rows = (contacts ?? []).filter(
        (contact) => contact.phone || contact.role !== 'customer',
    );

    if (rows.length === 0) {
        return null;
    }

    return (
        <ul className={cn('text-sm', className)} data-test="contact-lines">
            {rows.map((contact, index) => (
                <li
                    key={`${contact.role}-${index}`}
                    className="flex min-h-11 items-center"
                    data-test={`contact-${contact.role}`}
                >
                    <span
                        className={cn(
                            'min-w-0 flex-1 leading-snug text-muted-foreground',
                            // "Tenant: Tina Lee · (604) 555-1234" on one line of a 360 px phone.
                            contact.role !== 'customer' &&
                                'text-[13px] tracking-tight',
                        )}
                    >
                        {contact.role !== 'customer' && (
                            <>
                                {t(`jobs.contacts.${contact.role}`)}:{' '}
                                {contact.name}
                                {contact.name && contact.phone && ' · '}
                            </>
                        )}
                        {contact.phone && (
                            <PhoneLink
                                phone={contact.phone}
                                className="inline-block py-1"
                            />
                        )}
                    </span>
                    <WhatsAppButton phone={contact.phone} name={contact.name} />
                </li>
            ))}
        </ul>
    );
}

/** "Together: Alex, Tom" on a job several people go on. */
export function TogetherLine({
    names,
    className,
}: {
    names: string[] | null | undefined;
    className?: string;
}) {
    const t = useTrans();

    if (!names || names.length < 2) {
        return null;
    }

    return (
        <p
            className={cn('text-sm font-semibold text-violet-800', className)}
            data-test="together"
        >
            {t('jobs.together', { names: names.join(', ') })}
        </p>
    );
}
