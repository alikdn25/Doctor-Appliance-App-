import { router, usePage } from '@inertiajs/react';
import {
    Check,
    Package,
    Pencil,
    Plus,
    Sparkles,
    Trash2,
    X,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import {
    AddressEntry,
    addressComplete,
    emptyAddress,
} from '@/components/customers/address-entry';
import type { AddressData } from '@/components/customers/address-entry';
import { FormField } from '@/components/form-field';
import { TenantFields, tenantOf } from '@/components/jobs/tenant-fields';
import type { SavedTenant, TenantValue } from '@/components/jobs/tenant-fields';
import type { Assignable } from '@/components/jobs/types';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { PhoneInput } from '@/components/ui/phone-input';
import { TimeSelect, windowEnd } from '@/components/ui/time-select';
import { MicButton } from '@/components/ui/mic-button';
import { NativeSelect } from '@/components/ui/native-select';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Textarea } from '@/components/ui/textarea';
import { sendJson } from '@/lib/http';
import {
    billToForRole,
    billToOfJob,
    PayerFields,
    RoleSwitch,
    spokenBillTo,
} from '@/components/jobs/payer-fields';
import type {
    CustomerRole,
    JobBillTo,
    SavedJobPayer,
    SpokenBillTo,
} from '@/components/jobs/payer-fields';
import { useTrans } from '@/lib/i18n';
import { formatPhone, isPossiblePhone } from '@/lib/phone';
import { cn } from '@/lib/utils';
import { details, quickEdit } from '@/routes/jobs';
import { destroy as destroyVisit } from '@/routes/visits';

export type JobEditCustomer = {
    type: string;
    first_name: string | null;
    last_name: string | null;
    company_name: string | null;
};

type Form = {
    first_name: string;
    last_name: string;
    company_name: string;
    phone: string;
    /** The customer's other phones, and those added here. */
    phones: { id: number | null; number: string }[];
    email: string;
    description: string;
    notes: string;
    unit: string;
    gate_code: string;
    /** The customer's address the job is at, or "new". */
    address: string;
    date: string;
    start_time: string;
    end_time: string;
    technician_ids: number[];
    notify: boolean;
};

/**
 * The pencil on the job page's customer card (owner's update, October 24): customer name, address, date, arrival
 * window and technician, then Save. "Notify client" (off by default) sends the updated confirmation after Save;
 * unticked, nothing is sent.
 */
/** An appliance as Edit by voice reads and returns it. */
export type VoiceAppliance = {
    type: string;
    brand: string | null;
    model: string | null;
    serial_number?: string | null;
    problem: string | null;
};

export function JobEditSheet({
    open,
    onOpenChange,
    jobId,
    customer,
    canRename,
    propertyId,
    currentAddress,
    site,
    otherAddresses,
    when,
    today,
    technicianIds,
    technicians,
    canNotify,
    removableVisitId = null,
    contact,
    focusQuickEdit = false,
    focusProblem = false,
    tenant = null,
    appliances = [],
    payer = null,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    jobId: number;
    customer: JobEditCustomer;
    canRename: boolean;
    propertyId: number;
    /** "" when the job has no address yet. */
    currentAddress: string;
    /** The fields of that address, to correct it in place. */
    site: AddressData;
    otherAddresses: { id: number; full_address: string }[];
    /** The booked time now; null when nothing is booked. */
    when: { date: string; start_time: string; end_time: string } | null;
    today: string;
    /** Everyone on the job. */
    technicianIds: number[];
    /** The people who can go on calls; null when the person may not change the technician (or works alone). */
    technicians: Assignable[] | null;
    /** A draft sends nothing until Finish booking: no box. */
    canNotify: boolean;
    /** The booked time that has not started yet: "Remove time" takes it off the schedule. */
    removableVisitId?: number | null;
    /** Phone, email, problem and notes, also changed by Quick edit. */
    contact: {
        phone: string;
        /** The customer's other phones. */
        phones: { id: number; number: string }[];
        email: string;
        description: string;
        notes: string;
    };
    /** Opened by "Edit by voice": the cursor goes to Quick edit. */
    focusQuickEdit?: boolean;
    /** Opened by the Problem card: the cursor goes to the problem field. */
    focusProblem?: boolean;
    /** The tenant saved at the job's address (December 7 task). */
    tenant?: SavedTenant;
    /** The job's appliances with their problems: Edit by voice can add, remove or change them (December 18 task). */
    appliances?: VoiceAppliance[];
    /** Who called, who pays and the billing address (December 23 task). */
    payer?: SavedJobPayer | null;
}) {
    const t = useTrans();
    const { auth } = usePage().props;
    const country = auth.company?.country ?? 'US';
    const business = customer.type !== 'residential';
    const initial = (): Form => ({
        first_name: customer.first_name ?? '',
        last_name: customer.last_name ?? '',
        company_name: customer.company_name ?? '',
        phone: formatPhone(contact.phone, country),
        phones: contact.phones.map((p) => ({
            id: p.id,
            number: formatPhone(p.number, country),
        })),
        email: contact.email,
        description: contact.description,
        notes: contact.notes,
        unit: site.unit,
        gate_code: site.gate_code ?? '',
        address: currentAddress ? String(propertyId) : 'new',
        date: when?.date ?? '',
        start_time: when?.start_time ?? '',
        end_time: when?.end_time ?? '',
        technician_ids: technicianIds,
        notify: false,
    });
    const [form, setForm] = useState<Form>(initial);
    const [address, setAddress] = useState<AddressData>(emptyAddress(country));
    // "Correct this address": the fields of the address the job is at; null = not opened.
    const [fixed, setFixed] = useState<AddressData | null>(null);
    const [occupant, setOccupant] = useState<TenantValue>(() =>
        tenantOf(tenant, country),
    );
    const [occupantChanged, setOccupantChanged] = useState(false);
    const changeOccupant = (patch: Partial<TenantValue>) => {
        setOccupant((o) => ({ ...o, ...patch }));
        setOccupantChanged(true);
    };
    const [role, setRole] = useState<CustomerRole>(payer?.role ?? 'owner');
    const [billTo, setBillTo] = useState<JobBillTo>(() =>
        billToOfJob(payer, country),
    );
    const [payerChanged, setPayerChanged] = useState(false);
    const changeRole = (next: CustomerRole) => {
        setRole(next);
        setBillTo((v) =>
            billToForRole(v, next, country, payer?.customer_billing),
        );
        setPayerChanged(true);
    };
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [quick, setQuick] = useState('');
    const [quickBusy, setQuickBusy] = useState(false);
    const [quickNote, setQuickNote] = useState<string | null>(null);
    // Fields Quick edit filled in: highlighted until the person saves.
    const [changed, setChanged] = useState<string[]>([]);
    // Edit by voice "need a part" (December 8 task): Need to order parts on Save, the part named to Parts → To order.
    const [needParts, setNeedParts] = useState<{
        parts: { name: string; part_number: string | null }[];
    } | null>(null);
    // Edit by voice changed the appliances (December 18 task): the whole new list, saved on Save.
    const [voiceAppliances, setVoiceAppliances] = useState<
        VoiceAppliance[] | null
    >(null);
    const quickRef = useRef<HTMLTextAreaElement>(null);
    const set = (patch: Partial<Form>) => setForm((f) => ({ ...f, ...patch }));
    const mark = (field: string) =>
        changed.includes(field)
            ? 'bg-amber-50 ring-2 ring-amber-400'
            : undefined;

    useEffect(() => {
        if (open) {
            setForm(initial());
            setAddress(emptyAddress(country));
            setFixed(null);
            setOccupant(tenantOf(tenant, country));
            setOccupantChanged(false);
            setRole(payer?.role ?? 'owner');
            setBillTo(billToOfJob(payer, country));
            setPayerChanged(false);
            setErrors({});
            setQuick('');
            setQuickNote(null);
            setChanged([]);
            setNeedParts(null);
            setVoiceAppliances(null);
            if (focusQuickEdit) {
                window.setTimeout(() => quickRef.current?.focus(), 150);
            } else if (focusProblem) {
                window.setTimeout(() => {
                    const field = document.getElementById(
                        'edit-problem',
                    ) as HTMLTextAreaElement | null;
                    field?.focus();
                    field?.setSelectionRange(
                        field.value.length,
                        field.value.length,
                    );
                }, 150);
            }
        }
        // Reset only when the sheet opens.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const newAddress = form.address === 'new';
    const onSite = !newAddress && form.address === String(propertyId);

    // Quick edit: the AI returns only the fields named in the text; they are filled in and highlighted. Nothing is
    // saved until Save.
    const applyQuick = async () => {
        if (quick.trim() === '' || quickBusy) return;
        setQuickBusy(true);
        setQuickNote(null);
        try {
            const response = await sendJson(quickEdit(jobId).url, 'POST', {
                text: quick,
                current: {
                    date: form.date,
                    start_time: form.start_time,
                    end_time: form.end_time,
                    technician:
                        technicians
                            ?.filter((p) => form.technician_ids.includes(p.id))
                            .map((p) => p.name)
                            .join(', ') ?? '',
                    first_name: form.first_name,
                    last_name: form.last_name,
                    phone: form.phone,
                    email: form.email,
                    address: currentAddress,
                    problem: form.description,
                    notes: form.notes,
                    appliances: JSON.stringify(
                        (voiceAppliances ?? appliances).map((a) => ({
                            type: a.type,
                            brand: a.brand ?? '',
                            model: a.model ?? '',
                            problem: a.problem ?? '',
                        })),
                    ),
                },
            });
            const body = (await response.json()) as {
                changes?: Record<string, unknown>;
                message?: string;
            };
            const changes = body.changes ?? {};
            if (!response.ok || Object.keys(changes).length === 0) {
                setQuickNote(
                    body.message ?? t('automation.quick_edit.not_understood'),
                );

                return;
            }
            const patch: Partial<Form> = {};
            const touched: string[] = [];
            const put = (key: keyof Form, value: unknown) => {
                if (typeof value === 'string') {
                    (patch as Record<string, string>)[key] = value;
                    touched.push(key);
                }
            };
            put('date', changes.date);
            put('start_time', changes.start_time);
            put('end_time', changes.end_time);
            if (technicians !== null && Array.isArray(changes.technician_ids)) {
                patch.technician_ids = changes.technician_ids as number[];
                touched.push('technician_ids');
            }
            const spokenRole =
                changes.customer_role === 'tenant' ||
                changes.customer_role === 'owner'
                    ? (changes.customer_role as CustomerRole)
                    : null;
            if (spokenRole) {
                changeRole(spokenRole);
                touched.push('customer_role');
            }
            if (changes.bill_to) {
                setBillTo(
                    spokenBillTo(
                        changes.bill_to as SpokenBillTo,
                        country,
                        payer?.customer_billing,
                    ),
                );
                setPayerChanged(true);
                touched.push('bill_to');
            }
            if (canRename) {
                put('first_name', changes.first_name);
                put('last_name', changes.last_name);
                put('phone', changes.phone);
                put('email', changes.email);
            }
            put('description', changes.problem);
            put('notes', changes.notes);
            if (typeof changes.address === 'string') {
                patch.address = 'new';
                setAddress((a) => ({ ...a, line1: changes.address as string }));
                touched.push('address');
            }
            if (Array.isArray(changes.appliances)) {
                setVoiceAppliances(changes.appliances as VoiceAppliance[]);
                touched.push('appliances');
            }
            if (changes.need_parts === true) {
                setNeedParts({
                    parts: Array.isArray(changes.parts)
                        ? (changes.parts as {
                              name: string;
                              part_number: string | null;
                          }[])
                        : [],
                });
                touched.push('need_parts');
            }
            set(patch);
            setChanged(touched);
            setQuickNote(t('automation.quick_edit.filled'));
        } catch {
            setQuickNote(t('automation.inbox.failed'));
        } finally {
            setQuickBusy(false);
        }
    };
    const removeTime = () => {
        if (
            removableVisitId === null ||
            !window.confirm(t('jobs.confirm_delete_visit'))
        )
            return;
        router.delete(destroyVisit(removableVisitId).url, {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        });
    };
    const submit = (event: FormEvent) => {
        event.preventDefault();
        const data: Record<string, unknown> = {
            notify: canNotify && form.notify,
        };
        if (canRename) {
            if (business) {
                data.company_name = form.company_name;
            } else {
                data.first_name = form.first_name;
                data.last_name = form.last_name;
            }
            if (form.phone !== formatPhone(contact.phone, country)) {
                data.phone = form.phone;
            }
            const phones = form.phones.filter((p) => {
                const before = contact.phones.find((x) => x.id === p.id);

                return before
                    ? formatPhone(before.number, country) !== p.number
                    : p.number.trim() !== '';
            });
            if (phones.length > 0) data.phones = phones;
            if (form.email !== contact.email) data.email = form.email;
        }
        if (form.description !== contact.description) {
            data.description = form.description;
        }
        if (form.notes !== contact.notes) data.notes = form.notes;
        if (newAddress) {
            if (addressComplete(address)) {
                Object.assign(data, address, { address: 'new' });
            }
        } else {
            data.property_id = Number(form.address);
            if (onSite && fixed && addressComplete(fixed)) {
                Object.assign(data, fixed, { address: 'current' });
            } else if (onSite && form.unit !== site.unit) {
                data.unit = form.unit;
            }
        }
        // The buzzer of the address the job is at, or of the new one.
        if (newAddress ? form.gate_code !== '' : onSite) {
            if (form.gate_code !== (site.gate_code ?? '') || newAddress) {
                data.gate_code = form.gate_code;
            }
        }
        if (form.date || form.start_time || form.end_time) {
            Object.assign(data, {
                date: form.date,
                start_time: form.start_time,
                end_time: form.end_time,
            });
        }
        // The tenant goes only when changed here (kept with the address).
        if (occupantChanged && role === 'owner') data.occupant = occupant;
        if (payerChanged) {
            data.customer_role = role;
            data.bill_to = billTo;
        }
        if (voiceAppliances) {
            data.appliances = voiceAppliances.map((a) => ({
                type: a.type,
                manufacturer: a.brand,
                model_number: a.model,
                serial_number: a.serial_number ?? null,
                problem: a.problem,
            }));
        }
        if (needParts) {
            data.need_parts = true;
            data.new_parts = needParts.parts;
        }
        if (technicians !== null) {
            data.technician_ids = form.technician_ids;
        }

        setBusy(true);
        router.put(details(jobId).url, data as never, {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
            onError: (e) => setErrors(e),
            onFinish: () => setBusy(false),
        });
    };

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent
                side="bottom"
                className="mx-auto flex max-h-[90dvh] max-w-xl flex-col gap-3 overflow-y-auto rounded-t-3xl p-4 pb-[calc(1rem+env(safe-area-inset-bottom))]"
                data-test="job-edit-sheet"
                // No keyboard on open: the person taps the field they want to change.
                onOpenAutoFocus={(event) => event.preventDefault()}
            >
                <SheetHeader className="p-0 pr-8">
                    <SheetTitle>{t('jobs.details.edit')}</SheetTitle>
                    <SheetDescription className="sr-only">
                        {t('jobs.details.edit')}
                    </SheetDescription>
                </SheetHeader>
                <form onSubmit={submit} className="space-y-4">
                    <div
                        className="space-y-2 rounded-2xl border border-violet-200 bg-violet-50/60 p-3"
                        data-test="quick-edit"
                    >
                        <label
                            htmlFor="quick-edit"
                            className="text-sm font-semibold"
                        >
                            {t('automation.quick_edit.label')}
                        </label>
                        <div className="flex items-end gap-2">
                            <Textarea
                                voice={false}
                                ref={quickRef}
                                id="quick-edit"
                                value={quick}
                                rows={2}
                                maxLength={2000}
                                placeholder={t(
                                    'automation.quick_edit.placeholder',
                                )}
                                onChange={(e) => setQuick(e.target.value)}
                                className="min-w-0 flex-1 bg-white"
                            />
                            <MicButton value={quick} onChange={setQuick} />
                        </div>
                        <Button
                            type="button"
                            variant="outline"
                            className="w-full"
                            loading={quickBusy}
                            disabled={quick.trim() === ''}
                            onClick={() => void applyQuick()}
                            data-test="quick-edit-apply"
                        >
                            <Sparkles /> {t('automation.quick_edit.apply')}
                        </Button>
                        {quickNote && (
                            <p
                                role="status"
                                className="text-sm text-violet-800"
                            >
                                {quickNote}
                            </p>
                        )}
                        {needParts && (
                            <div
                                className="flex min-h-11 items-center gap-2 rounded-2xl bg-amber-100 px-3 text-sm font-semibold text-amber-900"
                                data-test="edit-need-parts"
                            >
                                <Package className="size-5 shrink-0" />
                                <span className="flex-1">
                                    {t('jobs.parts_booking.status')}
                                    {needParts.parts.length > 0 &&
                                        ` · ${needParts.parts
                                            .map((p) =>
                                                [p.name, p.part_number]
                                                    .filter(Boolean)
                                                    .join(' '),
                                            )
                                            .join(', ')}`}
                                </span>
                                <button
                                    type="button"
                                    className="flex size-11 shrink-0 items-center justify-center rounded-full"
                                    aria-label={t(
                                        'jobs.parts_booking.status_remove',
                                    )}
                                    onClick={() => setNeedParts(null)}
                                >
                                    <X className="size-5" />
                                </button>
                            </div>
                        )}
                    </div>
                    <RoleSwitch
                        value={role}
                        onChange={changeRole}
                        className={mark('customer_role')}
                    />
                    {canRename &&
                        (business ? (
                            <FormField
                                id="edit-company-name"
                                label={t('jobs.details.name')}
                                error={errors.company_name ?? errors.first_name}
                            >
                                <Input
                                    id="edit-company-name"
                                    value={form.company_name}
                                    maxLength={255}
                                    onChange={(e) =>
                                        set({ company_name: e.target.value })
                                    }
                                />
                            </FormField>
                        ) : (
                            <div className="grid grid-cols-2 gap-3">
                                <FormField
                                    id="edit-first-name"
                                    label={t('customers.fields.first_name')}
                                    error={errors.first_name}
                                >
                                    <Input
                                        id="edit-first-name"
                                        className={mark('first_name')}
                                        value={form.first_name}
                                        maxLength={100}
                                        autoComplete="off"
                                        onChange={(e) =>
                                            set({ first_name: e.target.value })
                                        }
                                    />
                                </FormField>
                                <FormField
                                    id="edit-last-name"
                                    label={t('customers.fields.last_name')}
                                    error={errors.last_name}
                                >
                                    <Input
                                        id="edit-last-name"
                                        className={mark('last_name')}
                                        value={form.last_name}
                                        maxLength={100}
                                        autoComplete="off"
                                        onChange={(e) =>
                                            set({ last_name: e.target.value })
                                        }
                                    />
                                </FormField>
                            </div>
                        ))}

                    {canRename && (
                        <div className="grid grid-cols-2 gap-3">
                            <FormField
                                id="edit-phone"
                                label={t('customers.fields.phone')}
                                error={errors.phone}
                            >
                                <PhoneInput
                                    id="edit-phone"
                                    autoComplete="off"
                                    className={mark('phone')}
                                    country={country}
                                    value={form.phone}
                                    onChange={(phone) => set({ phone })}
                                />
                                {changed.includes('phone') &&
                                    form.phone !== '' &&
                                    !isPossiblePhone(form.phone, country) && (
                                        <p
                                            className="text-xs font-semibold text-amber-800"
                                            data-test="edit-phone-unsure"
                                        >
                                            {t('jobs.quick.phone_check')}
                                        </p>
                                    )}
                            </FormField>
                            <FormField
                                id="edit-email"
                                label={t('customers.fields.email')}
                                error={errors.email}
                            >
                                <Input
                                    id="edit-email"
                                    type="email"
                                    className={mark('email')}
                                    value={form.email}
                                    maxLength={255}
                                    onChange={(e) =>
                                        set({ email: e.target.value })
                                    }
                                />
                            </FormField>
                        </div>
                    )}

                    {canRename && (
                        <div className="space-y-2" data-test="edit-phones">
                            {form.phones.map((phone, i) => (
                                <PhoneInput
                                    key={phone.id ?? `new-${i}`}
                                    autoComplete="off"
                                    aria-label={t('customers.fields.phone')}
                                    country={country}
                                    value={phone.number}
                                    onChange={(number) =>
                                        set({
                                            phones: form.phones.map((p, j) =>
                                                j === i ? { ...p, number } : p,
                                            ),
                                        })
                                    }
                                />
                            ))}
                            {contact.phone !== '' && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    onClick={() =>
                                        set({
                                            phones: [
                                                ...form.phones,
                                                { id: null, number: '' },
                                            ],
                                        })
                                    }
                                    data-test="edit-add-phone"
                                >
                                    <Plus /> {t('customers.add_phone')}
                                </Button>
                            )}
                        </div>
                    )}

                    <FormField
                        id="edit-address"
                        label={t('jobs.payer.job_site')}
                        error={errors.property_id}
                    >
                        <NativeSelect
                            id="edit-address"
                            className={mark('address')}
                            value={form.address}
                            onChange={(e) => set({ address: e.target.value })}
                        >
                            {currentAddress && (
                                <option value={propertyId}>
                                    {currentAddress}
                                </option>
                            )}
                            {otherAddresses.map((other) => (
                                <option key={other.id} value={other.id}>
                                    {other.full_address}
                                </option>
                            ))}
                            <option value="new">
                                {t('jobs.details.address_new')}
                            </option>
                        </NativeSelect>
                    </FormField>
                    {newAddress && (
                        <AddressEntry
                            id="edit-new-address"
                            value={address}
                            errors={errors}
                            onChange={(patch) =>
                                setAddress((a) => ({ ...a, ...patch }))
                            }
                        />
                    )}
                    {onSite &&
                        (fixed ? (
                            <AddressEntry
                                id="edit-fix-address"
                                value={fixed}
                                errors={errors}
                                onChange={(patch) =>
                                    setFixed((a) => a && { ...a, ...patch })
                                }
                            />
                        ) : (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => {
                                    const { gate_code: _, ...rest } = site;
                                    setFixed({ ...rest, unit: form.unit });
                                }}
                                data-test="edit-fix-address-open"
                            >
                                <Pencil /> {t('jobs.details.address_correct')}
                            </Button>
                        ))}
                    {(onSite || newAddress) && (
                        <div className="grid grid-cols-2 gap-3">
                            {onSite && !fixed && (
                                <FormField
                                    id="edit-unit"
                                    label={t('properties.fields.unit')}
                                    error={errors.unit}
                                >
                                    <Input
                                        id="edit-unit"
                                        value={form.unit}
                                        maxLength={50}
                                        onChange={(e) =>
                                            set({ unit: e.target.value })
                                        }
                                    />
                                </FormField>
                            )}
                            <FormField
                                id="edit-gate-code"
                                label={t('properties.fields.gate_code')}
                                error={errors.gate_code}
                            >
                                <Input
                                    id="edit-gate-code"
                                    value={form.gate_code}
                                    maxLength={100}
                                    onChange={(e) =>
                                        set({ gate_code: e.target.value })
                                    }
                                />
                            </FormField>
                        </div>
                    )}
                    <PayerFields
                        id="edit"
                        role={role}
                        value={billTo}
                        onChange={(value) => {
                            setBillTo(value);
                            setPayerChanged(true);
                        }}
                        siteAddress={
                            newAddress
                                ? address.line1
                                : String(propertyId) === form.address
                                  ? currentAddress
                                  : otherAddresses.find(
                                        (o) => String(o.id) === form.address,
                                    )?.full_address
                        }
                        customerBilling={payer?.customer_billing}
                        errors={errors}
                        highlight={mark('bill_to')}
                    />
                    {role === 'owner' && (
                        <div className="flex flex-col">
                            <TenantFields
                                id="edit-tenant"
                                value={occupant}
                                onChange={changeOccupant}
                                errors={errors}
                                country={country}
                            />
                        </div>
                    )}

                    <fieldset className="space-y-2">
                        <legend className="text-sm font-medium">
                            {t('jobs.details.when')}
                        </legend>
                        <div className="grid grid-cols-[1.4fr_1fr_1fr] gap-2">
                            <FormField
                                id="edit-date"
                                label={t('jobs.visit_fields.date')}
                                error={errors.date}
                            >
                                <Input
                                    id="edit-date"
                                    className={mark('date')}
                                    type="date"
                                    min={when ? undefined : today}
                                    value={form.date}
                                    onChange={(e) =>
                                        set({ date: e.target.value })
                                    }
                                />
                            </FormField>
                            <FormField
                                id="edit-start"
                                label={t('jobs.visit_fields.start_time')}
                                error={errors.start_time}
                            >
                                <TimeSelect
                                    id="edit-start"
                                    className={mark('start_time')}
                                    value={form.start_time}
                                    onChange={(start) =>
                                        set({
                                            start_time: start,
                                            end_time: windowEnd(start),
                                        })
                                    }
                                />
                            </FormField>
                            <FormField
                                id="edit-end"
                                label={t('jobs.visit_fields.end_time')}
                                error={errors.end_time}
                            >
                                <TimeSelect
                                    id="edit-end"
                                    className={mark('end_time')}
                                    value={form.end_time}
                                    onChange={(end) => set({ end_time: end })}
                                />
                            </FormField>
                        </div>
                    </fieldset>

                    {technicians !== null && (
                        <fieldset
                            className={cn('space-y-2', mark('technician_ids'))}
                            data-test="edit-technicians"
                        >
                            <legend className="mb-2 text-sm font-medium">
                                {t('jobs.technicians')}
                            </legend>
                            <div className="grid gap-2 sm:grid-cols-2">
                                {technicians.map((person) => (
                                    <label
                                        key={person.id}
                                        className="da-card flex min-h-11 items-center gap-3 px-3 py-2 text-sm"
                                    >
                                        <Checkbox
                                            checked={form.technician_ids.includes(
                                                person.id,
                                            )}
                                            onCheckedChange={(checked) =>
                                                set({
                                                    technician_ids:
                                                        checked === true
                                                            ? [
                                                                  ...form.technician_ids,
                                                                  person.id,
                                                              ]
                                                            : form.technician_ids.filter(
                                                                  (id) =>
                                                                      id !==
                                                                      person.id,
                                                              ),
                                                })
                                            }
                                        />
                                        {person.name}
                                    </label>
                                ))}
                            </div>
                            <p className="text-xs text-muted-foreground">
                                {t('jobs.technicians_hint')}
                            </p>
                            {(errors.technician_ids ||
                                errors.technician_id) && (
                                <p className="text-sm text-destructive">
                                    {errors.technician_ids ??
                                        errors.technician_id}
                                </p>
                            )}
                        </fieldset>
                    )}

                    {voiceAppliances && (
                        <ul
                            className={cn(
                                'da-card space-y-1 p-3 text-sm',
                                mark('appliances'),
                            )}
                            data-test="edit-voice-appliances"
                        >
                            {voiceAppliances.map((a, i) => (
                                <li key={i}>
                                    <span className="font-semibold">
                                        {t(`appliances.types.${a.type}`)}
                                    </span>
                                    {a.problem ? ` — ${a.problem}` : ''}
                                </li>
                            ))}
                        </ul>
                    )}
                    <FormField
                        id="edit-problem"
                        label={t('jobs.fields.description')}
                        error={errors.description}
                    >
                        <Textarea
                            id="edit-problem"
                            rows={2}
                            className={mark('description')}
                            value={form.description}
                            maxLength={5000}
                            onChange={(e) =>
                                set({ description: e.target.value })
                            }
                        />
                    </FormField>
                    <FormField
                        id="edit-notes"
                        label={t('jobs.fields.notes')}
                        error={errors.notes}
                    >
                        <Textarea
                            id="edit-notes"
                            rows={2}
                            className={mark('notes')}
                            value={form.notes}
                            maxLength={5000}
                            onChange={(e) => set({ notes: e.target.value })}
                        />
                    </FormField>

                    {canNotify && (
                        <NotifyClientBox
                            id="edit-notify"
                            checked={form.notify}
                            onChange={(notify) => set({ notify })}
                        />
                    )}

                    <div className="da-sheet-actions">
                        <Button
                            type="submit"
                            size="lg"
                            className="w-full"
                            loading={busy}
                            data-test="job-edit-save"
                        >
                            <Check /> {t('common.save')}
                        </Button>
                    </div>
                    {removableVisitId !== null && (
                        <Button
                            type="button"
                            variant="ghost"
                            className="w-full text-danger"
                            onClick={removeTime}
                            data-test="job-edit-remove-time"
                        >
                            <Trash2 /> {t('jobs.delete_visit')}
                        </Button>
                    )}
                </form>
            </SheetContent>
        </Sheet>
    );
}

/** "Notify client": off by default; ticked, the updated confirmation goes after Save. */
export function NotifyClientBox({
    id,
    checked,
    onChange,
}: {
    id: string;
    checked: boolean;
    onChange: (checked: boolean) => void;
}) {
    const t = useTrans();

    return (
        <label
            htmlFor={id}
            className="da-card flex min-h-12 cursor-pointer items-center gap-3 p-3"
            data-test="notify-client"
        >
            <Checkbox
                id={id}
                checked={checked}
                onCheckedChange={(value) => onChange(value === true)}
            />
            <span className="min-w-0 flex-1">
                <span className="block text-sm font-semibold">
                    {t('jobs.confirmation.notify')}
                </span>
                <span className="block text-xs text-muted-foreground">
                    {t('jobs.confirmation.notify_hint')}
                </span>
            </span>
        </label>
    );
}
