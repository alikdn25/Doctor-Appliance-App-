import { UserRoundCheck, UserRoundPlus } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { DateText } from '@/components/ui/date-text';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { phoneMatches } from '@/routes/customers';
import { lookup } from '@/routes/jobs';

/** A customer in the book with the phone typed, or the landlord of a tenant with it. */
export type PhoneMatch<Choice = unknown> = {
    id: number;
    display_name: string;
    /** Everything a booking form fills in; only sent to those who book. */
    option?: Choice;
    properties: {
        id: number;
        full_address: string;
        line1: string;
        unit: string;
    }[];
    jobs_count: number;
    last_job: {
        date: string;
        appliance: string | null;
        problem: string | null;
    } | null;
    tenant_at: {
        property_id: number;
        address: string;
        name: string | null;
    } | null;
};

/** The error the server answers with when somebody has this phone and nothing was chosen. */
export const MATCH_ERROR = 'customer_match';

/** A part of a number being typed is nobody's phone. */
const MIN_DIGITS = 7;

/**
 * "Already a customer" (December 29 task): who has the whole phone typed, in any format. Booking forms ask with
 * `booking`, the others (New charge, New invoice, Add customer) without. "Different person, same phone" is remembered
 * for this phone only.
 */
export function usePhoneMatches<Choice = unknown>(
    phone: string,
    { booking = false, off = false }: { booking?: boolean; off?: boolean } = {},
) {
    const [found, setFound] = useState<{
        phone: string;
        matches: PhoneMatch<Choice>[];
    }>({ phone: '', matches: [] });
    const [different, setDifferent] = useState<string | null>(null);
    const running = useRef<AbortController | null>(null);
    const digits = phone.replace(/\D/g, '');

    const load = useCallback(
        async (signal?: AbortSignal): Promise<PhoneMatch<Choice>[]> => {
            const url = booking
                ? lookup({ query: { search: phone, by: 'match' } }).url
                : phoneMatches({ query: { phone } }).url;
            const response = await fetch(url, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                signal,
            });
            const matches = response.ok
                ? ((await response.json()) as { matches: PhoneMatch<Choice>[] })
                      .matches
                : [];
            setFound({ phone, matches });

            return matches;
        },
        [booking, phone],
    );

    useEffect(() => {
        if (off || digits.length < MIN_DIGITS) return;
        const controller = new AbortController();
        running.current = controller;
        const timer = setTimeout(() => {
            load(controller.signal).catch(() => undefined);
        }, 250);

        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [off, digits, load]);

    const isDifferent = different === digits;

    return {
        /** Shown under the phone until somebody is chosen. */
        matches:
            off || isDifferent || found.phone !== phone ? [] : found.matches,
        isDifferent,
        setDifferent: () => setDifferent(digits),
        /** Asks the server now (it refused a save before the card was there). */
        reload: () => load().catch(() => [] as PhoneMatch<Choice>[]),
        /** A search still running when the form is sent is cancelled. */
        abort: () => running.current?.abort(),
    };
}

function MatchRow<Choice>({
    match,
    onUse,
    busy,
}: {
    match: PhoneMatch<Choice>;
    onUse: (match: PhoneMatch<Choice>) => void;
    busy?: boolean;
}) {
    const t = useTrans();
    const tenant = match.tenant_at;

    return (
        <li
            className="space-y-2 rounded-2xl bg-white/70 p-3"
            data-test={`phone-match-${match.id}`}
        >
            <div className="space-y-0.5 text-sm">
                <p className="text-base font-semibold break-words">
                    {tenant
                        ? t('customers.match.tenant_at', {
                              address: tenant.address,
                          })
                        : match.display_name}
                </p>
                {tenant ? (
                    <p className="text-muted-foreground">
                        {[
                            tenant.name,
                            t('customers.match.landlord', {
                                name: match.display_name,
                            }),
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </p>
                ) : (
                    <ul className="text-muted-foreground">
                        {match.properties.length === 0 && (
                            <li>{t('customers.match.no_address')}</li>
                        )}
                        {match.properties.map((property) => (
                            <li key={property.id}>{property.full_address}</li>
                        ))}
                    </ul>
                )}
                <p>
                    <span className="font-medium">
                        {t('customers.match.jobs', { count: match.jobs_count })}
                    </span>
                    {match.last_job && (
                        <>
                            {' · '}
                            {t('customers.match.last_job')}{' '}
                            <DateText
                                value={match.last_job.date}
                                format="date-only"
                            />
                        </>
                    )}
                </p>
                {match.last_job &&
                    (match.last_job.appliance || match.last_job.problem) && (
                        <p className="line-clamp-2 text-muted-foreground">
                            {[match.last_job.appliance, match.last_job.problem]
                                .filter(Boolean)
                                .join(' · ')}
                        </p>
                    )}
            </div>
            <Button
                type="button"
                className="w-full"
                disabled={busy}
                onClick={() => onUse(match)}
                data-test={`use-customer-${match.id}`}
            >
                <UserRoundCheck />
                {t(
                    tenant
                        ? 'customers.match.tenant_use'
                        : 'customers.match.use',
                )}
            </Button>
        </li>
    );
}

function Choices<Choice>({
    matches,
    onUse,
    onDifferent,
    busy,
}: {
    matches: PhoneMatch<Choice>[];
    onUse: (match: PhoneMatch<Choice>) => void;
    onDifferent: () => void;
    busy?: boolean;
}) {
    const t = useTrans();

    return (
        <>
            <ul className="space-y-2">
                {matches.map((match) => (
                    <MatchRow
                        key={`${match.id}-${match.tenant_at?.property_id ?? 0}`}
                        match={match}
                        onUse={onUse}
                        busy={busy}
                    />
                ))}
            </ul>
            <Button
                type="button"
                variant="outline"
                className="w-full"
                disabled={busy}
                onClick={onDifferent}
                data-test="different-person"
            >
                <UserRoundPlus />
                {t('customers.match.different')}
            </Button>
        </>
    );
}

/** The card right under the phone: everybody with this number, each with their own button. */
export function PhoneMatchCard<Choice>({
    matches,
    onUse,
    onDifferent,
    hint,
    busy,
    className,
}: {
    matches: PhoneMatch<Choice>[];
    onUse: (match: PhoneMatch<Choice>) => void;
    onDifferent: () => void;
    hint?: string;
    busy?: boolean;
    className?: string;
}) {
    const t = useTrans();

    if (matches.length === 0) return null;

    return (
        <section
            className={cn(
                'da-card mt-2 space-y-3 border-2 border-[#1e8cfd]/60 bg-[#eaf3ff] p-3',
                className,
            )}
            aria-live="polite"
            data-test="already-customer"
        >
            <h3 className="flex items-center gap-2 text-base font-semibold text-link">
                <UserRoundCheck className="size-5 shrink-0" />
                {t('customers.match.title')}
            </h3>
            {hint && <p className="text-sm text-muted-foreground">{hint}</p>}
            <Choices
                matches={matches}
                onUse={onUse}
                onDifferent={onDifferent}
                busy={busy}
            />
        </section>
    );
}

/** The same question over the form when it is saved without a choice: after a tap it is saved at once. */
export function PhoneMatchDialog<Choice>({
    open,
    onClose,
    matches,
    onUse,
    onDifferent,
    busy,
}: {
    open: boolean;
    onClose: () => void;
    matches: PhoneMatch<Choice>[];
    onUse: (match: PhoneMatch<Choice>) => void;
    onDifferent: () => void;
    busy?: boolean;
}) {
    const t = useTrans();

    return (
        <Sheet open={open} onOpenChange={(value) => !value && onClose()}>
            <SheetContent
                side="bottom"
                className="mx-auto flex max-w-xl flex-col gap-3 rounded-t-3xl p-4 pb-[calc(1rem+env(safe-area-inset-bottom))]"
                data-test="already-customer-window"
            >
                <SheetHeader className="p-0 pr-10">
                    <SheetTitle>{t('customers.match.title')}</SheetTitle>
                    <SheetDescription>
                        {t('customers.match.question')}
                    </SheetDescription>
                </SheetHeader>
                <Choices
                    matches={matches}
                    onUse={onUse}
                    onDifferent={onDifferent}
                    busy={busy}
                />
            </SheetContent>
        </Sheet>
    );
}

/**
 * The customer picked on a form outside a booking: their name with Change, all their addresses and "+ Add another
 * address" (the form's own address fields).
 */
export function PickedCustomer({
    match,
    propertyId,
    onProperty,
    onChange,
}: {
    match: PhoneMatch;
    /** Null: another address is being typed. */
    propertyId: number | null;
    onProperty: (id: number | null) => void;
    onChange: () => void;
}) {
    const t = useTrans();

    return (
        <section className="space-y-2" data-test="picked-customer">
            <div className="da-card flex items-center gap-3 p-3">
                <UserRoundCheck className="size-5 shrink-0 text-link" />
                <span className="min-w-0 flex-1 truncate font-semibold">
                    {match.display_name}
                </span>
                <Button
                    type="button"
                    variant="tertiary"
                    size="sm"
                    onClick={onChange}
                >
                    {t('jobs.quick.change')}
                </Button>
            </div>
            {match.properties.length > 0 && (
                <div role="radiogroup" className="space-y-2">
                    {match.properties.map((property) => (
                        <button
                            key={property.id}
                            type="button"
                            role="radio"
                            aria-checked={propertyId === property.id}
                            onClick={() => onProperty(property.id)}
                            className="da-chip da-press flex min-h-12 w-full items-center rounded-2xl px-4 py-2 text-left text-sm font-semibold"
                        >
                            {property.full_address}
                        </button>
                    ))}
                    <button
                        type="button"
                        role="radio"
                        aria-checked={propertyId === null}
                        onClick={() => onProperty(null)}
                        className="da-chip da-press flex min-h-12 w-full items-center rounded-2xl px-4 text-left text-sm font-semibold"
                        data-test="picked-add-address"
                    >
                        + {t('customers.match.add_address')}
                    </button>
                </div>
            )}
        </section>
    );
}

/** The address of the customer picked: the tenant's, the typed one they have, null (add the typed one) or the main. */
export const pickedProperty = (
    match: PhoneMatch,
    typed: { line1: string; unit?: string },
): number | null => {
    if (match.tenant_at) return match.tenant_at.property_id;
    const line = (value?: string) => (value ?? '').trim().toLowerCase();
    if (line(typed.line1) === '') return match.properties[0]?.id ?? null;

    return (
        match.properties.find(
            (p) =>
                line(p.line1) === line(typed.line1) &&
                line(p.unit) === line(typed.unit),
        )?.id ?? null
    );
};
