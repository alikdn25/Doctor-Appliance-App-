import { Mail, MessageSquare, Plus } from 'lucide-react';
import { useState } from 'react';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import { usePhone } from '@/lib/phone';
import { cn } from '@/lib/utils';

/** Who a document can go to (SendTargets on the server). */
export type SendTargetsSetup = {
    emails: { email: string; primary: boolean; checked: boolean }[];
    phone: string | null;
    /** SMS from the company number is possible (Automatic mode and a phone). */
    sms: boolean;
};

export type SendTargetsState = {
    checked: string[];
    extra: string;
    email: boolean;
    sms: boolean;
};

const EMPTY: SendTargetsSetup = { emails: [], phone: null, sms: false };

/**
 * The starting ticks (December 5 task): the primary email (or the last one used) ticked, Email on when the customer
 * has an email, SMS on when SMS can go to their phone.
 */
export function initialTargets(
    setup: SendTargetsSetup | null | undefined,
    fallbackEmail = '',
): SendTargetsState {
    const s = setup ?? EMPTY;
    const checked = s.emails.filter((e) => e.checked).map((e) => e.email);
    const extra =
        s.emails.length === 0 && fallbackEmail.trim() !== ''
            ? fallbackEmail.trim()
            : '';

    return {
        checked,
        extra,
        email: s.emails.length > 0 || extra !== '' || !s.sms,
        sms: s.sms,
    };
}

/** What the server reads: `emails[]` and `channels[]`. */
export function targetsPayload(state: SendTargetsState): {
    emails: string[];
    channels: string[];
} {
    const emails = state.email
        ? [...state.checked, state.extra.trim()].filter(
              (e, i, all) => e !== '' && all.indexOf(e) === i,
          )
        : [];

    return {
        emails,
        channels: [state.email && 'email', state.sms && 'sms'].filter(
            Boolean,
        ) as string[],
    };
}

/** Send stays off until a channel is on, and Email has an address. */
export function targetsReady(state: SendTargetsState): boolean {
    const payload = targetsPayload(state);

    return (
        payload.channels.length > 0 &&
        (!state.email || payload.emails.length > 0)
    );
}

/**
 * The customer's emails as ticks (primary ticked), "Add email", and the channels Email and SMS. Used in the windows
 * that send an invoice, estimate, report, receipt and review request.
 */
export function SendTargets({
    setup,
    value,
    onChange,
    errors = {},
    idPrefix = 'send',
}: {
    setup: SendTargetsSetup | null | undefined;
    value: SendTargetsState;
    onChange: (next: SendTargetsState) => void;
    errors?: Partial<Record<string, string>>;
    idPrefix?: string;
}) {
    const t = useTrans();
    const phoneText = usePhone();
    const s = setup ?? EMPTY;
    const [adding, setAdding] = useState(
        value.extra !== '' || s.emails.length === 0,
    );
    const set = (patch: Partial<SendTargetsState>) =>
        onChange({ ...value, ...patch });
    const toggle = (email: string, on: boolean) =>
        set({
            checked: on
                ? [...value.checked, email]
                : value.checked.filter((e) => e !== email),
        });
    const emailError =
        errors.emails ?? errors.email ?? errors['emails.0'] ?? undefined;

    return (
        <div className="min-w-0 space-y-3" data-test="send-targets">
            <div className="space-y-2">
                <p className="text-sm font-medium">
                    {t('documents.targets.channels')}
                </p>
                <div className="flex flex-wrap gap-2">
                    <label
                        className={cn(
                            'da-press flex min-h-11 items-center gap-2 rounded-xl border px-3 text-sm font-medium',
                            value.email && 'border-primary bg-primary/5',
                        )}
                    >
                        <Checkbox
                            checked={value.email}
                            onCheckedChange={(on) =>
                                set({ email: on === true })
                            }
                            data-test="send-channel-email"
                        />
                        <Mail className="size-4" />
                        {t('documents.targets.email')}
                    </label>
                    <label
                        className={cn(
                            'da-press flex min-h-11 items-center gap-2 rounded-xl border px-3 text-sm font-medium',
                            value.sms && 'border-primary bg-primary/5',
                            !s.sms && 'opacity-50',
                        )}
                    >
                        <Checkbox
                            checked={value.sms}
                            disabled={!s.sms}
                            onCheckedChange={(on) => set({ sms: on === true })}
                            data-test="send-channel-sms"
                        />
                        <MessageSquare className="size-4" />
                        {t('documents.targets.sms')}
                    </label>
                </div>
                {value.sms && s.phone && (
                    <p className="text-xs text-muted-foreground">
                        {t('documents.targets.sms_to', {
                            phone: phoneText(s.phone),
                        })}{' '}
                        · {t('documents.targets.sms_hint')}
                    </p>
                )}
                {!s.phone && (
                    <p className="text-xs text-muted-foreground">
                        {t('documents.targets.no_phone')}
                    </p>
                )}
                {errors.channels && (
                    <p className="text-sm text-destructive">
                        {errors.channels}
                    </p>
                )}
            </div>

            {value.email && (
                <div className="space-y-2">
                    <p className="text-sm font-medium">
                        {t('documents.targets.emails')}
                    </p>
                    {s.emails.length > 0 && (
                        <ul className="space-y-1" data-test="send-emails">
                            {s.emails.map((row) => (
                                <li key={row.email}>
                                    <label className="flex min-h-11 items-center gap-3 text-sm [overflow-wrap:anywhere]">
                                        <Checkbox
                                            checked={value.checked.includes(
                                                row.email,
                                            )}
                                            onCheckedChange={(on) =>
                                                toggle(row.email, on === true)
                                            }
                                            data-test="send-email-option"
                                        />
                                        <span className="min-w-0">
                                            {row.email}
                                            {row.primary && (
                                                <span className="ml-1 text-xs text-muted-foreground">
                                                    (
                                                    {t(
                                                        'documents.targets.primary',
                                                    )}
                                                    )
                                                </span>
                                            )}
                                        </span>
                                    </label>
                                </li>
                            ))}
                        </ul>
                    )}
                    {adding ? (
                        <Input
                            id={`${idPrefix}-add-email`}
                            type="email"
                            inputMode="email"
                            autoComplete="email"
                            aria-label={t('documents.targets.add_email')}
                            placeholder={t(
                                'documents.targets.add_email_placeholder',
                            )}
                            value={value.extra}
                            onChange={(e) => set({ extra: e.target.value })}
                            data-test="send-add-email"
                        />
                    ) : (
                        <button
                            type="button"
                            className="flex min-h-11 items-center gap-1 text-sm font-semibold text-link"
                            onClick={() => setAdding(true)}
                            data-test="send-add-email-open"
                        >
                            <Plus className="size-4" />
                            {t('documents.targets.add_email')}
                        </button>
                    )}
                    {value.extra.trim() !== '' && (
                        <p className="text-xs text-muted-foreground">
                            {t('documents.targets.saved_hint')}
                        </p>
                    )}
                    {emailError && (
                        <p className="text-sm text-destructive">{emailError}</p>
                    )}
                </div>
            )}
        </div>
    );
}
