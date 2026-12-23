import { Head, Link, router } from '@inertiajs/react';
import { Plus, Receipt } from 'lucide-react';
import { InvoiceDueBadge } from '@/components/billing/invoice-due-badge';
import { useMoney } from '@/components/billing/money';
import type { DocumentRow } from '@/components/billing/types';
import { PaginationLinks } from '@/components/pagination-links';
import type { Paginated } from '@/components/pagination-links';
import { headerButtonClass, ScreenHeader } from '@/components/screen-header';
import { Button } from '@/components/ui/button';
import { DataTable } from '@/components/ui/data-table';
import { EmptyState } from '@/components/ui/empty-state';
import { FilterChips } from '@/components/ui/filter-chips';
import { SearchField } from '@/components/ui/search-field';
import { useCompanyTime } from '@/lib/datetime';
import { useTrans } from '@/lib/i18n';
import { usePhone } from '@/lib/phone';
import { index, show, start } from '@/routes/invoices';

type Filters = {
    search: string;
    status: string;
    created_by?: number | null;
    sort?: string;
    dir?: 'asc' | 'desc';
};
type Total = { currency: string; amount: number };

const FILTERS = ['unpaid', 'paid', 'refunded', 'all'] as const;

/** A row's extras for paid invoices (owner's task of November 26). */
type InvoiceRow = DocumentRow & {
    walk_in?: boolean;
    phone?: string | null;
    first_line?: string | null;
    paid_at?: string | null;
    paid_method?: string | null;
    card_last4?: string | null;
    created_by_name?: string | null;
    delivery?: 'sent' | 'opened' | 'paid' | null;
};

/**
 * Invoices (UX-REDESIGN §10.1): Outstanding and Overdue totals on top, Unpaid · Paid · Refunded · All (Unpaid by
 * default; owner's task of November 26), live search over every status, one row per invoice with where it stands.
 * A paid row shows the customer (or Walk-in), phone, what was done, the amount, how and when it was paid.
 */
export default function InvoicesIndex({
    invoices,
    hasInvoices,
    filters,
    outstandingTotals,
    overdueTotals,
    creators = [],
}: {
    invoices: Paginated<InvoiceRow>;
    hasInvoices: boolean;
    filters: Filters;
    outstandingTotals: Total[];
    overdueTotals: Total[];
    creators?: { value: string; label: string }[];
}) {
    const t = useTrans();
    const phoneText = usePhone();
    const money = useMoney();
    const time = useCompanyTime();

    const apply = (next: Partial<Filters>) =>
        router.get(
            index().url,
            Object.fromEntries(
                Object.entries({ ...filters, ...next }).filter(
                    ([, value]) =>
                        value !== '' && value !== null && value !== undefined,
                ),
            ),
            { preserveState: true, preserveScroll: true, replace: true },
        );

    const sum = (totals: Total[]) =>
        totals.length > 0
            ? totals.map((row) => money(row.amount, row.currency)).join(' + ')
            : money(0);

    const emptyTitle =
        filters.search !== ''
            ? t('invoices.empty')
            : !hasInvoices
              ? t('invoices.first_invoice')
              : filters.status === 'overdue'
                ? t('invoices.empty_overdue')
                : filters.status === 'paid'
                  ? t('invoices.empty_paid')
                  : filters.status === 'refunded'
                    ? t('invoices.empty_refunded')
                    : filters.status === 'unpaid'
                      ? t('invoices.empty_outstanding')
                      : t('invoices.empty');

    return (
        <>
            <Head title={t('invoices.title')} />

            <ScreenHeader
                title={t('invoices.title')}
                actions={
                    <Link
                        href={start()}
                        className={headerButtonClass}
                        aria-label={t('invoices.add')}
                        title={t('invoices.add')}
                        data-test="add-invoice"
                    >
                        <Plus className="size-5" />
                    </Link>
                }
            />

            <div className="mx-auto w-full max-w-3xl space-y-3 p-4 sm:p-6 lg:max-w-[1440px]">
                <div className="grid grid-cols-2 gap-3">
                    <button
                        type="button"
                        onClick={() => apply({ status: 'unpaid' })}
                        className="da-card da-press p-3 text-left"
                        data-test="metric-outstanding"
                    >
                        <div className="text-xs font-medium text-muted-foreground">
                            {t('invoices.outstanding')}
                        </div>
                        <div className="text-xl font-bold tabular-nums">
                            {sum(outstandingTotals)}
                        </div>
                    </button>
                    <button
                        type="button"
                        onClick={() => apply({ status: 'overdue' })}
                        className="da-card da-press p-3 text-left"
                        data-test="metric-overdue"
                    >
                        <div className="text-xs font-medium text-muted-foreground">
                            {t('invoices.overdue')}
                        </div>
                        <div
                            className={
                                overdueTotals.length > 0
                                    ? 'text-xl font-bold text-danger tabular-nums'
                                    : 'text-xl font-bold tabular-nums'
                            }
                        >
                            {sum(overdueTotals)}
                        </div>
                    </button>
                </div>

                <SearchField
                    value={filters.search}
                    placeholder={t('invoices.search')}
                    onSearch={(search) => apply({ search })}
                />

                <FilterChips
                    label={t('invoices.filter')}
                    selected={[filters.status]}
                    onChange={(status) => apply({ status })}
                    chips={FILTERS.map((value) => ({
                        value,
                        label: t(`invoices.filters.${value}`),
                    }))}
                />

                {creators.length > 0 && (
                    <label className="flex items-center gap-2 text-sm">
                        <span className="shrink-0 text-muted-foreground">
                            {t('invoices.created_by')}
                        </span>
                        <select
                            className="h-11 min-w-0 flex-1 rounded-md border bg-background px-2"
                            value={filters.created_by ?? ''}
                            onChange={(e) =>
                                apply({
                                    created_by: e.target.value
                                        ? Number(e.target.value)
                                        : null,
                                })
                            }
                            data-test="invoices-created-by"
                        >
                            <option value="">
                                {t('invoices.created_by_all')}
                            </option>
                            {creators.map((c) => (
                                <option key={c.value} value={c.value}>
                                    {c.label}
                                </option>
                            ))}
                        </select>
                    </label>
                )}

                {invoices.data.length === 0 ? (
                    <div className="da-card">
                        <EmptyState
                            icon={Receipt}
                            title={emptyTitle}
                            action={
                                hasInvoices && filters.status !== 'all' ? (
                                    <Button
                                        variant="outline"
                                        onClick={() =>
                                            apply({
                                                status: 'all',
                                                search: '',
                                            })
                                        }
                                    >
                                        {t('invoices.show_all')}
                                    </Button>
                                ) : !hasInvoices ? (
                                    <Button asChild>
                                        <Link href={start()}>
                                            <Plus />
                                            {t('invoices.add')}
                                        </Link>
                                    </Button>
                                ) : undefined
                            }
                        />
                    </div>
                ) : (
                    <>
                        <DataTable
                            className="hidden lg:block"
                            label={t('invoices.title')}
                            rows={invoices.data}
                            rowKey={(invoice) => invoice.id}
                            rowHref={(invoice) => show(invoice.id)}
                            sort={filters.sort}
                            dir={filters.dir}
                            sortUrl={index().url}
                            query={{
                                search: filters.search,
                                status: filters.status,
                            }}
                            columns={[
                                {
                                    key: 'number',
                                    label: '#',
                                    sort: 'number',
                                    render: (r) => r.number,
                                },
                                {
                                    key: 'customer',
                                    label: t('invoices.customer'),
                                    sort: 'customer',
                                    render: (r) =>
                                        r.walk_in
                                            ? t('invoices.walk_in')
                                            : [r.customer, phoneText(r.phone)]
                                                  .filter(Boolean)
                                                  .join(' · '),
                                },
                                {
                                    key: 'paid',
                                    label: t('invoices.columns_paid'),
                                    sort: 'paid',
                                    render: (r) =>
                                        r.paid_at
                                            ? [
                                                  time.dateTime(r.paid_at),
                                                  r.paid_method,
                                              ]
                                                  .filter(Boolean)
                                                  .join(' · ')
                                            : '—',
                                },
                                {
                                    key: 'issued',
                                    label: t('invoices.columns.issued'),
                                    sort: 'issued',
                                    render: (r) => time.dateOnly(r.issued_on),
                                },
                                {
                                    key: 'due',
                                    label: t('invoices.columns.due'),
                                    sort: 'due',
                                    render: (r) =>
                                        r.due_on
                                            ? time.dateOnly(r.due_on)
                                            : '—',
                                },
                                {
                                    key: 'total',
                                    label: t('billing.total'),
                                    sort: 'total',
                                    align: 'right',
                                    render: (r) => money(r.total, r.currency),
                                },
                                {
                                    key: 'balance',
                                    label: t('invoices.balance'),
                                    sort: 'balance',
                                    align: 'right',
                                    render: (r) =>
                                        money(r.balance ?? 0, r.currency),
                                },
                                {
                                    key: 'status',
                                    label: t('invoices.columns.status'),
                                    sort: 'status',
                                    render: (r) => (
                                        <InvoiceDueBadge invoice={r} />
                                    ),
                                },
                            ]}
                        />
                        <ul
                            className="da-card divide-y overflow-hidden lg:hidden"
                            data-test="invoice-list"
                        >
                            {invoices.data.map((invoice) => (
                                <li key={invoice.id}>
                                    {invoice.paid_at &&
                                    (invoice.balance ?? 0) <= 0 ? (
                                        <PaidRow invoice={invoice} />
                                    ) : (
                                        <Link
                                            href={show(invoice.id)}
                                            className="flex min-h-16 items-center gap-3 px-3 py-2.5 hover:bg-black/[0.03]"
                                        >
                                            <div className="min-w-0 flex-1">
                                                <div className="flex min-w-0 items-center gap-2">
                                                    <span className="shrink-0 font-semibold">
                                                        {invoice.number}
                                                    </span>
                                                    <span className="truncate">
                                                        {invoice.customer}
                                                    </span>
                                                </div>
                                                {(invoice.created_by_name ||
                                                    invoice.delivery) && (
                                                    <div className="truncate text-xs text-muted-foreground">
                                                        {[
                                                            invoice.delivery &&
                                                                t(
                                                                    `invoices.delivery.${invoice.delivery}`,
                                                                ),
                                                            creators.length >
                                                                0 &&
                                                                invoice.created_by_name &&
                                                                t(
                                                                    'invoices.created_by_name',
                                                                    {
                                                                        name: invoice.created_by_name,
                                                                    },
                                                                ),
                                                        ]
                                                            .filter(Boolean)
                                                            .join(' · ')}
                                                    </div>
                                                )}
                                                <div className="truncate text-sm text-muted-foreground">
                                                    {invoice.due_on
                                                        ? t(
                                                              'invoices.issued_due',
                                                              {
                                                                  issued: time.dateOnly(
                                                                      invoice.issued_on,
                                                                  ),
                                                                  due: time.dateOnly(
                                                                      invoice.due_on,
                                                                  ),
                                                              },
                                                          )
                                                        : time.dateOnly(
                                                              invoice.issued_on,
                                                          )}
                                                </div>
                                            </div>
                                            <div className="flex shrink-0 flex-col items-end gap-1">
                                                <span className="font-semibold tabular-nums">
                                                    {money(
                                                        invoice.balance !==
                                                            null &&
                                                            invoice.balance >
                                                                0 &&
                                                            invoice.status !==
                                                                'void'
                                                            ? invoice.balance
                                                            : invoice.total,
                                                        invoice.currency,
                                                    )}
                                                </span>
                                                <InvoiceDueBadge
                                                    invoice={invoice}
                                                />
                                            </div>
                                        </Link>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </>
                )}

                <PaginationLinks links={invoices.links} />
            </div>
        </>
    );
}

InvoicesIndex.layout = {
    breadcrumbs: [{ title: 'invoices.title', href: index() }],
};

/** A paid invoice: customer (or Walk-in) and phone, what was done, amount, how and when it was paid, number. */
function PaidRow({ invoice }: { invoice: InvoiceRow }) {
    const t = useTrans();
    const phone = usePhone();
    const money = useMoney();
    const time = useCompanyTime();

    return (
        <Link
            href={show(invoice.id)}
            className="flex min-h-16 items-start gap-3 px-3 py-2.5 hover:bg-black/[0.03]"
            data-test="invoice-paid-row"
        >
            <div className="min-w-0 flex-1 space-y-0.5">
                <div className="flex min-w-0 items-center gap-2">
                    <span className="truncate font-semibold">
                        {invoice.walk_in
                            ? t('invoices.walk_in')
                            : invoice.customer}
                    </span>
                    {invoice.phone && (
                        <span className="shrink-0 text-sm text-muted-foreground">
                            {phone(invoice.phone)}
                        </span>
                    )}
                </div>
                {invoice.first_line && (
                    <div className="truncate text-sm">{invoice.first_line}</div>
                )}
                <div className="truncate text-xs text-muted-foreground">
                    {[
                        invoice.paid_method,
                        invoice.paid_at ? time.dateTime(invoice.paid_at) : null,
                        `#${invoice.number}`,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                </div>
            </div>
            <div className="flex shrink-0 flex-col items-end gap-1">
                <span className="font-semibold tabular-nums">
                    {money(invoice.total, invoice.currency)}
                </span>
                <InvoiceDueBadge invoice={invoice} />
            </div>
        </Link>
    );
}
