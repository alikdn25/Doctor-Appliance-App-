import { Head, router, useForm, usePage } from '@inertiajs/react';
import {
    ChevronDown,
    Pencil,
    Plus,
    Search,
    Trash2,
    UserPlus,
    X,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useRef, useState } from 'react';
import {
    AddressAutocomplete,
    clearedPlace,
    GEOCODED_FIELDS,
} from '@/components/customers/address-autocomplete';
import { FormField } from '@/components/form-field';
import InputError from '@/components/input-error';
import type { ApplianceItem, Assignable } from '@/components/jobs/types';
import {
    ApplianceCards,
    appliancesPayload,
    newBookedAppliance,
} from '@/components/jobs/appliance-cards';
import type { BookedAppliance } from '@/components/jobs/appliance-cards';
import { BookingParts } from '@/components/jobs/booking-parts';
import type { BookingPart } from '@/components/jobs/booking-parts';
import { VisitFields } from '@/components/jobs/visit-fields';
import {
    noTenant,
    TenantFields,
    tenantOf,
} from '@/components/jobs/tenant-fields';
import {
    billToFor,
    billToForRole,
    billToOfJob,
    PayerFields,
    RoleSwitch,
} from '@/components/jobs/payer-fields';
import type {
    CustomerRole,
    JobBillTo,
    SavedJobPayer,
} from '@/components/jobs/payer-fields';
import type { BillToCompany } from '@/components/billing/bill-to-block';
import { Checkbox } from '@/components/ui/checkbox';
import type { SavedTenant, TenantValue } from '@/components/jobs/tenant-fields';
import { CustomerAvatar } from '@/components/customers/customer-avatar';
import type { AvatarIcon } from '@/components/customers/customer-avatar';
import { CustomerNotes } from '@/components/customers/customer-notes';
import { ScreenHeader } from '@/components/screen-header';
import { Button } from '@/components/ui/button';
import { DateChips } from '@/components/ui/date-chips';
import { StickyActionBar } from '@/components/ui/sticky-action-bar';
import { TimeWindowChips } from '@/components/ui/time-window-chips';
import { Input } from '@/components/ui/input';
import { PhoneInput } from '@/components/ui/phone-input';
import { NativeSelect } from '@/components/ui/native-select';
import { Textarea } from '@/components/ui/textarea';
import { useCompanyTime } from '@/lib/datetime';
import {
    MATCH_ERROR,
    PhoneMatchCard,
    PhoneMatchDialog,
    usePhoneMatches,
} from '@/components/customers/phone-match';
import type { PhoneMatch } from '@/components/customers/phone-match';
import {
    AddressEntry,
    emptyAddress,
} from '@/components/customers/address-entry';
import { PreviousJobs } from '@/components/jobs/previous-jobs';
import type { PreviousJob } from '@/components/jobs/previous-jobs';
import { uuid } from '@/lib/upload-queue';
import { useTrans } from '@/lib/i18n';
import { withWindowDuration } from '@/lib/window-duration';
import { usePhone } from '@/lib/phone';
import { index, lookup, show, store, update } from '@/routes/jobs';
import { takeJobDraft } from '@/lib/quick-booking';
import { warranties as jobWarranties } from '@/routes/jobs';
import type { Option } from '@/types';

type CustomerOption = {
    id: number;
    display_name: string;
    first_name?: string | null;
    last_name?: string | null;
    company_name?: string | null;
    avatar_icon: AvatarIcon;
    notes: string | null;
    phone: string | null;
    lead_source: string | null;
    billing?: Parameters<typeof billToForRole>[3];
    /** "Always bill {company} for this customer". */
    bill_to?: BillToCompany | null;
    properties: {
        id: number;
        label: string | null;
        full_address: string;
        is_primary: boolean;
        address?: AddressParts;
        /** The tenant saved at this address (December 7 task). */
        occupant?: SavedTenant;
        appliances: ApplianceItem[];
    }[];
    previous_jobs?: PreviousJob[];
    /** Earlier jobs, for a return visit or warranty callback. */
    jobs?: {
        id: number;
        number: number;
        property_id: number;
        status_label: string;
        created_at: string | null;
        appliance_ids: number[];
        appliances: string;
    }[];
};

type BringItem = { description: string; quantity: string };

/** Another address: the cards stay, but no longer point at the old address's appliances. */
const unlinked = (list: BookedAppliance[]) =>
    list.map((a) => ({ ...a, appliance_id: null }));

type AddressParts = {
    line1: string;
    unit: string;
    city: string;
    region: string;
    postal_code: string;
    country: string;
    google_place_id: string;
    latitude: string;
    longitude: string;
};

type JobData = {
    id: number;
    number: number;
    brand_id: number;
    property_id: number;
    job_type: string;
    lead_source: string | null;
    description: string | null;
    notes: string | null;
    appliance_ids: number[];
    /** The job's appliances with their own problems (December 18 task). */
    appliances?: {
        appliance_id: number;
        type: string;
        name: string | null;
        manufacturer: string | null;
        model_number: string | null;
        serial_number: string | null;
        problem: string | null;
    }[];
    visit_type: string;
    previous_job_id: number | null;
    bring_items: BringItem[];
    parts: BookingPart[];
    bill_to?: SavedJobPayer;
    /** Null when the person may not change who goes. */
    technician_ids?: number[] | null;
};

type FormData = {
    brand_id: string;
    job_type: string;
    visit_type: string;
    previous_job_id: number | null;
    bring_items: BringItem[];
    parts: BookingPart[];
    /** "Part needed" (December 8 task): a new job is saved as Need to order parts. */
    need_parts: boolean;
    lead_source: string;
    description: string;
    notes: string;
    customer_id: number | null;
    property_id: number | null;
    /** Who called and who pays, with the billing address (December 23 task). */
    customer_role: CustomerRole;
    bill_to: JobBillTo;
    /** Everyone on the job (Edit job); a new job has them in its visit. */
    technician_ids: number[];
    /** Tenant / On-site contact of the job's address (December 7 task). */
    occupant: TenantValue;
    /** Several appliances, each with its own problem; sent as `appliances`. */
    appliances: BookedAppliance[];
    /** "+ Add another address" of a customer from the book; null = one of theirs. */
    new_property: FormData['new_customer']['property'] | null;
    new_customer_mode: boolean;
    new_customer: {
        first_name: string;
        last_name: string;
        company_name: string;
        phone: string;
        email: string;
        notes: string;
        property: {
            line1: string;
            unit: string;
            city: string;
            region: string;
            postal_code: string;
            country: string;
            gate_code: string;
            google_place_id: string;
            latitude: string;
            longitude: string;
        };
    };
    /** Name and main phone of the job's customer, editable when the job is edited. */
    customer_edit: {
        first_name: string;
        last_name: string;
        company_name: string;
        phone: string;
    } | null;
    /** Address of the job's place, editable when the job is edited. */
    address_edit: AddressParts | null;
    add_visit: boolean;
    visit: {
        date: string;
        start_time: string;
        end_time: string;
        estimated_duration_minutes: string;
        assignee_ids: number[];
        strict_arrival: boolean;
    };
};

type Props = {
    job: JobData | null;
    customer: CustomerOption | null;
    today: string;
    booking?: boolean;
    bookingDate?: string | null;
    brands: Option[];
    jobTypes: Option[];
    leadSources: Option[];
    applianceTypes: Option[];
    manufacturers: string[];
    assignableUsers: Assignable[];
    visitTypes: Option[];
};

const primaryPropertyId = (c: CustomerOption | null) =>
    (c?.properties.find((p) => p.is_primary) ?? c?.properties[0])?.id ?? null;

export default function JobForm({
    job,
    customer: initialCustomer,
    today,
    booking = false,
    bookingDate,
    brands,
    jobTypes,
    leadSources,
    applianceTypes,
    manufacturers,
    assignableUsers,
    visitTypes,
    arrivalWindows = [],
    nowTime = '00:00',
}: Props & {
    arrivalWindows?: { start: string; end: string }[];
    nowTime?: string;
}) {
    const t = useTrans();
    const time = useCompanyTime();
    const phoneText = usePhone();
    const { auth } = usePage().props;
    const tracksAppliances = auth.company?.tracks_appliances ?? true;
    const country = auth.company?.country ?? 'US';
    const editing = job !== null;
    const [customer, setCustomer] = useState<CustomerOption | null>(
        initialCustomer,
    );
    const [search, setSearch] = useState('');
    const [results, setResults] = useState<CustomerOption[] | null>(null);
    // Saved customers matching the new customer's name or phone as it is typed (December 5 task).
    const [newMatches, setNewMatches] = useState<CustomerOption[]>([]);
    const [searching, setSearching] = useState(false);
    // Edit: the customer's own name and phone, and the address fields, open on request (UX-REDESIGN §7.3).
    const [addressOpen, setAddressOpen] = useState(false);
    const [customTime, setCustomTime] = useState(false);

    const form = useForm<FormData>({
        brand_id: String(job?.brand_id ?? brands[0]?.value ?? ''),
        job_type: job?.job_type ?? 'repair',
        visit_type: job?.visit_type ?? 'new_diagnosis',
        previous_job_id: job?.previous_job_id ?? null,
        bring_items: job?.bring_items ?? [],
        parts: job?.parts ?? [],
        need_parts: false,
        lead_source: job?.lead_source ?? initialCustomer?.lead_source ?? '',
        description: job?.description ?? '',
        notes: job?.notes ?? '',
        customer_id: initialCustomer?.id ?? null,
        property_id: job?.property_id ?? primaryPropertyId(initialCustomer),
        customer_role: job?.bill_to?.role ?? 'owner',
        bill_to: job
            ? billToOfJob(job.bill_to, auth.company?.country ?? 'US')
            : billToFor(
                  initialCustomer,
                  'owner',
                  auth.company?.country ?? 'US',
              ),
        technician_ids: job?.technician_ids ?? [],
        occupant: tenantOf(
            initialCustomer?.properties.find(
                (p) =>
                    p.id ===
                    (job?.property_id ?? primaryPropertyId(initialCustomer)),
            )?.occupant,
            auth.company?.country ?? 'US',
        ),
        appliances: (job?.appliances ?? []).map((a) =>
            newBookedAppliance(a.type, {
                appliance_id: a.appliance_id,
                name: a.name ?? '',
                manufacturer: a.manufacturer ?? '',
                model_number: a.model_number ?? '',
                serial_number: a.serial_number ?? '',
                problem: a.problem ?? '',
            }),
        ),
        new_property: null,
        new_customer_mode: false,
        new_customer: {
            first_name: '',
            last_name: '',
            company_name: '',
            phone: '',
            email: '',
            notes: '',
            property: {
                line1: '',
                unit: '',
                city: '',
                region: '',
                postal_code: '',
                country: auth.company?.country ?? 'US',
                gate_code: '',
                google_place_id: '',
                latitude: '',
                longitude: '',
            },
        },
        customer_edit:
            job && initialCustomer
                ? {
                      first_name: initialCustomer.first_name ?? '',
                      last_name: initialCustomer.last_name ?? '',
                      company_name: initialCustomer.company_name ?? '',
                      phone: initialCustomer.phone
                          ? phoneText(initialCustomer.phone)
                          : '',
                  }
                : null,
        address_edit: job
            ? (initialCustomer?.properties.find((p) => p.id === job.property_id)
                  ?.address ?? null)
            : null,
        add_visit: !job && booking,
        visit: {
            date: bookingDate ?? today,
            start_time: '09:00',
            end_time: '11:00',
            estimated_duration_minutes: '60',
            assignee_ids:
                booking && assignableUsers.length === 1
                    ? [assignableUsers[0].id]
                    : [],
            strict_arrival: false,
        },
    });
    // "Open full job form" on Book customer: what was typed there comes along.
    useEffect(() => {
        if (
            editing ||
            !new URLSearchParams(window.location.search).has('draft')
        ) {
            return;
        }
        {
            const draft = takeJobDraft<{
                customer_id: number | null;
                phone: string;
                name: string;
                description: string;
                notes: string;
                appliance_type: string;
                appliances?: BookedAppliance[];
            }>();
            if (!draft) return;
            form.setData((d) => ({
                ...d,
                description: draft.description || d.description,
                notes: draft.notes || d.notes,
                ...(draft.customer_id
                    ? {}
                    : {
                          new_customer_mode: true,
                          new_customer: {
                              ...d.new_customer,
                              first_name: draft.name,
                              phone: draft.phone,
                          },
                      }),
                appliances:
                    (draft.appliances ?? []).length > 0
                        ? (draft.appliances ?? [])
                        : draft.appliance_type
                          ? [newBookedAppliance(draft.appliance_type)]
                          : d.appliances,
            }));
        }
        // Only when the form opens.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const followsUp = ['return_visit', 'callback'].includes(
        form.data.visit_type,
    );
    const earlierJobs = (customer?.jobs ?? []).filter((j) => j.id !== job?.id);

    // Picking the earlier job brings its appliances along (same address).
    const choosePreviousJob = (id: string) => {
        const previous = earlierJobs.find((j) => String(j.id) === id);
        form.setData((d) => ({
            ...d,
            previous_job_id: previous?.id ?? null,
            appliances:
                previous && previous.property_id === d.property_id
                    ? (
                          customer?.properties.find(
                              (p) => p.id === d.property_id,
                          )?.appliances ?? []
                      )
                          .filter((a) => previous.appliance_ids.includes(a.id))
                          .map((a) =>
                              newBookedAppliance(a.type, {
                                  appliance_id: a.id,
                                  manufacturer: a.manufacturer ?? '',
                                  model_number: a.model_number ?? '',
                              }),
                          )
                    : d.appliances,
        }));
    };

    // Warranty callback: which warranties of the original job still run on the visit day.
    const [warranties, setWarranties] = useState<{
        date: string;
        number: number;
        lines: {
            item_id: number;
            description: string;
            warranty: string;
            ends_on: string | null;
            active: boolean;
        }[];
    } | null>(null);
    const warrantyDate = form.data.add_visit ? form.data.visit.date : today;

    useEffect(() => {
        if (form.data.visit_type !== 'callback' || !form.data.previous_job_id) {
            setWarranties(null);

            return;
        }

        const controller = new AbortController();
        fetch(
            jobWarranties(form.data.previous_job_id, {
                query: { date: warrantyDate },
            }).url,
            {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            },
        )
            .then((r) => (r.ok ? r.json() : null))
            .then(setWarranties)
            .catch(() => undefined);

        return () => controller.abort();
    }, [form.data.visit_type, form.data.previous_job_id, warrantyDate]);

    const setBring = (index: number, patch: Partial<BringItem>) =>
        form.setData(
            'bring_items',
            form.data.bring_items.map((item, i) =>
                i === index ? { ...item, ...patch } : item,
            ),
        );
    const errors = form.errors as Record<string, string | undefined>;
    const { data } = form;

    // Customer lookup while typing (name, phone, address, model, serial).
    useEffect(() => {
        const term = search.trim();

        if (term.length < 2) {
            setResults(null);

            return;
        }

        const controller = new AbortController();
        const timer = setTimeout(() => {
            setSearching(true);
            fetch(lookup({ query: { search: term } }).url, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            })
                .then((r) => (r.ok ? r.json() : { customers: [] }))
                .then((json: { customers: CustomerOption[] }) =>
                    setResults(json.customers),
                )
                .catch(() => undefined)
                .finally(() => setSearching(false));
        }, 300);

        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [search]);

    // Matches for a new customer: the phone from 3 digits, else the name from 2 letters; a tap uses that customer.
    const newPhone = data.new_customer.phone;
    const ncDigits = newPhone.replace(/\D/g, '');
    const ncName =
        `${data.new_customer.first_name} ${data.new_customer.last_name}`.trim();
    useEffect(() => {
        setNewMatches([]);
        if (!data.new_customer_mode) return;
        const byPhone = ncDigits.length >= 3;
        if (!byPhone && ncName.length < 2) return;
        const controller = new AbortController();
        const timer = setTimeout(() => {
            fetch(
                lookup({
                    query: byPhone
                        ? { search: newPhone, by: 'phone' }
                        : { search: ncName },
                }).url,
                {
                    headers: { Accept: 'application/json' },
                    signal: controller.signal,
                },
            )
                .then((r) => (r.ok ? r.json() : { customers: [] }))
                .then((json: { customers: CustomerOption[] }) =>
                    setNewMatches(json.customers),
                )
                .catch(() => undefined);
        }, 300);

        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [ncDigits, newPhone, ncName, data.new_customer_mode]);

    // "Already a customer" (December 29 task): everybody with the whole phone typed, tenants of addresses too.
    const phoneMatch = usePhoneMatches<CustomerOption>(newPhone, {
        booking: true,
        off: editing || !data.new_customer_mode,
    });
    const [asking, setAsking] = useState<PhoneMatch<CustomerOption>[] | null>(
        null,
    );
    const [bookingToken] = useState(uuid);

    // What was typed (appliances, problem, day, the address) stays with the customer chosen; an address they do not
    // have yet is added as another one.
    const chosenFields = (c: CustomerOption, at?: number) => {
        const typed = data.new_customer.property;
        const line = (value?: string | null) =>
            (value ?? '').trim().toLowerCase();
        const isTyped = line(typed.line1) !== '';
        const property =
            at ??
            (isTyped
                ? c.properties.find(
                      (p) =>
                          line(p.address?.line1) === line(typed.line1) &&
                          line(p.address?.unit) === line(typed.unit),
                  )?.id
                : primaryPropertyId(c)) ??
            null;

        return {
            customer_id: c.id,
            property_id: property,
            new_property: property === null && isTyped ? typed : null,
            occupant: data.occupant.enabled
                ? data.occupant
                : tenantOf(
                      c.properties.find((p) => p.id === property)?.occupant,
                      country,
                  ),
            appliances: unlinked(data.appliances),
            lead_source: data.lead_source || c.lead_source || '',
            new_customer_mode: false,
            bill_to: billToFor(c, data.customer_role, country),
        };
    };
    const chooseCustomer = (c: CustomerOption, at?: number) => {
        const fields = chosenFields(c, at);
        setCustomer(c);
        setSearch('');
        setResults(null);
        form.setData((d) => ({ ...d, ...fields }));
    };

    const clearCustomer = () => {
        setCustomer(null);
        form.setData((d) => ({
            ...d,
            customer_id: null,
            property_id: null,
            new_property: null,
            occupant: noTenant,
            appliances: unlinked(d.appliances),
            bill_to: billToFor(null, d.customer_role, country),
        }));
    };

    // Another role: everything typed stays; only the default payer follows.
    const setRole = (role: CustomerRole) =>
        form.setData((d) => ({
            ...d,
            customer_role: role,
            bill_to: customer?.bill_to
                ? d.bill_to
                : billToForRole(d.bill_to, role, country, customer?.billing),
        }));

    const setCustomerEdit = (
        patch: Partial<NonNullable<FormData['customer_edit']>>,
    ) =>
        data.customer_edit &&
        form.setData('customer_edit', { ...data.customer_edit, ...patch });

    // Typing over a picked address clears its place ID and coordinates.
    const setAddressEdit = (patch: Partial<AddressParts>, picked = false) =>
        data.address_edit &&
        form.setData('address_edit', {
            ...data.address_edit,
            ...(picked ||
            !data.address_edit.google_place_id ||
            !GEOCODED_FIELDS.some((field) => field in patch)
                ? {}
                : clearedPlace),
            ...patch,
        });

    const setNewCustomer = (patch: Partial<FormData['new_customer']>) =>
        form.setData('new_customer', { ...data.new_customer, ...patch });

    // Typing over a picked address clears its place ID and coordinates.
    const setNewAddress = (
        patch: Partial<FormData['new_customer']['property']>,
        picked = false,
    ) =>
        form.setData('new_customer', {
            ...data.new_customer,
            property: {
                ...data.new_customer.property,
                ...(picked ||
                !data.new_customer.property.google_place_id ||
                !GEOCODED_FIELDS.some((field) => field in patch)
                    ? {}
                    : clearedPlace),
                ...patch,
            },
        });

    /** "New customer": what was typed in the search is their phone or name. */
    const startNewCustomer = () => {
        const digits = search.replace(/\D/g, '');
        form.setData((d) => ({
            ...d,
            new_customer_mode: true,
            new_customer: {
                ...d.new_customer,
                phone: digits.length >= 7 ? search : d.new_customer.phone,
                first_name:
                    digits.length >= 7 ? d.new_customer.first_name : search,
            },
        }));
    };

    const setVisit = (patch: Partial<FormData['visit']>) =>
        form.setData('visit', { ...data.visit, ...patch });

    const property = customer?.properties.find(
        (p) => p.id === data.property_id,
    );

    // A double tap fires twice before `processing` re-renders: the ref stops the second job.
    const payerChanged = useRef(false);
    const techniciansChanged = useRef(false);
    const sending = useRef(false);
    const submit = (e: FormEvent) => {
        e.preventDefault();
        save();
    };
    const save = (
        // The answer given in the window: saved with it at once.
        answer?: { choice: CustomerOption; at?: number } | 'different',
    ) => {
        if (form.processing || sending.current) return;
        if (answer === undefined && phoneMatch.matches.length > 0) {
            setAsking(phoneMatch.matches);
            return;
        }
        sending.current = true;
        phoneMatch.abort();
        const picked =
            answer !== undefined && answer !== 'different'
                ? chosenFields(answer.choice, answer.at)
                : null;
        const options = {
            onError: (failed: Record<string, string>) => {
                if (!(MATCH_ERROR in failed)) return;
                form.clearErrors();
                void phoneMatch.reload().then(setAsking);
            },
            onSuccess: () => setAsking(null),
            onFinish: () => {
                sending.current = false;
            },
        };

        // An appliance of that type already at the address is linked instead of added twice.
        const atAddress =
            (picked && answer !== undefined && answer !== 'different'
                ? answer.choice.properties.find(
                      (p) => p.id === picked.property_id,
                  )
                : data.new_property
                  ? undefined
                  : property
            )?.appliances ?? [];
        form.transform((typed) => {
            const d = { ...typed, ...picked };
            const taken = new Set(
                d.appliances
                    .map((a) => a.appliance_id)
                    .filter((id): id is number => id !== null),
            );

            const {
                customer_role,
                bill_to,
                technician_ids,
                occupant,
                new_property,
                ...rest
            } = d;

            return {
                ...rest,
                ...(job
                    ? {}
                    : {
                          booking_token: bookingToken,
                          different_person:
                              answer === 'different' || phoneMatch.isDifferent,
                          ...(new_property
                              ? { new_property, property_id: null }
                              : {}),
                      }),
                // The tenant who calls is saved as the address's tenant from the customer itself.
                ...(customer_role === 'tenant' ? {} : { occupant }),
                // Edit job sends the payer and the people only when they were changed here.
                ...(!job || payerChanged.current
                    ? { customer_role, bill_to }
                    : {}),
                ...(job && techniciansChanged.current
                    ? { technician_ids }
                    : {}),
                appliances: appliancesPayload(d.appliances).map((a) => {
                    if (a.appliance_id !== null) return a;
                    const known = atAddress.find(
                        (k) => k.type === a.type && !taken.has(k.id),
                    );
                    if (!known || a.type === 'other') return a;
                    taken.add(known.id);

                    return { ...a, appliance_id: known.id };
                }),
            };
        });

        if (job) {
            form.put(update(job.id).url, options);
        } else {
            form.post(store().url, options);
        }
    };

    const textField = (
        id: string,
        label: string,
        value: string,
        onChange: (v: string) => void,
        error?: string,
        extra: Record<string, string> = {},
        className = '',
    ) => (
        <FormField id={id} label={label} error={error} className={className}>
            {extra.type === 'tel' ? (
                <PhoneInput
                    id={id}
                    country={country}
                    value={value}
                    onChange={onChange}
                    autoComplete={extra.autoComplete}
                />
            ) : (
                <Input
                    id={id}
                    value={value}
                    onChange={(e) => onChange(e.target.value)}
                    {...extra}
                />
            )}
        </FormField>
    );

    const title = job
        ? t('jobs.edit') + ` #${job.number}`
        : t(booking ? 'nav.book_customer' : 'jobs.add');

    return (
        <>
            <Head title={title} />

            <ScreenHeader title={title} back={job ? show(job.id) : index()} />

            <form
                onSubmit={submit}
                className="mx-auto w-full max-w-3xl space-y-6 p-4"
                data-test="job-form"
            >
                {/* Customer */}
                <section className="space-y-3 rounded-lg border p-4">
                    <h2 className="text-base font-medium">
                        {t('jobs.sections.customer')}
                    </h2>
                    <RoleSwitch
                        value={data.customer_role}
                        onChange={(role) => {
                            payerChanged.current = true;
                            setRole(role);
                        }}
                    />

                    {customer && data.customer_edit ? (
                        <div className="space-y-3">
                            <div className="flex items-center gap-3">
                                <CustomerAvatar
                                    icon={customer.avatar_icon}
                                    name={customer.display_name}
                                    size="lg"
                                />
                                <span className="min-w-0 flex-1">
                                    <span className="block font-semibold">
                                        {customer.display_name}
                                    </span>
                                    {customer.phone && (
                                        <span className="block text-sm text-muted-foreground">
                                            {phoneText(customer.phone)}
                                        </span>
                                    )}
                                </span>
                            </div>
                            <CustomerNotes notes={customer.notes} />
                            {/* Name and phone belong to the customer, not to this job: folded, with a warning. */}
                            <details
                                className="da-card group"
                                data-test="customer-details"
                                open={
                                    !!(
                                        errors['customer_edit.first_name'] ||
                                        errors['customer_edit.last_name'] ||
                                        errors['customer_edit.phone'] ||
                                        errors['customer_edit.company_name'] ||
                                        errors.customer_edit
                                    ) || undefined
                                }
                            >
                                <summary className="flex min-h-12 cursor-pointer list-none items-center gap-2 px-4 text-sm font-semibold [&::-webkit-details-marker]:hidden">
                                    <span className="flex-1">
                                        {t('jobs.form.customer_details')}
                                    </span>
                                    <ChevronDown className="size-5 transition-transform group-open:rotate-180" />
                                </summary>
                                <div className="space-y-3 border-t p-4">
                                    <p className="rounded-xl bg-amber-50 p-3 text-sm font-medium text-amber-900">
                                        {t('jobs.form.changes_apply_to_all', {
                                            name: customer.display_name,
                                        })}
                                    </p>
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        {textField(
                                            'ce-first_name',
                                            t('customers.fields.first_name'),
                                            data.customer_edit.first_name,
                                            (v) =>
                                                setCustomerEdit({
                                                    first_name: v,
                                                }),
                                            errors['customer_edit.first_name'],
                                            { autoComplete: 'off' },
                                        )}
                                        {textField(
                                            'ce-last_name',
                                            t('customers.fields.last_name'),
                                            data.customer_edit.last_name,
                                            (v) =>
                                                setCustomerEdit({
                                                    last_name: v,
                                                }),
                                            errors['customer_edit.last_name'],
                                            { autoComplete: 'off' },
                                        )}
                                        {textField(
                                            'ce-phone',
                                            t('customers.fields.phone'),
                                            data.customer_edit.phone,
                                            (v) =>
                                                setCustomerEdit({ phone: v }),
                                            errors['customer_edit.phone'] ??
                                                errors.customer_edit,
                                            {
                                                type: 'tel',
                                                autoComplete: 'off',
                                            },
                                        )}
                                        {textField(
                                            'ce-company_name',
                                            t('customers.fields.company_name'),
                                            data.customer_edit.company_name,
                                            (v) =>
                                                setCustomerEdit({
                                                    company_name: v,
                                                }),
                                            errors[
                                                'customer_edit.company_name'
                                            ],
                                            { autoComplete: 'off' },
                                        )}
                                    </div>
                                </div>
                            </details>
                        </div>
                    ) : customer ? (
                        <div className="flex items-start justify-between gap-2 rounded-md bg-muted/50 p-3">
                            <div className="min-w-0 flex-1 space-y-3">
                                <div className="flex items-center gap-3">
                                    <CustomerAvatar
                                        icon={customer.avatar_icon}
                                        name={customer.display_name}
                                    />
                                    <span className="font-medium">
                                        {customer.display_name}
                                    </span>
                                </div>
                                {customer.phone && (
                                    <div className="text-sm text-muted-foreground">
                                        {phoneText(customer.phone)}
                                    </div>
                                )}
                                <CustomerNotes notes={customer.notes} />
                            </div>
                            {!editing && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    onClick={clearCustomer}
                                >
                                    <X /> {t('jobs.form.change_customer')}
                                </Button>
                            )}
                        </div>
                    ) : data.new_customer_mode ? (
                        <div className="space-y-4">
                            <p className="text-sm text-muted-foreground">
                                {t('jobs.form.new_customer_hint')}
                            </p>
                            <div className="grid gap-4 sm:grid-cols-2">
                                {textField(
                                    'nc-first_name',
                                    t('customers.fields.first_name'),
                                    data.new_customer.first_name,
                                    (v) => setNewCustomer({ first_name: v }),
                                    errors['new_customer.first_name'],
                                    { autoComplete: 'off' },
                                )}
                                {textField(
                                    'nc-last_name',
                                    t('customers.fields.last_name'),
                                    data.new_customer.last_name,
                                    (v) => setNewCustomer({ last_name: v }),
                                    errors['new_customer.last_name'],
                                    { autoComplete: 'off' },
                                )}
                                {textField(
                                    'nc-phone',
                                    t('customers.fields.phone'),
                                    data.new_customer.phone,
                                    (v) => setNewCustomer({ phone: v }),
                                    errors['new_customer.phone'],
                                    { type: 'tel', autoComplete: 'off' },
                                )}
                                {textField(
                                    'nc-email',
                                    t('customers.fields.email'),
                                    data.new_customer.email,
                                    (v) => setNewCustomer({ email: v }),
                                    errors['new_customer.email'],
                                    { type: 'email', autoComplete: 'off' },
                                )}
                                {textField(
                                    'nc-company_name',
                                    t('customers.fields.company_name'),
                                    data.new_customer.company_name,
                                    (v) => setNewCustomer({ company_name: v }),
                                    errors['new_customer.company_name'],
                                    { autoComplete: 'off' },
                                    'sm:col-span-2',
                                )}
                            </div>

                            <PhoneMatchCard
                                matches={phoneMatch.matches}
                                onUse={(match) =>
                                    match.option &&
                                    chooseCustomer(
                                        match.option,
                                        match.tenant_at?.property_id,
                                    )
                                }
                                onDifferent={phoneMatch.setDifferent}
                            />
                            {newMatches.length > 0 &&
                                phoneMatch.matches.length === 0 &&
                                !phoneMatch.isDifferent && (
                                    <ul
                                        className="divide-y rounded-md border"
                                        data-test="new-customer-matches"
                                    >
                                        {newMatches.map((c) => (
                                            <li key={c.id}>
                                                <button
                                                    type="button"
                                                    className="flex min-h-12 w-full flex-col items-start px-3 py-2 text-left hover:bg-muted/50"
                                                    onClick={() =>
                                                        chooseCustomer(c)
                                                    }
                                                >
                                                    <span className="font-medium">
                                                        {c.display_name}
                                                    </span>
                                                    <span className="text-xs text-muted-foreground">
                                                        {[
                                                            c.phone &&
                                                                phoneText(
                                                                    c.phone,
                                                                ),
                                                            c.properties[0]
                                                                ?.full_address,
                                                        ]
                                                            .filter(Boolean)
                                                            .join(' · ')}
                                                    </span>
                                                </button>
                                            </li>
                                        ))}
                                    </ul>
                                )}

                            <FormField
                                id="nc-notes"
                                label={t('customers.fields.notes')}
                                hint={t('customers.about_hint')}
                                error={errors['new_customer.notes']}
                            >
                                <Textarea
                                    id="nc-notes"
                                    rows={3}
                                    maxLength={10000}
                                    value={data.new_customer.notes}
                                    onChange={(e) =>
                                        setNewCustomer({
                                            notes: e.target.value,
                                        })
                                    }
                                />
                            </FormField>

                            <h3 className="text-sm font-semibold">
                                {t('jobs.payer.job_site')}
                            </h3>
                            <div className="grid gap-4 sm:grid-cols-2">
                                <FormField
                                    id="nc-line1"
                                    label={t('properties.fields.line1')}
                                    error={
                                        errors['new_customer.property.line1']
                                    }
                                    className="sm:col-span-2"
                                >
                                    <AddressAutocomplete
                                        id="nc-line1"
                                        autoComplete="off"
                                        value={data.new_customer.property.line1}
                                        country={
                                            data.new_customer.property.country
                                        }
                                        onChange={(v) =>
                                            setNewAddress({ line1: v })
                                        }
                                        onPick={(address) =>
                                            setNewAddress(
                                                {
                                                    ...address,
                                                    unit:
                                                        address.unit ??
                                                        data.new_customer
                                                            .property.unit,
                                                },
                                                true,
                                            )
                                        }
                                    />
                                </FormField>
                                {textField(
                                    'nc-unit',
                                    t('properties.fields.unit'),
                                    data.new_customer.property.unit,
                                    (v) => setNewAddress({ unit: v }),
                                    errors['new_customer.property.unit'],
                                )}
                                {textField(
                                    'nc-city',
                                    t('properties.fields.city'),
                                    data.new_customer.property.city,
                                    (v) => setNewAddress({ city: v }),
                                    errors['new_customer.property.city'],
                                )}
                                {textField(
                                    'nc-postal_code',
                                    auth.company?.address.postal_label ??
                                        t('properties.fields.postal_code'),
                                    data.new_customer.property.postal_code,
                                    (v) => setNewAddress({ postal_code: v }),
                                    errors['new_customer.property.postal_code'],
                                )}
                                {textField(
                                    'nc-gate_code',
                                    t('properties.fields.gate_code'),
                                    data.new_customer.property.gate_code,
                                    (v) => setNewAddress({ gate_code: v }),
                                    errors['new_customer.property.gate_code'],
                                )}
                            </div>

                            <Button
                                type="button"
                                variant="outline"
                                onClick={() =>
                                    form.setData('new_customer_mode', false)
                                }
                            >
                                <Search /> {t('jobs.form.existing_customer')}
                            </Button>
                        </div>
                    ) : (
                        <div className="space-y-3">
                            <FormField
                                id="customer-search"
                                label={t('jobs.form.find_customer')}
                                hint={t('jobs.form.find_customer_hint')}
                                error={errors.customer_id}
                            >
                                <Input
                                    id="customer-search"
                                    type="search"
                                    autoComplete="off"
                                    autoFocus
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                />
                            </FormField>

                            {searching && (
                                <p className="text-sm text-muted-foreground">
                                    {t('jobs.form.searching')}
                                </p>
                            )}

                            {results && (
                                <ul className="divide-y rounded-md border">
                                    {results.map((c) => (
                                        <li key={c.id}>
                                            <button
                                                type="button"
                                                className="flex min-h-12 w-full flex-col items-start px-3 py-2 text-left hover:bg-muted/50"
                                                onClick={() =>
                                                    chooseCustomer(c)
                                                }
                                            >
                                                <span className="font-medium">
                                                    {c.display_name}
                                                </span>
                                                <span className="text-xs text-muted-foreground">
                                                    {[
                                                        c.phone &&
                                                            phoneText(c.phone),
                                                        c.properties[0]
                                                            ?.full_address,
                                                    ]
                                                        .filter(Boolean)
                                                        .join(' · ')}
                                                </span>
                                            </button>
                                        </li>
                                    ))}
                                    {results.length === 0 && (
                                        <li className="p-3 text-sm text-muted-foreground">
                                            {t('jobs.form.no_customers_found')}
                                        </li>
                                    )}
                                </ul>
                            )}

                            <Button
                                type="button"
                                variant="outline"
                                onClick={startNewCustomer}
                            >
                                <UserPlus /> {t('jobs.form.new_customer')}
                            </Button>
                        </div>
                    )}

                    {/* Before the customer is chosen: an address typed here starts a new customer with it. */}
                    {!customer && !data.new_customer_mode && (
                        <FormField
                            id="job-site"
                            label={t('jobs.payer.job_site')}
                        >
                            <AddressAutocomplete
                                id="job-site"
                                autoComplete="off"
                                value={data.new_customer.property.line1}
                                country={data.new_customer.property.country}
                                onChange={(v) => setNewAddress({ line1: v })}
                                onPick={(address) => {
                                    setNewAddress(address, true);
                                    startNewCustomer();
                                }}
                                onBlur={() => {
                                    if (
                                        data.new_customer.property.line1.trim()
                                    ) {
                                        startNewCustomer();
                                    }
                                }}
                            />
                        </FormField>
                    )}

                    {customer && (
                        <FormField
                            id="property_id"
                            label={t('jobs.payer.job_site')}
                            error={errors.property_id}
                        >
                            <NativeSelect
                                id="property_id"
                                value={
                                    data.new_property
                                        ? 'new'
                                        : (data.property_id ?? '')
                                }
                                onChange={(e) =>
                                    e.target.value === 'new'
                                        ? form.setData((d) => ({
                                              ...d,
                                              new_property: {
                                                  ...emptyAddress(country),
                                                  gate_code: '',
                                              },
                                              occupant: noTenant,
                                              appliances: unlinked(
                                                  d.appliances,
                                              ),
                                          }))
                                        : form.setData((d) => ({
                                              ...d,
                                              new_property: null,
                                              property_id: Number(
                                                  e.target.value,
                                              ),
                                              // Another address: its own tenant.
                                              occupant: tenantOf(
                                                  customer.properties.find(
                                                      (p) =>
                                                          p.id ===
                                                          Number(
                                                              e.target.value,
                                                          ),
                                                  )?.occupant,
                                                  auth.company?.country ?? 'US',
                                              ),
                                              appliances: unlinked(
                                                  d.appliances,
                                              ),
                                              address_edit: editing
                                                  ? (customer.properties.find(
                                                        (p) =>
                                                            p.id ===
                                                            Number(
                                                                e.target.value,
                                                            ),
                                                    )?.address ?? null)
                                                  : null,
                                          }))
                                }
                            >
                                {customer.properties.length === 0 && (
                                    <option value="">—</option>
                                )}
                                {customer.properties.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {[
                                            p.label,
                                            p.full_address ||
                                                t('jobs.quick.address_pending'),
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </option>
                                ))}
                                {!editing && (
                                    <option value="new">
                                        + {t('customers.match.add_address')}
                                    </option>
                                )}
                            </NativeSelect>
                        </FormField>
                    )}
                    {customer && data.new_property && (
                        <div data-test="job-new-address">
                            <AddressEntry
                                id="job-new-address"
                                label={t('customers.match.add_address')}
                                value={data.new_property}
                                errors={errors}
                                errorPrefix="new_property."
                                onChange={(patch) =>
                                    data.new_property &&
                                    form.setData('new_property', {
                                        ...data.new_property,
                                        ...patch,
                                    })
                                }
                                withBuzzer
                            />
                        </div>
                    )}
                    {customer && !editing && (
                        <PreviousJobs
                            jobs={customer.previous_jobs ?? []}
                            propertyId={data.property_id}
                        />
                    )}

                    {/* The address can be added or corrected here (e.g. a booking taken without one). */}
                    {customer &&
                        data.address_edit &&
                        !addressOpen &&
                        !Object.keys(errors).some((key) =>
                            key.startsWith('address_edit'),
                        ) && (
                            <Button
                                type="button"
                                variant="tertiary"
                                size="sm"
                                className="w-fit"
                                onClick={() => setAddressOpen(true)}
                                data-test="edit-address"
                            >
                                <Pencil /> {t('jobs.form.edit_address')}
                            </Button>
                        )}
                    {customer &&
                        data.address_edit &&
                        (addressOpen ||
                            Object.keys(errors).some((key) =>
                                key.startsWith('address_edit'),
                            )) && (
                            <div className="grid gap-4 sm:grid-cols-2">
                                <FormField
                                    id="ae-line1"
                                    label={t('properties.fields.line1')}
                                    error={errors['address_edit.line1']}
                                    className="sm:col-span-2"
                                >
                                    <AddressAutocomplete
                                        id="ae-line1"
                                        autoComplete="off"
                                        value={data.address_edit.line1}
                                        country={data.address_edit.country}
                                        onChange={(v) =>
                                            setAddressEdit({ line1: v })
                                        }
                                        onPick={(address) =>
                                            setAddressEdit(
                                                {
                                                    ...address,
                                                    unit:
                                                        address.unit ??
                                                        data.address_edit
                                                            ?.unit ??
                                                        '',
                                                },
                                                true,
                                            )
                                        }
                                    />
                                </FormField>
                                {textField(
                                    'ae-unit',
                                    t('properties.fields.unit'),
                                    data.address_edit.unit,
                                    (v) => setAddressEdit({ unit: v }),
                                    errors['address_edit.unit'],
                                )}
                                {textField(
                                    'ae-city',
                                    t('properties.fields.city'),
                                    data.address_edit.city,
                                    (v) => setAddressEdit({ city: v }),
                                    errors['address_edit.city'],
                                )}
                                {textField(
                                    'ae-postal_code',
                                    auth.company?.address.postal_label ??
                                        t('properties.fields.postal_code'),
                                    data.address_edit.postal_code,
                                    (v) => setAddressEdit({ postal_code: v }),
                                    errors['address_edit.postal_code'],
                                )}
                            </div>
                        )}

                    {/* "Bill to" right under the job site address, then "Billing address". */}
                    <PayerFields
                        id="job"
                        role={data.customer_role}
                        value={data.bill_to}
                        onChange={(bill_to) => {
                            payerChanged.current = true;
                            form.setData('bill_to', bill_to);
                        }}
                        siteAddress={
                            property?.full_address ??
                            data.new_customer.property.line1
                        }
                        customerBilling={customer?.billing}
                        errors={errors}
                    />

                    {/* The tenant of the address, filled in by itself; a tenant who calls is that tenant already. */}
                    {data.customer_role === 'owner' && (
                        <div
                            className="flex flex-col"
                            data-test="job-form-tenant"
                        >
                            <TenantFields
                                id="job-tenant"
                                value={data.occupant}
                                onChange={(patch) =>
                                    form.setData('occupant', {
                                        ...data.occupant,
                                        ...patch,
                                    })
                                }
                                errors={errors}
                                country={country}
                            />
                        </div>
                    )}
                </section>

                {/* Edit job: everyone who goes, with ticks (a new job has them with its time below). */}
                {editing &&
                    job?.technician_ids != null &&
                    !auth.company?.works_alone && (
                        <fieldset
                            className="space-y-2 rounded-lg border p-4"
                            data-test="job-form-technicians"
                        >
                            <legend className="sr-only">
                                {t('jobs.technicians')}
                            </legend>
                            <h2 className="text-base font-medium">
                                {t('jobs.technicians')}
                            </h2>
                            <div className="grid gap-2 sm:grid-cols-2">
                                {assignableUsers.map((u) => (
                                    <label
                                        key={u.id}
                                        className="flex min-h-11 items-center gap-3 rounded-md border px-3 py-2 text-sm"
                                    >
                                        <Checkbox
                                            checked={data.technician_ids.includes(
                                                u.id,
                                            )}
                                            onCheckedChange={(c) => {
                                                techniciansChanged.current = true;
                                                form.setData(
                                                    'technician_ids',
                                                    c === true
                                                        ? [
                                                              ...data.technician_ids,
                                                              u.id,
                                                          ]
                                                        : data.technician_ids.filter(
                                                              (id) =>
                                                                  id !== u.id,
                                                          ),
                                                );
                                            }}
                                        />
                                        {u.name}
                                    </label>
                                ))}
                            </div>
                            <p className="text-xs text-muted-foreground">
                                {t('jobs.technicians_hint')}
                            </p>
                            <InputError message={errors.technician_ids} />
                        </fieldset>
                    )}

                {/* Appliances (appliance repair vertical only) */}
                {tracksAppliances && (customer || data.new_customer_mode) && (
                    <section className="space-y-3 rounded-lg border p-4">
                        <h2 className="text-base font-medium">
                            {t('jobs.sections.appliances')}
                        </h2>

                        <ApplianceCards
                            label={t('jobs.sections.appliances')}
                            options={applianceTypes}
                            value={data.appliances}
                            onChange={(value) =>
                                form.setData('appliances', value)
                            }
                            manufacturers={manufacturers}
                            idPrefix="job-appliance"
                            error={
                                errors.appliances ??
                                Object.entries(errors).find(([key]) =>
                                    key.startsWith('appliances.'),
                                )?.[1]
                            }
                        />
                    </section>
                )}

                {/* Job details */}
                <section className="grid gap-4 rounded-lg border p-4 sm:grid-cols-2">
                    <h2 className="text-base font-medium sm:col-span-2">
                        {t('jobs.sections.job')}
                    </h2>
                    {/* Job type (what kind of work) and visit reason (why we go) side by side (UX-REDESIGN §7.2). */}
                    <FormField
                        id="job_type"
                        label={t('jobs.fields.job_type')}
                        hint={t('jobs.form.job_type_hint')}
                        error={errors.job_type}
                        className="sm:col-span-2"
                    >
                        <NativeSelect
                            id="job_type"
                            value={data.job_type}
                            onChange={(e) =>
                                form.setData('job_type', e.target.value)
                            }
                        >
                            {jobTypes.map((o) => (
                                <option key={o.value} value={o.value}>
                                    {o.label}
                                </option>
                            ))}
                        </NativeSelect>
                    </FormField>
                    {auth.company?.vertical !== 'handyman' && (
                        <fieldset className="space-y-2 sm:col-span-2">
                            <legend className="text-sm font-medium">
                                {t('jobs.fields.visit_reason')}
                            </legend>
                            <p className="mb-2 text-xs text-muted-foreground">
                                {t('jobs.form.visit_reason_hint')}
                            </p>
                            <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                                {visitTypes.map((o) => (
                                    <Button
                                        key={o.value}
                                        type="button"
                                        variant={
                                            data.visit_type === o.value
                                                ? 'default'
                                                : 'outline'
                                        }
                                        className="h-auto min-h-11 whitespace-normal"
                                        onClick={() =>
                                            form.setData('visit_type', o.value)
                                        }
                                    >
                                        {o.label}
                                    </Button>
                                ))}
                            </div>
                            <InputError message={errors.visit_type} />
                        </fieldset>
                    )}
                    {followsUp && (
                        <FormField
                            id="previous_job_id"
                            label={t('jobs.previous_job')}
                            error={errors.previous_job_id}
                            className="sm:col-span-2"
                        >
                            <NativeSelect
                                id="previous_job_id"
                                value={data.previous_job_id ?? ''}
                                onChange={(e) =>
                                    choosePreviousJob(e.target.value)
                                }
                            >
                                <option value="">
                                    {t('jobs.pick_previous_job')}
                                </option>
                                {earlierJobs.map((j) => (
                                    <option key={j.id} value={j.id}>
                                        {[
                                            `#${j.number}`,
                                            j.status_label,
                                            j.appliances,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </option>
                                ))}
                            </NativeSelect>
                        </FormField>
                    )}
                    {warranties && (
                        <div className="space-y-2 rounded-md border p-3 text-sm sm:col-span-2">
                            <p className="font-medium">
                                {t('jobs.callback.warranties', {
                                    number: warranties.number,
                                    date: time.dateOnly(warranties.date),
                                })}
                            </p>
                            {warranties.lines.length === 0 ? (
                                <p className="text-muted-foreground">
                                    {t('jobs.callback.no_lines')}
                                </p>
                            ) : (
                                <ul className="space-y-1">
                                    {warranties.lines.map((line) => (
                                        <li
                                            key={line.item_id}
                                            className="flex justify-between gap-2"
                                        >
                                            <span className="min-w-0 truncate">
                                                {line.description}
                                            </span>
                                            <span
                                                className={
                                                    line.active
                                                        ? 'shrink-0 text-emerald-700'
                                                        : 'shrink-0 text-muted-foreground'
                                                }
                                            >
                                                {line.ends_on
                                                    ? t(
                                                          line.active
                                                              ? 'jobs.callback.covered'
                                                              : 'jobs.callback.expired',
                                                          {
                                                              date: time.dateOnly(
                                                                  line.ends_on,
                                                              ),
                                                          },
                                                      )
                                                    : t('jobs.callback.none')}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            <p className="text-xs text-muted-foreground">
                                {t('jobs.callback.free_hint')}
                            </p>
                        </div>
                    )}
                    {data.visit_type === 'return_visit' && (
                        <fieldset className="space-y-2 sm:col-span-2">
                            <legend className="text-sm font-medium">
                                {t('jobs.bring.title')}
                            </legend>
                            <p className="text-xs text-muted-foreground">
                                {t('jobs.bring.hint')}
                            </p>
                            {data.bring_items.map((item, i) => (
                                <div
                                    key={i}
                                    className="grid grid-cols-[1fr_5rem_auto] gap-2"
                                >
                                    <Input
                                        aria-label={t('jobs.bring.item')}
                                        placeholder={t('jobs.bring.item')}
                                        value={item.description}
                                        maxLength={255}
                                        onChange={(e) =>
                                            setBring(i, {
                                                description: e.target.value,
                                            })
                                        }
                                    />
                                    <Input
                                        aria-label={t('jobs.bring.qty')}
                                        inputMode="decimal"
                                        value={item.quantity}
                                        onChange={(e) =>
                                            setBring(i, {
                                                quantity: e.target.value,
                                            })
                                        }
                                    />
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        className="size-10"
                                        aria-label={t('jobs.bring.remove')}
                                        onClick={() =>
                                            form.setData(
                                                'bring_items',
                                                data.bring_items.filter(
                                                    (_, j) => j !== i,
                                                ),
                                            )
                                        }
                                    >
                                        <Trash2 />
                                    </Button>
                                    <InputError
                                        className="col-span-3"
                                        message={
                                            errors[
                                                `bring_items.${i}.description`
                                            ]
                                        }
                                    />
                                </div>
                            ))}
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                    form.setData('bring_items', [
                                        ...data.bring_items,
                                        { description: '', quantity: '1' },
                                    ])
                                }
                            >
                                <Plus /> {t('jobs.bring.add')}
                            </Button>
                        </fieldset>
                    )}
                    {brands.length > 1 || errors.brand_id ? (
                        <FormField
                            id="brand_id"
                            label={t('jobs.fields.brand')}
                            error={errors.brand_id}
                        >
                            <NativeSelect
                                id="brand_id"
                                value={data.brand_id}
                                onChange={(e) =>
                                    form.setData('brand_id', e.target.value)
                                }
                            >
                                {brands.map((o) => (
                                    <option key={o.value} value={o.value}>
                                        {o.label}
                                    </option>
                                ))}
                            </NativeSelect>
                        </FormField>
                    ) : null}
                    <FormField
                        id="lead_source"
                        label={t('jobs.fields.lead_source')}
                        error={errors.lead_source}
                    >
                        <NativeSelect
                            id="lead_source"
                            value={data.lead_source}
                            onChange={(e) =>
                                form.setData('lead_source', e.target.value)
                            }
                        >
                            <option value="">—</option>
                            {leadSources.map((o) => (
                                <option key={o.value} value={o.value}>
                                    {o.label}
                                </option>
                            ))}
                        </NativeSelect>
                    </FormField>
                    {data.appliances.length === 0 && (
                        <FormField
                            id="description"
                            label={t('jobs.fields.description')}
                            hint={t('jobs.fields.description_hint')}
                            error={errors.description}
                            className="sm:col-span-2"
                        >
                            <Textarea
                                id="description"
                                rows={3}
                                value={data.description}
                                onChange={(e) =>
                                    form.setData('description', e.target.value)
                                }
                            />
                        </FormField>
                    )}
                    <FormField
                        id="notes"
                        label={t('jobs.fields.notes')}
                        error={errors.notes}
                        className="sm:col-span-2"
                    >
                        <Textarea
                            id="notes"
                            rows={2}
                            value={data.notes}
                            onChange={(e) =>
                                form.setData('notes', e.target.value)
                            }
                        />
                    </FormField>
                </section>

                {/* "+ Add part" (December 3 task): saved on the job, listed under Parts → To order. */}
                <section
                    className="space-y-3 rounded-lg border p-4"
                    data-test="job-parts"
                >
                    <h2 className="text-base font-medium">
                        {t('jobs.form.parts')}
                    </h2>
                    <BookingParts
                        value={data.parts}
                        onChange={(parts) => form.setData('parts', parts)}
                        {...(editing
                            ? {}
                            : {
                                  needParts: data.need_parts,
                                  onNeedPartsChange: (value: boolean) =>
                                      form.setData('need_parts', value),
                              })}
                    />
                    {errors.parts && <InputError message={errors.parts} />}
                </section>

                {/* When (UX-REDESIGN §7.2): day and arrival-window chips; "Later" = Needs scheduling. */}
                {!editing && (
                    <section
                        className="space-y-3 rounded-lg border p-4"
                        data-test="job-when"
                    >
                        <h2 className="text-base font-medium">
                            {t('jobs.quick.when')}
                        </h2>
                        <div className="flex items-center gap-2">
                            <button
                                type="button"
                                role="radio"
                                aria-checked={!data.add_visit}
                                className="da-chip da-press inline-flex h-11 shrink-0 items-center rounded-2xl px-4 text-sm font-semibold whitespace-nowrap"
                                onClick={() => form.setData('add_visit', false)}
                            >
                                {t('jobs.form.later')}
                            </button>
                            <DateChips
                                className="min-w-0 flex-1"
                                label={t('jobs.quick.day')}
                                today={today}
                                value={data.add_visit ? data.visit.date : ''}
                                onChange={(date) => {
                                    const first = arrivalWindows.find(
                                        (w) =>
                                            date !== today || w.start > nowTime,
                                    );
                                    form.setData((d) => ({
                                        ...d,
                                        add_visit: true,
                                        visit: {
                                            ...d.visit,
                                            date,
                                            ...(first && !customTime
                                                ? {
                                                      start_time: first.start,
                                                      end_time: first.end,
                                                  }
                                                : {}),
                                        },
                                    }));
                                }}
                            />
                        </div>
                        {!data.add_visit && (
                            <p className="text-sm text-muted-foreground">
                                {t('jobs.form.later_hint')}
                            </p>
                        )}
                        {data.add_visit && (
                            <>
                                {!customTime && (
                                    <TimeWindowChips
                                        label={t('jobs.quick.arrival_window')}
                                        windows={arrivalWindows}
                                        nowTime={
                                            data.visit.date === today
                                                ? nowTime
                                                : null
                                        }
                                        // Booking for today: "Now" first, from this minute for an hour.
                                        leading={
                                            data.visit.date === today
                                                ? {
                                                      value: 'now',
                                                      label: t(
                                                          'jobs.quick.now',
                                                      ),
                                                  }
                                                : undefined
                                        }
                                        value={
                                            arrivalWindows.some(
                                                (w) =>
                                                    w.start ===
                                                        data.visit.start_time &&
                                                    w.end ===
                                                        data.visit.end_time,
                                            )
                                                ? data.visit.start_time
                                                : data.visit.date === today &&
                                                    data.visit.start_time <=
                                                        nowTime &&
                                                    data.visit.end_time >
                                                        nowTime
                                                  ? 'now'
                                                  : null
                                        }
                                        onChange={(start) => {
                                            if (start === 'now') {
                                                const [h, m] = nowTime
                                                    .split(':')
                                                    .map(Number);
                                                const from =
                                                    Math.floor(
                                                        (h * 60 + m) / 5,
                                                    ) * 5;
                                                const to = Math.min(
                                                    from + 60,
                                                    23 * 60 + 59,
                                                );
                                                const hhmm = (v: number) =>
                                                    `${String(Math.floor(v / 60)).padStart(2, '0')}:${String(v % 60).padStart(2, '0')}`;
                                                setVisit({
                                                    start_time: hhmm(from),
                                                    end_time: hhmm(to),
                                                });

                                                return;
                                            }
                                            const w = arrivalWindows.find(
                                                (x) => x.start === start,
                                            );
                                            if (w) {
                                                setVisit({
                                                    start_time: w.start,
                                                    end_time: w.end,
                                                });
                                            }
                                        }}
                                    />
                                )}
                                <button
                                    type="button"
                                    className="min-h-11 text-sm font-medium text-link"
                                    onClick={() => {
                                        // Own time: the duration follows the window (8:00–10:00 → 120).
                                        if (!customTime) {
                                            setVisit(
                                                withWindowDuration(
                                                    data.visit,
                                                    {},
                                                ),
                                            );
                                        }
                                        setCustomTime(!customTime);
                                    }}
                                >
                                    {t(
                                        customTime
                                            ? 'jobs.form.use_windows'
                                            : 'jobs.quick.custom_time',
                                    )}
                                </button>
                                <VisitFields
                                    value={data.visit}
                                    onChange={setVisit}
                                    errors={errors}
                                    errorPrefix="visit."
                                    assignableUsers={assignableUsers}
                                    hideTimes={
                                        !customTime &&
                                        !errors['visit.date'] &&
                                        !errors['visit.start_time'] &&
                                        !errors['visit.end_time']
                                    }
                                />
                            </>
                        )}
                    </section>
                )}

                <StickyActionBar>
                    <Button
                        type="submit"
                        size="lg"
                        disabled={form.processing}
                        loading={form.processing}
                        data-test="job-form-save"
                    >
                        {t('common.save')}
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="lg"
                        className="md:order-first"
                        onClick={() =>
                            router.visit((job ? show(job.id) : index()).url)
                        }
                    >
                        {t('common.cancel')}
                    </Button>
                </StickyActionBar>
            </form>
            <PhoneMatchDialog
                open={asking !== null}
                matches={asking ?? []}
                onClose={() => setAsking(null)}
                onUse={(match) =>
                    match.option &&
                    save({
                        choice: match.option,
                        at: match.tenant_at?.property_id,
                    })
                }
                onDifferent={() => save('different')}
                busy={form.processing}
            />
        </>
    );
}

JobForm.layout = {
    breadcrumbs: [{ title: 'jobs.title', href: index() }],
};
