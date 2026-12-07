import { UserRound, X } from 'lucide-react';
import type { ReactNode } from 'react';
import { FormField } from '@/components/form-field';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PhoneInput } from '@/components/ui/phone-input';
import { useTrans } from '@/lib/i18n';
import { formatPhone } from '@/lib/phone';
import { cn } from '@/lib/utils';

/** The tenant (on-site contact) of the job's address, as the forms send it (`occupant`). */
export type TenantValue = {
    enabled: boolean;
    name: string;
    phone: string;
    email: string;
    access_notes: string;
};

/** The tenant saved at an address (JobController::customerOption → occupant). */
export type SavedTenant = {
    name?: string | null;
    phone?: string | null;
    email?: string | null;
    access_notes?: string | null;
} | null;

/**
 * The tenant saved at an address, for a form: open when there is one. The phone is shown the national way
 * ("(604) 555-1234", no +1).
 */
export function tenantOf(
    saved: SavedTenant | undefined,
    country: string,
): TenantValue {
    return {
        enabled: !!(saved?.name || saved?.phone || saved?.email),
        name: saved?.name ?? '',
        phone: formatPhone(saved?.phone ?? '', country),
        email: saved?.email ?? '',
        access_notes: saved?.access_notes ?? '',
    };
}

export const noTenant: TenantValue = {
    enabled: false,
    name: '',
    phone: '',
    email: '',
    access_notes: '',
};

/**
 * "Tenant / On-site contact" under the job address (December 7 task): "+ Add tenant" opens Name, Phone, Email and
 * Access note, all optional. The customer above is the landlord: they pay and get the invoices; the tenant gets the
 * booking SMS, On my way and the reminders. Open by itself when the address already has a tenant; ✕ removes it.
 */
export function TenantFields({
    id,
    value,
    onChange,
    errors = {},
    country,
    highlight,
    children,
}: {
    id: string;
    value: TenantValue;
    onChange: (changes: Partial<TenantValue>) => void;
    errors?: Record<string, string | undefined>;
    country: string;
    /** A class that marks the block as filled by the AI. */
    highlight?: string;
    children?: ReactNode;
}) {
    const t = useTrans();

    if (!value.enabled) {
        return (
            <button
                type="button"
                className="min-h-11 self-start text-sm font-semibold text-link"
                onClick={() => onChange({ enabled: true })}
                data-test={`${id}-toggle`}
            >
                {t('jobs.quick.tenant_add')}
            </button>
        );
    }

    return (
        <section
            className={cn('da-card space-y-3 p-3', highlight)}
            data-test={`${id}-block`}
        >
            <div className="flex items-center gap-2">
                <UserRound className="size-4 text-muted-foreground" />
                <h3 className="min-w-0 flex-1 text-sm font-semibold">
                    {t('jobs.quick.tenant_title')}
                </h3>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    aria-label={t('jobs.quick.tenant_remove')}
                    onClick={() =>
                        onChange({
                            enabled: false,
                            name: '',
                            phone: '',
                            email: '',
                        })
                    }
                    data-test={`${id}-remove`}
                >
                    <X />
                </Button>
            </div>
            <div className="grid grid-cols-2 gap-3">
                <FormField
                    id={`${id}-name`}
                    label={t('jobs.quick.occupant_name')}
                    error={errors['occupant.name']}
                >
                    <Input
                        id={`${id}-name`}
                        autoComplete="off"
                        maxLength={255}
                        value={value.name}
                        onChange={(event) =>
                            onChange({ name: event.target.value })
                        }
                    />
                </FormField>
                <FormField
                    id={`${id}-phone`}
                    label={t('jobs.quick.occupant_phone')}
                    error={errors['occupant.phone']}
                >
                    <PhoneInput
                        id={`${id}-phone`}
                        maxLength={32}
                        country={country}
                        value={value.phone}
                        onChange={(phone) => onChange({ phone })}
                    />
                </FormField>
            </div>
            <FormField
                id={`${id}-email`}
                label={t('jobs.quick.occupant_email')}
                error={errors['occupant.email']}
            >
                <Input
                    id={`${id}-email`}
                    type="email"
                    inputMode="email"
                    autoComplete="off"
                    maxLength={255}
                    value={value.email}
                    onChange={(event) =>
                        onChange({ email: event.target.value })
                    }
                />
            </FormField>
            <FormField
                id={`${id}-access`}
                label={t('jobs.quick.access_notes')}
                error={errors['occupant.access_notes']}
            >
                <Input
                    id={`${id}-access`}
                    maxLength={2000}
                    placeholder={t('jobs.quick.access_hint')}
                    value={value.access_notes}
                    onChange={(event) =>
                        onChange({ access_notes: event.target.value })
                    }
                />
            </FormField>
            <p className="text-xs text-muted-foreground">
                {t('jobs.quick.tenant_hint')}
            </p>
            {children}
        </section>
    );
}

/**
 * "Tenant: Anna · (604) 555-1234" under the address on job cards and the job page.
 */
export function TenantLine({
    tenant,
    country,
    className,
}: {
    tenant: { name: string | null; phone: string | null } | null | undefined;
    country: string;
    className?: string;
}) {
    const t = useTrans();

    if (!tenant || (!tenant.name && !tenant.phone)) {
        return null;
    }

    return (
        <span
            className={cn(
                'block truncate text-sm text-muted-foreground',
                className,
            )}
            data-test="card-tenant"
        >
            {t('properties.site_contact')}:{' '}
            {[tenant.name, tenant.phone && formatPhone(tenant.phone, country)]
                .filter(Boolean)
                .join(' · ')}
        </span>
    );
}
