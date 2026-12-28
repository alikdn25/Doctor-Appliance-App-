import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    CalendarDays,
    ChevronDown,
    ClipboardPaste,
    ExternalLink,
    Search,
    Sparkles,
    X,
} from 'lucide-react';
import type { CSSProperties, FormEvent, ReactNode } from 'react';
import { useEffect, useMemo, useRef, useState } from 'react';
import {
    ApplianceCards,
    appliancesPayload,
    newBookedAppliance,
} from '@/components/jobs/appliance-cards';
import type { BookedAppliance } from '@/components/jobs/appliance-cards';
import {
    AddressEntry,
    emptyAddress,
} from '@/components/customers/address-entry';
import { verifyAddress } from '@/components/customers/address-autocomplete';
import {
    MATCH_ERROR,
    PhoneMatchCard,
    PhoneMatchDialog,
    usePhoneMatches,
} from '@/components/customers/phone-match';
import type { PhoneMatch } from '@/components/customers/phone-match';
import { PreviousJobs } from '@/components/jobs/previous-jobs';
import type { PreviousJob } from '@/components/jobs/previous-jobs';
import { CustomerNotes } from '@/components/customers/customer-notes';
import { FormField } from '@/components/form-field';
import InputError from '@/components/input-error';
import type { Assignable } from '@/components/jobs/types';
import { BookingParts } from '@/components/jobs/booking-parts';
import { TimeSelect, windowEnd } from '@/components/ui/time-select';
import type { BookingPart } from '@/components/jobs/booking-parts';
import { TechnicianCards } from '@/components/jobs/technician-cards';
import {
    noTenant,
    TenantFields,
    tenantOf,
} from '@/components/jobs/tenant-fields';
import {
    billToFor,
    billToForRole,
    PayerFields,
    RoleSwitch,
    spokenBillTo,
} from '@/components/jobs/payer-fields';
import type {
    CustomerRole,
    SpokenBillTo,
} from '@/components/jobs/payer-fields';
import type { BillToCompany } from '@/components/billing/bill-to-block';
import type { TechnicianCard } from '@/components/jobs/technician-cards';
import { ScreenHeader } from '@/components/screen-header';
import { ActionSheet } from '@/components/ui/action-sheet';
import { Button } from '@/components/ui/button';
import { DateChips } from '@/components/ui/date-chips';
import { IconButton } from '@/components/ui/icon-button';
import { Input } from '@/components/ui/input';
import { MonthCalendar } from '@/components/ui/month-calendar';
import { NativeSelect } from '@/components/ui/native-select';
import { PhoneInput } from '@/components/ui/phone-input';
import { StickyActionBar } from '@/components/ui/sticky-action-bar';
import { Textarea } from '@/components/ui/textarea';
import { TimeWindowChips } from '@/components/ui/time-window-chips';
import { uuid } from '@/lib/upload-queue';
import { useTrans } from '@/lib/i18n';
import { usePhone } from '@/lib/phone';
import { cn } from '@/lib/utils';
import { index as brandsPage } from '@/routes/brands';
import { create, index, lookup, parseMessage, store } from '@/routes/jobs';
import { quickBooking } from '@/routes/jobs';
import { nearby as nearbyRoute } from '@/routes/booking';
import {
    clearBooking,
    handJobDraft,
    takeQuickResult as takeHandedResult,
} from '@/lib/quick-booking';
import { trackSearch } from '@/lib/usage';
import { xsrfToken } from '@/lib/http';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { toast } from 'sonner';
import type { Option } from '@/types';

type Occupant = {
    name: string | null;
    phone: string | null;
    email?: string | null;
    access_notes: string | null;
};

type BillingParts = {
    line1: string | null;
    unit: string | null;
    city: string | null;
    region: string | null;
    postal_code: string | null;
    country: string | null;
};

type CustomerChoice = {
    id: number;
    display_name: string;
    phone: string | null;
    email?: string | null;
    billing?: BillingParts | null;
    /** "Always bill {company} for this customer". */
    bill_to?: BillToCompany | null;
    notes: string | null;
    jobs_count?: number;
    previous_jobs?: PreviousJob[];
    properties: {
        id: number;
        full_address: string;
        is_primary: boolean;
        address?: { line1: string; unit?: string | null };
        occupant?: Occupant;
        appliances?: { id: number; type: string }[];
    }[];
};

/** What "Paste from message" read from the text (server: BookingTextParser). */
type ParsedAddress = {
    line1: string;
    unit: string | null;
    city: string | null;
    region: string | null;
    postal_code: string | null;
};
type Parsed = {
    source: 'ai' | 'basic';
    customer: CustomerChoice | null;
    fields: {
        first_name: string | null;
        last_name: string | null;
        company_name: string | null;
        phone: string | null;
        email: string | null;
        job_address: ParsedAddress | null;
        billing_address: ParsedAddress | null;
        occupant_name: string | null;
        occupant_phone: string | null;
        occupant_email?: string | null;
        access_notes: string | null;
        appliance_type: string | null;
        appliance_brand: string | null;
        problem: string | null;
        customer_role?: CustomerRole | null;
        bill_to?: SpokenBillTo | null;
        together_ids?: number[];
        uncertain_fields?: string[];
    };
};

/** What Quick booking read from the text (server: QuickBookingParser), handed over from its screen. */
type QuickResult = {
    customer: CustomerChoice | null;
    matched_by: 'phone' | 'name_address' | null;
    /** From a text or the assistant: a known phone is not asked about. */
    unasked?: boolean;
    fields: {
        first_name: string | null;
        last_name: string | null;
        phone: string | null;
        email: string | null;
        address: {
            line1: string;
            city: string | null;
            region: string | null;
            postal_code: string | null;
        } | null;
        unit: string | null;
        buzzer: string | null;
        appliance_type: string | null;
        brand: string | null;
        model: string | null;
        serial_number?: string | null;
        problem: string | null;
        /** Every appliance named, each with its own problem ("Check" when none was named). */
        appliances?: {
            type: string;
            brand: string | null;
            model: string | null;
            serial_number: string | null;
            problem: string | null;
        }[];
        date: string | null;
        arrival_now: boolean;
        arrival_start: string | null;
        arrival_end: string | null;
        notes: string | null;
        /** The tenant living at the job address (the customer is the landlord who pays). */
        tenant_name?: string | null;
        tenant_phone?: string | null;
        tenant_email?: string | null;
        /** The text says a part is needed: saved as Need to order parts. */
        need_parts?: boolean;
        /** Parts named in the text ("+ Add part"). */
        parts?: {
            name: string;
            part_number: string | null;
            supplier: string | null;
        }[];
        /** Who called, who pays, who goes together (server: SpokenPayer). */
        customer_role?: CustomerRole | null;
        bill_to?: SpokenBillTo | null;
        together_ids?: number[];
        /** Fields the AI is not sure about (QuickBookingParser::FIELDS). */
        uncertain_fields: string[];
    };
    /** Photos the booking was read from, attached to the job on save. */
    photos?: { id: string; url: string }[];
};

/** How a field filled by the AI is marked until the person checks the form. */
const AI_FILLED = 'rounded-2xl bg-amber-50 p-2 ring-2 ring-amber-300';

/** A field the AI is not sure about: yellow, with a raised "Check" tab (its text comes from --check-label on the form). */
const AI_UNSURE =
    'relative rounded-2xl bg-yellow-100 p-2 ring-2 ring-yellow-400 after:pointer-events-none after:absolute after:-top-2.5 after:right-3 after:rounded-full after:bg-yellow-400 after:px-2 after:text-[11px] after:leading-5 after:font-semibold after:text-yellow-950 after:shadow-md after:content-(--check-label)';

/** The form key (what hl() marks) for each field name in uncertain_fields. */
const UNSURE_KEYS: Record<string, string> = {
    first_name: 'first_name',
    last_name: 'last_name',
    phone: 'phone',
    email: 'email',
    address: 'address',
    unit: 'address',
    buzzer: 'address',
    appliance_type: 'appliance',
    brand: 'brand_model',
    model: 'brand_model',
    serial_number: 'brand_model',
    problem: 'problem',
    date: 'when',
    arrival: 'when',
    notes: 'notes',
    tenant: 'tenant',
    bill_to: 'bill_to',
};

const WEEKDAY_KEYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

/** Takes the Quick booking result once (in memory); null on a normal visit. */
const takeQuickResult = (): QuickResult | null => {
    if (typeof window === 'undefined') return null;
    if (new URLSearchParams(window.location.search).get('quick') !== '1') {
        return null;
    }

    return takeHandedResult<QuickResult>();
};

type Window = { start: string; end: string };
type Busy = { date: string; start: string; end: string };
/** The chosen time: "Now", one of the company's windows, or a custom time typed below. */
type Slot =
    | { kind: 'now' }
    | ({ kind: 'window' } & Window)
    | { kind: 'custom' }
    // "No time": the job is saved without a visit and shows under No time in Not completed jobs.
    | { kind: 'none' };

const toMinutes = (hhmm: string) =>
    Number(hhmm.slice(0, 2)) * 60 + Number(hhmm.slice(3, 5));
const toHhmm = (minutes: number) => {
    const m = Math.max(0, Math.min(minutes, 23 * 60 + 59));

    return `${String(Math.floor(m / 60)).padStart(2, '0')}:${String(m % 60).padStart(2, '0')}`;
};
const addDays = (ymd: string, days: number) => {
    const date = new Date(`${ymd}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() + days);

    return date.toISOString().slice(0, 10);
};

type PropertyChoice = CustomerChoice['properties'][number];

/** The customer's primary real address (or the first one). */
const initialPrimary = (customer: CustomerChoice | null) => {
    const usable = (customer?.properties ?? []).filter(
        (p) => (p.address?.line1 ?? p.full_address) !== '',
    );

    return usable.find((p) => p.is_primary) ?? usable[0];
};

/** Customers found by phone or name, with [Use]. */
function Matches({
    matches,
    onUse,
}: {
    matches: CustomerChoice[];
    onUse: (choice: CustomerChoice) => void;
}) {
    const t = useTrans();
    const phoneText = usePhone();

    if (matches.length === 0) {
        return null;
    }

    return (
        <ul className="mt-2 space-y-2" data-test="customer-matches">
            {matches.map((match) => (
                <li
                    key={match.id}
                    className="da-card flex items-center gap-3 p-3 text-sm"
                >
                    <span className="min-w-0 flex-1">
                        <span className="block truncate font-semibold">
                            {match.display_name}
                        </span>
                        <span className="block truncate text-muted-foreground">
                            {[
                                match.phone && phoneText(match.phone),
                                match.properties[0]?.full_address,
                                match.jobs_count !== undefined &&
                                    t('jobs.quick.jobs_count', {
                                        count: match.jobs_count,
                                    }),
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        </span>
                    </span>
                    <Button
                        type="button"
                        size="sm"
                        variant="secondary"
                        onClick={() => onUse(match)}
                    >
                        {t('jobs.quick.use')}
                    </Button>
                </li>
            ))}
        </ul>
    );
}

/** A titled step of the form. */
function Step({
    title,
    hint,
    children,
    className,
}: {
    title: string;
    hint?: string;
    children: ReactNode;
    className?: string;
}) {
    return (
        <section className={cn('space-y-2', className)}>
            <div className="flex items-baseline justify-between gap-2">
                <h2 className="text-sm font-semibold">{title}</h2>
                {hint && (
                    <span className="text-xs text-muted-foreground">
                        {hint}
                    </span>
                )}
            </div>
            {children}
        </section>
    );
}

/**
 * Book customer (UX-REDESIGN §7.1, §25) on one page, in the order of a phone call: Phone (a caller already in the
 * book is offered after 3 digits), Name (the magnifier searches by name), Appliance, Problem, When (day chips and
 * the company's arrival windows; "Now" first for today), Technician (free / busy in that window), Address
 * (optional) and More details. Finish booking is pinned at the bottom and always active; ✕ closes and "⋯" opens
 * the full job form with what was typed.
 */
export default function QuickBook({
    booking,
    openInvoice,
    bookingDate,
    bookingStart = null,
    bookingTechnician = null,
    today,
    nowTime = '00:00',
    brands,
    jobTypes,
    applianceTypes,
    leadSources = [],
    arrivalWindows = [],
    bookingTechnicians = [],
    busy = {},
    closedDays = [],
    soloCompany = false,
    ownBooking = false,
    customer: initialCustomer,
}: {
    booking: boolean;
    openInvoice: boolean;
    bookingDate: string | null;
    bookingStart?: string | null;
    bookingTechnician?: number | null;
    today: string;
    nowTime?: string;
    brands: Option[];
    jobTypes: Option[];
    applianceTypes: Option[];
    leadSources?: Option[];
    assignableUsers: Assignable[];
    arrivalWindows?: Window[];
    bookingTechnicians?: { id: number; name: string }[];
    busy?: Record<number, Busy[]>;
    closedDays?: string[];
    /** One person in the company: no technician choice, the job goes to them. */
    soloCompany?: boolean;
    /** A technician with "Can book jobs": always booked to them, customers found by the whole phone only. */
    ownBooking?: boolean;
    customer: CustomerChoice | null;
}) {
    const t = useTrans();
    const phoneText = usePhone();
    const { auth } = usePage().props;
    const country = auth.company?.country ?? 'US';
    // The tenant saved at an address: the tenant block opens by itself when there is one (December 7 task).
    const occupantOf = (property: PropertyChoice | undefined) =>
        tenantOf(property?.occupant, country);
    const locale = auth.company?.locale ?? 'en-US';
    const tracksAppliances = auth.company?.tracks_appliances ?? true;
    const [customer, setCustomer] = useState(initialCustomer);
    // Several appliances, each with its own problem (December 18 task).
    const [appliances, setAppliances] = useState<BookedAppliance[]>([]);
    const [parts, setParts] = useState<BookingPart[]>([]);
    // "Part needed" (December 8 task): Need to order parts, shown before saving; can be taken off.
    const [needParts, setNeedParts] = useState(false);
    const [nameSearch, setNameSearch] = useState(false);
    const [matches, setMatches] = useState<CustomerChoice[]>([]);
    // Where the matches came from: shown under the phone, or under the name fields.
    const [matchBy, setMatchBy] = useState<'phone' | 'name'>('phone');

    // The first window that has not started yet today; after the last one, tomorrow's first.
    const upcomingToday = arrivalWindows.filter((w) => w.start > nowTime);
    const firstDate =
        bookingDate ?? (upcomingToday.length > 0 ? today : addDays(today, 1));
    const firstWindow =
        firstDate === today ? upcomingToday[0] : arrivalWindows[0];
    // A tap on an empty calendar slot brings its time: the window starting then, or a two-hour custom time.
    const slotWindow = bookingStart
        ? arrivalWindows.find((w) => w.start === bookingStart)
        : undefined;
    const [slot, setSlot] = useState<Slot>(
        bookingStart
            ? slotWindow
                ? { kind: 'window', ...slotWindow }
                : { kind: 'custom' }
            : firstWindow
              ? { kind: 'window', ...firstWindow }
              : { kind: 'custom' },
    );

    const form = useForm({
        quick_booking: true,
        open_invoice: openInvoice,
        brand_id: brands[0]?.value ?? '',
        job_type:
            jobTypes.find((o) => o.value === 'repair')?.value ??
            jobTypes[0]?.value ??
            '',
        lead_source: '',
        notes: '',
        new_customer_mode: initialCustomer === null,
        customer_id: initialCustomer?.id ?? (null as number | null),
        property_id:
            (
                initialCustomer?.properties.find((p) => p.is_primary) ??
                initialCustomer?.properties[0]
            )?.id ?? (null as number | null),
        new_customer: {
            first_name: '',
            last_name: '',
            phone: '',
            email: '',
            notes: '',
            property: emptyAddress(country),
        },
        // The tenant of the job address: saved with the address and filled in next time.
        occupant: occupantOf(initialPrimary(initialCustomer)),
        // Who called and who pays, with the billing address (December 23 task).
        customer_role: 'owner' as CustomerRole,
        bill_to: billToFor(initialCustomer, 'owner', country),
        // Address typed for a customer from the book who has none yet.
        new_property: emptyAddress(country),
        description: '',
        add_visit: booking,
        visit: {
            date: firstDate,
            start_time: bookingStart ?? firstWindow?.start ?? '09:00',
            end_time: bookingStart
                ? toHhmm(toMinutes(bookingStart) + 120)
                : (firstWindow?.end ?? '11:00'),
            estimated_duration_minutes: 60,
            // One person on calls (a one-person business): booked to them. Otherwise Unassigned until picked.
            assignee_ids: bookingTechnician
                ? [bookingTechnician]
                : bookingTechnicians.length === 1
                  ? [bookingTechnicians[0].id]
                  : ([] as number[]),
        },
    });
    const { data } = form;
    const errors = form.errors as Record<string, string | undefined>;
    const existing = customer !== null;
    // Addresses of the chosen customer that are real addresses (an empty one is filled in instead).
    const addresses = (customer?.properties ?? []).filter(
        (p) => (p.address?.line1 ?? p.full_address) !== '',
    );
    // "New address" for a customer from the book: typed in place and saved to the customer.
    const [newAddress, setNewAddress] = useState(false);
    const needsAddress = existing && (addresses.length === 0 || newAddress);
    const [calendarOpen, setCalendarOpen] = useState(false);
    const [pasteOpen, setPasteOpen] = useState(false);
    const [pasteText, setPasteText] = useState('');
    const [pasting, setPasting] = useState(false);
    // "Already a customer" (December 29 task): everybody with the whole phone typed.
    const phoneMatch = usePhoneMatches<CustomerChoice>(
        data.new_customer.phone,
        { booking: true, off: existing },
    );
    // Saved without a choice: the same question in a window; the answer saves at once.
    const [asking, setAsking] = useState<{
        mode: 'finish' | 'draft';
        matches: PhoneMatch<CustomerChoice>[];
    } | null>(null);
    // Opened from a text or the assistant: nobody is asked, the server marks "Possible duplicate".
    const [unasked, setUnasked] = useState(false);
    // The typed address is not one of the chosen customer's: it is added to them as another one.
    const [addingTyped, setAddingTyped] = useState(false);
    // One key for this opening of the form: sent twice, it still saves one job.
    const [bookingToken] = useState(uuid);
    const isToday = data.visit.date === today;
    const technicianId = data.visit.assignee_ids[0] ?? null;
    const chosenKey = data.visit.assignee_ids.join(',');

    // "Now" (§25): from this minute until the technician's next job today, or one hour.
    const nowRange = (userId: number | null): Window => {
        const start = Math.floor(toMinutes(nowTime) / 5) * 5;
        const next = (userId === null ? [] : (busy[userId] ?? []))
            .filter((b) => b.date === today && toMinutes(b.start) > start)
            .map((b) => toMinutes(b.start))
            .sort((a, b) => a - b)[0];
        const end =
            next !== undefined && next - start >= 10 ? next : start + 60;

        return { start: toHhmm(start), end: toHhmm(end) };
    };
    const times: Window =
        slot.kind === 'now'
            ? nowRange(technicianId)
            : slot.kind === 'window'
              ? { start: slot.start, end: slot.end }
              : { start: data.visit.start_time, end: data.visit.end_time };

    // Live search: the phone from 3 digits, the name (magnifier) from 2 letters.
    // A search still running when Book is pressed is cancelled: a request after the booking would use up the
    // "Booked …" message before the next screen shows it.
    const lookupAbort = useRef<AbortController | null>(null);
    // Sent as typed: the server finds a number in any format.
    const typedPhone = data.new_customer.phone;
    const phoneDigits = typedPhone.replace(/\D/g, '');
    const nameTerm =
        `${data.new_customer.first_name} ${data.new_customer.last_name}`.trim();
    useEffect(() => {
        setMatches([]);
        // A technician finds a customer by the whole phone only.
        if (existing || ownBooking) return;
        // The name finds customers as it is typed (December 5 task), unless a phone is being typed: then the phone.
        const byName =
            nameTerm.length >= 2 && (nameSearch || phoneDigits.length < 3);
        if (!byName && phoneDigits.length < 3) return;
        const controller = new AbortController();
        lookupAbort.current = controller;
        const timer = setTimeout(() => {
            if (controller.signal.aborted) return;
            fetch(
                lookup({
                    query: byName
                        ? { search: nameTerm }
                        : { search: typedPhone, by: 'phone' },
                }).url,
                {
                    headers: { Accept: 'application/json' },
                    signal: controller.signal,
                },
            )
                .then((response) => (response.ok ? response.json() : null))
                .then((found: { customers: CustomerChoice[] } | null) => {
                    setMatchBy(byName ? 'name' : 'phone');
                    setMatches(found?.customers ?? []);
                    trackSearch(
                        byName ? 'booking_name' : 'booking_phone',
                        (found?.customers ?? []).length > 0,
                    );
                })
                .catch(() => undefined);
        }, 300);

        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [typedPhone, phoneDigits, nameTerm, nameSearch, existing, ownBooking]);

    // The chosen customer in the form; what was typed (name, appliance, problem, day, address) stays. A typed address
    // they do not have yet is offered as another one.
    const chosenFields = (choice: CustomerChoice, at?: number) => {
        const typed = data.new_customer.property;
        const line = (value?: string | null) =>
            (value ?? '').trim().toLowerCase();
        const usable = choice.properties.filter(
            (p) => (p.address?.line1 ?? p.full_address) !== '',
        );
        const isTyped = line(typed.line1) !== '';
        const same = usable.filter(
            (p) => line(p.address?.line1) === line(typed.line1),
        );
        const property =
            at !== undefined
                ? choice.properties.find((p) => p.id === at)
                : isTyped
                  ? (same.find(
                        (p) =>
                            typed.unit === '' ||
                            line(p.address?.unit) === line(typed.unit),
                    ) ??
                    // The same street saved without a unit is that address.
                    same.find((p) => line(p.address?.unit) === ''))
                  : (usable.find((p) => p.is_primary) ?? usable[0]);
        const adding = at === undefined && isTyped && !property;

        return {
            adding,
            fields: {
                new_customer_mode: false,
                customer_id: choice.id,
                property_id: property?.id ?? null,
                ...(adding ? { new_property: typed } : {}),
                occupant: data.occupant.enabled
                    ? data.occupant
                    : occupantOf(property),
                bill_to: billToFor(choice, data.customer_role, country),
            },
        };
    };
    const useCustomer = (choice: CustomerChoice, at?: number) => {
        const { adding, fields } = chosenFields(choice, at);
        setCustomer(choice);
        setMatches([]);
        setNameSearch(false);
        form.clearErrors();
        setNewAddress(adding);
        setAddingTyped(adding);
        form.setData((d) => ({ ...d, ...fields }));
    };
    const pickProperty = (id: number) => {
        setNewAddress(false);
        setAddingTyped(false);
        form.setData((d) => ({
            ...d,
            property_id: id,
            occupant: occupantOf(customer?.properties.find((p) => p.id === id)),
        }));
    };
    const changeCustomer = () => {
        setCustomer(null);
        setAddingTyped(false);
        setNewAddress(false);
        form.setData((d) => ({
            ...d,
            new_customer_mode: true,
            customer_id: null,
            property_id: null,
            occupant: occupantOf(undefined),
            bill_to: billToFor(null, d.customer_role, country),
        }));
    };
    const setOccupant = (changes: Partial<typeof data.occupant>) =>
        form.setData('occupant', { ...data.occupant, ...changes });
    // Another role: the name, phone, email and everything typed stay; only the default payer follows.
    const setRole = (role: CustomerRole) =>
        form.setData((d) => ({
            ...d,
            customer_role: role,
            bill_to: customer?.bill_to
                ? d.bill_to
                : billToForRole(d.bill_to, role, country, customer?.billing),
        }));
    // What the AI read about the caller and the payer, over the customer's own defaults.
    const spoken = (
        f: {
            customer_role?: CustomerRole | null;
            bill_to?: SpokenBillTo | null;
            together_ids?: number[];
        },
        choice: CustomerChoice | null,
    ) => {
        const role = f.customer_role ?? 'owner';

        return {
            customer_role: role,
            bill_to: f.bill_to
                ? spokenBillTo(f.bill_to, country, choice?.billing)
                : billToFor(choice, role, country),
        };
    };

    // "Paste from message": the server reads the text (the company's AI, or a basic reading) and the form is
    // filled for the person to check. A phone already in the book brings that customer.
    const applyParsed = (parsed: Parsed) => {
        const f = parsed.fields;
        const address = (a: ParsedAddress | null) =>
            a
                ? {
                      ...emptyAddress(country),
                      line1: a.line1,
                      unit: a.unit ?? '',
                      city: a.city ?? '',
                      region: a.region ?? '',
                      postal_code: a.postal_code ?? '',
                  }
                : null;
        const jobAddress = address(f.job_address);
        const payer = spoken(f, parsed.customer);
        const together = f.together_ids ?? [];
        const occupant =
            f.occupant_name || f.occupant_phone || f.occupant_email
                ? {
                      enabled: true,
                      name: f.occupant_name ?? '',
                      phone: phoneText(f.occupant_phone),
                      email: f.occupant_email ?? '',
                      access_notes: f.access_notes ?? '',
                  }
                : null;
        if (f.appliance_type) {
            setAppliances([
                newBookedAppliance(f.appliance_type, {
                    manufacturer: f.appliance_brand ?? '',
                    problem: f.problem ?? '',
                }),
            ]);
        }

        if (parsed.customer) {
            const choice = parsed.customer;
            setCustomer(choice);
            setMatches([]);
            const known = choice.properties.find(
                (p) =>
                    jobAddress !== null &&
                    p.address?.line1.trim().toLowerCase() ===
                        jobAddress.line1.trim().toLowerCase(),
            );
            const usable = choice.properties.filter(
                (p) => (p.address?.line1 ?? p.full_address) !== '',
            );
            const property =
                known ??
                (jobAddress
                    ? undefined
                    : (usable.find((p) => p.is_primary) ?? usable[0]));
            setNewAddress(!property && jobAddress !== null);
            form.setData((d) => ({
                ...d,
                new_customer_mode: false,
                customer_id: choice.id,
                property_id: property?.id ?? null,
                new_property:
                    !property && jobAddress ? jobAddress : d.new_property,
                description: f.problem ?? d.description,
                occupant: occupant ?? occupantOf(property),
                ...payer,
                visit:
                    together.length > 0
                        ? { ...d.visit, assignee_ids: together }
                        : d.visit,
            }));

            return;
        }

        form.setData((d) => ({
            ...d,
            new_customer: {
                ...d.new_customer,
                first_name:
                    f.first_name ?? f.company_name ?? d.new_customer.first_name,
                last_name: f.last_name ?? d.new_customer.last_name,
                phone: f.phone ? phoneText(f.phone) : d.new_customer.phone,
                email: f.email ?? d.new_customer.email,
                property: jobAddress ?? d.new_customer.property,
            },
            description: f.problem ?? d.description,
            occupant: occupant ?? d.occupant,
            ...payer,
            visit:
                together.length > 0
                    ? { ...d.visit, assignee_ids: together }
                    : d.visit,
        }));
    };
    const readMessage = () => {
        if (pasteText.trim() === '' || pasting) return;
        setPasting(true);
        fetch(parseMessage().url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: JSON.stringify({ text: pasteText }),
        })
            .then((response) =>
                response.ok ? response.json() : Promise.reject(),
            )
            .then((parsed: Parsed) => {
                applyParsed(parsed);
                markUnsure(parsed.fields, parsed.customer !== null);
                setPasteOpen(false);
                setPasteText('');
                toast.success(
                    parsed.customer
                        ? t('jobs.quick.paste_known', {
                              name: parsed.customer.display_name,
                          })
                        : t(
                              parsed.source === 'ai'
                                  ? 'jobs.quick.paste_filled'
                                  : 'jobs.quick.paste_basic',
                          ),
                );
            })
            .catch(() => toast.error(t('jobs.quick.paste_failed')))
            .finally(() => setPasting(false));
    };

    // Quick booking: the AI's reading of the text fills the form once; the filled fields are marked, a customer found
    // in the book is used (never a duplicate), the address is checked with the address suggestions, and without a
    // day or window the free windows of the next days are offered. Nothing is saved until Save.
    const [aiFilled, setAiFilled] = useState<Set<string>>(new Set());
    const [aiUnsure, setAiUnsure] = useState<Set<string>>(new Set());
    const [quickInfo, setQuickInfo] = useState<{
        matchedBy: QuickResult['matched_by'];
        customerName: string | null;
        address: 'checking' | 'verified' | 'unverified' | null;
        needsTime: boolean;
    } | null>(null);
    // Photos the booking was read from (Quick booking / assistant): shown above the form, each removable with ✕, and
    // attached to the new job when it is saved.
    const [bookingPhotos, setBookingPhotos] = useState<
        { id: string; url: string }[]
    >([]);
    const hl = (key: string) =>
        aiUnsure.has(key)
            ? AI_UNSURE
            : aiFilled.has(key)
              ? AI_FILLED
              : undefined;
    // The fields the reading is not sure about (a phone that cannot be read is one) are marked "Check".
    const markUnsure = (
        f: { uncertain_fields?: string[]; appliance_type?: string | null },
        foundCustomer: boolean,
    ) => {
        const unsure = new Set<string>();
        for (const name of f.uncertain_fields ?? []) {
            let key = UNSURE_KEYS[name];
            if (!key) continue;
            if (key === 'brand_model' && !f.appliance_type) key = 'problem';
            if (
                foundCustomer &&
                ['first_name', 'last_name', 'phone', 'email'].includes(key)
            ) {
                key = 'customer';
            }
            unsure.add(key);
        }
        setAiUnsure(unsure);
    };
    const mapsKey = auth.company?.google_maps_key ?? null;

    const applyQuick = (result: QuickResult) => {
        const f = result.fields;
        const filled = new Set<string>();
        const mark = (key: string, value: unknown) => {
            if (value !== null && value !== undefined && value !== '') {
                filled.add(key);
            }
        };
        const jobAddress = f.address
            ? {
                  ...emptyAddress(country),
                  line1: f.address.line1,
                  unit: f.unit ?? '',
                  gate_code: f.buzzer ?? '',
                  city: f.address.city ?? '',
                  region: f.address.region ?? '',
                  postal_code: f.address.postal_code ?? '',
              }
            : null;
        setBookingPhotos(result.photos ?? []);
        setUnasked(result.unasked === true);
        // Every appliance named gets its own card with its own problem; the problem field is for a booking without one.
        const named =
            (f.appliances ?? []).length > 0
                ? (f.appliances ?? [])
                : f.appliance_type
                  ? [
                        {
                            type: f.appliance_type,
                            brand: f.brand,
                            model: f.model,
                            serial_number: f.serial_number ?? null,
                            problem: f.problem,
                        },
                    ]
                  : [];
        const extra = !f.appliance_type
            ? [
                  f.brand,
                  f.model && `model ${f.model}`,
                  f.serial_number && `serial ${f.serial_number}`,
              ]
                  .filter(Boolean)
                  .join(', ')
            : '';
        const description =
            named.length > 0
                ? ''
                : [f.problem, extra].filter(Boolean).join('. ');
        // Unit and buzzer go into their own address fields (December 3 task); a buzzer without an address stays in
        // the notes.
        const notes = [!f.address && f.buzzer && `Buzzer: ${f.buzzer}`, f.notes]
            .filter(Boolean)
            .join('\n');
        mark('problem', description);
        mark('notes', notes);
        // The tenant named in the text ("my tenant Anna …"): the customer is the landlord who pays.
        const tenant =
            f.tenant_name || f.tenant_phone || f.tenant_email
                ? {
                      enabled: true,
                      name: f.tenant_name ?? '',
                      phone: phoneText(f.tenant_phone),
                      email: f.tenant_email ?? '',
                      access_notes: '',
                  }
                : null;
        if (tenant) filled.add('tenant');
        if (f.bill_to) filled.add('bill_to');
        if (f.customer_role) filled.add('role');
        // "We go together with Alex": everybody named is ticked.
        const together = f.together_ids ?? [];
        if (together.length > 0) {
            filled.add('technician');
            form.setData((d) => ({
                ...d,
                visit: { ...d.visit, assignee_ids: together },
            }));
        }
        if (f.parts && f.parts.length > 0) {
            setParts(
                f.parts.map((p) => ({
                    name: p.name,
                    part_number: p.part_number ?? '',
                    supplier: p.supplier ?? '',
                })),
            );
            filled.add('parts');
        }
        if (f.need_parts || (f.parts && f.parts.length > 0)) {
            setNeedParts(true);
            filled.add('parts');
        }
        if (named.length > 0) {
            setAppliances(
                named.map((a) =>
                    newBookedAppliance(a.type, {
                        manufacturer: a.brand ?? '',
                        model_number: a.model ?? '',
                        serial_number: a.serial_number ?? '',
                        problem: a.problem ?? '',
                    }),
                ),
            );
            filled.add('appliance');
        }

        let verifyTarget: 'new_customer' | 'new_property' | null = null;
        if (result.customer) {
            const choice = result.customer;
            setCustomer(choice);
            setMatches([]);
            filled.add('customer');
            const usable = choice.properties.filter(
                (p) => (p.address?.line1 ?? p.full_address) !== '',
            );
            const known = usable.find(
                (p) =>
                    jobAddress !== null &&
                    p.address?.line1.trim().toLowerCase() ===
                        jobAddress.line1.trim().toLowerCase(),
            );
            const property =
                known ??
                (jobAddress
                    ? undefined
                    : (usable.find((p) => p.is_primary) ?? usable[0]));
            setNewAddress(!property && jobAddress !== null);
            if (!property && jobAddress) {
                verifyTarget = 'new_property';
                filled.add('address');
            }
            form.setData((d) => ({
                ...d,
                new_customer_mode: false,
                customer_id: choice.id,
                property_id: property?.id ?? null,
                new_property:
                    !property && jobAddress ? jobAddress : d.new_property,
                description: description || d.description,
                notes: notes || d.notes,
                occupant: tenant ?? occupantOf(property),
                ...spoken(f, choice),
            }));
        } else {
            mark('phone', f.phone);
            mark('first_name', f.first_name);
            mark('last_name', f.last_name);
            mark('email', f.email);
            if (jobAddress) {
                verifyTarget = 'new_customer';
                filled.add('address');
            }
            form.setData((d) => ({
                ...d,
                new_customer: {
                    ...d.new_customer,
                    first_name: f.first_name ?? '',
                    last_name: f.last_name ?? '',
                    phone: phoneText(f.phone),
                    email: f.email ?? '',
                    property: jobAddress ?? d.new_customer.property,
                },
                description: description || d.description,
                notes: notes || d.notes,
                occupant: tenant ?? d.occupant,
                ...spoken(f, null),
            }));
        }

        // The day and arrival window the customer asked for.
        const date =
            f.date && f.date >= today
                ? f.date
                : f.arrival_now || f.arrival_start
                  ? today
                  : null;
        if (date) {
            filled.add('when');
            const window = f.arrival_start
                ? arrivalWindows.find(
                      (w) =>
                          w.start === f.arrival_start &&
                          w.end === f.arrival_end,
                  )
                : undefined;
            if (f.arrival_now && date === today) {
                setSlot({ kind: 'now' });
                form.setData((d) => ({ ...d, visit: { ...d.visit, date } }));
            } else if (window) {
                setSlot({ kind: 'window', ...window });
                form.setData((d) => ({ ...d, visit: { ...d.visit, date } }));
            } else if (f.arrival_start) {
                // A time that is none of the windows is kept exactly; without an end, two hours (December 7 task).
                const start = f.arrival_start;
                setSlot({ kind: 'custom' });
                form.setData((d) => ({
                    ...d,
                    visit: {
                        ...d.visit,
                        date,
                        start_time: start,
                        end_time:
                            f.arrival_end && f.arrival_end > start
                                ? f.arrival_end
                                : windowEnd(start),
                    },
                }));
            } else {
                // No time named: "No time" on that day, never a window picked for the customer.
                setSlot({ kind: 'none' });
                form.setData((d) => ({ ...d, visit: { ...d.visit, date } }));
            }
        } else {
            // Neither a day nor a time: "No time" until the person picks one (free windows are offered).
            setSlot({ kind: 'none' });
        }

        setAiFilled(filled);
        // Without an appliance type, brand and model go into the problem; a found customer stands for name and phone.
        markUnsure(f, result.customer !== null);
        setQuickInfo({
            matchedBy: result.matched_by,
            customerName: result.customer?.display_name ?? null,
            address: verifyTarget && mapsKey ? 'checking' : null,
            needsTime: !date,
        });

        // The address is checked with the same suggestions the address field uses (Google Places).
        if (verifyTarget && jobAddress && mapsKey) {
            const text = [
                jobAddress.line1,
                jobAddress.city,
                [jobAddress.region, jobAddress.postal_code]
                    .filter(Boolean)
                    .join(' '),
            ]
                .filter(Boolean)
                .join(', ');
            void verifyAddress(
                mapsKey,
                text,
                country,
                auth.company?.service_area,
            ).then((found) => {
                setQuickInfo((info) =>
                    info
                        ? {
                              ...info,
                              address: found ? 'verified' : 'unverified',
                          }
                        : info,
                );
                if (!found) return;
                const checked = {
                    ...found,
                    unit: jobAddress.unit || found.unit || '',
                };
                form.setData((d) =>
                    verifyTarget === 'new_customer'
                        ? {
                              ...d,
                              new_customer: {
                                  ...d.new_customer,
                                  property: {
                                      ...d.new_customer.property,
                                      ...checked,
                                  },
                              },
                          }
                        : {
                              ...d,
                              new_property: { ...d.new_property, ...checked },
                          },
                );
            });
        }
    };
    useEffect(() => {
        const result = takeQuickResult();
        if (result) applyQuick(result);
        // Once, on opening from Quick booking.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);
    // Closing the form (✕, back, saved, saved as a draft) keeps nothing; only "Back to the text" keeps the text.
    const toText = useRef(false);
    useEffect(
        () => () => {
            if (!toText.current) clearBooking();
        },
        [],
    );

    // Windows by area (owner's task of November 19): days with a job near the chosen address come first.
    const [nearby, setNearby] = useState<
        Record<string, { label: string; km: number }>
    >({});
    const typedAddress = data.customer_id
        ? data.new_property
        : data.new_customer.property;
    const siteAddress = data.property_id
        ? customer?.properties.find((p) => p.id === data.property_id)
              ?.full_address
        : [typedAddress.line1, typedAddress.unit, typedAddress.city]
              .filter(Boolean)
              .join(', ');
    const nearbyQuery = data.property_id
        ? `property_id=${data.property_id}`
        : typedAddress.latitude && typedAddress.longitude
          ? `lat=${typedAddress.latitude}&lng=${typedAddress.longitude}`
          : typedAddress.line1.trim().length > 4
            ? `address=${encodeURIComponent(
                  [typedAddress.line1, typedAddress.city]
                      .filter(Boolean)
                      .join(', '),
              )}`
            : '';
    useEffect(() => {
        if (!nearbyQuery) {
            setNearby({});
            return;
        }
        const timer = setTimeout(() => {
            fetch(`${nearbyRoute().url}?${nearbyQuery}`, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            })
                .then((r) => (r.ok ? r.json() : { days: {} }))
                .then(
                    (r: {
                        days:
                            | Record<string, { label: string; km: number }>
                            | [];
                    }) => setNearby(Array.isArray(r.days) ? {} : r.days),
                )
                .catch(() => setNearby({}));
        }, 500);
        return () => clearTimeout(timer);
    }, [nearbyQuery]);

    // Free windows of the next days (company windows not taken by every technician; "Now" first for today),
    // offered when the text named no day or window.
    const freeWindows = useMemo(() => {
        const options: { date: string; slot: Slot; label: string }[] = [];
        // For the chosen technician; Unassigned: free for anyone.
        const chosen = chosenKey ? chosenKey.split(',').map(Number) : [];
        const people =
            chosen.length > 0 ? chosen : bookingTechnicians.map((p) => p.id);
        // People going together must all be free.
        const some = (test: (id: number) => boolean) =>
            chosen.length > 0 ? people.every(test) : people.some(test);
        const free = (date: string, w: Window) =>
            people.length === 0 ||
            some(
                (id) =>
                    !(busy[id] ?? []).some(
                        (b) =>
                            b.date === date &&
                            b.start < w.end &&
                            b.end > w.start,
                    ),
            );
        for (let i = 0; i < 7; i++) {
            const date = addDays(today, i);
            const weekday =
                WEEKDAY_KEYS[new Date(`${date}T00:00:00Z`).getUTCDay()];
            if (closedDays.includes(weekday)) continue;
            if (i === 0) {
                options.push({ date, slot: { kind: 'now' }, label: '' });
            }
            for (const w of arrivalWindows) {
                if (i === 0 && w.start <= nowTime) continue;
                if (free(date, w)) {
                    options.push({
                        date,
                        slot: { kind: 'window', ...w },
                        label: '',
                    });
                }
            }
        }

        // Nearby days first (nearest first), the rest in their order.
        const ranked = options
            .map((option, i) => ({ option, i, km: nearby[option.date]?.km }))
            .sort((a, b) =>
                a.km === undefined && b.km === undefined
                    ? a.i - b.i
                    : a.km === undefined
                      ? 1
                      : b.km === undefined
                        ? -1
                        : a.km - b.km || a.i - b.i,
            )
            .map(({ option }) => ({
                ...option,
                label: nearby[option.date]?.label ?? '',
            }));

        return ranked.slice(0, 6);
    }, [
        nearby,
        arrivalWindows,
        bookingTechnicians,
        busy,
        closedDays,
        nowTime,
        chosenKey,
        today,
    ]);

    const phoneError = errors['new_customer.phone'];
    const sending = useRef(false);
    const [saveMode, setSaveMode] = useState<'finish' | 'draft'>('finish');
    const submit = (event: FormEvent) => {
        event.preventDefault();
        submitAs('finish');
    };
    const submitAs = (
        mode: 'finish' | 'draft',
        // The answer given in the window: saved with it at once.
        answer?: { choice: CustomerChoice; at?: number } | 'different',
    ) => {
        // A double tap fires twice before `processing` re-renders: the ref stops the second job.
        // Every field is optional (owner's update, November 16): Finish booking is always active.
        if (form.processing || sending.current) return;
        if (
            !existing &&
            !unasked &&
            answer === undefined &&
            phoneMatch.matches.length > 0
        ) {
            setAsking({ mode, matches: phoneMatch.matches });
            return;
        }
        sending.current = true;
        phoneMatch.abort();
        const picked =
            answer !== undefined && answer !== 'different'
                ? chosenFields(answer.choice, answer.at)
                : null;
        const chosen =
            answer !== undefined && answer !== 'different'
                ? answer.choice
                : customer;
        const site = picked ? picked.fields.property_id : data.property_id;
        const addAddress = picked
            ? picked.adding || (chosen?.properties.length ?? 0) === 0
            : needsAddress;
        lookupAbort.current?.abort();
        // An appliance of that type already at the address is linked instead of added twice (one per type).
        const atAddress =
            chosen?.properties.find((p) => p.id === site)?.appliances ?? [];
        const linked = new Set<number>();
        const booked = appliancesPayload(appliances).map((a) => {
            const known = atAddress.find(
                (k) => k.type === a.type && !linked.has(k.id),
            );
            if (!known || addAddress) return a;
            linked.add(known.id);

            return { ...a, appliance_id: known.id };
        });
        setSaveMode(mode);
        form.transform((typed) => {
            const { new_property, ...d } = { ...typed, ...picked?.fields };

            return {
                ...d,
                draft: booking && mode === 'draft',
                booking_token: bookingToken,
                customer_phone: d.new_customer.phone,
                different_person:
                    answer === 'different' || phoneMatch.isDifferent,
                unasked,
                ...(addAddress ? { new_property, property_id: null } : {}),
                // "No time" keeps the day: the job shows under No time on that day (owner's task of November 25).
                add_visit: booking,
                visit:
                    slot.kind === 'none'
                        ? { ...d.visit, start_time: null, end_time: null }
                        : {
                              ...d.visit,
                              start_time: times.start,
                              end_time: times.end,
                          },
                booking_photos: bookingPhotos.map((photo) => photo.id),
                parts: parts.filter((p) => p.name.trim() !== ''),
                need_parts: needParts,
                appliances: booked,
            };
        });
        form.post(store().url, {
            onError: (failed) => {
                // Saved before the card was there: the server asks the same question.
                if (MATCH_ERROR in failed) {
                    form.clearErrors();
                    void phoneMatch
                        .reload()
                        .then((matches) => setAsking({ mode, matches }));
                }
            },
            onSuccess: () => setAsking(null),
            onFinish: () => {
                sending.current = false;
            },
        });
    };

    // ✕ closes without asking; nothing typed is kept (a new booking always opens empty).
    const cancel = () => {
        clearBooking();
        if (window.history.length > 1) {
            window.history.back();
        } else {
            router.visit(index().url);
        }
    };
    const openFullForm = () => {
        handJobDraft({
            customer_id: data.customer_id,
            phone: data.new_customer.phone,
            name: nameTerm,
            description: data.description,
            notes: data.notes,
            appliance_type: appliances[0]?.type ?? '',
            appliances,
        });
        router.visit(
            create({
                query: data.customer_id
                    ? { customer_id: data.customer_id, draft: 1 }
                    : { draft: 1 },
            }).url,
        );
    };

    const setVisit = (changes: Partial<typeof data.visit>) =>
        form.setData('visit', { ...data.visit, ...changes });
    const setNewCustomer = (changes: Partial<typeof data.new_customer>) =>
        form.setData('new_customer', { ...data.new_customer, ...changes });
    const setProperty = (changes: Partial<typeof data.new_customer.property>) =>
        setNewCustomer({
            property: { ...data.new_customer.property, ...changes },
        });
    const setNewProperty = (changes: Partial<typeof data.new_property>) =>
        form.setData('new_property', { ...data.new_property, ...changes });

    const pickDay = (ymd: string) => {
        setVisit({ date: ymd });
        // A window that already started today, or "Now" on another day, moves to the first open window.
        if (
            (slot.kind === 'now' && ymd !== today) ||
            (slot.kind === 'window' && ymd === today && slot.start <= nowTime)
        ) {
            const first = ymd === today ? upcomingToday[0] : arrivalWindows[0];
            setSlot(first ? { kind: 'window', ...first } : { kind: 'custom' });
        }
    };
    const pickWindow = (start: string) => {
        if (start === 'now' || start === 'none') {
            setSlot({ kind: start });
            return;
        }
        const window = arrivalWindows.find((w) => w.start === start);
        if (window) setSlot({ kind: 'window', ...window });
    };
    const hours = useMemo(
        () =>
            new Intl.DateTimeFormat(locale, {
                hour: 'numeric',
                minute: '2-digit',
                timeZone: 'UTC',
            }),
        [locale],
    );
    const range = (w: Window) =>
        hours.formatRange(
            new Date(`1970-01-01T${w.start}:00Z`),
            new Date(`1970-01-01T${w.end}:00Z`),
        );
    // The technician's visit that clashes with the chosen day and time, if any.
    const clashFor = (userId: number) => {
        const slotTimes = slot.kind === 'now' ? nowRange(userId) : times;

        return (busy[userId] ?? []).find(
            (b) =>
                b.date === data.visit.date &&
                b.start < slotTimes.end &&
                b.end > slotTimes.start,
        );
    };
    // Who goes: "Me" first, the team by name, Unassigned last; a dot says free or busy in the chosen window.
    // A company of one person has no choice: the job goes to them.
    const meId = auth.user?.id ?? null;
    const showTechnicians =
        !soloCompany &&
        !ownBooking &&
        bookingTechnicians.length > 0 &&
        !auth.company?.works_alone;
    const technicianCards: TechnicianCard[] = [
        ...[...bookingTechnicians]
            .sort((a, b) => (a.id === meId ? -1 : b.id === meId ? 1 : 0))
            .map((user) => {
                const clash =
                    slot.kind === 'none' ? undefined : clashFor(user.id);

                return {
                    id: user.id as number | null,
                    name: user.name,
                    me: user.id === meId,
                    free: slot.kind === 'none' ? undefined : !clash,
                    hint:
                        slot.kind === 'none'
                            ? undefined
                            : clash
                              ? t('jobs.quick.busy', { time: range(clash) })
                              : t('jobs.quick.free'),
                };
            }),
        { id: null, name: t('calendar.unassigned') },
    ];
    const pickedOutsideChips =
        data.visit.date > addDays(today, 6) || data.visit.date < today;
    const pickedLabel = new Intl.DateTimeFormat(locale, {
        weekday: 'short',
        month: 'short',
        day: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(`${data.visit.date}T00:00:00Z`));
    const title = t(booking ? 'nav.book_customer' : 'invoices.add');
    const assigneeError = Object.entries(errors).find(([key]) =>
        key.startsWith('visit.assignee_ids'),
    )?.[1];

    return (
        <>
            <Head title={title} />
            <ScreenHeader
                title={title}
                leading={
                    <IconButton
                        label={t('common.cancel')}
                        variant="header"
                        onClick={cancel}
                        data-test="booking-cancel"
                    >
                        <X />
                    </IconButton>
                }
                actions={
                    ownBooking ? undefined : (
                        <ActionSheet
                            title={title}
                            items={[
                                {
                                    key: 'full-form',
                                    label: t('jobs.quick.full_form'),
                                    icon: <ExternalLink />,
                                    onSelect: openFullForm,
                                },
                            ]}
                        />
                    )
                }
            />

            <form
                onSubmit={submit}
                className="mx-auto w-full max-w-2xl space-y-5 p-4 sm:p-6"
                style={
                    {
                        '--check-label': JSON.stringify(
                            t('jobs.quick_booking.check'),
                        ),
                    } as CSSProperties
                }
                data-test="booking-form"
            >
                {brands.length === 0 && (
                    <div className="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950">
                        <p>
                            {t(
                                auth.can.manageCompany
                                    ? 'dashboard.brand_needed_hint'
                                    : 'dashboard.brand_needed_admin',
                            )}
                        </p>
                        {auth.can.manageCompany && (
                            <Button asChild variant="outline" className="mt-3">
                                <Link href={brandsPage()}>
                                    {t('dashboard.brand_needed')}
                                </Link>
                            </Button>
                        )}
                    </div>
                )}

                {bookingPhotos.length > 0 && (
                    <section className="space-y-1.5" data-test="booking-photos">
                        <p className="text-sm text-muted-foreground">
                            {t('jobs.quick_booking.photos_title')}
                        </p>
                        <div className="flex gap-2 overflow-x-auto pt-1.5">
                            {bookingPhotos.map((photo, index) => (
                                <div
                                    key={photo.id}
                                    className="relative size-16 shrink-0"
                                >
                                    <img
                                        src={photo.url}
                                        alt={t('jobs.quick_booking.photo', {
                                            number: index + 1,
                                        })}
                                        className="size-16 rounded-xl border object-cover shadow-sm"
                                    />
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setBookingPhotos((list) =>
                                                list.filter(
                                                    (p) => p.id !== photo.id,
                                                ),
                                            )
                                        }
                                        className="absolute -top-1.5 -right-1.5 inline-flex size-7 items-center justify-center rounded-full bg-slate-900 text-white shadow"
                                        aria-label={t(
                                            'jobs.quick_booking.remove_photo',
                                        )}
                                        data-test="booking-photo-remove"
                                    >
                                        <X className="size-4" />
                                    </button>
                                </div>
                            ))}
                        </div>
                    </section>
                )}

                {quickInfo && (
                    <section
                        className="da-card space-y-1.5 border-amber-300 p-4 text-sm"
                        data-test="quick-booking-filled"
                    >
                        <p className="flex items-center gap-2 font-semibold">
                            <Sparkles className="size-4 text-amber-500" />
                            {t('jobs.quick_booking.filled')}
                        </p>
                        {quickInfo.customerName && (
                            <p data-test="quick-booking-existing">
                                {t(
                                    quickInfo.matchedBy === 'phone'
                                        ? 'jobs.quick_booking.existing_by_phone'
                                        : 'jobs.quick_booking.existing_by_name',
                                    { name: quickInfo.customerName },
                                )}
                            </p>
                        )}
                        {quickInfo.address === 'verified' && (
                            <p data-test="quick-booking-address-verified">
                                {t('jobs.quick_booking.address_verified')}
                            </p>
                        )}
                        {quickInfo.address === 'unverified' && (
                            <p
                                className="text-amber-700"
                                data-test="quick-booking-address-unverified"
                            >
                                {t('jobs.quick_booking.address_unverified')}
                            </p>
                        )}
                        <Link
                            href={quickBooking()}
                            className="inline-flex min-h-11 items-center font-medium text-link"
                            onClick={() => {
                                toText.current = true;
                            }}
                        >
                            {t('jobs.quick_booking.back_to_text')}
                        </Link>
                    </section>
                )}

                <Button
                    type="button"
                    variant="outline"
                    className="w-full"
                    onClick={() => setPasteOpen(true)}
                    data-test="booking-paste"
                >
                    <ClipboardPaste /> {t('jobs.quick.paste')}
                </Button>

                {existing ? (
                    /* The customer is chosen: one row with Change; their notes stay visible. */
                    <section className="space-y-2" data-test="booking-customer">
                        <div
                            className={cn(
                                'da-card flex items-center gap-3 p-3',
                                hl('customer'),
                            )}
                        >
                            <span className="min-w-0 flex-1">
                                <span className="block truncate font-semibold">
                                    {customer.display_name}
                                </span>
                                <span className="block truncate text-sm text-muted-foreground">
                                    {[
                                        phoneText(customer.phone),
                                        customer.properties.find(
                                            (p) => p.id === data.property_id,
                                        )?.full_address,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </span>
                            </span>
                            <Button
                                type="button"
                                variant="tertiary"
                                size="sm"
                                onClick={changeCustomer}
                            >
                                {t('jobs.quick.change')}
                            </Button>
                        </div>
                        <RoleSwitch
                            value={data.customer_role}
                            onChange={setRole}
                            className={hl('role')}
                        />
                        <CustomerNotes notes={customer.notes} />
                        {addresses.length > 0 && (
                            <Step title={t('jobs.payer.job_site')}>
                                <div
                                    role="radiogroup"
                                    aria-label={t('jobs.payer.job_site')}
                                    className="space-y-2"
                                    data-test="booking-properties"
                                >
                                    {addresses.map((property) => (
                                        <button
                                            key={property.id}
                                            type="button"
                                            role="radio"
                                            aria-checked={
                                                !newAddress &&
                                                data.property_id === property.id
                                            }
                                            onClick={() =>
                                                pickProperty(property.id)
                                            }
                                            className="da-chip da-press flex min-h-12 w-full flex-col items-start justify-center rounded-2xl px-4 py-2 text-left text-sm"
                                        >
                                            <span className="font-semibold">
                                                {property.full_address}
                                            </span>
                                            {property.occupant?.name && (
                                                <span className="text-xs opacity-80">
                                                    {t(
                                                        'properties.site_contact',
                                                    )}
                                                    : {property.occupant.name}
                                                </span>
                                            )}
                                        </button>
                                    ))}
                                    <button
                                        type="button"
                                        role="radio"
                                        aria-checked={newAddress}
                                        onClick={() => {
                                            setNewAddress(true);
                                            setAddingTyped(false);
                                            setOccupant(noTenant);
                                        }}
                                        className="da-chip da-press flex min-h-12 w-full items-center rounded-2xl px-4 text-left text-sm font-semibold"
                                        data-test="booking-new-address"
                                    >
                                        + {t('customers.match.add_address')}
                                    </button>
                                </div>
                                <InputError message={errors.property_id} />
                            </Step>
                        )}
                        {needsAddress && (
                            <div className={hl('address')}>
                                {addingTyped && (
                                    <p
                                        className="mb-2 text-sm text-muted-foreground"
                                        data-test="booking-address-added"
                                    >
                                        {t('customers.match.address_unknown', {
                                            name: customer.display_name,
                                        })}
                                    </p>
                                )}
                                <AddressEntry
                                    id="booking-address"
                                    label={t('jobs.payer.job_site')}
                                    value={data.new_property}
                                    errors={errors}
                                    errorPrefix="new_property."
                                    onChange={setNewProperty}
                                    withBuzzer
                                />
                            </div>
                        )}
                        <InputError message={errors.customer_id} />
                        <PreviousJobs
                            jobs={customer.previous_jobs ?? []}
                            propertyId={data.property_id}
                        />
                    </section>
                ) : (
                    <>
                        <FormField
                            id="booking-phone"
                            label={t('customers.fields.phone')}
                            error={phoneError}
                            className={hl('phone')}
                        >
                            <PhoneInput
                                id="booking-phone"
                                autoFocus
                                maxLength={32}
                                country={country}
                                value={data.new_customer.phone}
                                aria-invalid={!!phoneError}
                                onChange={(phone) => {
                                    form.clearErrors('new_customer.phone');
                                    setNewCustomer({ phone });
                                }}
                            />
                            <PhoneMatchCard
                                matches={phoneMatch.matches}
                                onUse={(match) =>
                                    match.option &&
                                    useCustomer(
                                        match.option,
                                        match.tenant_at?.property_id,
                                    )
                                }
                                onDifferent={phoneMatch.setDifferent}
                            />
                            {matchBy === 'phone' &&
                                phoneMatch.matches.length === 0 &&
                                !phoneMatch.isDifferent && (
                                    <Matches
                                        matches={matches}
                                        onUse={useCustomer}
                                    />
                                )}
                        </FormField>
                        <RoleSwitch
                            value={data.customer_role}
                            onChange={setRole}
                            className={hl('role')}
                        />
                        <div className="grid grid-cols-2 gap-3">
                            <FormField
                                id="booking-name"
                                label={t('customers.fields.first_name')}
                                error={errors['new_customer.first_name']}
                                className={hl('first_name')}
                            >
                                <Input
                                    id="booking-name"
                                    autoComplete="given-name"
                                    maxLength={100}
                                    placeholder={
                                        nameSearch
                                            ? t('jobs.quick.search_by_name')
                                            : undefined
                                    }
                                    value={data.new_customer.first_name}
                                    onChange={(event) =>
                                        setNewCustomer({
                                            first_name: event.target.value,
                                        })
                                    }
                                />
                            </FormField>
                            <FormField
                                id="booking-last-name"
                                label={t('customers.fields.last_name')}
                                error={errors['new_customer.last_name']}
                                className={hl('last_name')}
                            >
                                <div className="relative">
                                    <Input
                                        id="booking-last-name"
                                        autoComplete="family-name"
                                        maxLength={100}
                                        className="pr-12"
                                        value={data.new_customer.last_name}
                                        onChange={(event) =>
                                            setNewCustomer({
                                                last_name: event.target.value,
                                            })
                                        }
                                    />
                                    {!ownBooking && (
                                        <button
                                            type="button"
                                            aria-label={t(
                                                'jobs.quick.find_by_name',
                                            )}
                                            aria-pressed={nameSearch}
                                            className={cn(
                                                'absolute inset-y-0 right-0 flex w-12 items-center justify-center rounded-r-[14px] text-muted-foreground',
                                                nameSearch && 'text-link',
                                            )}
                                            onClick={() =>
                                                setNameSearch(!nameSearch)
                                            }
                                        >
                                            <Search className="size-5" />
                                        </button>
                                    )}
                                </div>
                            </FormField>
                        </div>
                        {matchBy === 'name' && (
                            <Matches matches={matches} onUse={useCustomer} />
                        )}
                        <FormField
                            id="booking-email"
                            label={t('jobs.quick.email')}
                            error={errors['new_customer.email']}
                            className={hl('email')}
                        >
                            <Input
                                id="booking-email"
                                type="email"
                                inputMode="email"
                                autoComplete="email"
                                maxLength={255}
                                value={data.new_customer.email}
                                onChange={(event) =>
                                    setNewCustomer({
                                        email: event.target.value,
                                    })
                                }
                            />
                        </FormField>
                        {/* The address comes right after the name: a booking always has one. */}
                        <div className={hl('address')}>
                            <AddressEntry
                                id="booking-address"
                                label={t('jobs.payer.job_site')}
                                value={data.new_customer.property}
                                errors={errors}
                                errorPrefix="new_customer.property."
                                onChange={setProperty}
                                withBuzzer
                            />
                        </div>
                    </>
                )}

                {/* "Bill to" right under the job site address, then "Billing address" (December 23 task). */}
                <PayerFields
                    id="booking"
                    companiesClosed={ownBooking}
                    role={data.customer_role}
                    value={data.bill_to}
                    onChange={(bill_to) => form.setData('bill_to', bill_to)}
                    siteAddress={siteAddress}
                    customerBilling={customer?.billing}
                    errors={errors}
                    highlight={hl('bill_to')}
                />

                {/* An owner may name the tenant of the address; a tenant who calls is that tenant already. */}
                {data.customer_role === 'owner' && (
                    <section
                        className="flex flex-col"
                        data-test="booking-occupant"
                    >
                        <TenantFields
                            id="booking-occupant"
                            value={data.occupant}
                            onChange={setOccupant}
                            errors={errors}
                            country={country}
                            highlight={hl('tenant')}
                        />
                    </section>
                )}

                {tracksAppliances && (
                    <Step
                        title={t('jobs.quick.appliance')}
                        hint={t('jobs.quick.appliance_optional')}
                        className={hl('appliance')}
                    >
                        <ApplianceCards
                            label={t('jobs.quick.appliance')}
                            options={applianceTypes}
                            value={appliances}
                            onChange={setAppliances}
                            idPrefix="booking-appliance"
                            highlight={hl}
                            error={
                                errors.appliances ??
                                Object.entries(errors).find(([key]) =>
                                    key.startsWith('appliances.'),
                                )?.[1]
                            }
                        />
                    </Step>
                )}

                {appliances.length === 0 && (
                    <FormField
                        id="booking-problem"
                        label={t('jobs.quick.problem')}
                        error={errors.description}
                        className={hl('problem')}
                    >
                        <Textarea
                            id="booking-problem"
                            rows={2}
                            className="[field-sizing:content] min-h-16"
                            placeholder={t('jobs.quick.problem_hint')}
                            value={data.description}
                            onChange={(event) =>
                                form.setData('description', event.target.value)
                            }
                        />
                    </FormField>
                )}

                {booking && showTechnicians && (
                    <Step
                        title={t('jobs.quick.technician')}
                        hint={t('jobs.technicians_hint')}
                        className={hl('technician')}
                    >
                        <TechnicianCards
                            label={t('jobs.quick.technician')}
                            cards={technicianCards}
                            value={data.visit.assignee_ids}
                            onChange={(assignee_ids) =>
                                setVisit({ assignee_ids })
                            }
                        />
                        <InputError message={assigneeError} />
                    </Step>
                )}

                {booking && (
                    <Step title={t('jobs.quick.when')} className={hl('when')}>
                        {quickInfo?.needsTime && freeWindows.length > 0 && (
                            <div
                                className="space-y-2"
                                data-test="quick-booking-free"
                            >
                                <p className="text-xs text-muted-foreground">
                                    {t('jobs.quick_booking.free_windows')}
                                </p>
                                <div className="flex flex-wrap gap-2">
                                    {freeWindows.map((option) => {
                                        const chosen =
                                            data.visit.date === option.date &&
                                            (option.slot.kind === 'now'
                                                ? slot.kind === 'now'
                                                : slot.kind === 'window' &&
                                                  option.slot.kind ===
                                                      'window' &&
                                                  slot.start ===
                                                      option.slot.start);
                                        const day =
                                            option.date === today
                                                ? t('jobs.quick.today')
                                                : option.date ===
                                                    addDays(today, 1)
                                                  ? t('jobs.quick.tomorrow')
                                                  : new Intl.DateTimeFormat(
                                                        locale,
                                                        {
                                                            weekday: 'short',
                                                            timeZone: 'UTC',
                                                        },
                                                    ).format(
                                                        new Date(
                                                            `${option.date}T00:00:00Z`,
                                                        ),
                                                    );

                                        return (
                                            <button
                                                key={`${option.date}-${option.slot.kind === 'window' ? option.slot.start : 'now'}`}
                                                type="button"
                                                className="da-chip da-press inline-flex min-h-11 items-center rounded-2xl px-3 text-sm font-semibold"
                                                data-state={
                                                    chosen ? 'on' : 'off'
                                                }
                                                onClick={() => {
                                                    setVisit({
                                                        date: option.date,
                                                    });
                                                    setSlot(option.slot);
                                                }}
                                            >
                                                {day}{' '}
                                                {option.slot.kind === 'window'
                                                    ? range(option.slot)
                                                    : t('jobs.quick.now')}
                                                {option.label && (
                                                    <span
                                                        className="ml-1 text-xs font-medium text-emerald-700"
                                                        data-test="nearby-label"
                                                    >
                                                        · {option.label}
                                                    </span>
                                                )}
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>
                        )}
                        <div className="flex items-center gap-2">
                            <DateChips
                                className="min-w-0 flex-1"
                                label={t('jobs.quick.day')}
                                today={today}
                                value={data.visit.date}
                                onChange={pickDay}
                                trailing={
                                    <button
                                        type="button"
                                        aria-expanded={calendarOpen}
                                        className="da-chip da-press inline-flex h-11 shrink-0 items-center gap-1.5 rounded-2xl px-3 text-sm font-semibold whitespace-nowrap"
                                        data-state={
                                            pickedOutsideChips || calendarOpen
                                                ? 'on'
                                                : 'off'
                                        }
                                        data-test="booking-pick-date"
                                        onClick={() =>
                                            setCalendarOpen(!calendarOpen)
                                        }
                                    >
                                        <CalendarDays className="size-4" />
                                        {pickedOutsideChips
                                            ? pickedLabel
                                            : t('jobs.quick.pick_date')}
                                    </button>
                                }
                            />
                        </div>
                        {/* In the page flow under the day row: it never covers the days. */}
                        {calendarOpen && (
                            <MonthCalendar
                                label={t('jobs.quick.pick_date')}
                                value={data.visit.date}
                                min={today}
                                onChange={(ymd) => {
                                    pickDay(ymd);
                                    setCalendarOpen(false);
                                }}
                            />
                        )}
                        <TimeWindowChips
                            label={t('jobs.quick.arrival_window')}
                            windows={arrivalWindows}
                            nowTime={isToday ? nowTime : null}
                            leading={
                                isToday
                                    ? {
                                          value: 'now',
                                          label: t('jobs.quick.now'),
                                      }
                                    : undefined
                            }
                            trailing={{
                                value: 'none',
                                label: t('jobs.quick.no_time'),
                            }}
                            value={
                                slot.kind === 'now'
                                    ? 'now'
                                    : slot.kind === 'none'
                                      ? 'none'
                                      : slot.kind === 'window'
                                        ? slot.start
                                        : null
                            }
                            onChange={pickWindow}
                        />
                        {slot.kind === 'none' && (
                            <p className="text-xs text-muted-foreground">
                                {t('jobs.quick.no_time_hint')}
                            </p>
                        )}
                        {slot.kind === 'now' && (
                            <p className="text-xs text-muted-foreground">
                                {t('jobs.quick.now_hint', {
                                    time: range(times),
                                })}
                            </p>
                        )}
                        {slot.kind === 'custom' ? (
                            <div className="grid grid-cols-2 gap-3">
                                <FormField
                                    id="booking-date"
                                    label={t('jobs.visit_fields.date')}
                                    className="col-span-2"
                                    error={errors['visit.date']}
                                >
                                    <Input
                                        id="booking-date"
                                        type="date"
                                        value={data.visit.date}
                                        onChange={(event) =>
                                            setVisit({
                                                date: event.target.value,
                                            })
                                        }
                                    />
                                </FormField>
                                <FormField
                                    id="booking-from"
                                    label={t('jobs.visit_fields.start_time')}
                                    error={errors['visit.start_time']}
                                >
                                    <TimeSelect
                                        id="booking-from"
                                        value={data.visit.start_time}
                                        onChange={(start) =>
                                            // The end follows: two hours later (it can be changed after).
                                            setVisit({
                                                start_time: start,
                                                end_time: windowEnd(start),
                                            })
                                        }
                                    />
                                </FormField>
                                <FormField
                                    id="booking-to"
                                    label={t('jobs.visit_fields.end_time')}
                                    error={errors['visit.end_time']}
                                >
                                    <TimeSelect
                                        id="booking-to"
                                        value={data.visit.end_time}
                                        onChange={(end) =>
                                            setVisit({ end_time: end })
                                        }
                                    />
                                </FormField>
                            </div>
                        ) : (
                            slot.kind !== 'none' && (
                                <button
                                    type="button"
                                    className="min-h-11 text-sm font-medium text-link"
                                    onClick={() => {
                                        setVisit({
                                            start_time: times.start,
                                            end_time: times.end,
                                        });
                                        setSlot({ kind: 'custom' });
                                    }}
                                >
                                    {t('jobs.quick.custom_time')}
                                </button>
                            )
                        )}
                        <InputError
                            message={
                                errors['visit.date'] ??
                                errors['visit.start_time'] ??
                                errors['visit.end_time']
                            }
                        />
                    </Step>
                )}

                {/* More details, folded: about the customer, brand, source, notes for the team. */}
                <BookingParts
                    value={parts}
                    onChange={setParts}
                    highlighted={aiFilled.has('parts')}
                    needParts={needParts}
                    onNeedPartsChange={setNeedParts}
                />

                <details
                    className="da-card group"
                    data-test="booking-more"
                    open={aiFilled.has('notes') || undefined}
                >
                    <summary className="flex min-h-12 cursor-pointer list-none items-center gap-2 px-4 text-sm font-semibold [&::-webkit-details-marker]:hidden">
                        <span className="flex-1">
                            {t('jobs.quick.more_details')}
                        </span>
                        <ChevronDown className="size-5 transition-transform group-open:rotate-180" />
                    </summary>
                    <div className="space-y-3 border-t p-4">
                        {!existing && (
                            <FormField
                                id="booking-notes"
                                label={t('jobs.quick.customer_notes')}
                                error={errors['new_customer.notes']}
                            >
                                <Input
                                    id="booking-notes"
                                    value={data.new_customer.notes}
                                    onChange={(event) =>
                                        setNewCustomer({
                                            notes: event.target.value,
                                        })
                                    }
                                />
                            </FormField>
                        )}
                        {brands.length > 1 && (
                            <FormField
                                id="booking-brand"
                                label={t('jobs.fields.brand')}
                                error={errors.brand_id}
                            >
                                <NativeSelect
                                    id="booking-brand"
                                    value={data.brand_id}
                                    onChange={(event) =>
                                        form.setData(
                                            'brand_id',
                                            event.target.value,
                                        )
                                    }
                                >
                                    {brands.map((brand) => (
                                        <option
                                            key={brand.value}
                                            value={brand.value}
                                        >
                                            {brand.label}
                                        </option>
                                    ))}
                                </NativeSelect>
                            </FormField>
                        )}
                        {leadSources.length > 0 && (
                            <FormField
                                id="booking-source"
                                label={t('jobs.fields.lead_source')}
                                error={errors.lead_source}
                            >
                                <NativeSelect
                                    id="booking-source"
                                    value={data.lead_source}
                                    onChange={(event) =>
                                        form.setData(
                                            'lead_source',
                                            event.target.value,
                                        )
                                    }
                                >
                                    <option value="">—</option>
                                    {leadSources.map((source) => (
                                        <option
                                            key={source.value}
                                            value={source.value}
                                        >
                                            {source.label}
                                        </option>
                                    ))}
                                </NativeSelect>
                            </FormField>
                        )}
                        <FormField
                            id="booking-team-notes"
                            label={t('jobs.fields.notes')}
                            error={errors.notes}
                            className={hl('notes')}
                        >
                            <Textarea
                                id="booking-team-notes"
                                rows={2}
                                className="[field-sizing:content] min-h-16"
                                value={data.notes}
                                onChange={(event) =>
                                    form.setData('notes', event.target.value)
                                }
                            />
                        </FormField>
                    </div>
                </details>
                {brands.length <= 1 && <InputError message={errors.brand_id} />}

                {Object.entries(errors)
                    .filter(
                        ([key]) =>
                            ![
                                'brand_id',
                                'customer_id',
                                'property_id',
                                'description',
                                'notes',
                                'lead_source',
                                'new_customer.first_name',
                                'new_customer.last_name',
                                'new_customer.phone',
                                'new_customer.notes',
                                'new_customer.email',
                                'occupant.name',
                                'occupant.phone',
                                'occupant.access_notes',
                                'billing.line1',
                                'billing.city',
                                'new_customer.property.line1',
                                'new_customer.property.city',
                                'new_customer.property.unit',
                                'new_customer.property.region',
                                'new_customer.property.postal_code',
                                'new_property.line1',
                                'new_property.city',
                                'visit.date',
                                'visit.start_time',
                                'visit.end_time',
                                'new_appliances.0.type',
                                'appliance_ids',
                            ].includes(key) &&
                            !key.startsWith('appliances.') &&
                            !key.startsWith('visit.assignee_ids'),
                    )
                    .map(([key, message]) => (
                        <InputError key={key} message={message} />
                    ))}

                <StickyActionBar>
                    <div className="flex w-full flex-col gap-2">
                        {booking ? (
                            // Finish booking sends the confirmation by itself; Save as draft sends nothing yet.
                            <div className="grid grid-cols-[2fr_3fr] gap-2">
                                <Button
                                    type="button"
                                    size="lg"
                                    variant="outline"
                                    loading={
                                        form.processing && saveMode === 'draft'
                                    }
                                    onClick={() => submitAs('draft')}
                                    data-test="booking-save-draft"
                                >
                                    {t('jobs.quick.save_draft')}
                                </Button>
                                <Button
                                    type="submit"
                                    size="lg"
                                    loading={
                                        form.processing && saveMode === 'finish'
                                    }
                                    data-test="booking-finish"
                                >
                                    {t('jobs.quick.finish_booking')}
                                </Button>
                            </div>
                        ) : (
                            <Button
                                type="submit"
                                size="lg"
                                className="w-full"
                                loading={form.processing}
                            >
                                {t('jobs.quick.continue_invoice')}
                            </Button>
                        )}
                    </div>
                </StickyActionBar>
            </form>

            <PhoneMatchDialog
                open={asking !== null}
                matches={asking?.matches ?? []}
                onClose={() => setAsking(null)}
                onUse={(match) =>
                    asking &&
                    match.option &&
                    submitAs(asking.mode, {
                        choice: match.option,
                        at: match.tenant_at?.property_id,
                    })
                }
                onDifferent={() => asking && submitAs(asking.mode, 'different')}
                busy={form.processing}
            />

            <Sheet open={pasteOpen} onOpenChange={setPasteOpen}>
                <SheetContent
                    side="bottom"
                    className="mx-auto flex max-h-[85dvh] max-w-xl flex-col gap-3 rounded-t-3xl p-4 pb-[calc(1rem+env(safe-area-inset-bottom))]"
                    data-test="booking-paste-sheet"
                >
                    <SheetHeader className="p-0 pr-8">
                        <SheetTitle>{t('jobs.quick.paste_title')}</SheetTitle>
                        <SheetDescription>
                            {t('jobs.quick.paste_hint')}
                        </SheetDescription>
                    </SheetHeader>
                    <Textarea
                        id="booking-paste-text"
                        aria-label={t('jobs.quick.paste_title')}
                        rows={6}
                        maxLength={5000}
                        className="min-h-36"
                        value={pasteText}
                        onChange={(event) => setPasteText(event.target.value)}
                    />
                    <Button
                        type="button"
                        size="lg"
                        disabled={pasteText.trim() === ''}
                        loading={pasting}
                        onClick={readMessage}
                        data-test="booking-paste-fill"
                    >
                        {t('jobs.quick.paste_fill')}
                    </Button>
                </SheetContent>
            </Sheet>
        </>
    );
}
