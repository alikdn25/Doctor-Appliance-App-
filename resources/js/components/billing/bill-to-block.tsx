import { usePage } from '@inertiajs/react';
import { Building2, Check, Plus, User } from 'lucide-react';
import { useMemo, useState } from 'react';
import {
    AddressEntry,
    emptyAddress,
} from '@/components/customers/address-entry';
import type { AddressData } from '@/components/customers/address-entry';
import { FormField } from '@/components/form-field';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { PhoneInput } from '@/components/ui/phone-input';
import { SearchField } from '@/components/ui/search-field';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useTrans } from '@/lib/i18n';
import { phoneMatches, usePhone } from '@/lib/phone';

/** A company to bill (a property manager, strata, a commercial customer): sent as `bill_to`. */
export type BillToCompany = {
    /** A landlord (a person) or a company; a company when not said. */
    kind?: 'landlord' | 'company';
    customer_id: number | null;
    company_name: string;
    manager: string;
    email: string;
    phone: string;
    billing: {
        line1: string;
        unit: string;
        city: string;
        region: string;
        postal_code: string;
        country: string;
    };
};

export type JobCustomer = {
    id: number | null;
    name: string | null;
    phone: string | null;
    email: string | null;
    address: string | null;
};

const toAddress = (
    billing: BillToCompany['billing'],
    country: string,
): AddressData => ({
    ...emptyAddress(billing.country || country),
    line1: billing.line1,
    unit: billing.unit,
    city: billing.city,
    region: billing.region,
    postal_code: billing.postal_code,
});

export const emptyCompany = (country: string): BillToCompany => ({
    customer_id: null,
    company_name: '',
    manager: '',
    email: '',
    phone: '',
    billing: {
        line1: '',
        unit: '',
        city: '',
        region: '',
        postal_code: '',
        country,
    },
});

/**
 * "Bill to" above the lines of an estimate or invoice (December 18 task): the job's customer by default; "Change"
 * opens the saved companies with a search and "New company". A company's name, manager, email, phone and billing
 * address can all be changed here; it is saved as a Property manager customer and offered on any invoice again.
 * "Always bill {company} for this customer" makes the customer's next invoices start on that company.
 */
export function BillToBlock({
    value,
    onChange,
    always,
    onAlwaysChange,
    options,
    jobCustomer,
    errors = {},
    companyOnly = false,
}: {
    value: BillToCompany | null;
    onChange: (value: BillToCompany | null) => void;
    always: boolean;
    onAlwaysChange: (always: boolean) => void;
    options: BillToCompany[];
    /** Null on a new invoice for a new customer (the customer is typed below). */
    jobCustomer: JobCustomer | null;
    errors?: Record<string, string | undefined>;
    /** In a booking: only companies are offered, and the billing address is a field of its own below. */
    companyOnly?: boolean;
}) {
    const t = useTrans();
    const phoneText = usePhone();
    const { auth } = usePage().props;
    const country = auth.company?.country ?? 'US';
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const shown = useMemo(() => {
        const q = query.trim().toLowerCase();

        return q === ''
            ? options
            : options.filter(
                  (o) =>
                      [o.company_name, o.manager, o.email, o.phone]
                          .join(' ')
                          .toLowerCase()
                          .includes(q) || phoneMatches(o.phone, q, country),
              );
    }, [options, query, country]);
    const set = (patch: Partial<BillToCompany>) =>
        value && onChange({ ...value, ...patch });
    const pick = (company: BillToCompany | null) => {
        onChange(company);
        if (company === null) onAlwaysChange(false);
        setOpen(false);
        setQuery('');
    };

    return (
        <section className="da-card space-y-3 p-4" data-test="bill-to">
            <div className="flex items-start gap-3">
                <span className="da-soft flex size-10 shrink-0 items-center justify-center rounded-full [&_svg]:size-5">
                    {value && value.kind !== 'landlord' ? (
                        <Building2 />
                    ) : (
                        <User />
                    )}
                </span>
                <div className="min-w-0 flex-1">
                    <h2 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                        {t(
                            companyOnly
                                ? 'jobs.payer.company'
                                : 'billing.bill_to.title',
                        )}
                    </h2>
                    {value ? (
                        <p
                            className="truncate font-semibold"
                            data-test="bill-to-name"
                        >
                            {value.company_name ||
                                t('billing.bill_to.new_company')}
                        </p>
                    ) : (
                        <>
                            <p
                                className="truncate font-semibold"
                                data-test="bill-to-name"
                            >
                                {jobCustomer?.name ??
                                    t('billing.bill_to.customer')}
                            </p>
                            {jobCustomer && (
                                <p className="text-sm text-muted-foreground">
                                    {[
                                        jobCustomer.address,
                                        jobCustomer.phone &&
                                            phoneText(jobCustomer.phone),
                                        jobCustomer.email,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </p>
                            )}
                        </>
                    )}
                </div>
                <Button
                    type="button"
                    variant="outline"
                    className="min-h-11 shrink-0"
                    onClick={() => setOpen(true)}
                    data-test="bill-to-change"
                >
                    {t('billing.bill_to.change')}
                </Button>
            </div>

            {value && (
                <div className="grid gap-3" data-test="bill-to-fields">
                    <FormField
                        id="bill-to-company"
                        label={t(
                            value.kind === 'landlord'
                                ? 'jobs.payer.landlord_name'
                                : 'billing.bill_to.company_name',
                        )}
                        error={errors['bill_to.company_name']}
                    >
                        <Input
                            id="bill-to-company"
                            value={value.company_name}
                            autoComplete="organization"
                            onChange={(e) =>
                                set({ company_name: e.target.value })
                            }
                        />
                    </FormField>
                    {value.kind !== 'landlord' && (
                        <FormField
                            id="bill-to-manager"
                            label={t('billing.bill_to.manager')}
                            error={errors['bill_to.manager']}
                        >
                            <Input
                                id="bill-to-manager"
                                value={value.manager}
                                autoComplete="name"
                                onChange={(e) =>
                                    set({ manager: e.target.value })
                                }
                            />
                        </FormField>
                    )}
                    <div className="grid gap-3 sm:grid-cols-2">
                        <FormField
                            id="bill-to-email"
                            label={t('billing.bill_to.email')}
                            error={errors['bill_to.email']}
                        >
                            <Input
                                id="bill-to-email"
                                type="email"
                                inputMode="email"
                                value={value.email}
                                autoComplete="email"
                                onChange={(e) => set({ email: e.target.value })}
                            />
                        </FormField>
                        <FormField
                            id="bill-to-phone"
                            label={t('billing.bill_to.phone')}
                            error={errors['bill_to.phone']}
                        >
                            <PhoneInput
                                id="bill-to-phone"
                                value={value.phone}
                                country={country}
                                onChange={(phone) => set({ phone })}
                            />
                        </FormField>
                    </div>
                    {!companyOnly && (
                        <AddressEntry
                            id="bill-to-address"
                            label={t('billing.bill_to.billing_address')}
                            value={toAddress(value.billing, country)}
                            onChange={(patch) =>
                                set({
                                    billing: {
                                        ...value.billing,
                                        ...Object.fromEntries(
                                            Object.entries(patch).filter(
                                                ([key]) =>
                                                    [
                                                        'line1',
                                                        'unit',
                                                        'city',
                                                        'region',
                                                        'postal_code',
                                                        'country',
                                                    ].includes(key),
                                            ),
                                        ),
                                    },
                                })
                            }
                        />
                    )}
                    {jobCustomer && (
                        <label className="flex min-h-11 items-center gap-3 text-sm">
                            <Checkbox
                                checked={always}
                                onCheckedChange={(checked) =>
                                    onAlwaysChange(checked === true)
                                }
                                data-test="bill-to-always"
                            />
                            <span>
                                {t('billing.bill_to.always', {
                                    company:
                                        value.company_name ||
                                        t('billing.bill_to.new_company'),
                                })}
                            </span>
                        </label>
                    )}
                </div>
            )}

            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent
                    side="bottom"
                    className="mx-auto flex max-h-[90dvh] max-w-xl flex-col gap-3 overflow-y-auto rounded-t-3xl p-4 pb-[calc(1rem+env(safe-area-inset-bottom))]"
                    data-test="bill-to-sheet"
                >
                    <SheetHeader className="p-0 pr-8">
                        <SheetTitle>
                            {t('billing.bill_to.pick_title')}
                        </SheetTitle>
                        <SheetDescription className="sr-only">
                            {t('billing.bill_to.search')}
                        </SheetDescription>
                    </SheetHeader>
                    <SearchField
                        value={query}
                        onSearch={setQuery}
                        delay={0}
                        placeholder={t('billing.bill_to.search')}
                    />
                    <ul className="divide-y rounded-2xl border">
                        {jobCustomer && !companyOnly && (
                            <li>
                                <button
                                    type="button"
                                    className="flex min-h-14 w-full items-center gap-3 px-3 py-2 text-left"
                                    onClick={() => pick(null)}
                                    data-test="bill-to-pick-customer"
                                >
                                    <User className="size-5 shrink-0 text-muted-foreground" />
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate font-semibold">
                                            {jobCustomer.name}
                                        </span>
                                        <span className="block text-xs text-muted-foreground">
                                            {t('billing.bill_to.customer')}
                                        </span>
                                    </span>
                                    {value === null && (
                                        <Check className="size-5 text-primary" />
                                    )}
                                </button>
                            </li>
                        )}
                        {shown.map((company) => (
                            <li key={company.customer_id}>
                                <button
                                    type="button"
                                    className="flex min-h-14 w-full items-center gap-3 px-3 py-2 text-left"
                                    onClick={() => pick(company)}
                                    data-test="bill-to-option"
                                >
                                    <Building2 className="size-5 shrink-0 text-muted-foreground" />
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate font-semibold">
                                            {company.company_name}
                                        </span>
                                        <span className="block truncate text-xs text-muted-foreground">
                                            {[company.manager, company.email]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </span>
                                    </span>
                                    {value?.customer_id ===
                                        company.customer_id && (
                                        <Check className="size-5 text-primary" />
                                    )}
                                </button>
                            </li>
                        ))}
                    </ul>
                    {options.length === 0 && (
                        <p className="text-sm text-muted-foreground">
                            {t('billing.bill_to.no_companies')}
                        </p>
                    )}
                    <div className="da-sheet-actions">
                        <Button
                            type="button"
                            className="min-h-12 w-full"
                            onClick={() =>
                                pick({
                                    ...emptyCompany(country),
                                    company_name: query.trim(),
                                })
                            }
                            data-test="bill-to-new"
                        >
                            <Plus />
                            {t('billing.bill_to.new_company')}
                        </Button>
                    </div>
                </SheetContent>
            </Sheet>
        </section>
    );
}
