import { Head, Link, router, usePage } from '@inertiajs/react';
import type { InertiaLinkProps } from '@inertiajs/react';
import {
    CreditCard,
    AlarmClock,
    AlertTriangle,
    Banknote,
    CalendarPlus,
    Car,
    Check,
    CheckCircle2,
    ClipboardList,
    FileText,
    Flag,
    KeyRound,
    ClipboardPaste,
    MapPinPlus,
    ListChecks,
    MessageSquare,
    Mic,
    Navigation,
    Package,
    Pencil,
    PencilLine,
    Phone,
    Play,
    Plus,
    Star,
    Receipt,
    RotateCcw,
    Send,
    ShieldCheck,
    Trash2,
    User,
} from 'lucide-react';
import { Fragment, useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { ApplianceImage } from '@/components/appliance-image';
import type { CashSetup } from '@/components/billing/cash-fields';
import { DocumentList } from '@/components/billing/document-list';
import { useMoney } from '@/components/billing/money';
import { PaymentDialog } from '@/components/billing/payment-dialog';
import type { DocumentRow } from '@/components/billing/types';
import {
    CustomerAvatar,
    CustomerAvatarPicker,
} from '@/components/customers/customer-avatar';
import type {
    AvatarIcon,
    AvatarStyle,
} from '@/components/customers/customer-avatar';
import { CustomerNotes } from '@/components/customers/customer-notes';
import { mapsUrl, telUrl } from '@/components/customers/types';
import {
    ContactLines,
    TogetherLine,
    WhatsAppButton,
} from '@/components/jobs/contact-lines';
import type { JobContact } from '@/components/jobs/contact-lines';
import type { SavedJobPayer } from '@/components/jobs/payer-fields';
import { PayerSheet } from '@/components/jobs/payer-sheet';
import type { PropertyData } from '@/components/customers/types';
import InputError from '@/components/input-error';
import {
    ConfirmationLine,
    ConfirmationSendSheet,
} from '@/components/jobs/booking-confirmation-sheet';
import { JobNotesTab } from '@/components/jobs/job-notes-tab';
import type { TeamNote } from '@/components/jobs/job-notes-tab';
import { FinishDialog } from '@/components/jobs/finish-dialog';
import type {
    CallbackInfo,
    ClosureReasons,
} from '@/components/jobs/finish-dialog';
import { JobAddressSheet } from '@/components/jobs/job-address-sheet';
import type { AddressEditable } from '@/components/jobs/job-address-sheet';
import { JobPasteSheet } from '@/components/jobs/job-paste-sheet';
import { NoAddressBadge } from '@/components/jobs/no-address-badge';
import { PartCard } from '@/components/jobs/part-card';
import type { PartItem, SupplierOption } from '@/components/parts/types';
import { VoiceCloseSheet } from '@/components/jobs/voice-close-sheet';
import { ReviewReceivedButton } from '@/components/cabinet/review-received';
import type { ReviewReceived } from '@/components/cabinet/types';
import { JobCash } from '@/components/jobs/job-cash';
import type { CashPayment } from '@/components/jobs/job-cash';
import { CloseJobSheet } from '@/components/jobs/close-job-sheet';
import type { CloseSheetSetup } from '@/components/jobs/close-job-sheet';
import type {
    PossibleWarranty,
    ReviewPrompt,
} from '@/components/messaging/types';
import { ReviewPromptDialog } from '@/components/billing/review-prompt';
import { WarrantyNotice } from '@/components/messaging/warranty-notice';
import { HandoffSheet } from '@/components/jobs/handoff-sheet';
import { emptyAddress } from '@/components/customers/address-entry';
import { JobEditSheet } from '@/components/jobs/job-edit-sheet';
import type { JobEditCustomer } from '@/components/jobs/job-edit-sheet';
import { JobApplianceDialog } from '@/components/jobs/job-appliance-dialog';
import { JobCostsSection } from '@/components/jobs/job-costs';
import { JobMyExpensesSection } from '@/components/jobs/job-my-expenses';
import type { JobMyExpenses } from '@/components/jobs/job-my-expenses';
import { JobSettlementCard } from '@/components/jobs/job-purchases';
import type { JobSettlementData } from '@/components/jobs/job-purchases';
import { JobStatsCard } from '@/components/jobs/job-stats-card';
import type { JobStats } from '@/components/jobs/job-stats-card';
import type { JobCosts } from '@/components/jobs/job-costs';
import {
    BringList,
    FollowUpLinks,
    OutcomeCard,
    StrictBadge,
} from '@/components/jobs/job-outcome';
import type { BringItemData } from '@/components/jobs/job-outcome';
import { PhotoSection } from '@/components/jobs/photo-section';
import type { JobPhotoData } from '@/components/jobs/photo-section';
import { RatingPlateButton } from '@/components/jobs/rating-plate-button';
import { SignatureSection } from '@/components/jobs/signature-section';
import type { SignatureData } from '@/components/jobs/signature-section';
import { formatMoney } from '@/components/billing/money';
import { ReopenDialog } from '@/components/jobs/reopen-dialog';
import { StatusBadge } from '@/components/jobs/status-badge';
import { StatusDialog } from '@/components/jobs/status-dialog';
import { TechnicianPicker } from '@/components/jobs/technician-picker';
import type { ApplianceItem, Assignable, Visit } from '@/components/jobs/types';
import { applianceTitle } from '@/components/jobs/types';
import { VisitDialog } from '@/components/jobs/visit-dialog';
import { WarrantyDialog } from '@/components/jobs/warranty-dialog';
import type { WarrantyLine } from '@/components/jobs/warranty-dialog';
import {
    JobMessagingSection,
    openOnPhone,
    openSmsApp,
} from '@/components/messaging/job-messaging';
import type { JobMessaging } from '@/components/messaging/types';
import { RecordHistory } from '@/components/record-history';
import {
    ReceiptsSentList,
    SendReceiptButton,
} from '@/components/billing/send-receipt';
import type { ReceiptSetup } from '@/components/billing/send-receipt';
import { ScreenHeader } from '@/components/screen-header';
import type { TimeWindow } from '@/components/ui/time-window-chips';
import { ActionSheet } from '@/components/ui/action-sheet';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { IconButton } from '@/components/ui/icon-button';
import { StickyActionBar } from '@/components/ui/sticky-action-bar';
import { SwipeTabs } from '@/components/ui/swipe-tabs';
import { Textarea } from '@/components/ui/textarea';
import { useAutosave } from '@/hooks/use-autosave';
import type { AutosaveState } from '@/hooks/use-autosave';
import { formatMinutes, useCompanyTime } from '@/lib/datetime';
import { currentPosition } from '@/lib/geo';
import { PossibleDuplicateNotice } from '@/components/customers/possible-duplicate';
import type { PossibleDuplicate } from '@/components/customers/possible-duplicate';
import { PaymentsList } from '@/components/payments/payment-state';
import type { PaymentRow } from '@/components/payments/payment-state';
import { PreviousJobs } from '@/components/jobs/previous-jobs';
import type { PreviousJob } from '@/components/jobs/previous-jobs';
import { useTrans } from '@/lib/i18n';
import { usePhone } from '@/lib/phone';
import { smsUrl } from '@/lib/sms';
import { cn } from '@/lib/utils';
import { isDraftJob } from '@/lib/status';
import { show as showAppliance } from '@/routes/appliances';
import { show as showCustomer } from '@/routes/customers';
import { create as createEstimate } from '@/routes/estimates';
import {
    create as createInvoice,
    show as showInvoice,
} from '@/routes/invoices';
import {
    destroy,
    edit,
    finishBooking as finishBookingRoute,
    index,
    instructions as instructionsRoute,
    techNotes,
    technician as technicianRoute,
} from '@/routes/jobs';
import { ordered as partsOrdered } from '@/routes/jobs/parts';
import { finishScreen, onMyWay, start } from '@/routes/visits';
import type { Option } from '@/types';

type Job = {
    id: number;
    number: number;
    status: string;
    status_label: string;
    job_type_label: string;
    visit_type: string;
    visit_type_label: string;
    previous_job: { id: number; number: number } | null;
    follow_ups: {
        id: number;
        number: number;
        visit_type_label: string;
        status_label: string;
    }[];
    outcome: string | null;
    outcome_label: string | null;
    outcome_reason: string | null;
    outcome_note: string | null;
    closed_at: string | null;
    refunded?: { amount: number; currency: string } | null;
    reports: {
        id: number;
        title: string;
        url: string;
        sent_at: string | null;
        sent_to: string | null;
    }[];
    confirmation: {
        at: string | null;
        sms: string | null;
        email: string | null;
        error: string | null;
    } | null;
    closed_by: string | null;
    bring_items: BringItemData[];
    lead_source_label: string | null;
    stats: JobStats;
    brand: string | null;
    description: string | null;
    notes: string | null;
    tech_notes: string | null;
    parts: PartItem[];
    created_at: string | null;
    completed_at: string | null;
    allows_visit_work: boolean;
    allows_visit_finish: boolean;
    customer: JobEditCustomer & {
        id: number;
        display_name: string;
        avatar_icon: AvatarIcon;
        avatar_style: AvatarStyle;
        notes: string | null;
        email: string | null;
        phones: {
            id: number;
            number: string;
            label_text: string;
            contact_name: string | null;
        }[];
    };
    property: PropertyData & {
        full_address: string;
        nav_address?: string;
        site_contact_email?: string | null;
    };
    /** Who booked and who pays; everyone's phones (December 23 task). */
    bill_to: SavedJobPayer;
    contacts: JobContact[];
    appliances: (ApplianceItem & { rating_plate_url: string | null })[];
    visits: Visit[];
    photos: JobPhotoData[];
    signature: SignatureData;
    /** The job's person when it has no open visit. */
    assignees: { id: number; name: string }[];
    estimates: DocumentRow[];
    invoices: DocumentRow[];
    /** Google review: requested by hand, link clicked, the one reminder sent. */
    review: {
        requested: boolean;
        clicked_at: string | null;
        reminder_sent_at: string | null;
    } | null;
    minutes_on_job: number;
    team_notes: TeamNote[];
    receipts_sent: ReceiptSetup['sent'];
    history: {
        id: number;
        from_label: string | null;
        to: string;
        to_label: string;
        user: string | null;
        note: string | null;
        created_at: string | null;
    }[];
};

type Props = {
    job: Job;
    myVisitId: number | null;
    receipt: ReceiptSetup | null;
    can: {
        update: boolean;
        finishBooking?: boolean;
        delete: boolean;
        work: boolean;
        close: boolean;
        reopen?: boolean;
        viewCustomer: boolean;
        updateCustomer: boolean;
        /** Corrects the job's texts, contacts, address and time. */
        correct: boolean;
        renameCustomer: boolean;
        assign: boolean;
    };
    otherAddresses: { id: number; full_address: string }[];
    statusOptions: Option[];
    closureReasons: ClosureReasons;
    callback: CallbackInfo;
    warrantyLines: WarrantyLine[];
    warrantyUnits: Option[];
    openWarranty: boolean;
    costs: JobCosts | null;
    myExpenses: JobMyExpenses | null;
    /** The Owner: invoice, parts, profit and who gets what. */
    settlement?: JobSettlementData | null;
    assignableUsers: Assignable[];
    otherAppliances: ApplianceItem[];
    applianceTypes: Option[];
    manufacturers: string[];
    today: string;
    nowTime?: string;
    arrivalWindows?: TimeWindow[];
    photoKinds: Option[];
    messaging: JobMessaging;
    possibleWarranty: PossibleWarranty;
    /** The customer's earlier jobs (December 29 task); no money for a technician. */
    previousJobs?: PreviousJob[];
    /** Every payment of the job, Paid and Left to pay. */
    jobPayments?: {
        rows: PaymentRow[];
        paid: string;
        left: string;
        open: boolean;
    } | null;
    possibleDuplicate?: PossibleDuplicate;
    /** "Request review" on a closed job, any number of times (December 3 task). */
    reviewPrompt?: ReviewPrompt;
    /** "Review received" with a bonus: the Owner, on a closed job. */
    reviewReceived?: ReviewReceived | null;
    /** Invoices with money owed that this person may mark as paid. */
    payable: {
        id: number;
        number: string;
        balance: number;
        currency: string;
    }[];
    paymentMethods: Option[];
    /** The Close job window (owner's task of November 26); null once the job is closed. */
    closeSheet: CloseSheetSetup | null;
    /** Cash of the job and who has it (December 26 task). */
    cashPayments: CashPayment[];
    cashSetup: CashSetup;
    applianceCategories: Option[];
};

/** Minutes since an ISO time, refreshed every 30 seconds. */
function useElapsedMinutes(since: string | null): number | null {
    const [now, setNow] = useState(() => Date.now());

    useEffect(() => {
        if (!since) {
            return;
        }

        const timer = setInterval(() => setNow(Date.now()), 30_000);

        return () => clearInterval(timer);
    }, [since]);

    return since
        ? Math.max(0, Math.floor((now - new Date(since).getTime()) / 60_000))
        : null;
}
type BarAction = {
    key: string;
    label: string;
    icon: ReactNode;
    onClick?: () => void;
    href?: NonNullable<InertiaLinkProps['href']>;
};

/** "Saving… / Saved" next to an autosaved field. */
function SaveState({ state }: { state: AutosaveState }) {
    const t = useTrans();

    if (state === 'idle') {
        return null;
    }

    return (
        <span
            role="status"
            data-test="autosave-state"
            className={cn(
                'flex items-center gap-1 text-xs font-medium',
                state === 'saved' && 'text-success',
                state === 'saving' && 'text-muted-foreground',
                state === 'error' && 'text-danger',
            )}
        >
            {state === 'saved' && <Check className="size-3.5" />}
            {t(`ui.autosave.${state}`)}
        </span>
    );
}

/** Work done: saves by itself a second after typing stops; no Save button. */
function WorkDone({ jobId, notes }: { jobId: number; notes: string | null }) {
    const t = useTrans();
    const [value, setValue] = useState(notes ?? '');
    const state = useAutosave(value, techNotes(jobId).url, 'tech_notes');

    return (
        <Section
            title={t('jobs.sections.tech_notes')}
            action={<SaveState state={state} />}
        >
            <Textarea
                rows={4}
                aria-label={t('jobs.fields.tech_notes')}
                placeholder={t('jobs.fields.tech_notes_placeholder')}
                value={value}
                maxLength={5000}
                onChange={(e) => setValue(e.target.value)}
            />
            <p className="text-xs text-muted-foreground">
                {t('jobs.fields.tech_notes_autosave_hint')}
            </p>
        </Section>
    );
}

/**
 * The problem, in plain view under the customer and address (December 16 task). A tap opens the edit sheet with the
 * cursor in the problem field; an empty problem shows "+ Add problem".
 */
/** Brand, model or serial still to be read on site: filled in by anyone on the job. */
const missesPlate = (appliances: ApplianceItem[]) =>
    appliances.some(
        (a) => !a.manufacturer || !a.model_number || !a.serial_number,
    );

function ProblemCard({
    problem,
    onEdit,
    appliances = [],
    onEditAppliance = null,
}: {
    problem: string | null;
    onEdit: (() => void) | null;
    /** The job's appliances: with problems of their own, one row each ("Dishwasher — loose", December 18 task). */
    appliances?: ApplianceItem[];
    onEditAppliance?: ((appliance: ApplianceItem) => void) | null;
}) {
    const t = useTrans();
    const heading = t('jobs.sections.problem');
    const rows = appliances.filter((a) => !a.removed);
    // Older jobs (one appliance, the problem in the job's description) show as before.
    if (rows.some((a) => (a.problem ?? '').trim() !== '')) {
        return (
            <section
                className="da-card flex w-full items-start gap-3 border border-amber-300 bg-amber-50 p-4"
                data-test="job-problem"
            >
                <AlertTriangle
                    className="mt-0.5 size-5 shrink-0 text-amber-600"
                    aria-hidden
                />
                <div className="min-w-0 flex-1">
                    <p className="text-xs font-semibold tracking-wide text-amber-800 uppercase">
                        {heading}
                    </p>
                    <ul className="-mx-2 mt-1 divide-y divide-amber-200">
                        {rows.map((a) => {
                            const line = (
                                <>
                                    <span className="font-semibold">
                                        {a.type === 'other' && a.name
                                            ? a.name
                                            : a.type_label}
                                    </span>
                                    {' — '}
                                    {(a.problem ?? '').trim() ||
                                        t('jobs.appliance_no_problem')}
                                </>
                            );

                            return (
                                <li key={a.id}>
                                    {onEditAppliance ? (
                                        <button
                                            type="button"
                                            onClick={() => onEditAppliance(a)}
                                            className="da-press block min-h-11 w-full rounded-md px-2 py-2 text-left text-lg break-words text-amber-950"
                                            data-test="job-problem-row"
                                        >
                                            {line}
                                        </button>
                                    ) : (
                                        <p
                                            className="px-2 py-2 text-lg break-words text-amber-950"
                                            data-test="job-problem-row"
                                        >
                                            {line}
                                        </p>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                </div>
            </section>
        );
    }
    const empty = !problem?.trim();
    if (empty && !onEdit) return null;
    const body = (
        <>
            <AlertTriangle
                className="mt-0.5 size-5 shrink-0 text-amber-600"
                aria-hidden
            />
            <div className="min-w-0 flex-1">
                <p className="text-xs font-semibold tracking-wide text-amber-800 uppercase">
                    {heading}
                </p>
                {empty ? (
                    <p className="text-base font-semibold text-amber-800">
                        {t('jobs.problem_add')}
                    </p>
                ) : (
                    <p className="text-lg font-semibold break-words whitespace-pre-line text-amber-950">
                        {problem}
                    </p>
                )}
            </div>
        </>
    );
    const className = cn(
        'da-card flex w-full items-start gap-3 border border-amber-300 bg-amber-50 p-4 text-left',
        empty && 'opacity-60',
    );

    return onEdit ? (
        <button
            type="button"
            onClick={onEdit}
            className={cn(className, 'da-press')}
            data-test="job-problem"
            data-empty={empty || undefined}
        >
            {body}
        </button>
    ) : (
        <section className={className} data-test="job-problem">
            {body}
        </section>
    );
}

/**
 * Instructions for the technician, always under the main block: the office writes them (saved by themselves), the
 * technician reads them.
 */
function Instructions({
    jobId,
    notes,
    canEdit,
}: {
    jobId: number;
    notes: string | null;
    canEdit: boolean;
}) {
    const t = useTrans();
    const [value, setValue] = useState(notes ?? '');
    const state = useAutosave(value, instructionsRoute(jobId).url, 'notes');

    return (
        <section className="da-card space-y-2 p-4" data-test="job-instructions">
            <div className="flex items-center justify-between gap-2">
                <h2 className="text-sm font-semibold">
                    {t('jobs.instructions.title')}
                </h2>
                {canEdit && <SaveState state={state} />}
            </div>
            {canEdit ? (
                <Textarea
                    rows={2}
                    aria-label={t('jobs.instructions.title')}
                    placeholder={t('jobs.instructions.placeholder')}
                    className="[field-sizing:content] min-h-16"
                    value={value}
                    maxLength={5000}
                    onChange={(e) => setValue(e.target.value)}
                />
            ) : (
                <p className="text-sm whitespace-pre-line">
                    {notes?.trim() ? notes : t('jobs.instructions.none')}
                </p>
            )}
        </section>
    );
}

/** A titled block of the job page. */
function Section({
    title,
    action,
    id,
    children,
}: {
    title: string;
    action?: ReactNode;
    id?: string;
    children: ReactNode;
}) {
    return (
        <section id={id} className="scroll-mt-24 space-y-2">
            <div className="flex min-h-9 flex-wrap items-center justify-between gap-2">
                <h2 className="text-base font-semibold">{title}</h2>
                {action}
            </div>
            {children}
        </section>
    );
}

/**
 * The job page (UX-REDESIGN §6.2), in the order of the work: customer (gate code large), problem and notes,
 * appliances with Scan rating plate, photos, Work done (autosaved), estimates and invoices, the signature, and
 * Activity folded at the end. The next step for the job's status sits in a bar at the bottom; rare actions
 * (close, change status, warranty, edit, delete) are under "⋯".
 */
export default function JobShow({
    job,
    myVisitId,
    can,
    statusOptions,
    assignableUsers,
    otherAppliances,
    applianceTypes,
    manufacturers,
    today,
    nowTime = '00:00',
    arrivalWindows = [],
    photoKinds,
    messaging,
    payable,
    closeSheet,
    cashPayments,
    cashSetup,
    paymentMethods,
    receipt,
    applianceCategories,
    closureReasons,
    callback,
    warrantyLines,
    warrantyUnits,
    openWarranty,
    costs,
    myExpenses,
    settlement = null,
    otherAddresses,
    possibleWarranty,
    previousJobs = [],
    jobPayments = null,
    possibleDuplicate = null,
    reviewPrompt = null,
    reviewReceived = null,
    suppliers = [],
}: Props & { suppliers?: SupplierOption[] }) {
    const t = useTrans();
    const [reviewOpen, setReviewOpen] = useState(false);
    const phoneText = usePhone();
    const { auth } = usePage().props;
    // Handyman companies do not record appliances; show the section only when the job has some.
    const showAppliances =
        (auth.company?.tracks_appliances ?? true) || job.appliances.length > 0;
    const time = useCompanyTime();
    const [statusOpen, setStatusOpen] = useState(false);
    const [reopenOpen, setReopenOpen] = useState(false);
    // "Close job" in Need to close opens the job with its closing window.
    const closeNow =
        typeof window !== 'undefined' &&
        new URLSearchParams(window.location.search).get('close') === '1' &&
        !job.outcome;
    const [closeOpen, setCloseOpen] = useState(
        closeNow && !closeSheet && can.close,
    );
    // "Complete" and "⋯ → Close job" open one window (owner's task of November 26).
    const [closeSheetOpen, setCloseSheetOpen] = useState(
        closeNow && !!closeSheet,
    );
    const [confirmationOpen, setConfirmationOpen] = useState(false);
    const draft = isDraftJob(job.status);
    const [finishing, setFinishing] = useState(false);
    // Finish booking: Scheduled, and the confirmation goes by itself (the "Booked …" sheet says how).
    const finishBooking = () =>
        router.post(
            finishBookingRoute(job.id).url,
            {},
            {
                preserveScroll: true,
                onStart: () => setFinishing(true),
                onFinish: () => setFinishing(false),
            },
        );
    const [paying, setPaying] = useState<Props['payable'][number] | null>(null);
    const money = useMoney();
    const [warrantyOpen, setWarrantyOpen] = useState(openWarranty);
    const [busy, setBusy] = useState(false);
    const [visitDialog, setVisitDialog] = useState<{
        open: boolean;
        visit: Visit | null;
    }>({ open: false, visit: null });
    const [applianceDialog, setApplianceDialog] = useState<{
        open: boolean;
        appliance: ApplianceItem | null;
    }>({ open: false, appliance: null });
    const [actionError, setActionError] = useState<string | undefined>();

    const myVisit = job.visits.find((v) => v.id === myVisitId) ?? null;
    // The time the job is booked for now: the latest one not finished or cancelled.
    const current =
        [...job.visits]
            .reverse()
            .find((v) =>
                ['scheduled', 'on_the_way', 'in_progress'].includes(v.status),
            ) ?? null;
    // A closed job: the time of its last visit can be corrected.
    const shownVisit =
        current ??
        (job.closed_at || job.completed_at
            ? ([...job.visits]
                  .reverse()
                  .find((v) => v.status === 'completed') ?? null)
            : null);
    const elapsed = useElapsedMinutes(
        myVisit?.status === 'in_progress' ? myVisit.started_at : null,
    );
    const phone = job.customer.phones[0]?.number;
    const property = job.property;
    const hasAddress = Boolean(property.line1);
    const worksAlone = auth.company?.works_alone ?? false;
    const [pickerOpen, setPickerOpen] = useState(false);
    const [tab, setTab] = useState<
        'job' | 'notes' | 'messages' | 'files' | 'history'
    >(() =>
        // "Job corrected" (the Owner's notice) opens the history.
        typeof window !== 'undefined' &&
        new URLSearchParams(window.location.search).get('tab') === 'history'
            ? 'history'
            : 'job',
    );
    const [addressOpen, setAddressOpen] = useState(false);
    const [pasteOpen, setPasteOpen] = useState(false);
    // Booked with missing data: Add address and Paste from message (fills only the empty fields).
    const missingData =
        !hasAddress || !phone || !job.customer.display_name || !job.description;
    // "Edit by voice" on a job card opens the edit sheet with the cursor in Quick edit.
    const voiceEdit =
        typeof window !== 'undefined' &&
        new URLSearchParams(window.location.search).get('voice_edit') === '1';
    const [editOpen, setEditOpen] = useState(voiceEdit && can.correct);
    // The Problem card opens the edit sheet with the cursor in the problem field.
    const [editFocus, setEditFocus] = useState<'problem' | null>(null);
    const [voiceCloseOpen, setVoiceCloseOpen] = useState(false);
    const canVoiceClose =
        can.work &&
        job.allows_visit_work &&
        ![
            'completed',
            'invoiced',
            'awaiting_payment',
            'paid',
            'cancelled',
        ].includes(job.status);
    const textFromPhone =
        messaging.mode === 'technician_phone' &&
        messaging.phone &&
        !messaging.sms_blocked &&
        !messaging.opted_out;

    // The job's technician: on its booked time, or the job's own person when nothing is booked.
    const technicians = current ? current.assignees : job.assignees;
    const technicianNames =
        technicians.length > 0
            ? technicians.map((a) => a.name).join(', ')
            : t('jobs.technician.not_assigned');
    const assign = (userIds: number[]) => {
        setPickerOpen(false);
        router.put(
            technicianRoute(job.id).url,
            { user_ids: userIds },
            { preserveScroll: true },
        );
    };

    // Text: the SMS chat with the customer (Automatic), the phone's messages app with the text ready (From
    // technician's phone) or the plain messages app.
    // Call and Text go to the occupant when there is one (they are at the door), otherwise to the customer.
    const [payerOpen, setPayerOpen] = useState(false);
    const together =
        technicians.length > 1
            ? // The same order as on the cards and the calendar: by name.
              technicians
                  .map((a) => a.name)
                  .sort((a, b) =>
                      a.localeCompare(b, undefined, { numeric: true }),
                  )
            : null;
    const billToLine = job.bill_to.missing ? (
        <b className="font-semibold text-amber-800">
            {t('jobs.payer.missing')}
        </b>
    ) : (
        <>
            <b className="font-semibold text-foreground">
                {t('jobs.payer.bill_to')}:
            </b>{' '}
            {[job.bill_to.name, job.bill_to.address]
                .filter(Boolean)
                .join(' · ')}
        </>
    );
    const occupantPhone = property.site_contact_phone || null;
    const textButton = occupantPhone ? (
        <Button asChild variant="outline" className="px-2">
            <a href={smsUrl(occupantPhone, '')} data-test="job-text">
                <MessageSquare /> {t('jobs.text')}
            </a>
        </Button>
    ) : !phone ? (
        <Button variant="outline" className="px-2" disabled>
            <MessageSquare /> {t('jobs.text')}
        </Button>
    ) : messaging.mode === 'automatic' && messaging.chat_url ? (
        <Button asChild variant="outline" className="px-2">
            <Link href={messaging.chat_url} data-test="job-text">
                <MessageSquare /> {t('jobs.text')}
            </Link>
        </Button>
    ) : messaging.mode === 'automatic' ? (
        // Automatic texts go from the company number: the job's conversation on the Messages tab.
        <Button
            variant="outline"
            className="px-2"
            data-test="job-text"
            onClick={() => {
                setTab('messages');
                requestAnimationFrame(() =>
                    document.getElementById('job-tabs')?.scrollIntoView({
                        behavior: 'smooth',
                        block: 'start',
                    }),
                );
            }}
        >
            <MessageSquare /> {t('jobs.text')}
        </Button>
    ) : textFromPhone ? (
        <Button
            variant="outline"
            className="px-2"
            data-test="job-text"
            onClick={() =>
                openOnPhone(
                    job.id,
                    'general',
                    messaging.phone!,
                    messaging.texts.general,
                )
            }
        >
            <MessageSquare /> {t('jobs.text')}
        </Button>
    ) : (
        <Button asChild variant="outline" className="px-2">
            <a href={smsUrl(phone, '')} data-test="job-text">
                <MessageSquare /> {t('jobs.text')}
            </a>
        </Button>
    );

    const act = (url: string, data: Record<string, unknown> = {}) => {
        setBusy(true);
        router.post(url, data as never, {
            preserveScroll: true,
            onSuccess: () => setActionError(undefined),
            onError: (errors) =>
                setActionError(Object.values(errors)[0] as string),
            onFinish: () => setBusy(false),
        });
    };

    const [deleteOpen, setDeleteOpen] = useState(false);
    const remove = () => setDeleteOpen(true);

    const onMyWayNow = (visit: Visit) => {
        // From the technician's phone: the messages app opens with the text ready; the status change records
        // the text in one request.
        // To the tenant of the address when there is one (December 7 task).
        // (null when that number cannot be read: nothing is texted then).
        const to = messaging.on_my_way_to;
        const sms =
            messaging.mode === 'technician_phone' && to
                ? { to, body: messaging.texts.on_my_way }
                : null;
        if (sms) {
            act(onMyWay(visit.id).url, { phone_sms: sms });
            openSmsApp(sms.to, sms.body);

            return;
        }
        // The app texts the customer: with the drive time from here when the phone knows where it is.
        setBusy(true);
        void currentPosition().then((position) =>
            act(onMyWay(visit.id).url, position ?? {}),
        );
    };

    // Start / Complete of the person's own visit: in the main block, always in view (owner's update, October 24).
    const visitActions: BarAction[] = (() => {
        if (!myVisit) return [];
        // Finish visit stays available once the job is invoiced or paid (not when cancelled).
        if (myVisit.status === 'in_progress' && !job.allows_visit_work) {
            return job.allows_visit_finish
                ? [
                      {
                          key: 'complete',
                          label: t('jobs.actions.complete'),
                          icon: <CheckCircle2 />,
                          ...(closeSheet
                              ? { onClick: () => setCloseSheetOpen(true) }
                              : { href: finishScreen(myVisit.id) }),
                      },
                  ]
                : [];
        }
        if (!job.allows_visit_work) return [];
        if (['scheduled', 'on_the_way'].includes(myVisit.status)) {
            return [
                {
                    key: 'start',
                    label: t('jobs.actions.start'),
                    icon: <Play />,
                    onClick: () => act(start(myVisit.id).url),
                },
            ];
        }
        if (myVisit.status === 'in_progress') {
            return [
                {
                    key: 'complete',
                    label: t('jobs.actions.complete'),
                    icon: <CheckCircle2 />,
                    ...(closeSheet
                        ? { onClick: () => setCloseSheetOpen(true) }
                        : { href: finishScreen(myVisit.id) }),
                },
                {
                    key: 'parts',
                    label: t('jobs.actions.waiting_for_parts'),
                    icon: <Package />,
                    href: finishScreen(myVisit.id, {
                        query: { result: 'parts' },
                    }),
                },
            ];
        }

        return [];
    })();
    const canOnMyWay =
        !!myVisit && job.allows_visit_work && myVisit.status === 'scheduled';

    // The bottom bar: the next step for the job's money and paperwork (UX-REDESIGN §6.2), primary first.
    const bar: BarAction[] = (() => {
        if (visitActions.length > 0) return [];

        const unpaid = job.invoices.find((i) =>
            payable.some((p) => p.id === i.id),
        );
        if (payable.length > 0) {
            return [
                {
                    key: 'pay',
                    // One invoice owed: its balance on the button.
                    label:
                        payable.length === 1
                            ? `${t('jobs.actions.take_payment')} · ${money(payable[0].balance, payable[0].currency)}`
                            : t('jobs.actions.take_payment'),
                    icon: <Banknote />,
                    onClick: () => setPaying(payable[0]),
                },
                ...(unpaid
                    ? [
                          {
                              key: 'send-invoice',
                              label: t('jobs.actions.send_invoice'),
                              icon: <Send />,
                              href: showInvoice(unpaid.id),
                          },
                      ]
                    : []),
            ];
        }

        // "Part needed" from the technician: the office orders the part, then the job waits for it.
        if (job.status === 'need_to_order_parts' && can.update && !current) {
            return [
                {
                    key: 'parts-ordered',
                    label: t('jobs.actions.parts_ordered'),
                    icon: <Package />,
                    // Every part still to order is ordered today; the job follows its parts.
                    onClick: () =>
                        router.post(
                            partsOrdered(job.id).url,
                            {},
                            { preserveScroll: true },
                        ),
                },
                {
                    key: 'schedule',
                    label: t('jobs.actions.schedule_next'),
                    icon: <CalendarPlus />,
                    onClick: () => setVisitDialog({ open: true, visit: null }),
                },
            ];
        }

        if (
            ['waiting_for_parts', 'parts_ready'].includes(job.status) &&
            can.update &&
            !current
        ) {
            return [
                {
                    key: 'schedule',
                    label: t('jobs.actions.schedule_next'),
                    icon: <CalendarPlus />,
                    onClick: () => setVisitDialog({ open: true, visit: null }),
                },
            ];
        }

        if (job.status === 'completed' && can.work) {
            return [
                {
                    key: 'invoice',
                    label: t('billing.new_invoice'),
                    icon: <Receipt />,
                    href: createInvoice(job.id),
                },
                {
                    key: 'estimate',
                    label: t('billing.new_estimate'),
                    icon: <FileText />,
                    href: createEstimate(job.id),
                },
            ];
        }

        // A paid job is closed by itself (owner's task of November 25); "⋯ → Close job" can still note an outcome.
        return [];
    })();

    const subtitle = (() => {
        if (myVisit?.status === 'in_progress' && myVisit.started_at) {
            return t('jobs.subtitle.started', {
                time: time.time(myVisit.started_at),
                elapsed: formatMinutes(elapsed ?? 0, t),
            });
        }
        if (current) {
            const when = [
                time.isToday(current.scheduled_start)
                    ? t('jobs.tabs.today')
                    : time.day(current.scheduled_start),
                time.shortRange(current.scheduled_start, current.scheduled_end),
            ].join(' · ');

            // The technician's name in the header opens the same choice as the Technician row.
            if (can.assign) {
                return (
                    <>
                        {when} ·{' '}
                        <button
                            type="button"
                            className="underline underline-offset-2"
                            onClick={() => setPickerOpen(true)}
                            data-test="header-technician"
                        >
                            {together
                                ? `${together[0]} +${together.length - 1}`
                                : technicianNames}
                        </button>
                    </>
                );
            }

            return [
                when,
                worksAlone
                    ? ''
                    : technicianNames.replace(
                          t('jobs.technician.not_assigned'),
                          '',
                      ),
            ]
                .filter(Boolean)
                .join(' · ');
        }
        if (job.completed_at) {
            return [
                t('jobs.subtitle.completed', {
                    time: time.dateTime(job.completed_at),
                }),
                job.minutes_on_job > 0 && formatMinutes(job.minutes_on_job, t),
            ]
                .filter(Boolean)
                .join(' · ');
        }

        return job.visit_type_label;
    })();

    const documents = (
        <Section id="documents" title={t('billing.section')}>
            {job.estimates.length + job.invoices.length === 0 ? (
                <p className="da-card p-4 text-sm text-muted-foreground">
                    {t('billing.empty')}
                </p>
            ) : (
                <DocumentList documents={[...job.invoices, ...job.estimates]} />
            )}
            {job.review && (
                <p
                    className="flex flex-wrap items-center gap-2 text-xs font-semibold"
                    data-test="job-review-state"
                >
                    <Star
                        className="size-4 text-amber-500"
                        aria-hidden="true"
                    />
                    {job.review.requested && (
                        <span className="rounded-full bg-muted px-2 py-0.5">
                            {t('reviews.state.requested')}
                        </span>
                    )}
                    {job.review.clicked_at && (
                        <span className="rounded-full bg-emerald-100 px-2 py-0.5 text-emerald-800">
                            {t('reviews.state.clicked', {
                                time: time.dateTime(job.review.clicked_at),
                            })}
                        </span>
                    )}
                    {job.review.reminder_sent_at && (
                        <span className="rounded-full bg-sky-100 px-2 py-0.5 text-sky-800">
                            {t('reviews.state.reminder_sent', {
                                time: time.dateTime(
                                    job.review.reminder_sent_at,
                                ),
                            })}
                        </span>
                    )}
                </p>
            )}
            {reviewReceived && (
                <ReviewReceivedButton
                    jobId={job.id}
                    review={reviewReceived}
                    className="w-full"
                />
            )}
            {/* Several invoices with money owed: Mark as paid for each (the bar takes the first). */}
            {payable.length > 1 &&
                payable.map((invoice) => (
                    <Button
                        key={invoice.id}
                        variant="outline"
                        className="w-full"
                        onClick={() => setPaying(invoice)}
                    >
                        <Banknote />
                        {t('payments.mark_paid_invoice', {
                            number: invoice.number,
                            amount: money(invoice.balance, invoice.currency),
                        })}
                    </Button>
                ))}
            {myExpenses && (
                <JobMyExpensesSection jobId={job.id} expenses={myExpenses} />
            )}
            {settlement && <JobSettlementCard settlement={settlement} />}
            {costs && (
                <JobCostsSection
                    jobId={job.id}
                    costs={costs}
                    buyers={myExpenses?.buyers}
                />
            )}
        </Section>
    );

    // The job's buttons, at the bottom of the Job tab (owner's task of November 25): one size and style, each with
    // its icon — New estimate | New invoice, Take payment | Close by voice, Hand to technician.
    const canTakePayment =
        can.work &&
        !!auth.can?.takeCharges &&
        !['paid', 'cancelled', 'draft'].includes(job.status);
    const jobButton = 'min-h-11 w-full px-2 text-sm';
    const jobButtons = (
        <div className="grid grid-cols-2 gap-2" data-test="job-buttons">
            {can.work && (
                <>
                    <Button
                        variant="outline"
                        className={jobButton}
                        asChild
                        data-test="job-new-estimate"
                    >
                        <Link href={createEstimate(job.id)}>
                            <FileText /> {t('billing.new_estimate')}
                        </Link>
                    </Button>
                    <Button
                        variant="outline"
                        className={jobButton}
                        asChild
                        data-test="job-new-invoice"
                    >
                        <Link href={createInvoice(job.id)}>
                            <Receipt /> {t('billing.new_invoice')}
                        </Link>
                    </Button>
                    <Button
                        variant="outline"
                        className={jobButton}
                        asChild
                        data-test="job-new-report"
                    >
                        <Link href={`/jobs/${job.id}/reports/create`}>
                            <ClipboardList /> {t('service_reports.button')}
                        </Link>
                    </Button>
                </>
            )}
            {canTakePayment && (
                <Button
                    variant="outline"
                    className={cn(
                        jobButton,
                        // With the amount left it needs the whole row.
                        jobPayments?.open && 'col-span-2',
                    )}
                    asChild
                    data-test="job-take-payment"
                >
                    <Link href={`/jobs/${job.id}/take-payment`}>
                        <CreditCard /> {t('charges.take.title')}
                        {jobPayments?.open && ` · ${jobPayments.left}`}
                    </Link>
                </Button>
            )}
            {canVoiceClose && (
                <Button
                    variant="outline"
                    className={jobButton}
                    onClick={() => setVoiceCloseOpen(true)}
                    data-test="voice-close"
                >
                    <Mic /> {t('automation.voice_close.open')}
                </Button>
            )}
            <div className="col-span-2 space-y-2 empty:hidden">
                <HandoffSheet jobId={job.id} buttonClassName={jobButton} />
            </div>
        </div>
    );

    return (
        <>
            <Head title={t('jobs.job_number', { number: job.number })} />
            <ConfirmationSendSheet
                jobId={job.id}
                open={confirmationOpen}
                onOpenChange={setConfirmationOpen}
                title={t('jobs.confirmation.resend')}
            />

            {can.reopen && (
                <ReopenDialog
                    open={reopenOpen}
                    onOpenChange={setReopenOpen}
                    jobId={job.id}
                    today={today}
                    nowTime={nowTime}
                    windows={arrivalWindows}
                    assignableUsers={assignableUsers}
                />
            )}
            <ScreenHeader
                title={`#${job.number} · ${job.job_type_label}`}
                subtitle={subtitle}
                back={index()}
                actions={
                    <>
                        {/* "Send receipt" on any job with a payment, in any status (December 4 task). */}
                        <SendReceiptButton setup={receipt} variant="header" />
                        <ActionSheet
                            title={t('jobs.job_number', { number: job.number })}
                            items={[
                                can.close &&
                                    !job.outcome && {
                                        key: 'close',
                                        label: t('jobs.close.action'),
                                        hint: t('jobs.close.with_reason'),
                                        icon: <Flag />,
                                        onSelect: () =>
                                            closeSheet
                                                ? setCloseSheetOpen(true)
                                                : setCloseOpen(true),
                                    },
                                reviewPrompt !== null && {
                                    key: 'request-review',
                                    label: t('reviews.prompt.request'),
                                    icon: <Star />,
                                    onSelect: () => setReviewOpen(true),
                                },
                                statusOptions.length > 0 && {
                                    key: 'status',
                                    label: t('jobs.change_status'),
                                    icon: <ListChecks />,
                                    onSelect: () => setStatusOpen(true),
                                },
                                warrantyLines.length > 0 &&
                                    can.work && {
                                        key: 'warranty',
                                        label: t('jobs.warranty.review'),
                                        icon: <ShieldCheck />,
                                        onSelect: () => setWarrantyOpen(true),
                                    },
                                // Only for a finished booking; a draft has Finish booking at the top.
                                can.work &&
                                    !draft &&
                                    current?.status === 'scheduled' && {
                                        key: 'resend-confirmation',
                                        label: t('jobs.confirmation.resend'),
                                        icon: <Send />,
                                        onSelect: () =>
                                            setConfirmationOpen(true),
                                    },
                                can.update && {
                                    key: 'edit',
                                    label: t('jobs.edit_job'),
                                    icon: <Pencil />,
                                    onSelect: () =>
                                        router.visit(edit(job.id).url),
                                },
                                'separator' as const,
                                can.delete && {
                                    key: 'delete',
                                    label: t('jobs.delete'),
                                    icon: <Trash2 />,
                                    destructive: true,
                                    onSelect: remove,
                                },
                            ]}
                        />
                    </>
                }
            />

            <div className="mx-auto flex w-full max-w-3xl flex-col gap-4 p-4 sm:p-6">
                {possibleWarranty && (
                    <WarrantyNotice warranty={possibleWarranty} />
                )}
                <PossibleDuplicateNotice duplicate={possibleDuplicate} />
                {draft && (
                    <section
                        className="da-draft-chip flex flex-wrap items-center gap-3 rounded-2xl p-3"
                        data-test="job-draft-banner"
                    >
                        <PencilLine className="size-5 shrink-0" />
                        <div className="min-w-0 flex-1">
                            <p className="font-semibold">
                                {t('jobs.confirmation.banner')}
                            </p>
                            <p className="text-sm">
                                {t('jobs.confirmation.banner_hint')}
                            </p>
                        </div>
                        {can.finishBooking && (
                            <Button
                                type="button"
                                className="w-full sm:w-auto"
                                loading={finishing}
                                onClick={finishBooking}
                                data-test="job-finish-booking"
                            >
                                {t('jobs.confirmation.finish')}
                            </Button>
                        )}
                    </section>
                )}

                {myVisit?.strict_arrival && myVisit.status === 'scheduled' && (
                    <p className="flex items-center gap-2 rounded-lg bg-red-600 p-3 text-sm font-semibold text-white">
                        <AlarmClock className="size-5 shrink-0" />
                        {t('jobs.strict.banner', {
                            window: time.window(
                                myVisit.scheduled_start,
                                myVisit.scheduled_end,
                            ),
                        })}
                    </p>
                )}

                {/* Main block, always at the top (owner's update, October 24): customer, job address, time and arrival
                    window, status, technician, Navigate · Call · Text · On my way, Start / Complete. */}
                <section className="da-card space-y-3 p-4" data-test="job-main">
                    <div className="flex flex-wrap items-center gap-2">
                        <StatusBadge
                            status={job.status}
                            label={job.status_label}
                            className="h-7 px-3 text-sm"
                        />
                        <span className="da-badge rounded-full px-2.5 py-0.5 text-xs font-medium">
                            {job.visit_type_label}
                        </span>
                        {job.refunded && (
                            <span
                                className="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-bold text-amber-900"
                                data-test="job-refunded"
                            >
                                {t('payments.refunds.refunded_label', {
                                    amount: formatMoney(
                                        job.refunded.amount,
                                        job.refunded.currency,
                                        auth.company?.locale,
                                    ),
                                })}
                            </span>
                        )}
                    </div>
                    <div
                        className="flex items-start gap-3"
                        data-test="job-customer"
                    >
                        {can.updateCustomer ? (
                            <CustomerAvatarPicker
                                customerId={job.customer.id}
                                icon={job.customer.avatar_icon}
                                style={job.customer.avatar_style}
                                name={job.customer.display_name}
                                size="lg"
                            />
                        ) : (
                            <CustomerAvatar
                                icon={job.customer.avatar_icon}
                                name={job.customer.display_name}
                                size="lg"
                            />
                        )}
                        <div className="min-w-0 flex-1">
                            <div className="flex items-start justify-between gap-2">
                                {can.viewCustomer ? (
                                    <Link
                                        href={showCustomer(job.customer.id)}
                                        className="text-lg font-semibold underline-offset-4 hover:underline"
                                    >
                                        {job.customer.display_name}
                                    </Link>
                                ) : (
                                    <span className="text-lg font-semibold">
                                        {job.customer.display_name}
                                    </span>
                                )}
                                {/* Pencil: name, address, date, window and technician in one sheet. Beside the
                            name, so that the address keeps the full width and On my way the first screen. */}
                                {can.correct && (
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="-my-2 -mr-2 size-11 shrink-0"
                                        aria-label={t('jobs.details.edit')}
                                        onClick={() => setEditOpen(true)}
                                        data-test="job-edit"
                                    >
                                        <Pencil />
                                    </Button>
                                )}
                            </div>
                            {hasAddress ? (
                                can.correct ? (
                                    <button
                                        type="button"
                                        className="flex items-start gap-1.5 text-left text-sm leading-relaxed text-muted-foreground underline-offset-4 hover:underline"
                                        onClick={() => setAddressOpen(true)}
                                        data-test="job-address"
                                    >
                                        <span>
                                            <b className="font-semibold text-foreground">
                                                {t('jobs.payer.job_site_line')}:
                                            </b>{' '}
                                            {property.full_address}
                                        </span>
                                        <Pencil
                                            className="mt-1 size-3.5 shrink-0"
                                            aria-label={t('jobs.address.edit')}
                                        />
                                    </button>
                                ) : (
                                    <p className="text-sm leading-relaxed text-muted-foreground">
                                        <b className="font-semibold text-foreground">
                                            {t('jobs.payer.job_site_line')}:
                                        </b>{' '}
                                        {property.full_address}
                                    </p>
                                )
                            ) : (
                                <NoAddressBadge className="mt-1" />
                            )}
                        </div>
                    </div>

                    {/* Every phone in full under the address (a tap calls, a long press copies), WhatsApp beside each;
                        then the time. Tight, so Navigate, Call and On my way stay on the first screen of a phone. */}
                    <div className="-mt-2">
                        <ContactLines contacts={job.contacts} />
                        <p
                            className="flex flex-wrap items-center gap-2 text-sm font-semibold"
                            data-test="job-when"
                        >
                            {current ? (
                                <>
                                    {/* "Tue, Oct 20 · 3:00–5:00 p.m.": the day once, then the window. */}
                                    {time.dayWindow(
                                        current.scheduled_start,
                                        current.scheduled_end,
                                    )}
                                    {current.strict_arrival && <StrictBadge />}
                                </>
                            ) : (
                                <span className="font-normal text-muted-foreground">
                                    {t('jobs.no_visits')}
                                </span>
                            )}
                        </p>
                    </div>

                    {reviewPrompt && (
                        <Button
                            type="button"
                            variant="outline"
                            size="lg"
                            className="w-full"
                            onClick={() => setReviewOpen(true)}
                            data-test="job-request-review"
                        >
                            <Star /> {t('reviews.prompt.request')}
                        </Button>
                    )}
                    {reviewPrompt && (
                        <ReviewPromptDialog
                            prompt={reviewPrompt}
                            open={reviewOpen}
                            onOpenChange={setReviewOpen}
                        />
                    )}

                    {/* Reopen job (owner's task of November 26): only on a closed job, only here. */}
                    {can.reopen && (
                        <Button
                            type="button"
                            size="lg"
                            className="w-full"
                            onClick={() => setReopenOpen(true)}
                            data-test="job-reopen"
                        >
                            <RotateCcw /> {t('jobs.reopen.action')}
                        </Button>
                    )}

                    {/* Technician: one tap opens the choice with each person's load (team only). */}
                    {!worksAlone && (
                        <div
                            className="flex min-h-11 items-center gap-2 text-sm"
                            data-test="job-technician"
                        >
                            <User className="size-4 shrink-0 text-muted-foreground" />
                            {/* Several go together: "Together: Alex, Tom" instead of "Technician: Alex". */}
                            {!together && (
                                <span className="text-muted-foreground">
                                    {t('jobs.technician.label')}:
                                </span>
                            )}
                            {can.assign ? (
                                <button
                                    type="button"
                                    className={cn(
                                        'min-h-11 text-left font-semibold text-link underline-offset-4 hover:underline',
                                        technicians.length === 0 &&
                                            'text-amber-700',
                                    )}
                                    onClick={() => setPickerOpen(true)}
                                    data-test="job-technician-button"
                                >
                                    {together ? (
                                        <TogetherLine names={together} />
                                    ) : (
                                        technicianNames
                                    )}
                                </button>
                            ) : together ? (
                                <TogetherLine names={together} />
                            ) : (
                                <span className="font-semibold">
                                    {technicianNames}
                                </span>
                            )}
                        </div>
                    )}

                    {property.gate_code && (
                        <div
                            className="da-soft flex items-center gap-3 rounded-2xl px-3 py-2"
                            data-test="gate-code"
                        >
                            <KeyRound className="size-5 shrink-0" />
                            <span>
                                <span className="block text-xs font-medium tracking-wide uppercase opacity-80">
                                    {t('jobs.gate_label')}
                                </span>
                                <span className="text-xl font-bold tabular-nums select-all">
                                    {property.gate_code}
                                </span>
                            </span>
                        </div>
                    )}
                    {property.access_notes && (
                        <div className="space-y-1 text-sm">
                            {property.access_notes && (
                                <p className="whitespace-pre-line">
                                    {property.access_notes}
                                </p>
                            )}
                        </div>
                    )}

                    <CustomerNotes notes={job.customer.notes} />

                    {/* Navigate (blue) · Call (green) · Text (white) · On my way (white), one size: every row as tall
                        as the tallest; a label too wide for its icon's side (large system font) goes under the icon. */}
                    <div
                        className="grid auto-rows-fr grid-cols-2 gap-2 sm:grid-cols-4 [&>*]:flex-wrap [&>*]:content-center [&>*]:gap-x-1.5 [&>*]:gap-y-0.5"
                        data-test="job-contact-actions"
                    >
                        {hasAddress ? (
                            <Button asChild variant="sky" className="px-2">
                                <a
                                    href={mapsUrl(
                                        property.nav_address ||
                                            property.full_address,
                                    )}
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    <Navigation /> {t('jobs.navigate')}
                                </a>
                            </Button>
                        ) : (
                            <Button
                                variant="sky"
                                className="px-2"
                                disabled={!can.work}
                                onClick={() => setAddressOpen(true)}
                                data-test="job-add-address"
                            >
                                <MapPinPlus /> {t('jobs.address.add')}
                            </Button>
                        )}
                        {occupantPhone || phone ? (
                            <Button asChild variant="success" className="px-2">
                                <a
                                    href={telUrl((occupantPhone ?? phone)!)}
                                    data-test="job-call"
                                >
                                    <Phone /> {t('jobs.call')}
                                </a>
                            </Button>
                        ) : (
                            <Button variant="success" className="px-2" disabled>
                                <Phone /> {t('jobs.call')}
                            </Button>
                        )}
                        {textButton}
                        <Button
                            variant="outline"
                            className="px-2"
                            disabled={!canOnMyWay || busy}
                            onClick={() =>
                                hasAddress
                                    ? myVisit && onMyWayNow(myVisit)
                                    : setAddressOpen(true)
                            }
                            data-test="job-on-my-way"
                        >
                            <Car /> {t('jobs.actions.on_my_way')}
                        </Button>
                    </div>
                    <JobCash payments={cashPayments} />
                    {/* Who pays and where the invoice is addressed; a tap changes it (December 23 task). */}
                    {can.work || can.update ? (
                        <button
                            type="button"
                            className="flex min-h-11 w-full items-center gap-1.5 text-left text-sm leading-relaxed text-muted-foreground underline-offset-4 hover:underline"
                            onClick={() => setPayerOpen(true)}
                            data-test="job-bill-to"
                        >
                            <span className="min-w-0">{billToLine}</span>
                            {!job.bill_to.missing && (
                                <Pencil className="size-3.5 shrink-0" />
                            )}
                        </button>
                    ) : (
                        <p
                            className="text-sm text-muted-foreground"
                            data-test="job-bill-to"
                        >
                            {billToLine}
                        </p>
                    )}
                    {job.bill_to.missing && (can.work || can.update) && (
                        <Button
                            type="button"
                            variant="outline"
                            className="w-full"
                            onClick={() => setPayerOpen(true)}
                            data-test="job-add-payer"
                        >
                            {t('jobs.payer.add')}
                        </Button>
                    )}
                    {!isDraftJob(job.status) && (
                        <ConfirmationLine
                            confirmation={job.confirmation}
                            canSend={can.work}
                            onResend={() => setConfirmationOpen(true)}
                        />
                    )}
                    {can.work && missingData && (
                        <div
                            className="grid grid-cols-2 gap-2"
                            data-test="job-missing-data"
                        >
                            {!hasAddress && (
                                <Button
                                    variant="outline"
                                    className="px-2"
                                    onClick={() => setAddressOpen(true)}
                                    data-test="job-add-address-button"
                                >
                                    <MapPinPlus /> {t('jobs.address.add')}
                                </Button>
                            )}
                            <Button
                                variant="outline"
                                className={cn(
                                    'px-2',
                                    hasAddress && 'col-span-2',
                                )}
                                onClick={() => setPasteOpen(true)}
                                data-test="job-paste"
                            >
                                <ClipboardPaste /> {t('jobs.quick.paste')}
                            </Button>
                        </div>
                    )}
                    {/* With a tenant, Call goes to them; the landlord (the customer) is one small tap away. */}
                    {occupantPhone && phone && (
                        <a
                            href={telUrl(phone)}
                            className="flex min-h-11 items-center gap-1.5 self-start text-sm font-medium text-link"
                            data-test="job-call-customer"
                        >
                            <Phone className="size-4" />
                            {t('jobs.call_landlord')}
                        </a>
                    )}

                    {visitActions.length > 0 && (
                        <div
                            className="grid auto-cols-fr grid-flow-col gap-2"
                            data-test="job-main-actions"
                        >
                            {visitActions.map((action, position) => {
                                const variant =
                                    position === 0 ? 'default' : 'outline';
                                const content = (
                                    <>
                                        {action.icon} {action.label}
                                    </>
                                );

                                return action.href ? (
                                    <Button
                                        key={action.key}
                                        asChild
                                        variant={variant}
                                        size="lg"
                                        data-test={`bar-${action.key}`}
                                    >
                                        <Link href={action.href}>
                                            {content}
                                        </Link>
                                    </Button>
                                ) : (
                                    <Button
                                        key={action.key}
                                        variant={variant}
                                        size="lg"
                                        loading={busy && position === 0}
                                        disabled={busy}
                                        data-test={`bar-${action.key}`}
                                        onClick={action.onClick}
                                    >
                                        {content}
                                    </Button>
                                );
                            })}
                        </div>
                    )}

                    {/* Other numbers, e.g. the second person of a couple: Call and SMS for each. */}
                    {job.customer.phones.length > 1 && (
                        <ul className="space-y-2 text-sm">
                            {job.customer.phones.slice(1).map((p) => (
                                <li
                                    key={p.id}
                                    className="flex flex-wrap items-center gap-2"
                                >
                                    <span className="min-w-0 flex-1">
                                        <span className="block font-semibold">
                                            {p.contact_name ??
                                                phoneText(p.number)}
                                        </span>
                                        <span className="block text-xs text-muted-foreground">
                                            {[
                                                p.contact_name &&
                                                    phoneText(p.number),
                                                p.label_text,
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </span>
                                    </span>
                                    <WhatsAppButton
                                        phone={p.number}
                                        name={
                                            p.contact_name ??
                                            job.customer.display_name
                                        }
                                    />
                                    <IconButton label={t('jobs.call')} asChild>
                                        <a href={telUrl(p.number)}>
                                            <Phone />
                                        </a>
                                    </IconButton>
                                    <IconButton label={t('jobs.sms')} asChild>
                                        <a href={smsUrl(p.number, '')}>
                                            <MessageSquare />
                                        </a>
                                    </IconButton>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
                {jobPayments && (
                    <PaymentsList
                        rows={jobPayments.rows}
                        paid={jobPayments.paid}
                        left={jobPayments.left}
                    />
                )}
                <PreviousJobs jobs={previousJobs} propertyId={property.id} />
                <ProblemCard
                    problem={job.description}
                    appliances={job.appliances}
                    onEditAppliance={
                        can.work && (can.correct || missesPlate(job.appliances))
                            ? (appliance) =>
                                  setApplianceDialog({ open: true, appliance })
                            : null
                    }
                    onEdit={
                        can.correct
                            ? () => {
                                  setEditFocus('problem');
                                  setEditOpen(true);
                              }
                            : null
                    }
                />
                {(job.parts.length > 0 ||
                    (can.work &&
                        job.allows_visit_work &&
                        ![
                            'completed',
                            'invoiced',
                            'awaiting_payment',
                            'paid',
                            'cancelled',
                            'booking_draft',
                        ].includes(job.status))) && (
                    <PartCard
                        jobId={job.id}
                        parts={job.parts}
                        suppliers={suppliers}
                        canAdd={
                            can.work &&
                            ![
                                'invoiced',
                                'awaiting_payment',
                                'paid',
                                'cancelled',
                            ].includes(job.status)
                        }
                        canTextArrived={
                            can.update &&
                            ['waiting_for_parts', 'parts_ready'].includes(
                                job.status,
                            )
                        }
                        openText={
                            typeof window !== 'undefined' &&
                            new URLSearchParams(window.location.search).get(
                                'parts_sms',
                            ) === '1'
                        }
                    />
                )}

                <Instructions
                    jobId={job.id}
                    notes={job.notes}
                    canEdit={can.correct}
                />

                {/* Job / Notes / Files / History: a tap or a swipe left and right. */}
                <div id="job-tabs" className="scroll-mt-28">
                    <SwipeTabs
                        label={t('jobs.page_tabs.label')}
                        value={tab}
                        onChange={setTab}
                        tabs={[
                            {
                                value: 'job',
                                label: t('jobs.page_tabs.job'),
                                content: (
                                    <div
                                        // Room under the last buttons for the round "+" (it covers nothing).
                                        className="flex flex-col gap-5 pb-44 md:pb-24"
                                        data-test="job-tab-job"
                                    >
                                        {job.outcome && job.outcome_label && (
                                            <OutcomeCard
                                                outcome={job.outcome}
                                                label={job.outcome_label}
                                                reason={job.outcome_reason}
                                                note={job.outcome_note}
                                                closedAt={job.closed_at}
                                                closedBy={job.closed_by}
                                            />
                                        )}
                                        <FollowUpLinks
                                            visitTypeLabel={
                                                job.visit_type_label
                                            }
                                            previous={job.previous_job}
                                            followUps={job.follow_ups}
                                        />
                                        <BringList
                                            jobId={job.id}
                                            items={job.bring_items}
                                            canTick={can.work}
                                        />
                                        <Section
                                            title={t(
                                                'statistics.fields.section',
                                            )}
                                        >
                                            <JobStatsCard
                                                jobId={job.id}
                                                stats={job.stats}
                                                categories={applianceCategories}
                                                manufacturers={manufacturers}
                                            />
                                        </Section>
                                        {showAppliances && (
                                            <Section
                                                title={t(
                                                    'jobs.sections.appliances',
                                                )}
                                                action={
                                                    can.work && (
                                                        <Button
                                                            variant="ghost"
                                                            size="sm"
                                                            onClick={() =>
                                                                setApplianceDialog(
                                                                    {
                                                                        open: true,
                                                                        appliance:
                                                                            null,
                                                                    },
                                                                )
                                                            }
                                                        >
                                                            <Plus />{' '}
                                                            {t(
                                                                'jobs.appliance.add',
                                                            )}
                                                        </Button>
                                                    )
                                                }
                                            >
                                                {job.appliances.length === 0 ? (
                                                    <p className="da-card p-4 text-sm text-muted-foreground">
                                                        {t('appliances.empty')}
                                                    </p>
                                                ) : (
                                                    <ul className="da-card divide-y overflow-hidden">
                                                        {job.appliances.map(
                                                            (a) => (
                                                                <li
                                                                    key={a.id}
                                                                    className="flex min-h-14 items-center gap-3 px-3 py-2"
                                                                >
                                                                    <ApplianceImage
                                                                        type={
                                                                            a.type
                                                                        }
                                                                        className="size-14"
                                                                    />
                                                                    <div className="min-w-0 flex-1">
                                                                        <div className="flex flex-wrap items-center gap-2 text-sm font-semibold">
                                                                            {a.removed ? (
                                                                                <span className="text-muted-foreground line-through">
                                                                                    {applianceTitle(
                                                                                        a,
                                                                                    )}
                                                                                </span>
                                                                            ) : (
                                                                                <Link
                                                                                    href={showAppliance(
                                                                                        a.id,
                                                                                    )}
                                                                                    className="underline-offset-4 hover:underline"
                                                                                >
                                                                                    {applianceTitle(
                                                                                        a,
                                                                                    )}
                                                                                </Link>
                                                                            )}
                                                                            {a.under_warranty && (
                                                                                <ShieldCheck
                                                                                    className="size-4 text-emerald-600"
                                                                                    aria-label={t(
                                                                                        'appliances.under_warranty',
                                                                                    )}
                                                                                />
                                                                            )}
                                                                        </div>
                                                                        <div className="text-xs break-all text-muted-foreground select-all">
                                                                            {[
                                                                                a.model_number &&
                                                                                    t(
                                                                                        'appliances.model',
                                                                                        {
                                                                                            model: a.model_number,
                                                                                        },
                                                                                    ),
                                                                                a.serial_number &&
                                                                                    t(
                                                                                        'appliances.serial',
                                                                                        {
                                                                                            serial: a.serial_number,
                                                                                        },
                                                                                    ),
                                                                            ]
                                                                                .filter(
                                                                                    Boolean,
                                                                                )
                                                                                .join(
                                                                                    ' · ',
                                                                                )}
                                                                        </div>
                                                                    </div>
                                                                    {can.work &&
                                                                        !a.removed && (
                                                                            <RatingPlateButton
                                                                                jobId={
                                                                                    job.id
                                                                                }
                                                                                applianceId={
                                                                                    a.id
                                                                                }
                                                                                url={
                                                                                    a.rating_plate_url
                                                                                }
                                                                            />
                                                                        )}
                                                                    {can.work &&
                                                                        (can.correct ||
                                                                            missesPlate(
                                                                                [
                                                                                    a,
                                                                                ],
                                                                            )) &&
                                                                        !a.removed && (
                                                                            <IconButton
                                                                                variant="plain"
                                                                                label={t(
                                                                                    'jobs.appliance.edit',
                                                                                )}
                                                                                onClick={() =>
                                                                                    setApplianceDialog(
                                                                                        {
                                                                                            open: true,
                                                                                            appliance:
                                                                                                a,
                                                                                        },
                                                                                    )
                                                                                }
                                                                            >
                                                                                <Pencil />
                                                                            </IconButton>
                                                                        )}
                                                                </li>
                                                            ),
                                                        )}
                                                    </ul>
                                                )}
                                            </Section>
                                        )}
                                        {can.work ? (
                                            <WorkDone
                                                jobId={job.id}
                                                notes={job.tech_notes}
                                            />
                                        ) : (
                                            <Section
                                                title={t(
                                                    'jobs.sections.tech_notes',
                                                )}
                                            >
                                                <p className="text-sm whitespace-pre-line text-muted-foreground">
                                                    {job.tech_notes ?? '—'}
                                                </p>
                                            </Section>
                                        )}
                                        {documents}
                                        {job.signature && (
                                            <SignatureSection
                                                jobId={job.id}
                                                signature={job.signature}
                                                customerName={
                                                    job.customer.display_name
                                                }
                                                canSign={false}
                                            />
                                        )}
                                        {jobButtons}
                                    </div>
                                ),
                            },
                            {
                                value: 'notes',
                                label: t('jobs.page_tabs.notes'),
                                count: job.team_notes.length,
                                content: (
                                    <JobNotesTab
                                        jobId={job.id}
                                        customerId={job.customer.id}
                                        customerNotes={job.customer.notes}
                                        canUpdateCustomer={can.updateCustomer}
                                        canWork={can.work}
                                        notes={job.team_notes}
                                    />
                                ),
                            },
                            {
                                value: 'messages',
                                label: t('jobs.page_tabs.messages'),
                                content: (
                                    <div
                                        className="flex flex-col gap-5"
                                        data-test="job-tab-messages"
                                    >
                                        <JobMessagingSection
                                            jobId={job.id}
                                            messaging={messaging}
                                            canWork={can.work}
                                        />
                                    </div>
                                ),
                            },
                            {
                                value: 'files',
                                label: t('jobs.page_tabs.files'),
                                count: job.photos.length,
                                content: (
                                    <div
                                        className="space-y-4"
                                        data-test="job-tab-files"
                                    >
                                        {job.reports.length > 0 && (
                                            <section
                                                className="space-y-2"
                                                data-test="job-reports"
                                            >
                                                <h3 className="text-sm font-semibold">
                                                    {t('service_reports.list')}
                                                </h3>
                                                <ul className="space-y-2">
                                                    {job.reports.map((r) => (
                                                        <li key={r.id}>
                                                            <Link
                                                                href={r.url}
                                                                className="da-chip da-press flex min-h-12 items-center gap-3 rounded-2xl px-4 text-sm"
                                                            >
                                                                <ClipboardList className="size-4 shrink-0" />
                                                                <span className="min-w-0 flex-1">
                                                                    {r.title}
                                                                </span>
                                                                <span className="text-xs text-muted-foreground">
                                                                    {r.sent_at
                                                                        ? t(
                                                                              'service_reports.sent_at',
                                                                              {
                                                                                  date: time.date(
                                                                                      r.sent_at,
                                                                                  ),
                                                                                  to:
                                                                                      r.sent_to ??
                                                                                      '',
                                                                              },
                                                                          )
                                                                        : t(
                                                                              'service_reports.not_sent_yet',
                                                                          )}
                                                                </span>
                                                            </Link>
                                                        </li>
                                                    ))}
                                                </ul>
                                            </section>
                                        )}
                                        <PhotoSection
                                            jobId={job.id}
                                            visitId={myVisitId}
                                            photos={job.photos}
                                            kinds={photoKinds}
                                            canAdd={can.work}
                                        />
                                    </div>
                                ),
                            },
                            {
                                value: 'history',
                                label: t('jobs.page_tabs.history'),
                                content: (
                                    <div
                                        id="activity"
                                        className="flex flex-col gap-5"
                                        data-test="job-activity"
                                    >
                                        <Section
                                            title={t('jobs.sections.history')}
                                        >
                                            <ReceiptsSentList
                                                sent={job.receipts_sent}
                                                className="mb-3"
                                            />
                                            <ol className="space-y-2 border-l pl-4">
                                                {job.history.map((h) => (
                                                    <li
                                                        key={h.id}
                                                        className="text-sm"
                                                    >
                                                        <div className="flex flex-wrap items-center gap-2">
                                                            {h.from_label ===
                                                            null ? (
                                                                <span className="font-medium">
                                                                    {t(
                                                                        'jobs.history_entry.created',
                                                                    )}
                                                                </span>
                                                            ) : null}
                                                            <StatusBadge
                                                                status={h.to}
                                                                label={
                                                                    h.to_label
                                                                }
                                                            />
                                                        </div>
                                                        <div className="text-xs text-muted-foreground">
                                                            {[
                                                                h.created_at &&
                                                                    time.dateTime(
                                                                        h.created_at,
                                                                    ),
                                                                h.user,
                                                            ]
                                                                .filter(Boolean)
                                                                .join(' · ')}
                                                        </div>
                                                        {h.note && (
                                                            <p className="text-xs whitespace-pre-line">
                                                                {h.note}
                                                            </p>
                                                        )}
                                                    </li>
                                                ))}
                                            </ol>
                                        </Section>

                                        <Section
                                            title={t('jobs.sections.details')}
                                        >
                                            <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                                                {(
                                                    [
                                                        [
                                                            'jobs.fields.job_type',
                                                            job.job_type_label,
                                                        ],
                                                        [
                                                            'jobs.fields.visit_type',
                                                            job.visit_type_label,
                                                        ],
                                                        [
                                                            'jobs.fields.brand',
                                                            job.brand,
                                                        ],
                                                        [
                                                            'jobs.fields.lead_source',
                                                            job.lead_source_label,
                                                        ],
                                                        [
                                                            'jobs.details.created',
                                                            job.created_at &&
                                                                time.dateTime(
                                                                    job.created_at,
                                                                ),
                                                        ],
                                                        [
                                                            'jobs.details.time_on_job',
                                                            job.minutes_on_job >
                                                                0 &&
                                                                formatMinutes(
                                                                    job.minutes_on_job,
                                                                    t,
                                                                ),
                                                        ],
                                                    ] as [
                                                        string,
                                                        string | null | false,
                                                    ][]
                                                )
                                                    .filter(
                                                        ([, value]) => value,
                                                    )
                                                    .map(([label, value]) => (
                                                        <Fragment key={label}>
                                                            <dt className="text-muted-foreground">
                                                                {t(label)}
                                                            </dt>
                                                            <dd>{value}</dd>
                                                        </Fragment>
                                                    ))}
                                            </dl>
                                        </Section>

                                        {/* Everyone who opens the job reads its history (December 28 task). */}
                                        <RecordHistory
                                            type="job"
                                            id={job.id}
                                            startOpen={tab === 'history'}
                                        />
                                    </div>
                                ),
                            },
                        ]}
                    />
                </div>
            </div>

            {bar.length > 0 && (
                <StickyActionBar>
                    {bar.map((action, position) => {
                        const variant = position === 0 ? 'default' : 'outline';
                        const content = (
                            <>
                                {action.icon} {action.label}
                            </>
                        );

                        return action.href ? (
                            <Button
                                key={action.key}
                                asChild
                                variant={variant}
                                size="lg"
                                data-test={`bar-${action.key}`}
                            >
                                <Link href={action.href}>{content}</Link>
                            </Button>
                        ) : (
                            <Button
                                key={action.key}
                                variant={variant}
                                size="lg"
                                loading={busy && position === 0}
                                disabled={busy}
                                data-test={`bar-${action.key}`}
                                onClick={action.onClick}
                            >
                                {content}
                            </Button>
                        );
                    })}
                </StickyActionBar>
            )}
            {actionError && (
                <div className="fixed inset-x-3 bottom-24 z-50 md:static">
                    <InputError message={actionError} />
                </div>
            )}

            {can.delete && (
                <ConfirmDialog
                    open={deleteOpen}
                    onOpenChange={setDeleteOpen}
                    destructive
                    title={t('jobs.delete_confirm_title')}
                    description={t('jobs.delete_confirm_text', { days: 30 })}
                    confirmLabel={t('jobs.delete')}
                    processing={busy}
                    onConfirm={() => {
                        setBusy(true);
                        router.delete(destroy(job.id).url, {
                            onFinish: () => {
                                setBusy(false);
                                setDeleteOpen(false);
                            },
                        });
                    }}
                />
            )}

            {statusOptions.length > 0 && (
                <StatusDialog
                    open={statusOpen}
                    onOpenChange={setStatusOpen}
                    jobId={job.id}
                    current={job.status}
                    options={statusOptions}
                    cancelReasons={closureReasons.cancelled}
                />
            )}

            {closeSheet && (
                <CloseJobSheet
                    open={closeSheetOpen}
                    onOpenChange={setCloseSheetOpen}
                    setup={closeSheet}
                    onOtherOutcome={
                        can.close
                            ? () => {
                                  setCloseSheetOpen(false);
                                  setCloseOpen(true);
                              }
                            : undefined
                    }
                />
            )}
            {can.close && (
                <FinishDialog
                    open={closeOpen}
                    onOpenChange={setCloseOpen}
                    jobId={job.id}
                    reasons={closureReasons}
                    callback={callback}
                />
            )}
            {can.work && warrantyLines.length > 0 && (
                <WarrantyDialog
                    open={warrantyOpen}
                    onOpenChange={setWarrantyOpen}
                    jobId={job.id}
                    lines={warrantyLines}
                    units={warrantyUnits}
                />
            )}

            {paying && (
                <PaymentDialog
                    open={paying !== null}
                    onOpenChange={(open) => !open && setPaying(null)}
                    invoiceId={paying.id}
                    balance={paying.balance}
                    currency={paying.currency}
                    methods={paymentMethods}
                    today={today}
                    cash={cashSetup}
                />
            )}

            {can.update && (
                <VisitDialog
                    open={visitDialog.open}
                    onOpenChange={(open) =>
                        setVisitDialog((s) => ({ ...s, open }))
                    }
                    jobId={job.id}
                    visit={visitDialog.visit}
                    today={today}
                    assignableUsers={assignableUsers}
                />
            )}

            {can.assign && (
                <TechnicianPicker
                    open={pickerOpen}
                    onOpenChange={setPickerOpen}
                    date={current?.date ?? today}
                    window={
                        current
                            ? {
                                  start: current.start_time,
                                  end: current.end_time,
                              }
                            : null
                    }
                    excludeVisitIds={job.visits.map((v) => v.id)}
                    currentIds={technicians.map((a) => a.id)}
                    onSave={assign}
                />
            )}
            {(can.work || can.update) && (
                <PayerSheet
                    saved={job.bill_to}
                    siteAddress={property.full_address}
                    open={payerOpen}
                    onOpenChange={setPayerOpen}
                    startWith={job.bill_to.missing ? 'landlord' : undefined}
                />
            )}
            {can.correct && (
                <JobEditSheet
                    open={editOpen}
                    onOpenChange={(open) => {
                        setEditOpen(open);
                        if (!open) setEditFocus(null);
                    }}
                    jobId={job.id}
                    customer={job.customer}
                    canRename={can.renameCustomer}
                    propertyId={property.id}
                    currentAddress={hasAddress ? property.full_address : ''}
                    site={{
                        ...emptyAddress(property.country ?? ''),
                        line1: property.line1 ?? '',
                        unit: property.unit ?? '',
                        city: property.city ?? '',
                        region: property.region ?? '',
                        postal_code: property.postal_code ?? '',
                        gate_code: property.gate_code ?? '',
                    }}
                    otherAddresses={otherAddresses}
                    when={
                        shownVisit
                            ? {
                                  date: shownVisit.date,
                                  start_time: shownVisit.start_time,
                                  end_time: shownVisit.end_time,
                              }
                            : null
                    }
                    today={today}
                    technicianIds={technicians.map((a) => a.id)}
                    payer={job.bill_to}
                    technicians={
                        can.assign && !worksAlone ? assignableUsers : null
                    }
                    canNotify={!draft}
                    contact={{
                        phone: phone ?? '',
                        phones: job.customer.phones.slice(1),
                        email: job.customer.email ?? '',
                        description: job.description ?? '',
                        notes: job.notes ?? '',
                    }}
                    focusQuickEdit={voiceEdit}
                    focusProblem={editFocus === 'problem'}
                    appliances={job.appliances.map((a) => ({
                        type: a.type,
                        brand: a.manufacturer,
                        model: a.model_number,
                        serial_number: a.serial_number,
                        problem: a.problem ?? null,
                    }))}
                    tenant={{
                        name: property.site_contact_name,
                        phone: property.site_contact_phone,
                        email: property.site_contact_email,
                        access_notes: property.access_notes,
                    }}
                    removableVisitId={
                        can.update && current?.status === 'scheduled'
                            ? current.id
                            : null
                    }
                />
            )}
            {canVoiceClose && (
                <VoiceCloseSheet
                    open={voiceCloseOpen}
                    onOpenChange={setVoiceCloseOpen}
                    jobId={job.id}
                    cashSetup={cashSetup}
                    applianceCategories={applianceCategories}
                />
            )}
            {can.work && (
                <JobPasteSheet
                    open={pasteOpen}
                    onOpenChange={setPasteOpen}
                    jobId={job.id}
                />
            )}
            {can.work && (
                <JobAddressSheet
                    open={addressOpen}
                    onOpenChange={setAddressOpen}
                    jobId={job.id}
                    current={hasAddress ? property.full_address : ''}
                    editable={
                        hasAddress
                            ? (property as unknown as AddressEditable)
                            : null
                    }
                    others={otherAddresses}
                />
            )}

            {can.work && (
                <JobApplianceDialog
                    open={applianceDialog.open}
                    onOpenChange={(open) =>
                        setApplianceDialog((s) => ({ ...s, open }))
                    }
                    jobId={job.id}
                    appliance={applianceDialog.appliance}
                    otherAppliances={otherAppliances}
                    applianceTypes={applianceTypes}
                    manufacturers={manufacturers}
                    address={property.full_address}
                />
            )}
        </>
    );
}

JobShow.layout = {
    breadcrumbs: [{ title: 'jobs.title', href: index() }],
};
