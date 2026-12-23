import { Link, router, usePage } from '@inertiajs/react';
import { Send, UserPlus, UserRoundCheck } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { SegmentedControl } from '@/components/ui/segmented-control';
import { xsrfToken } from '@/lib/http';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { index as team } from '@/routes/team';
import * as handoff from '@/routes/jobs/handoff';

type Option = {
    key: string;
    name: string;
    phone: string | null;
    outside: boolean;
};

/**
 * "Hand to technician" (owner's task of November 19): pick a technician of the app or an outside one, see the two
 * texts (to the technician and to the customer). Two switches under the preview (December 16 task): "Text the
 * technician" (on) and "Text the customer" (off); Confirm sends only what is on, and the job is handed over always.
 * Nothing is sent before Confirm.
 */
export function HandoffSheet({
    jobId,
    buttonClassName = 'w-full',
}: {
    jobId: number;
    /** The job page's button block sets one size for its buttons. */
    buttonClassName?: string;
}) {
    const t = useTrans();
    const {
        handoffOptions = [],
        job,
        auth,
    } = usePage<{
        handoffOptions?: Option[];
        job: { handed_to?: string | null };
    }>().props;
    // Nobody to hand the job to but the person themselves: "Add technician" under the list.
    const noOthers = !handoffOptions.some(
        (option) => option.key !== `user:${auth.user?.id}`,
    );
    const [open, setOpen] = useState(false);
    const [to, setTo] = useState<string | null>(null);
    const [preview, setPreview] = useState<{
        technician: string;
        customer: string | null;
    } | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    // "Hand over" (the job goes to the person) or "Go together" (they join, everyone on it stays).
    const [mode, setMode] = useState<'hand_over' | 'together'>('hand_over');
    const [textTechnician, setTextTechnician] = useState(true);
    const [textCustomer, setTextCustomer] = useState(false);

    if (handoffOptions.length === 0 && !job.handed_to) return null;

    const picked = handoffOptions.find((option) => option.key === to);
    // Somebody outside the app cannot be on the job here: it can only be handed over to them.
    const together = mode === 'together' && !picked?.outside;
    const techHasPhone = Boolean(picked?.phone);
    const sendTechnician = textTechnician && techHasPhone;
    const sendCustomer = textCustomer && preview?.customer != null;
    const sending = sendTechnician || sendCustomer;

    const pick = async (key: string) => {
        setTo(key);
        setPreview(null);
        setTextTechnician(true);
        setTextCustomer(false);
        setError(null);
        setBusy(true);
        try {
            const response = await fetch(handoff.preview(jobId).url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify({ to: key }),
            });
            const data = (await response.json()) as {
                technician?: string;
                customer?: string | null;
                message?: string;
            };
            if (!response.ok || !data.technician) {
                throw new Error(data.message ?? '');
            }
            setPreview({
                technician: data.technician,
                customer: data.customer ?? null,
            });
        } catch (e) {
            setError(e instanceof Error && e.message ? e.message : '…');
        } finally {
            setBusy(false);
        }
    };

    const close = () => {
        setOpen(false);
        setTo(null);
        setMode('hand_over');
        setPreview(null);
        setError(null);
    };

    return (
        <>
            {job.handed_to && (
                <p
                    className="rounded-xl bg-sky-50 px-3 py-2 text-sm font-medium text-sky-900"
                    data-test="handed-to"
                >
                    {t('handoff.handed', { name: job.handed_to })}
                </p>
            )}
            {handoffOptions.length > 0 && (
                <Button
                    variant="outline"
                    className={buttonClassName}
                    onClick={() => setOpen(true)}
                    data-test="handoff-open"
                >
                    <UserRoundCheck /> {t('handoff.button')}
                </Button>
            )}
            {open && (
                <div
                    role="dialog"
                    aria-modal="true"
                    aria-label={t('handoff.title')}
                    data-modal-panel
                    className="fixed inset-0 z-[60] flex items-end justify-center bg-black/40 sm:items-center"
                    data-test="handoff-sheet"
                >
                    {/* The list scrolls; Cancel and Confirm stay at the bottom, above the phone's safe area. */}
                    <div className="flex max-h-[90dvh] w-full max-w-lg flex-col rounded-t-2xl bg-background sm:rounded-2xl">
                        <div className="min-h-0 flex-1 space-y-3 overflow-y-auto p-4">
                            <h2 className="text-lg font-semibold">
                                {t('handoff.pick')}
                            </h2>
                            <div className="flex flex-wrap gap-2">
                                {handoffOptions.map((option) => (
                                    <button
                                        key={option.key}
                                        type="button"
                                        onClick={() => void pick(option.key)}
                                        className={cn(
                                            'da-press min-h-11 rounded-xl border px-3 text-sm font-medium',
                                            to === option.key &&
                                                'border-primary bg-primary/10',
                                        )}
                                    >
                                        {option.name}
                                        {option.outside && (
                                            <span className="ml-1 text-xs text-muted-foreground">
                                                · {t('handoff.outside')}
                                            </span>
                                        )}
                                    </button>
                                ))}
                            </div>
                            {picked && !picked.outside && (
                                <div className="space-y-1.5">
                                    <SegmentedControl
                                        label={t('handoff.title')}
                                        className="flex w-full"
                                        value={mode}
                                        onChange={setMode}
                                        options={[
                                            {
                                                value: 'hand_over',
                                                label: t('handoff.hand_over'),
                                            },
                                            {
                                                value: 'together',
                                                label: t('handoff.together'),
                                            },
                                        ]}
                                    />
                                    <p
                                        className="text-xs text-muted-foreground"
                                        data-test="handoff-mode-hint"
                                    >
                                        {t(
                                            together
                                                ? 'handoff.together_hint'
                                                : 'handoff.hand_over_hint',
                                        )}
                                    </p>
                                </div>
                            )}
                            {noOthers && auth.can?.manageTeam && (
                                <Button
                                    variant="tertiary"
                                    className="w-full"
                                    asChild
                                >
                                    <Link
                                        href={team({
                                            query: { add: 'technician' },
                                        })}
                                        data-test="handoff-add-technician"
                                    >
                                        <UserPlus />{' '}
                                        {t('handoff.add_technician')}
                                    </Link>
                                </Button>
                            )}
                            {error && (
                                <p
                                    className="text-sm text-red-700"
                                    role="alert"
                                >
                                    {error}
                                </p>
                            )}
                            {preview && (
                                <div className="space-y-2">
                                    <p className="text-xs font-semibold">
                                        {t('handoff.to_technician')}
                                    </p>
                                    <p
                                        className={cn(
                                            'rounded-xl bg-muted p-3 text-sm whitespace-pre-line',
                                            !sendTechnician && 'opacity-50',
                                        )}
                                        data-test="handoff-preview-technician"
                                    >
                                        {preview.technician}
                                    </p>
                                    <p className="text-xs font-semibold">
                                        {t('handoff.to_customer')}
                                    </p>
                                    <p
                                        className={cn(
                                            'rounded-xl bg-muted p-3 text-sm',
                                            !sendCustomer && 'opacity-50',
                                        )}
                                        data-test="handoff-preview-customer"
                                    >
                                        {preview.customer ??
                                            t('handoff.no_customer_text')}
                                    </p>
                                    <div className="grid gap-1 pt-1">
                                        <TextSwitch
                                            label={t('handoff.text_technician')}
                                            checked={sendTechnician}
                                            disabled={!techHasPhone}
                                            hint={
                                                techHasPhone
                                                    ? null
                                                    : t('handoff.no_phone')
                                            }
                                            onChange={setTextTechnician}
                                            testId="handoff-text-technician"
                                        />
                                        <TextSwitch
                                            label={t('handoff.text_customer')}
                                            checked={sendCustomer}
                                            disabled={preview.customer === null}
                                            hint={
                                                preview.customer === null
                                                    ? t(
                                                          'handoff.no_customer_text',
                                                      )
                                                    : null
                                            }
                                            onChange={setTextCustomer}
                                            testId="handoff-text-customer"
                                        />
                                    </div>
                                </div>
                            )}
                        </div>
                        <div
                            className="flex shrink-0 gap-2 border-t px-4 pt-3 pb-[max(1rem,env(safe-area-inset-bottom))]"
                            data-test="handoff-actions"
                        >
                            <Button
                                variant="outline"
                                className="flex-1"
                                onClick={close}
                            >
                                {t('handoff.cancel')}
                            </Button>
                            <Button
                                className="flex-1"
                                disabled={!preview || busy}
                                onClick={() =>
                                    router.post(
                                        handoff.store(jobId).url,
                                        {
                                            to,
                                            mode: together
                                                ? 'together'
                                                : 'hand_over',
                                            text_technician: sendTechnician,
                                            text_customer: sendCustomer,
                                        },
                                        {
                                            preserveScroll: true,
                                            onSuccess: close,
                                        },
                                    )
                                }
                                data-test="handoff-confirm"
                            >
                                {sending && <Send className="size-4" />}
                                {sending
                                    ? t('handoff.confirm_send')
                                    : t('handoff.confirm')}
                            </Button>
                        </div>
                    </div>
                </div>
            )}
        </>
    );
}

/** One "Text the …" switch under the preview; a disabled one says why under its label. */
function TextSwitch({
    label,
    checked,
    disabled,
    hint,
    onChange,
    testId,
}: {
    label: string;
    checked: boolean;
    disabled: boolean;
    hint: string | null;
    onChange: (checked: boolean) => void;
    testId: string;
}) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={checked}
            disabled={disabled}
            onClick={() => onChange(!checked)}
            data-test={testId}
            className="da-press flex min-h-11 items-center gap-3 text-left text-sm font-medium disabled:opacity-60"
        >
            <span
                aria-hidden="true"
                className={cn(
                    'relative h-6 w-10 shrink-0 rounded-full transition-colors',
                    checked ? 'bg-[#1e8cfd]' : 'da-track',
                )}
            >
                <span
                    className={cn(
                        'da-raised absolute top-0.5 size-5 rounded-full bg-white transition-all',
                        checked ? 'left-[18px]' : 'left-0.5',
                    )}
                />
            </span>
            <span className="grid">
                <span>{label}</span>
                {hint && (
                    <span className="text-xs font-normal text-muted-foreground">
                        {hint}
                    </span>
                )}
            </span>
        </button>
    );
}
