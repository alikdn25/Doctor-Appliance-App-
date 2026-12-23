import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { BillToBlock, emptyCompany } from '@/components/billing/bill-to-block';
import type { BillToCompany } from '@/components/billing/bill-to-block';
import {
    AddressEntry,
    emptyAddress,
} from '@/components/customers/address-entry';
import type { AddressData } from '@/components/customers/address-entry';
import { FormField } from '@/components/form-field';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { PhoneInput } from '@/components/ui/phone-input';
import { SegmentedControl } from '@/components/ui/segmented-control';
import { useTrans } from '@/lib/i18n';
import { formatPhone } from '@/lib/phone';
import { cn } from '@/lib/utils';
import { companies as companiesRoute } from '@/routes/jobs/payer';

/** Who called: the owner / landlord, or a tenant living at the address. */
export type CustomerRole = 'owner' | 'tenant';
export type PayerKind = 'customer' | 'landlord' | 'company' | 'tenant';

/** "Bill to" of a booking, as the forms send it (`bill_to`). Kind null = "Not added yet". */
export type JobBillTo = Omit<BillToCompany, 'kind'> & {
    kind: PayerKind | null;
    same_as_site: boolean;
    always: boolean;
};

type BillingParts = {
    line1: string | null;
    unit: string | null;
    city: string | null;
    region: string | null;
    postal_code: string | null;
    country: string | null;
};

/** "Bill to" of a saved job (JobPayer::present). */
export type SavedJobPayer = {
    role: CustomerRole | null;
    missing: boolean;
    kind: PayerKind | null;
    name: string | null;
    address: string | null;
    same_as_site: boolean;
    always: boolean;
    payer: BillToCompany | null;
    customer_billing: BillingParts | null;
    url: string;
};

/** "Bill to" as the AI read it from the text (server: SpokenPayer). */
export type SpokenBillTo = {
    kind: PayerKind;
    customer_id: number | null;
    company_name: string;
    manager: string;
    phone: string;
    email: string;
    billing: BillingParts;
    same_as_site: boolean;
};

const partsOf = (
    billing: BillingParts | null | undefined,
    country: string,
): BillToCompany['billing'] => ({
    line1: billing?.line1 ?? '',
    unit: billing?.unit ?? '',
    city: billing?.city ?? '',
    region: billing?.region ?? '',
    postal_code: billing?.postal_code ?? '',
    country: billing?.country ?? country,
});

export function emptyBillTo(
    kind: PayerKind | null,
    country: string,
    customerBilling?: BillingParts | null,
): JobBillTo {
    const own = kind === 'customer' || kind === 'tenant';

    return {
        ...emptyCompany(country),
        billing: partsOf(own ? customerBilling : null, country),
        kind,
        // On for the customer (unless they have a billing address of their own), off for a landlord or a company.
        same_as_site: kind === null || (own && !customerBilling?.line1),
        always: false,
    };
}

/**
 * "Bill to" of a new booking for a customer: the company they are always billed to when one is set, otherwise the
 * customer; nobody yet for a tenant.
 */
export function billToFor(
    customer: {
        billing?: BillingParts | null;
        bill_to?: BillToCompany | null;
    } | null,
    role: CustomerRole,
    country: string,
): JobBillTo {
    if (customer?.bill_to) {
        return {
            ...customer.bill_to,
            kind: customer.bill_to.kind ?? 'company',
            same_as_site: false,
            always: true,
        };
    }

    return emptyBillTo(
        role === 'tenant' ? null : 'customer',
        country,
        customer?.billing,
    );
}

export function billToOfJob(
    saved: SavedJobPayer | null | undefined,
    country: string,
): JobBillTo {
    if (!saved) return emptyBillTo('customer', country);

    const base = emptyBillTo(saved.kind, country, saved.customer_billing);

    return {
        ...base,
        ...saved.payer,
        kind: saved.kind,
        same_as_site: saved.kind === null ? true : saved.same_as_site,
        always: saved.always,
    };
}

export function spokenBillTo(
    read: SpokenBillTo,
    country: string,
    customerBilling?: BillingParts | null,
): JobBillTo {
    return {
        ...emptyBillTo(read.kind, country, customerBilling),
        customer_id: read.customer_id,
        company_name: read.company_name,
        manager: read.manager,
        phone: formatPhone(read.phone, country) || read.phone,
        email: read.email,
        ...(read.billing.line1
            ? { billing: partsOf(read.billing, country), same_as_site: false }
            : {}),
    };
}

/** The role was switched: the customer's own choice follows, a landlord or company stays. */
export function billToForRole(
    value: JobBillTo,
    role: CustomerRole,
    country: string,
    customerBilling?: BillingParts | null,
): JobBillTo {
    if (role === 'tenant' && value.kind === 'customer') {
        return emptyBillTo(null, country);
    }
    if (role === 'owner' && (value.kind === null || value.kind === 'tenant')) {
        return emptyBillTo('customer', country, customerBilling);
    }

    return value;
}

/** "Owner / Landlord | Tenant" next to the caller's name. */
export function RoleSwitch({
    value,
    onChange,
    className,
}: {
    value: CustomerRole;
    onChange: (role: CustomerRole) => void;
    className?: string;
}) {
    const t = useTrans();

    return (
        <div className={cn('space-y-1.5', className)} data-test="customer-role">
            <SegmentedControl<CustomerRole>
                label={t('jobs.payer.role')}
                className="flex w-full"
                value={value}
                onChange={onChange}
                options={[
                    { value: 'owner', label: t('jobs.payer.owner') },
                    { value: 'tenant', label: t('jobs.payer.tenant') },
                ]}
            />
            {value === 'tenant' && (
                <p className="text-xs text-muted-foreground">
                    {t('jobs.payer.tenant_hint')}
                </p>
            )}
        </div>
    );
}

/**
 * "Bill to" and "Billing address" of a booking (December 23 task), always shown under the job site address: the
 * customer, a landlord (a person) or a company from the saved ones or a new one; for a tenant "Not added yet" and
 * "Tenant pays". "Same as job site address" off opens the billing address; the two addresses never change each other.
 */
export function PayerFields({
    id,
    role,
    value,
    onChange,
    siteAddress,
    customerBilling,
    errors = {},
    highlight,
}: {
    id: string;
    role: CustomerRole;
    value: JobBillTo;
    onChange: (value: JobBillTo) => void;
    /** The job site address as text, shown while "Same as job site address" is on. */
    siteAddress?: string | null;
    /** The customer's own billing address, offered when they pay themselves. */
    customerBilling?: BillingParts | null;
    errors?: Record<string, string | undefined>;
    /** A class that marks the block as filled by the AI. */
    highlight?: string;
}) {
    const t = useTrans();
    const country = value.billing.country;
    const set = (patch: Partial<JobBillTo>) => onChange({ ...value, ...patch });
    const kinds: { value: PayerKind | null; label: string }[] =
        role === 'tenant'
            ? [
                  { value: null, label: t('jobs.payer.not_added') },
                  { value: 'landlord', label: t('jobs.payer.landlord') },
                  { value: 'company', label: t('jobs.payer.company') },
                  { value: 'tenant', label: t('jobs.payer.tenant_pays') },
              ]
            : [
                  { value: 'customer', label: t('jobs.payer.customer') },
                  { value: 'landlord', label: t('jobs.payer.landlord') },
                  { value: 'company', label: t('jobs.payer.company') },
              ];

    // Saved companies, once "Company" is chosen.
    const [companies, setCompanies] = useState<BillToCompany[]>([]);
    const isCompany = value.kind === 'company';
    useEffect(() => {
        if (!isCompany) return;
        const controller = new AbortController();
        fetch(companiesRoute().url, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        })
            .then((r) => (r.ok ? r.json() : { companies: [] }))
            .then((r: { companies: BillToCompany[] }) =>
                setCompanies(r.companies),
            )
            .catch(() => undefined);

        return () => controller.abort();
    }, [isCompany]);

    return (
        <div className={cn('space-y-5', highlight)} data-test={`${id}-payer`}>
            <section className="space-y-2">
                <h2 className="text-sm font-semibold">
                    {t('jobs.payer.bill_to')}
                </h2>
                <div
                    role="radiogroup"
                    aria-label={t('jobs.payer.bill_to')}
                    className={cn(
                        'grid gap-2',
                        role === 'tenant' ? 'grid-cols-2' : 'grid-cols-3',
                    )}
                    data-test="payer-kinds"
                >
                    {kinds.map((kind) => (
                        <button
                            key={kind.value ?? 'none'}
                            type="button"
                            role="radio"
                            aria-checked={value.kind === kind.value}
                            data-state={
                                value.kind === kind.value ? 'on' : 'off'
                            }
                            className="da-chip da-press min-h-11 rounded-2xl px-2 text-sm font-semibold"
                            onClick={() =>
                                value.kind !== kind.value &&
                                onChange(
                                    emptyBillTo(
                                        kind.value,
                                        country,
                                        customerBilling,
                                    ),
                                )
                            }
                            data-test={`payer-${kind.value ?? 'none'}`}
                        >
                            {kind.label}
                        </button>
                    ))}
                </div>
                {value.kind === 'landlord' && (
                    <div className="da-card grid gap-3 p-3">
                        <FormField
                            id={`${id}-landlord-name`}
                            label={t('jobs.payer.landlord_name')}
                            error={errors['bill_to.company_name']}
                        >
                            <Input
                                id={`${id}-landlord-name`}
                                autoComplete="off"
                                maxLength={200}
                                value={value.company_name}
                                onChange={(e) =>
                                    set({ company_name: e.target.value })
                                }
                            />
                        </FormField>
                        <FormField
                            id={`${id}-landlord-phone`}
                            label={t('billing.bill_to.phone')}
                            error={errors['bill_to.phone']}
                        >
                            <PhoneInput
                                id={`${id}-landlord-phone`}
                                maxLength={32}
                                country={country}
                                value={value.phone}
                                onChange={(phone) => set({ phone })}
                            />
                        </FormField>
                        <FormField
                            id={`${id}-landlord-email`}
                            label={t('billing.bill_to.email')}
                            error={errors['bill_to.email']}
                        >
                            <Input
                                id={`${id}-landlord-email`}
                                type="email"
                                inputMode="email"
                                autoComplete="off"
                                maxLength={254}
                                value={value.email}
                                onChange={(e) => set({ email: e.target.value })}
                            />
                        </FormField>
                    </div>
                )}
                {isCompany && (
                    <BillToBlock
                        companyOnly
                        value={{ ...value, kind: 'company' }}
                        onChange={(company) =>
                            company &&
                            onChange({
                                ...value,
                                ...company,
                                kind: 'company',
                                // Another company picked: "Always bill" is asked again for it.
                                always:
                                    company.customer_id === value.customer_id &&
                                    value.always,
                            })
                        }
                        always={value.always}
                        onAlwaysChange={(always) => set({ always })}
                        options={companies}
                        jobCustomer={{
                            id: null,
                            name: null,
                            phone: null,
                            email: null,
                            address: null,
                        }}
                        errors={errors}
                    />
                )}
            </section>

            <section className="space-y-2" data-test={`${id}-billing-address`}>
                <h2 className="text-sm font-semibold">
                    {t('jobs.payer.billing_address')}
                </h2>
                {value.kind === null ? (
                    <p className="text-sm text-muted-foreground">
                        {t('jobs.payer.not_added')}
                    </p>
                ) : (
                    <>
                        <label className="flex min-h-11 items-center gap-3 text-sm">
                            <Checkbox
                                checked={value.same_as_site}
                                onCheckedChange={(checked) =>
                                    set({ same_as_site: checked === true })
                                }
                                data-test="billing-same"
                            />
                            <span className="min-w-0">
                                {t('jobs.payer.same_as_site')}
                                {value.same_as_site && siteAddress && (
                                    <span className="block truncate text-xs text-muted-foreground">
                                        {siteAddress}
                                    </span>
                                )}
                            </span>
                        </label>
                        {!value.same_as_site && (
                            <>
                                <AddressEntry
                                    key={`${value.kind}-${value.customer_id ?? 'new'}`}
                                    id={`${id}-billing`}
                                    value={{
                                        ...emptyAddress(country),
                                        ...value.billing,
                                    }}
                                    errors={errors}
                                    errorPrefix="bill_to.billing."
                                    onChange={(patch: Partial<AddressData>) =>
                                        set({
                                            billing: {
                                                ...value.billing,
                                                ...(Object.fromEntries(
                                                    Object.entries(
                                                        patch,
                                                    ).filter(
                                                        ([key]) =>
                                                            key in
                                                            value.billing,
                                                    ),
                                                ) as Partial<
                                                    BillToCompany['billing']
                                                >),
                                            },
                                        })
                                    }
                                />
                                <p className="text-xs text-muted-foreground">
                                    {t('jobs.payer.billing_hint')}
                                </p>
                            </>
                        )}
                    </>
                )}
            </section>
        </div>
    );
}

/** "Job site address": where the work is done, apart from the billing address. */
export function JobSiteSection({
    children,
    className,
}: {
    children: ReactNode;
    className?: string;
}) {
    const t = useTrans();

    return (
        <section
            className={cn('space-y-2', className)}
            data-test="job-site-address"
        >
            <h2 className="text-sm font-semibold">
                {t('jobs.payer.job_site')}
            </h2>
            {children}
        </section>
    );
}
