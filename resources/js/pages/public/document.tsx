import { Head, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    CheckCircle2,
    CreditCard,
    Download,
    XCircle,
} from 'lucide-react';
import { useState } from 'react';
import type { EstimateActions } from '@/components/billing/estimate-approval';
import {
    ApproveDialog,
    DeclineDialog,
    estimateTotals,
} from '@/components/billing/estimate-approval';
import { formatMoney } from '@/components/billing/money';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { useTrans } from '@/lib/i18n';
import {
    deposit as depositRoute,
    pay as payRoute,
    pdf as pdfRoute,
} from '@/routes/documents/public';

type PrintedDocument = {
    kind: 'estimate' | 'invoice';
    title: string;
    number: string;
    status: string;
    status_label: string;
    issued_on: string | null;
    due_on: string | null;
    valid_until: string | null;
    brand: {
        name: string | null;
        fallback_name: string;
        color: string;
        logo: string | null;
        address: string | null;
        phone: string | null;
        email: string | null;
        website: string | null;
        tax_number: string | null;
    };
    customer: {
        name: string | null;
        attn?: string | null;
        address: string | null;
    };
    /** The job's address and tenant beside "Bill to" (a company is billed, or another address). */
    service?: { address: string; tenant: string | null } | null;
    appliances?: string[];
    items: {
        id: number;
        description: string;
        quantity: string;
        unit_price: string;
        total: string;
        taxable: boolean;
        tax_names: string[];
        optional: boolean;
        included: boolean;
        unit: string | null;
        part_number: string | null;
        warranty: string | null;
        warranty_until: string | null;
    }[];
    warranty_terms: string | null;
    subtotal: string;
    discount: string | null;
    taxes: { label: string; amount: string }[];
    prices_include_tax: boolean;
    total: string;
    amount_paid: string | null;
    balance: string | null;
    balance_minor: number | null;
    notes: string | null;
    terms: string | null;
    footer: string | null;
    approval: {
        approved_at: string | null;
        declined_at: string | null;
        online: boolean;
        signer_name: string | null;
        signature_type: 'drawn' | 'typed' | null;
        signature: string | null;
        decline_reason: string | null;
        expired: boolean;
        deposit: string | null;
        deposit_percent: string | null;
        deposit_paid: string | null;
        deposit_due: string | null;
        deposit_due_minor: number;
    } | null;
};

type LockedInvoice = {
    brand: string;
    logo: string | null;
    color: string | null;
    number: string;
    issued_on: string | null;
    appliances: string[];
    address: string | null;
    /** Only when the invoice has no lines. */
    description: string | null;
    groups: {
        kind: 'service' | 'part' | 'material';
        title: string;
        items: (LineFactsData & { description: string; total: string })[];
    }[];
    subtotal: string;
    discount: string | null;
    taxes: { label: string; amount: string }[];
    prices_include_tax: boolean;
    total: string;
    amount_paid: string | null;
    warranty_terms: string | null;
    amount_due: string;
};

type LineFactsData = {
    quantity: string;
    unit: string | null;
    unit_price: string;
    tax_names: string[];
    warranty: string | null;
    warranty_until: string | null;
};

/**
 * The customer's online estimate / invoice (no login). A locked invoice (Lock until paid) shows the lines,
 * prices and warranty; the report, photos, PDF and part numbers are not sent to the browser until it is paid.
 */
export default function PublicDocument(props: {
    token: string;
    document: PrintedDocument | null;
    locked?: LockedInvoice | null;
    canPay: boolean;
    estimate?: EstimateActions | null;
    report?: {
        text: string | null;
        photos: { url: string; caption: string | null }[];
    } | null;
}) {
    if (props.locked || !props.document) {
        return (
            <LockedDocument
                token={props.token}
                locked={props.locked as LockedInvoice}
                canPay={props.canPay}
            />
        );
    }

    return <FullDocument {...props} document={props.document} />;
}

function LockedDocument({
    token,
    locked,
    canPay,
}: {
    token: string;
    locked: LockedInvoice;
    canPay: boolean;
}) {
    const t = useTrans();
    const { errors } = usePage().props as { errors?: Record<string, string> };
    const [paying, setPaying] = useState(false);
    const color = locked.color ?? undefined;

    return (
        <>
            <Head title={`${locked.number} · ${locked.brand}`} />
            <div className="min-h-screen bg-muted/40 py-6">
                <main className="mx-auto max-w-md space-y-4 bg-background p-5 shadow-sm sm:rounded-lg">
                    <div
                        className="-mx-5 -mt-5 h-1.5 sm:rounded-t-lg"
                        style={{ backgroundColor: color }}
                    />
                    <header className="space-y-1 text-center">
                        {locked.logo ? (
                            <img
                                src={locked.logo}
                                alt={locked.brand}
                                className="mx-auto max-h-16"
                            />
                        ) : (
                            <p className="text-lg font-bold">{locked.brand}</p>
                        )}
                        <p className="text-sm text-muted-foreground">
                            {t('documents.public.locked_heading', {
                                number: locked.number,
                            })}
                            {locked.issued_on ? ` · ${locked.issued_on}` : ''}
                        </p>
                    </header>
                    {(locked.appliances.length > 0 || locked.address) && (
                        <div
                            className="da-raised rounded-2xl p-3 text-sm"
                            data-test="locked-appliance"
                        >
                            {locked.appliances.map((appliance, i) => (
                                <p key={i} className="font-semibold">
                                    {appliance}
                                </p>
                            ))}
                            {locked.address && (
                                <p className="text-muted-foreground">
                                    {locked.address}
                                </p>
                            )}
                        </div>
                    )}
                    {locked.description && (
                        <p className="text-center text-sm">
                            {locked.description}
                        </p>
                    )}
                    {locked.groups.map((group) => (
                        <section
                            key={group.kind}
                            data-test={`locked-group-${group.kind}`}
                        >
                            <h2
                                className="text-sm font-semibold"
                                style={{ color }}
                            >
                                {group.title}
                            </h2>
                            <ul className="divide-y text-sm">
                                {group.items.map((item, i) => (
                                    <li key={i} className="flex gap-3 py-2">
                                        <div className="min-w-0 flex-1">
                                            <p className="[overflow-wrap:anywhere] whitespace-pre-line">
                                                {item.description}
                                            </p>
                                            <LineFacts item={item} />
                                        </div>
                                        <span className="tabular-nums">
                                            {item.total}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    ))}
                    <dl className="space-y-1 text-sm" data-test="locked-totals">
                        <Row
                            label={t('billing.subtotal')}
                            value={locked.subtotal}
                        />
                        {locked.discount && (
                            <Row
                                label={t('billing.discount')}
                                value={locked.discount}
                            />
                        )}
                        {locked.taxes.map((tax) => (
                            <Row
                                key={tax.label}
                                label={tax.label}
                                value={tax.amount}
                            />
                        ))}
                        <Row
                            bold
                            label={t('billing.total')}
                            value={locked.total}
                        />
                        {locked.prices_include_tax && (
                            <p className="text-right text-xs text-muted-foreground">
                                {t('billing.prices_include_tax')}
                            </p>
                        )}
                        {locked.amount_paid && (
                            <Row
                                label={t('invoices.paid')}
                                value={locked.amount_paid}
                            />
                        )}
                    </dl>
                    <div className="rounded-lg bg-muted/50 p-4 text-center">
                        <p className="text-sm text-muted-foreground">
                            {t('documents.public.amount_due')}
                        </p>
                        <p
                            className="text-3xl font-bold tabular-nums"
                            data-test="locked-amount"
                        >
                            {locked.amount_due}
                        </p>
                    </div>
                    {canPay && (
                        <Button
                            className="min-h-12 w-full text-base"
                            style={{ backgroundColor: color }}
                            disabled={paying}
                            onClick={() =>
                                router.post(
                                    payRoute(token).url,
                                    {},
                                    {
                                        onStart: () => setPaying(true),
                                        onFinish: () => setPaying(false),
                                    },
                                )
                            }
                        >
                            <CreditCard />
                            {t('documents.public.pay_button', {
                                amount: locked.amount_due,
                            })}
                        </Button>
                    )}
                    {errors?.pay && (
                        <p className="text-sm text-destructive">{errors.pay}</p>
                    )}
                    {locked.warranty_terms && (
                        <div className="text-xs">
                            <p className="font-medium">
                                {t('billing.warranty_terms')}
                            </p>
                            <p className="whitespace-pre-line text-muted-foreground">
                                {locked.warranty_terms}
                            </p>
                        </div>
                    )}
                    <p className="text-center text-xs text-muted-foreground">
                        {t('documents.public.locked_note')}
                    </p>
                </main>
            </div>
        </>
    );
}

function FullDocument({
    token,
    document: doc,
    canPay,
    estimate = null,
    report = null,
}: {
    token: string;
    document: PrintedDocument;
    canPay: boolean;
    estimate?: EstimateActions | null;
    report?: {
        text: string | null;
        photos: { url: string; caption: string | null }[];
    } | null;
}) {
    const t = useTrans();
    const { errors } = usePage().props as { errors?: Record<string, string> };
    const [paying, setPaying] = useState(false);
    const [approveOpen, setApproveOpen] = useState(false);
    const [declineOpen, setDeclineOpen] = useState(false);
    const brandName = doc.brand.name ?? doc.brand.fallback_name;
    const due = (doc.balance_minor ?? 0) > 0;
    const approval = doc.approval;

    // Optional lines the customer ticks; the totals follow live while they can still approve.
    const [selected, setSelected] = useState<number[]>(
        () =>
            estimate?.calc.items
                .filter((item) => item.optional && item.selected)
                .map((item) => item.id) ?? [],
    );
    const choosing = estimate?.can_approve ?? false;
    const live =
        estimate && choosing ? estimateTotals(estimate.calc, selected) : null;
    const money = (minor: number) =>
        estimate
            ? formatMoney(minor, estimate.calc.currency, estimate.calc.locale)
            : '';
    const subtotal = live ? money(live.subtotal) : doc.subtotal;
    const discount = live
        ? live.discount > 0
            ? money(-live.discount)
            : null
        : doc.discount;
    const taxes = live
        ? live.taxes.map((tax) => ({
              label: t(
                  doc.prices_include_tax
                      ? 'billing.includes_tax'
                      : 'billing.tax_line',
                  { name: tax.name, rate: tax.rate },
              ),
              amount: money(tax.amount),
          }))
        : doc.taxes;
    const total = live ? money(live.total) : doc.total;
    const deposit = live
        ? live.deposit > 0
            ? money(live.deposit)
            : null
        : (approval?.deposit ?? null);

    const toggle = (id: number, on: boolean) =>
        setSelected((current) =>
            on ? [...current, id] : current.filter((x) => x !== id),
        );

    const payDeposit = () =>
        router.post(
            depositRoute(token).url,
            {},
            {
                onStart: () => setPaying(true),
                onFinish: () => setPaying(false),
            },
        );

    const pay = () =>
        router.post(
            payRoute(token).url,
            {},
            {
                onStart: () => setPaying(true),
                onFinish: () => setPaying(false),
            },
        );

    return (
        <>
            <Head title={`${doc.title} ${doc.number} · ${brandName}`} />

            <div className="min-h-screen bg-muted/40 py-6">
                <main className="mx-auto max-w-2xl space-y-4 bg-background p-5 shadow-sm sm:rounded-lg">
                    <div
                        className="-mx-5 -mt-5 h-1.5 sm:rounded-t-lg"
                        style={{ backgroundColor: doc.brand.color }}
                    />

                    <header className="flex flex-wrap items-start justify-between gap-4">
                        <div className="text-sm">
                            {doc.brand.logo && (
                                <img
                                    src={doc.brand.logo}
                                    alt={brandName}
                                    className="mb-2 max-h-14 max-w-48"
                                />
                            )}
                            <p className="text-base font-semibold">
                                {brandName}
                            </p>
                            {[
                                doc.brand.address,
                                doc.brand.phone,
                                doc.brand.email,
                                doc.brand.website,
                            ]
                                .filter(Boolean)
                                .map((line) => (
                                    <p
                                        key={line}
                                        className="text-muted-foreground"
                                    >
                                        {line}
                                    </p>
                                ))}
                        </div>
                        <div className="text-sm sm:text-right">
                            <p
                                className="text-2xl font-bold"
                                style={{ color: doc.brand.color }}
                            >
                                {doc.title}
                            </p>
                            <p>{doc.number}</p>
                            <p className="text-muted-foreground">
                                {doc.issued_on}
                            </p>
                            {doc.due_on && (
                                <p className="text-muted-foreground">
                                    {t('documents.due')}: {doc.due_on}
                                </p>
                            )}
                            {doc.valid_until && (
                                <p className="text-muted-foreground">
                                    {t('documents.valid_until')}:{' '}
                                    {doc.valid_until}
                                </p>
                            )}
                        </div>
                    </header>

                    <section className="grid gap-3 text-sm sm:grid-cols-2">
                        <div>
                            <p className="text-xs text-muted-foreground uppercase">
                                {t('documents.bill_to')}
                            </p>
                            <p className="font-medium">{doc.customer.name}</p>
                            {doc.customer.attn && (
                                <p>
                                    {t('documents.attn', {
                                        name: doc.customer.attn,
                                    })}
                                </p>
                            )}
                            {doc.customer.address && (
                                <p>{doc.customer.address}</p>
                            )}
                        </div>
                        {doc.service && (
                            <div data-test="service-address">
                                <p className="text-xs text-muted-foreground uppercase">
                                    {t('documents.service_address')}
                                </p>
                                <p>{doc.service.address}</p>
                                {doc.service.tenant && (
                                    <p>
                                        {t('documents.tenant', {
                                            name: doc.service.tenant,
                                        })}
                                    </p>
                                )}
                            </div>
                        )}
                    </section>

                    {choosing && doc.items.some((item) => item.optional) && (
                        <p className="text-sm text-muted-foreground">
                            {t('estimates.online.choose_hint')}
                        </p>
                    )}
                    <ul className="divide-y rounded-lg border text-sm">
                        {doc.items.map((item, i) => (
                            <li
                                key={i}
                                className={
                                    item.optional &&
                                    !(choosing
                                        ? selected.includes(item.id)
                                        : item.included)
                                        ? 'flex gap-3 p-3 text-muted-foreground'
                                        : 'flex gap-3 p-3'
                                }
                            >
                                {item.optional && choosing && (
                                    <Checkbox
                                        className="mt-0.5 size-6"
                                        aria-label={item.description}
                                        checked={selected.includes(item.id)}
                                        onCheckedChange={(c) =>
                                            toggle(item.id, c === true)
                                        }
                                    />
                                )}
                                <div className="min-w-0 flex-1">
                                    {item.optional && (
                                        <p className="text-xs font-medium text-muted-foreground uppercase">
                                            {choosing
                                                ? t('estimates.optional')
                                                : item.included
                                                  ? t(
                                                        'estimates.optional_included',
                                                    )
                                                  : t(
                                                        'estimates.optional_not_included',
                                                    )}
                                        </p>
                                    )}
                                    <p className="whitespace-pre-line">
                                        {item.description}
                                    </p>
                                    <LineFacts item={item} />
                                </div>
                                <span className="tabular-nums">
                                    {item.total}
                                </span>
                            </li>
                        ))}
                    </ul>

                    <dl className="ml-auto max-w-xs space-y-1 text-sm">
                        <Row label={t('billing.subtotal')} value={subtotal} />
                        {discount && (
                            <Row
                                label={t('billing.discount')}
                                value={discount}
                            />
                        )}
                        {taxes.map((tax) => (
                            <Row
                                key={tax.label}
                                label={tax.label}
                                value={tax.amount}
                            />
                        ))}
                        <Row bold label={t('billing.total')} value={total} />
                        {doc.prices_include_tax && (
                            <p className="text-right text-xs text-muted-foreground">
                                {t('billing.prices_include_tax')}
                            </p>
                        )}
                        {doc.amount_paid && (
                            <Row
                                label={t('invoices.paid')}
                                value={doc.amount_paid}
                            />
                        )}
                        {doc.balance !== null && (
                            <Row
                                bold
                                label={t('invoices.balance')}
                                value={doc.balance}
                            />
                        )}
                        {deposit && (
                            <Row
                                label={
                                    approval?.deposit_percent
                                        ? t('estimates.deposit_percent', {
                                              percent: approval.deposit_percent,
                                          })
                                        : t('estimates.deposit')
                                }
                                value={deposit}
                            />
                        )}
                        {approval?.deposit_paid && (
                            <Row
                                label={t('estimates.deposit_paid')}
                                value={approval.deposit_paid}
                            />
                        )}
                    </dl>

                    {estimate && approval && (
                        <EstimateStatus
                            status={doc.status}
                            approval={approval}
                            actions={estimate}
                            deposit={deposit}
                            validUntil={doc.valid_until}
                        />
                    )}
                    {estimate?.can_pay_deposit && approval?.deposit_due && (
                        <Button
                            className="min-h-12 w-full text-base"
                            style={{ backgroundColor: doc.brand.color }}
                            disabled={paying}
                            onClick={payDeposit}
                        >
                            <CreditCard />
                            {t('estimates.online.pay_deposit', {
                                amount: approval.deposit_due,
                            })}
                        </Button>
                    )}
                    {estimate &&
                        (estimate.can_approve || estimate.can_decline) && (
                            <div className="grid gap-2 sm:grid-cols-2">
                                {estimate.can_approve && (
                                    <Button
                                        className="min-h-12 text-base"
                                        style={{
                                            backgroundColor: doc.brand.color,
                                        }}
                                        onClick={() => setApproveOpen(true)}
                                    >
                                        <CheckCircle2 />
                                        {t('estimates.online.approve')}
                                    </Button>
                                )}
                                {estimate.can_decline && (
                                    <Button
                                        variant="outline"
                                        className="min-h-12 text-base"
                                        onClick={() => setDeclineOpen(true)}
                                    >
                                        <XCircle />
                                        {t('estimates.online.decline')}
                                    </Button>
                                )}
                            </div>
                        )}

                    {doc.kind === 'invoice' && doc.status === 'void' && (
                        <p className="rounded-md bg-muted p-3 text-sm">
                            {t('documents.public.void')}
                        </p>
                    )}
                    {doc.kind === 'invoice' &&
                        doc.status !== 'void' &&
                        !due && (
                            <p className="rounded-md bg-green-50 p-3 text-sm text-green-800">
                                {t('documents.public.paid')}
                            </p>
                        )}
                    {canPay && (
                        <Button
                            className="min-h-12 w-full text-base"
                            style={{ backgroundColor: doc.brand.color }}
                            disabled={paying}
                            onClick={pay}
                        >
                            <CreditCard />
                            {t('documents.public.pay', {
                                amount: doc.balance ?? '',
                            })}
                        </Button>
                    )}
                    {errors?.pay && (
                        <p className="text-sm text-destructive">{errors.pay}</p>
                    )}

                    <Button
                        variant="outline"
                        className="min-h-11 w-full"
                        asChild
                    >
                        <a
                            href={pdfRoute(token).url}
                            target="_blank"
                            rel="noreferrer"
                        >
                            <Download /> {t('documents.public.download')}
                        </a>
                    </Button>

                    {doc.notes && (
                        <p className="rounded-md bg-muted/50 p-3 text-sm whitespace-pre-line">
                            {doc.notes}
                        </p>
                    )}
                    {report && (
                        <section
                            className="space-y-3"
                            data-test="public-report"
                        >
                            <h2 className="border-b pb-1 text-base font-semibold">
                                {t('service_reports.pdf_title')}
                            </h2>
                            {report.text && (
                                <p className="text-sm whitespace-pre-line">
                                    {report.text}
                                </p>
                            )}
                            {report.photos.length > 0 && (
                                <div className="grid grid-cols-2 gap-3">
                                    {report.photos.map((photo) => (
                                        <figure
                                            key={photo.url}
                                            className="space-y-1"
                                        >
                                            <a
                                                href={photo.url}
                                                target="_blank"
                                                rel="noreferrer"
                                            >
                                                <img
                                                    src={photo.url}
                                                    alt={photo.caption ?? ''}
                                                    loading="lazy"
                                                    className="aspect-[4/3] w-full rounded-md object-cover"
                                                />
                                            </a>
                                            {photo.caption && (
                                                <figcaption className="text-xs text-muted-foreground">
                                                    {photo.caption}
                                                </figcaption>
                                            )}
                                        </figure>
                                    ))}
                                </div>
                            )}
                        </section>
                    )}
                    {doc.warranty_terms &&
                        doc.items.some((item) => item.warranty) && (
                            <div className="text-sm">
                                <p className="font-medium">
                                    {t('billing.warranty_terms')}
                                </p>
                                <p className="whitespace-pre-line text-muted-foreground">
                                    {doc.warranty_terms}
                                </p>
                            </div>
                        )}
                    {doc.terms && (
                        <div className="text-sm">
                            <p className="font-medium">
                                {t('documents.terms')}
                            </p>
                            <p className="whitespace-pre-line text-muted-foreground">
                                {doc.terms}
                            </p>
                        </div>
                    )}
                    {doc.brand.tax_number && (
                        <p className="text-xs text-muted-foreground">
                            {t('documents.tax_number', {
                                number: doc.brand.tax_number,
                            })}
                        </p>
                    )}
                    {doc.footer && (
                        <p className="border-t pt-3 text-center text-xs text-muted-foreground">
                            {doc.footer}
                        </p>
                    )}
                </main>
            </div>

            {estimate?.can_approve && (
                <ApproveDialog
                    open={approveOpen}
                    onOpenChange={setApproveOpen}
                    token={token}
                    actions={estimate}
                    selected={selected}
                    total={total}
                    deposit={deposit}
                    color={doc.brand.color}
                />
            )}
            {estimate?.can_decline && (
                <DeclineDialog
                    open={declineOpen}
                    onOpenChange={setDeclineOpen}
                    token={token}
                />
            )}
        </>
    );
}

/**
 * Where the estimate stands for the customer: approved (with their signature and the deposit), declined, expired.
 */
function EstimateStatus({
    status,
    approval,
    actions,
    deposit,
    validUntil,
}: {
    status: string;
    approval: NonNullable<PrintedDocument['approval']>;
    actions: EstimateActions;
    deposit: string | null;
    validUntil: string | null;
}) {
    const t = useTrans();

    if (status === 'revised') {
        return (
            <div className="space-y-2 rounded-md bg-amber-50 p-3 text-sm text-amber-900">
                <p>{t('estimates.online.revised')}</p>
                {actions.latest_url && (
                    <a
                        href={actions.latest_url}
                        className="font-medium underline"
                    >
                        {t('estimates.online.view_latest')}
                    </a>
                )}
            </div>
        );
    }

    if (status === 'invoiced') {
        return (
            <p className="rounded-md bg-muted p-3 text-sm">
                {t('estimates.online.invoiced')}
            </p>
        );
    }

    if (status === 'approved') {
        return (
            <div className="space-y-2 rounded-md bg-green-50 p-3 text-sm text-green-900">
                <p className="flex items-center gap-2 font-medium">
                    <CheckCircle2 className="size-4" />
                    {t('estimates.online.approved_notice', {
                        date: approval.approved_at ?? '',
                    })}
                </p>
                {approval.online && <Signature approval={approval} />}
                {approval.deposit_paid && (
                    <p>
                        {t('estimates.online.deposit_received', {
                            amount: approval.deposit_paid,
                        })}
                    </p>
                )}
                {approval.deposit_due_minor > 0 && !actions.online_payments && (
                    <p>
                        {t('estimates.online.deposit_contact', {
                            amount: approval.deposit_due ?? '',
                        })}
                    </p>
                )}
            </div>
        );
    }

    if (approval.expired && !actions.can_approve) {
        return (
            <p className="flex items-start gap-2 rounded-md bg-amber-50 p-3 text-sm text-amber-900">
                <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                {t('estimates.online.expired', { date: validUntil ?? '' })}
            </p>
        );
    }

    if (status === 'declined') {
        return (
            <div className="space-y-1 rounded-md bg-muted p-3 text-sm">
                <p>
                    {t('estimates.online.declined_notice', {
                        date: approval.declined_at ?? '',
                    })}
                </p>
                {approval.decline_reason && (
                    <p className="text-muted-foreground">
                        {t('estimates.online.decline_reason_label', {
                            reason: approval.decline_reason,
                        })}
                    </p>
                )}
                {actions.can_approve && (
                    <p>{t('estimates.online.reconsider')}</p>
                )}
            </div>
        );
    }

    return deposit && actions.can_approve ? (
        <p className="rounded-md bg-muted/50 p-3 text-sm">
            {t('estimates.online.deposit_asked', { amount: deposit })}
        </p>
    ) : null;
}

function Signature({
    approval,
}: {
    approval: NonNullable<PrintedDocument['approval']>;
}) {
    const t = useTrans();

    return (
        <div className="space-y-1">
            {approval.signature ? (
                <img
                    src={approval.signature}
                    alt={t('estimates.online.signature')}
                    className="h-20 max-w-64 rounded border bg-white object-contain"
                />
            ) : (
                <p className="font-serif text-2xl italic">
                    {approval.signer_name}
                </p>
            )}
            <p className="text-xs">
                {t('estimates.online.signed_by', {
                    name: approval.signer_name ?? '',
                    date: approval.approved_at ?? '',
                })}
            </p>
        </div>
    );
}

/** Quantity × price, taxes and warranty of a line. */
function LineFacts({ item }: { item: LineFactsData }) {
    const t = useTrans();

    return (
        <>
            <p className="text-xs text-muted-foreground">
                {t('billing.qty_times_price', {
                    quantity: item.unit
                        ? `${item.quantity} ${item.unit}`
                        : item.quantity,
                    price: item.unit_price,
                })}
                {item.tax_names.length > 0 && ` · ${item.tax_names.join(', ')}`}
            </p>
            {item.warranty && (
                <p className="text-xs text-muted-foreground">
                    {item.warranty_until
                        ? t('billing.warranty_until', {
                              length: item.warranty,
                              date: item.warranty_until,
                          })
                        : t('billing.warranty_line', { length: item.warranty })}
                </p>
            )}
        </>
    );
}

function Row({
    label,
    value,
    bold = false,
}: {
    label: string;
    value: string;
    bold?: boolean;
}) {
    return (
        <div
            className={
                bold
                    ? 'flex justify-between border-t pt-1 text-base font-semibold'
                    : 'flex justify-between'
            }
        >
            <dt>{label}</dt>
            <dd className="tabular-nums">{value}</dd>
        </div>
    );
}
