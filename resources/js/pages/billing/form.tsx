import { Head, Link, useForm, usePage } from '@inertiajs/react';
import {
    CalendarDays,
    Download,
    FileText,
    Plus,
    ShieldCheck,
    X,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useRef, useState } from 'react';
import {
    computeTotals,
    currencyDecimals,
    currencySymbol,
    fromMinor,
    normalizeNumber,
    parseNumber,
    toMinor,
    toNumber,
    useMoney,
} from '@/components/billing/money';
import { WarrantyLength } from '@/components/billing/warranty-length';
import { buyerValue } from '@/components/billing/who-paid';
import { TaxIncludedSwitch } from '@/components/billing/tax-included-switch';
import { NumberHint } from '@/components/billing/number-hint';
import { depositFor } from '@/components/billing/estimate-approval';
import { AddItemSheet } from '@/components/billing/add-item-sheet';
import { ServiceCallChip } from '@/components/billing/service-call-chip';
import { BillToBlock } from '@/components/billing/bill-to-block';
import type {
    BillToCompany,
    JobCustomer,
} from '@/components/billing/bill-to-block';
import {
    AddressEntry,
    emptyAddress,
} from '@/components/customers/address-entry';
import type { AddressData } from '@/components/customers/address-entry';
import { PhoneInput } from '@/components/ui/phone-input';
import { ReportPhotos, ReportText } from '@/components/reports/report-editor';
import type {
    JobPhotoOption,
    ReportPhotoItem,
} from '@/components/reports/report-editor';
import {
    LineEditor,
    lineWarranty,
    newLine,
    servicePatch,
} from '@/components/billing/line-editor';
import type {
    DocumentWarranty,
    Length,
    Line,
    LineKind,
    LineSetup,
} from '@/components/billing/line-editor';
import type {
    BillingDocument,
    DocumentItem,
    DocumentKind,
    DocumentRow,
    JobEstimate,
    JobSummary,
    ServiceOption,
    TaxOption,
} from '@/components/billing/types';
import { FormField } from '@/components/form-field';
import InputError from '@/components/input-error';
import { ScreenHeader } from '@/components/screen-header';
import { StickyActionBar } from '@/components/ui/sticky-action-bar';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import { Textarea } from '@/components/ui/textarea';
import { useCompanyTime } from '@/lib/datetime';
import {
    MATCH_ERROR,
    PhoneMatchCard,
    PhoneMatchDialog,
    PickedCustomer,
    pickedProperty,
    usePhoneMatches,
} from '@/components/customers/phone-match';
import type { PhoneMatch } from '@/components/customers/phone-match';
import { useTrans } from '@/lib/i18n';
import { customerView } from '@/routes/invoices';
import { withServiceCall } from '@/lib/service-call';
import type { ServiceCall } from '@/lib/service-call';
import {
    show as showEstimate,
    store as storeEstimate,
    update as updateEstimate,
} from '@/routes/estimates';
import {
    show as showInvoice,
    start as startInvoice,
    store as storeInvoice,
    storeBlank as storeBlankInvoice,
    update as updateInvoice,
} from '@/routes/invoices';
import { show as showJob } from '@/routes/jobs';

type FormData = {
    issued_on: string;
    valid_until: string;
    due_on: string;
    discount_type: '' | 'amount' | 'percent';
    discount_value: string;
    notes: string;
    tax_rate_ids: number[];
    items: Line[];
    deposit_type: '' | 'amount' | 'percent';
    deposit_value: string;
    /** A new invoice made from an approved estimate: the estimate becomes invoiced. */
    estimate_id: number | null;
    /** "Price includes tax" under the lines: off on every new document. */
    prices_include_tax: boolean;
    /** Invoices: "Lock until paid", on by default. */
    lock_until_paid: boolean;
    /** "+ Add report": text and photos under the lines (owner's task of November 25). */
    report: { enabled: boolean; text: string; photos: ReportPhotoItem[] };
    /** "Bill to" (December 18 task): null = the job's customer. */
    bill_to: BillToCompany | null;
    bill_to_always: boolean;
    /** "New invoice — new customer": the customer typed on the invoice. */
    customer: {
        name: string;
        phone: string;
        email: string;
        property: AddressData;
        /** Picked on "Already a customer", with one of their addresses (null: the typed one is added). */
        customer_id: number | null;
        property_id: number | null;
        different_person: boolean;
    };
};

/**
 * Estimate or invoice form: compact item rows that open on tap, one "Add item" sheet (price book or custom line),
 * dates folded into one line and the totals above a pinned Save button. Works with one hand on a phone;
 * totals update as you type (the server recalculates them on save).
 */
export default function BillingForm({
    kind,
    document,
    job,
    taxRates,
    today,
    defaultDueOn,
    services = [],
    paymentTerms,
    defaultValidUntil = null,
    canTakeDeposit = false,
    prefillItems = null,
    lineSetup,
    existingInvoices = [],
    estimates = [],
    fromEstimateId = null,
    report = { enabled: false, text: '', photos: [] },
    jobPhotos: initialJobPhotos = [],
    serviceCall = null,
    billTo = null,
    billToAlways = false,
    billToOptions = [],
    billToMissing = false,
    jobCustomer = null,
    newCustomer = false,
}: {
    kind: DocumentKind;
    document: BillingDocument | null;
    /** Null only for "New invoice — new customer" (the job is made on save). */
    job: JobSummary | null;
    billTo?: BillToCompany | null;
    billToAlways?: boolean;
    billToOptions?: BillToCompany[];
    billToMissing?: boolean;
    jobCustomer?: JobCustomer | null;
    newCustomer?: boolean;
    taxRates: TaxOption[];
    today: string;
    defaultDueOn?: string;
    paymentTerms?: string;
    services?: ServiceOption[];
    defaultValidUntil?: string | null;
    canTakeDeposit?: boolean;
    /** Lines to start a new document with (e.g. the diagnostic fee). */
    prefillItems?:
        | {
              description: string;
              unit_price: number | null;
              taxable: boolean;
              kind?: LineKind;
              quantity?: string;
              warranty_value?: number | null;
              warranty_unit?: string | null;
          }[]
        | null;
    lineSetup: LineSetup;
    /** Invoices this job already has (new invoice only). */
    existingInvoices?: DocumentRow[];
    /** Estimates of the job, for "From estimate" in Add item (invoices). */
    estimates?: JobEstimate[];
    /** The approved estimate a new invoice starts from (UX-REDESIGN §21.2). */
    fromEstimateId?: number | null;
    report?: { enabled: boolean; text: string; photos: ReportPhotoItem[] };
    jobPhotos?: JobPhotoOption[];
    /** The "Service call" chip over the first line (invoices; Company → Invoices). */
    serviceCall?: ServiceCall | null;
}) {
    const t = useTrans();
    const time = useCompanyTime();
    const { auth } = usePage().props;
    // A document keeps the currency it was created with.
    const currency = document?.currency ?? auth.company?.currency ?? 'USD';
    const symbol = currencySymbol(currency, auth.company?.locale);
    const money = useMoney(currency);
    const group = kind === 'invoice' ? 'invoices' : 'estimates';

    // A new line gets the default taxes that apply to its type (e.g. a sales tax on parts and materials only).
    const defaultTaxIds = (lineKind: LineKind) =>
        taxRates
            .filter((r) => r.is_default && r.applies_to.includes(lineKind))
            .map((r) => r.id);

    // A saved line as an editable row; copied lines (from an estimate) get no id.
    const lineFromItem = (item: DocumentItem, keepId: boolean) =>
        newLine({
            ...(keepId ? { id: item.id } : {}),
            costs_editable: item.costs_editable !== false,
            description: item.description,
            quantity: String(Number(item.quantity)),
            unit_price: fromMinor(item.unit_price, currency),
            taxable: item.taxable,
            tax_rate_ids: item.tax_rate_ids ?? null,
            optional: kind === 'estimate' && item.optional,
            selected: kind === 'estimate' ? item.selected : true,
            kind: item.kind,
            service_id: item.service_id,
            part_number: item.part_number ?? '',
            supplier: item.supplier ?? '',
            unit: item.unit ?? '',
            unit_cost:
                item.unit_cost !== null
                    ? fromMinor(item.unit_cost, currency)
                    : '',
            supplier_taxes: Object.fromEntries(
                item.supplier_taxes.map((tax) => [
                    String(tax.tax_rate_id),
                    fromMinor(tax.amount, currency),
                ]),
            ),
            bill_to_customer: item.bill_to_customer,
            warranty_value:
                item.warranty_value === null ? '' : String(item.warranty_value),
            warranty_unit: item.warranty_unit ?? 'days',
            // A saved line follows the document's warranty when it has the same one.
            warranty_own: ownWarranty(item),
            price_touched: true,
            // Other taxes than its type gets by default: chosen by hand.
            taxes_own:
                item.taxable !== true ||
                (item.tax_rate_ids !== null &&
                    [...item.tax_rate_ids].sort((a, b) => a - b).join() !==
                        [...defaultTaxIds(item.kind)]
                            .sort((a, b) => a - b)
                            .join()),
            ...(item.paid_by_editable || item.paid_out
                ? {
                      paid_by: item.paid_by ?? null,
                      paid_by_saved: item.paid_by ?? null,
                      paid_by_editable: item.paid_by_editable === true,
                      paid_out: item.paid_out === true,
                  }
                : { paid_by: lineSetup.buyers?.default ?? null }),
        });
    const fromEstimate = document
        ? undefined
        : estimates.find((estimate) => estimate.id === fromEstimateId);

    // The warranty for the whole document (owner's fixes, October 19): labour and parts from the company's settings;
    // a saved document shows the warranty of its first labour and part lines. A line has its own only under More.
    const savedWarranty = (lineKind: LineKind, fallback: Length): Length => {
        const line = (document?.items ?? fromEstimate?.items ?? []).find(
            (item) => item.kind === lineKind && item.warranty_value !== null,
        );

        return line
            ? {
                  value: line.warranty_value ?? 0,
                  unit: line.warranty_unit ?? 'days',
              }
            : fallback;
    };
    const [docWarranty, setDocWarranty] = useState<DocumentWarranty>(() => ({
        labor: savedWarranty('service', lineSetup.warranty.labor),
        parts: savedWarranty('part', lineSetup.warranty.parts),
    }));
    const sameLength = (a: Length, b: Length) =>
        a.value === b.value && a.unit === b.unit;
    const [warrantyTouched, setWarrantyTouched] = useState(
        () =>
            !sameLength(docWarranty.labor, lineSetup.warranty.labor) ||
            !sameLength(docWarranty.parts, lineSetup.warranty.parts),
    );
    const [warrantyOpen, setWarrantyOpen] = useState(false);
    const changeWarranty = (part: keyof DocumentWarranty, length: Length) => {
        const lineKind = part === 'parts' ? 'part' : 'service';
        setDocWarranty((w) => ({ ...w, [part]: length }));
        setWarrantyTouched(true);
        // Chosen for the whole document: every line of the type follows it.
        form.setData((d) => ({
            ...d,
            items: d.items.map((line) =>
                line.kind === lineKind
                    ? { ...line, warranty_own: false }
                    : line,
            ),
        }));
    };
    const lengthText = (length: Length) =>
        length.value === 0
            ? t('billing.no_warranty')
            : `${length.value} ${(
                  lineSetup.warranty_units.find((u) => u.value === length.unit)
                      ?.label ?? length.unit
              ).toLowerCase()}`;
    const effectiveWarranty = warrantyTouched ? docWarranty : null;
    function ownWarranty(item: DocumentItem): boolean {
        if (item.warranty_value === null || item.kind === 'material') {
            return false;
        }
        const shared = lineWarranty(
            newLine({ kind: item.kind }),
            lineSetup,
            effectiveWarranty,
            item.unit_price,
        );

        return (
            !shared ||
            !sameLength(shared, {
                value: item.warranty_value,
                unit: item.warranty_unit ?? 'days',
            })
        );
    }
    const warrantyOf = (line: Line) =>
        lineWarranty(
            line,
            lineSetup,
            effectiveWarranty,
            toMinor(line.unit_price, currency),
        );
    const form = useForm<FormData>({
        issued_on: document?.issued_on ?? today,
        valid_until: document
            ? (document.valid_until ?? '')
            : (defaultValidUntil ?? ''),
        due_on: document?.due_on ?? (document ? '' : (defaultDueOn ?? today)),
        discount_type:
            document?.discount_type ?? fromEstimate?.discount_type ?? '',
        discount_value:
            document?.discount_type && document.discount_value
                ? String(Number(document.discount_value))
                : fromEstimate?.discount_type && fromEstimate.discount_value
                  ? String(Number(fromEstimate.discount_value))
                  : '',
        notes: document?.notes ?? fromEstimate?.notes ?? '',
        lock_until_paid: document?.lock_until_paid ?? true,
        report,
        bill_to: billTo,
        bill_to_always: billToAlways,
        customer: {
            name: '',
            phone: '',
            email: '',
            property: emptyAddress(auth.company?.country ?? 'US'),
            customer_id: null,
            property_id: null,
            different_person: false,
        },
        // A saved document keeps its tax mode; an invoice from an estimate takes the estimate's (the company's, see
        // approvedEstimate); any other new document opens with the switch off: taxes on top.
        prices_include_tax:
            document?.prices_include_tax ??
            (fromEstimate
                ? (auth.company?.prices_include_tax ?? false)
                : false),
        tax_rate_ids: document
            ? document.taxes
                  .map((tax) => tax.tax_rate_id)
                  .filter((id): id is number => id !== null)
            : taxRates.filter((r) => r.is_default).map((r) => r.id),
        items: document
            ? document.items.map((item) => lineFromItem(item, true))
            : fromEstimate
              ? fromEstimate.items.map((item) => lineFromItem(item, false))
              : prefillItems
                ? prefillItems.map((item) =>
                      newLine({
                          description: item.description,
                          unit_price:
                              item.unit_price !== null
                                  ? fromMinor(item.unit_price, currency)
                                  : '',
                          taxable: item.taxable,
                          tax_rate_ids: defaultTaxIds(item.kind ?? 'service'),
                          price_touched: item.unit_price !== null,
                          ...(item.kind ? { kind: item.kind } : {}),
                          ...(item.quantity ? { quantity: item.quantity } : {}),
                          ...(item.warranty_value !== undefined &&
                          item.warranty_value !== null
                              ? {
                                    warranty_value: String(item.warranty_value),
                                    warranty_unit: item.warranty_unit ?? 'days',
                                    warranty_own: true,
                                }
                              : {}),
                      }),
                  )
                : [],
        deposit_type: document?.deposit_type ?? '',
        deposit_value:
            document?.deposit_type && document.deposit_value
                ? String(Number(document.deposit_value))
                : '',
        estimate_id: fromEstimate?.id ?? null,
    });
    const { data, errors } = form;
    const pricesIncludeTax = data.prices_include_tax;
    const fieldErrors = errors as Record<string, string | undefined>;

    // The taxes each line is charged: its own selection, or the document's taxes (lines saved before
    // per-line selection). The document carries every tax used by a line.
    const lineTaxIds = (line: Line): number[] =>
        line.taxable ? (line.tax_rate_ids ?? data.tax_rate_ids) : [];
    const documentTaxIds = taxRates
        .map((r) => r.id)
        .filter((id) =>
            data.items.some((line) => lineTaxIds(line).includes(id)),
        );
    // Taxes as on the document (rates kept from when it was made), new ones at today's rate.
    const selectedTaxes = taxRates
        .filter((r) => documentTaxIds.includes(r.id))
        .map(
            (r) =>
                document?.taxes.find((tax) => tax.tax_rate_id === r.id) ?? {
                    tax_rate_id: r.id,
                    name: r.name,
                    rate: r.rate,
                    compound: r.is_compound,
                },
        );
    const lineIncluded = (line: Line) => !line.optional || line.selected;
    const totals = computeTotals({
        items: data.items.map((line) => ({
            ...line,
            tax_rate_ids: lineTaxIds(line),
            included: lineIncluded(line) && line.bill_to_customer,
        })),
        discount_type: data.discount_type,
        discount_value: data.discount_value,
        taxes: selectedTaxes,
        currency,
        prices_include_tax: pricesIncludeTax,
    });

    // Rows are one line each; a tap opens the line's sheet. A new line without a price opens it straight away.
    const [openKeys, setOpenKeys] = useState<number[]>([]);
    const [adding, setAdding] = useState(false);
    const [datesOpen, setDatesOpen] = useState(false);
    const [discountOpen, setDiscountOpen] = useState(false);
    const [notesOpen, setNotesOpen] = useState(false);
    const [jobPhotos, setJobPhotos] = useState(initialJobPhotos);
    const pdfUrl = document
        ? kind === 'invoice'
            ? `/invoices/${document.id}/pdf`
            : `/estimates/${document.id}/pdf`
        : '';
    // The saved invoice is locked: the customer gets the page without the PDF.
    const lockedPreview = document?.locked_now === true;
    const lineTaxOptions = taxRates.map((r) => ({
        id: r.id,
        name: r.name,
        rate: r.rate,
    }));
    const addLine = (line: Line, edit = true) => {
        setOpenKeys(edit ? [line.key] : []);
        form.setData((d) => ({ ...d, items: [...d.items, line] }));
    };
    const addCustom = (lineKind: LineKind) =>
        addLine(
            newLine({
                kind: lineKind,
                tax_rate_ids: defaultTaxIds(lineKind),
                paid_by: lineSetup.buyers?.default ?? null,
            }),
        );
    // "From estimate": all its lines at once, the rows stay folded.
    const addEstimate = (estimate: JobEstimate) =>
        form.setData((d) => ({
            ...d,
            items: [
                ...d.items,
                ...estimate.items.map((item) => lineFromItem(item, false)),
            ],
        }));
    const addService = (service: ServiceOption) => {
        const line = newLine({
            kind: service.kind,
            tax_rate_ids: defaultTaxIds(service.kind),
            paid_by: lineSetup.buyers?.default ?? null,
        });
        const patch = servicePatch(service, currency, line);
        // A price book item with a price is a finished line: no form.
        addLine({ ...line, ...patch }, patch.unit_price === undefined);
    };

    // Updates always start from the latest lines: two quick changes (a typed price and the default
    // warranty that follows it) must not overwrite each other.
    const setLine = (key: number, patch: Partial<Line>) =>
        form.setData((d) => ({
            ...d,
            items: d.items.map((line) =>
                line.key === key ? { ...line, ...patch } : line,
            ),
        }));

    const fmt = (value: number) =>
        money(Math.round(value * 10 ** currencyDecimals(currency)));

    // Checked before sending, next to the Save button: numbers that cannot be read and a discount over 100%.
    const clientErrors = (): Record<string, string> => {
        const found: Record<string, string> = {};
        const invalid = t('billing.number.invalid', { example: '150.50' });

        // Nothing is required (owner's task of November 25): only a number that was typed is checked.
        const typed = (value: string | number | null | undefined) =>
            String(value ?? '').trim() !== '';

        data.items.forEach((line, i) => {
            if (
                typed(line.quantity) &&
                parseNumber(line.quantity).normalized === null
            ) {
                found[`items.${i}.quantity`] = invalid;
            }

            if (
                typed(line.unit_price) &&
                parseNumber(line.unit_price).normalized === null
            ) {
                found[`items.${i}.unit_price`] = invalid;
            }

            if (
                typed(line.unit_cost) &&
                parseNumber(line.unit_cost).normalized === null
            ) {
                found[`items.${i}.unit_cost`] = invalid;
            }
        });

        if (data.discount_type && typed(data.discount_value)) {
            if (parseNumber(data.discount_value).normalized === null) {
                found.discount_value = invalid;
            } else if (
                data.discount_type === 'percent' &&
                toNumber(data.discount_value) > 100
            ) {
                found.discount_value = t('billing.percent_over_100');
            } else if (
                data.discount_type === 'amount' &&
                totals.subtotal > 0 &&
                toNumber(data.discount_value) *
                    10 ** currencyDecimals(currency) >
                    totals.subtotal
            ) {
                found.discount_value = t('billing.discount_over_subtotal');
            }
        }

        if (
            kind === 'estimate' &&
            data.deposit_type &&
            typed(data.deposit_value)
        ) {
            if (parseNumber(data.deposit_value).normalized === null) {
                found.deposit_value = invalid;
            } else if (
                data.deposit_type === 'percent' &&
                toNumber(data.deposit_value) > 100
            ) {
                found.deposit_value = t('billing.percent_over_100');
            }
        }

        return found;
    };
    const allBlocking = clientErrors();
    // "Add at least one item" is said only after a Save without lines (UX-REDESIGN §10.3).
    const blocking = Object.fromEntries(
        Object.entries(allBlocking).filter(([key]) => key !== 'items'),
    );
    const hasErrors =
        Object.keys(blocking).length > 0 || Object.keys(errors).length > 0;

    // A double tap fires twice before `processing` re-renders: the ref stops the second document.
    const sending = useRef(false);
    // "Already a customer" (December 29 task) on "New invoice — new customer".
    const [picked, setPicked] = useState<PhoneMatch | null>(null);
    const phoneMatch = usePhoneMatches(form.data.customer.phone, {
        off: !newCustomer || picked !== null,
    });
    const [asking, setAsking] = useState<PhoneMatch[] | null>(null);
    const pick = (match: PhoneMatch | null) => {
        setPicked(match);
        form.setData((d) => ({
            ...d,
            customer: {
                ...d.customer,
                customer_id: match?.id ?? null,
                property_id: match
                    ? pickedProperty(match, d.customer.property)
                    : null,
            },
        }));
    };
    const submit = (e: FormEvent) => {
        e.preventDefault();
        save();
    };
    const save = (answer?: PhoneMatch | 'different') => {
        if (answer === undefined && phoneMatch.matches.length > 0) {
            setAsking(phoneMatch.matches);

            return;
        }

        if (form.processing || sending.current) {
            return;
        }

        form.clearErrors();

        if (Object.keys(allBlocking).length > 0) {
            form.setError(
                allBlocking as Partial<Record<keyof FormData, string>>,
            );

            return;
        }

        form.transform((d) => ({
            ...d,
            // Only "New invoice — new customer" sends a customer.
            customer: newCustomer
                ? {
                      ...d.customer,
                      different_person:
                          answer === 'different' || phoneMatch.isDifferent,
                      ...(answer !== undefined && answer !== 'different'
                          ? {
                                customer_id: answer.id,
                                property_id: pickedProperty(
                                    answer,
                                    d.customer.property,
                                ),
                            }
                          : {}),
                  }
                : undefined,
            report: {
                enabled: d.report.enabled,
                text: d.report.text,
                photos: d.report.photos.map((p) => ({
                    job_photo_id: p.job_photo_id,
                    caption: p.caption,
                })),
            },
            tax_rate_ids: documentTaxIds,
            valid_until:
                kind === 'estimate' ? d.valid_until || null : undefined,
            due_on: kind === 'invoice' ? d.due_on || null : undefined,
            lock_until_paid: kind === 'invoice' ? d.lock_until_paid : undefined,
            discount_type: d.discount_type || null,
            discount_value: d.discount_type
                ? normalizeNumber(d.discount_value) || 0
                : null,
            items: d.items.map((line) => ({
                id: line.id,
                description: line.description,
                quantity: normalizeNumber(line.quantity),
                unit_price: normalizeNumber(line.unit_price),
                taxable: line.taxable,
                tax_rate_ids: line.taxable
                    ? lineTaxIds(line).filter((id) =>
                          documentTaxIds.includes(id),
                      )
                    : null,
                kind: line.kind,
                service_id: line.service_id,
                part_number: line.part_number || null,
                unit:
                    line.kind === 'material' ? line.unit.trim() || null : null,
                bill_to_customer: line.bill_to_customer,
                // Its own warranty or the document's; materials carry none.
                warranty_value: warrantyOf(line)?.value ?? null,
                warranty_unit: warrantyOf(line)?.unit ?? null,
                // A service has no purchase price: values typed while the line was a part are not sent.
                ...(lineSetup.costs_visible && line.costs_editable
                    ? line.kind === 'service'
                        ? {
                              supplier: null,
                              unit_cost: null,
                              supplier_taxes: [],
                          }
                        : {
                              supplier: line.supplier || null,
                              unit_cost:
                                  normalizeNumber(line.unit_cost) || null,
                              supplier_taxes: Object.entries(
                                  line.supplier_taxes,
                              )
                                  .filter(([, amount]) => amount.trim() !== '')
                                  .map(([id, amount]) => ({
                                      tax_rate_id: Number(id),
                                      amount: normalizeNumber(amount),
                                  })),
                          }
                    : {}),
                // Who paid: only a new answer; nobody else's is sent back.
                ...(line.kind !== 'service' &&
                !line.paid_out &&
                line.paid_by !== line.paid_by_saved &&
                (lineSetup.costs_visible || line.paid_by_editable)
                    ? { paid_by: buyerValue(line.paid_by) }
                    : {}),
                ...(kind === 'estimate'
                    ? { optional: line.optional, selected: line.selected }
                    : {}),
            })),
            estimate_id: kind === 'invoice' && !document ? d.estimate_id : null,
            deposit_type:
                kind === 'estimate' ? d.deposit_type || null : undefined,
            deposit_value:
                kind === 'estimate' && d.deposit_type
                    ? normalizeNumber(d.deposit_value) || 0
                    : undefined,
        }));

        sending.current = true;
        const options = {
            onFinish: () => {
                sending.current = false;
            },
        };

        if (document) {
            form.put(
                (kind === 'invoice'
                    ? updateInvoice(document.id)
                    : updateEstimate(document.id)
                ).url,
                options,
            );
        } else if (!job) {
            form.post(storeBlankInvoice().url, {
                ...options,
                onError: (failed) => {
                    if (!(MATCH_ERROR in failed)) return;
                    form.clearErrors();
                    void phoneMatch.reload().then(setAsking);
                },
                onSuccess: () => setAsking(null),
            });
        } else {
            form.post(
                (kind === 'invoice'
                    ? storeInvoice(job.id)
                    : storeEstimate(job.id)
                ).url,
                options,
            );
        }
    };

    const title = document
        ? t(`${group}.edit_title`, { number: document.number })
        : t(`${group}.add`);
    const back = document
        ? kind === 'invoice'
            ? showInvoice(document.id)
            : showEstimate(document.id)
        : job
          ? showJob(job.id)
          : startInvoice();

    const datesError =
        errors.issued_on ?? errors.due_on ?? errors.valid_until ?? undefined;
    const dueLabel =
        kind === 'invoice'
            ? !data.due_on
                ? t('invoices.no_due_date')
                : data.due_on <= data.issued_on
                  ? t('invoices.terms.due_on_receipt')
                  : paymentTerms && !document && data.due_on === defaultDueOn
                    ? t('invoices.due_date_terms', {
                          date: time.dateOnly(data.due_on),
                          terms: paymentTerms,
                      })
                    : t('invoices.due_date', {
                          date: time.dateOnly(data.due_on),
                      })
            : data.valid_until
              ? t('estimates.valid_until_date', {
                    date: time.dateOnly(data.valid_until),
                })
              : t('estimates.no_expiry');
    const discountShown = discountOpen || data.discount_type !== '';

    return (
        <>
            <Head title={title} />

            <ScreenHeader
                title={title}
                subtitle={[
                    job && t('billing.job', { number: job.number }),
                    job?.customer,
                ]
                    .filter(Boolean)
                    .join(' · ')}
                back={back}
            />

            <form
                onSubmit={submit}
                className="mx-auto w-full max-w-3xl space-y-5 p-4 sm:p-6"
            >
                {!document && existingInvoices.length > 0 && (
                    <p
                        className="da-warning rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900"
                        role="status"
                        data-test="second-invoice"
                    >
                        {t('invoices.second_invoice_before')}{' '}
                        {existingInvoices.map((invoice, index) => (
                            <span key={invoice.id}>
                                {index > 0 && ', '}
                                <Link
                                    href={showInvoice(invoice.id)}
                                    className="font-semibold underline"
                                >
                                    {invoice.number}
                                </Link>{' '}
                                ({invoice.status_label})
                            </span>
                        ))}
                        . {t('invoices.second_invoice_after')}
                    </p>
                )}
                {fromEstimate && (
                    <p
                        className="rounded-xl border border-emerald-300 bg-emerald-50 p-3 text-sm text-emerald-900"
                        role="status"
                        data-test="from-approved-estimate"
                    >
                        {t('invoices.from_approved_estimate', {
                            number: fromEstimate.number,
                        })}
                    </p>
                )}

                {/* "New invoice — new customer" (December 18 task): the customer and the job are made on save. */}
                {newCustomer && (
                    <section
                        className="da-card grid gap-3 p-4"
                        data-test="invoice-new-customer-fields"
                    >
                        <div>
                            <h2 className="text-base font-semibold">
                                {t('invoices.new_customer.title')}
                            </h2>
                            <p className="text-sm text-muted-foreground">
                                {t('invoices.new_customer.hint')}
                            </p>
                        </div>
                        <FormField
                            id="new-customer-name"
                            label={t('invoices.new_customer.name')}
                            error={fieldErrors['customer.name']}
                        >
                            <Input
                                id="new-customer-name"
                                value={data.customer.name}
                                autoComplete="name"
                                onChange={(e) =>
                                    form.setData('customer', {
                                        ...data.customer,
                                        name: e.target.value,
                                    })
                                }
                            />
                        </FormField>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <FormField
                                id="new-customer-phone"
                                label={t('invoices.new_customer.phone')}
                                error={fieldErrors['customer.phone']}
                            >
                                <PhoneInput
                                    id="new-customer-phone"
                                    value={data.customer.phone}
                                    country={auth.company?.country}
                                    onChange={(phone) =>
                                        form.setData('customer', {
                                            ...data.customer,
                                            phone,
                                        })
                                    }
                                />
                            </FormField>
                            <FormField
                                id="new-customer-email"
                                label={t('invoices.new_customer.email')}
                                error={fieldErrors['customer.email']}
                            >
                                <Input
                                    id="new-customer-email"
                                    type="email"
                                    inputMode="email"
                                    value={data.customer.email}
                                    autoComplete="email"
                                    onChange={(e) =>
                                        form.setData('customer', {
                                            ...data.customer,
                                            email: e.target.value,
                                        })
                                    }
                                />
                            </FormField>
                        </div>
                        {picked ? (
                            <PickedCustomer
                                match={picked}
                                propertyId={data.customer.property_id}
                                onProperty={(property_id) =>
                                    form.setData('customer', {
                                        ...data.customer,
                                        property_id,
                                    })
                                }
                                onChange={() => pick(null)}
                            />
                        ) : (
                            <PhoneMatchCard
                                matches={phoneMatch.matches}
                                onUse={pick}
                                onDifferent={phoneMatch.setDifferent}
                            />
                        )}
                        {data.customer.property_id === null && (
                            <AddressEntry
                                id="new-customer-address"
                                label={t('invoices.new_customer.address')}
                                value={data.customer.property}
                                errors={fieldErrors}
                                errorPrefix="customer.property."
                                onChange={(patch) =>
                                    form.setData('customer', {
                                        ...data.customer,
                                        property: {
                                            ...data.customer.property,
                                            ...patch,
                                        },
                                    })
                                }
                            />
                        )}
                    </section>
                )}

                {/* A tenant booked and nobody is chosen to pay yet (December 23 task). */}
                {billToMissing && data.bill_to === null && (
                    <p
                        className="rounded-2xl bg-amber-50 p-3 text-sm text-amber-900"
                        data-test="bill-to-missing"
                    >
                        <b>{t('jobs.payer.missing')}.</b>{' '}
                        {t('jobs.payer.missing_send')}
                    </p>
                )}
                {/* "Bill to" above the lines (December 18 task). */}
                <BillToBlock
                    value={data.bill_to}
                    onChange={(value) => form.setData('bill_to', value)}
                    always={data.bill_to_always}
                    onAlwaysChange={(value) =>
                        form.setData('bill_to_always', value)
                    }
                    options={billToOptions}
                    jobCustomer={
                        newCustomer
                            ? {
                                  id: null,
                                  name:
                                      data.customer.name.trim() ||
                                      t('invoices.new_customer.title'),
                                  phone: null,
                                  email: data.customer.email || null,
                                  address: null,
                              }
                            : jobCustomer
                    }
                    errors={fieldErrors}
                />

                {/* Dates fold into one line: "Oct 8, 2026 · Due on receipt · Edit". */}
                {datesOpen || datesError ? (
                    <section className="grid grid-cols-2 gap-3">
                        <FormField
                            id="issued_on"
                            label={t('billing.fields.issued_on')}
                            error={errors.issued_on}
                        >
                            <Input
                                id="issued_on"
                                type="date"
                                value={data.issued_on}
                                onChange={(e) =>
                                    form.setData('issued_on', e.target.value)
                                }
                            />
                        </FormField>
                        {kind === 'invoice' ? (
                            <FormField
                                id="due_on"
                                label={t('invoices.fields.due_on')}
                                hint={
                                    paymentTerms &&
                                    t('invoices.terms_hint', {
                                        terms: paymentTerms,
                                    })
                                }
                                error={errors.due_on}
                            >
                                <Input
                                    id="due_on"
                                    type="date"
                                    value={data.due_on}
                                    onChange={(e) =>
                                        form.setData('due_on', e.target.value)
                                    }
                                />
                            </FormField>
                        ) : (
                            <FormField
                                id="valid_until"
                                label={t('estimates.fields.valid_until')}
                                error={errors.valid_until}
                            >
                                <Input
                                    id="valid_until"
                                    type="date"
                                    value={data.valid_until}
                                    onChange={(e) =>
                                        form.setData(
                                            'valid_until',
                                            e.target.value,
                                        )
                                    }
                                />
                            </FormField>
                        )}
                    </section>
                ) : (
                    <button
                        type="button"
                        className="flex min-h-11 w-full items-center gap-2 text-left text-sm"
                        onClick={() => setDatesOpen(true)}
                    >
                        <CalendarDays className="size-4 shrink-0 text-muted-foreground" />
                        <span className="min-w-0 flex-1 truncate">
                            {data.issued_on
                                ? time.dateOnly(data.issued_on)
                                : t('billing.fields.issued_on')}
                            {' · '}
                            {dueLabel}
                        </span>
                        <span className="font-medium text-primary">
                            {t('common.edit')}
                        </span>
                    </button>
                )}

                <section className="space-y-2">
                    <h2 className="text-base font-medium">
                        {t('billing.items')}
                    </h2>
                    <InputError message={errors.items} />
                    {serviceCall && (
                        <ServiceCallChip
                            serviceCall={serviceCall}
                            onAdd={() => {
                                const line = newLine({
                                    kind: 'service',
                                    description: serviceCall.description,
                                    unit_price: serviceCall.amount,
                                    taxable: true,
                                    tax_rate_ids: defaultTaxIds('service'),
                                    price_touched: true,
                                });
                                setOpenKeys([]);
                                form.setData((d) => ({
                                    ...d,
                                    items: withServiceCall(
                                        d.items,
                                        (l) =>
                                            l.description.trim() === '' &&
                                            l.unit_price.trim() === '',
                                        () => line,
                                    ),
                                }));
                            }}
                        />
                    )}
                    <ul className="space-y-2">
                        {data.items.map((line, i) => (
                            <LineEditor
                                key={line.key}
                                line={line}
                                index={i}
                                currency={currency}
                                symbol={symbol}
                                total={totals.itemTotals[i] ?? 0}
                                setup={lineSetup}
                                services={services}
                                taxes={lineTaxOptions}
                                activeTaxIds={lineTaxIds(line)}
                                warranty={warrantyOf(line)}
                                estimate={kind === 'estimate'}
                                open={openKeys.includes(line.key)}
                                errors={fieldErrors}
                                money={money}
                                onOpen={(open) =>
                                    setOpenKeys((keys) =>
                                        open
                                            ? [...keys, line.key]
                                            : keys.filter(
                                                  (key) => key !== line.key,
                                              ),
                                    )
                                }
                                onChange={(patch) => {
                                    const touched = Object.keys(patch).map(
                                        (field) => `items.${i}.${field}`,
                                    );

                                    if (
                                        touched.some((field) => field in errors)
                                    ) {
                                        form.clearErrors(
                                            ...(touched as (keyof FormData)[]),
                                        );
                                    }

                                    // A line switched to another type takes that type's default taxes, unless the taxes were
                                    // ticked by hand.
                                    setLine(
                                        line.key,
                                        patch.kind &&
                                            patch.kind !== line.kind &&
                                            !line.taxes_own
                                            ? {
                                                  ...patch,
                                                  taxable: true,
                                                  tax_rate_ids: defaultTaxIds(
                                                      patch.kind,
                                                  ),
                                              }
                                            : patch,
                                    );
                                }}
                                onRemove={() => {
                                    form.clearErrors();
                                    form.setData((d) => ({
                                        ...d,
                                        items: d.items.filter(
                                            (item) => item.key !== line.key,
                                        ),
                                    }));
                                }}
                            />
                        ))}
                    </ul>
                    <button
                        type="button"
                        className="flex min-h-14 w-full items-center justify-center gap-2 rounded-2xl border-2 border-dashed border-primary/40 bg-primary/5 text-base font-semibold text-primary active:translate-y-0.5"
                        onClick={() => {
                            form.clearErrors('items');
                            setAdding(true);
                        }}
                    >
                        <Plus className="size-5" /> {t('billing.add_item')}
                    </button>
                    <TaxIncludedSwitch
                        checked={data.prices_include_tax}
                        onChange={(on) =>
                            form.setData('prices_include_tax', on)
                        }
                    />
                    {kind === 'invoice' && (
                        <label className="flex min-h-11 items-start gap-3 text-sm">
                            <input
                                type="checkbox"
                                className="mt-0.5 size-5 shrink-0 accent-primary"
                                checked={data.lock_until_paid}
                                onChange={(e) =>
                                    form.setData(
                                        'lock_until_paid',
                                        e.target.checked,
                                    )
                                }
                                data-test="lock-until-paid"
                            />
                            <span>
                                <span className="font-medium">
                                    {t('invoices.lock_until_paid')}
                                </span>
                                <span className="block text-xs text-muted-foreground">
                                    {t('invoices.lock_until_paid_hint')}
                                </span>
                            </span>
                        </label>
                    )}

                    {discountShown ? (
                        <FormField
                            id="discount_type"
                            label={t('billing.fields.discount')}
                            error={
                                errors.discount_value ?? errors.discount_type
                            }
                        >
                            <div className="flex gap-2">
                                <NativeSelect
                                    id="discount_type"
                                    value={data.discount_type}
                                    onChange={(e) => {
                                        form.clearErrors('discount_value');
                                        form.setData(
                                            'discount_type',
                                            e.target
                                                .value as FormData['discount_type'],
                                        );
                                    }}
                                >
                                    <option value="">
                                        {t('billing.discount_types.none')}
                                    </option>
                                    <option value="amount">
                                        {t('billing.discount_types.amount', {
                                            symbol,
                                        })}
                                    </option>
                                    <option value="percent">
                                        {t('billing.discount_types.percent')}
                                    </option>
                                </NativeSelect>
                                {data.discount_type && (
                                    <Input
                                        aria-label={t(
                                            'billing.fields.discount',
                                        )}
                                        inputMode="decimal"
                                        className="w-28"
                                        value={data.discount_value}
                                        onChange={(e) => {
                                            form.clearErrors('discount_value');
                                            form.setData(
                                                'discount_value',
                                                e.target.value,
                                            );
                                        }}
                                    />
                                )}
                            </div>
                            {data.discount_type === 'amount' && (
                                <NumberHint
                                    text={data.discount_value}
                                    format={fmt}
                                />
                            )}
                        </FormField>
                    ) : (
                        <button
                            type="button"
                            className="min-h-11 text-sm font-medium text-primary"
                            onClick={() => {
                                setDiscountOpen(true);
                                form.setData('discount_type', 'amount');
                            }}
                        >
                            {t('billing.add_discount')}
                        </button>
                    )}
                    {/* One warranty for the whole document; a line has its own only under More. */}
                    {data.items.some((line) => line.kind !== 'material') && (
                        <div
                            className="da-card space-y-3 p-3"
                            data-test="document-warranty"
                        >
                            {data.items.some(
                                (line) => line.kind === 'service',
                            ) && (
                                <div className="space-y-2">
                                    <button
                                        type="button"
                                        className="flex min-h-11 w-full items-center gap-2 text-left text-sm"
                                        aria-expanded={warrantyOpen}
                                        onClick={() =>
                                            setWarrantyOpen((o) => !o)
                                        }
                                    >
                                        <ShieldCheck className="size-4 shrink-0 text-muted-foreground" />
                                        <span className="min-w-0 flex-1 truncate">
                                            {t(
                                                'billing.document_warranty.labor',
                                                {
                                                    length: lengthText(
                                                        docWarranty.labor,
                                                    ),
                                                },
                                            )}
                                        </span>
                                        <span className="font-medium text-primary">
                                            {t('common.edit')}
                                        </span>
                                    </button>
                                    {warrantyOpen && (
                                        <WarrantyLength
                                            label={t('billing.kinds.service')}
                                            value={docWarranty.labor}
                                            units={lineSetup.warranty_units}
                                            onChange={(length) =>
                                                changeWarranty('labor', length)
                                            }
                                            testId="labor-warranty"
                                        />
                                    )}
                                </div>
                            )}
                            {data.items.some(
                                (line) => line.kind === 'part',
                            ) && (
                                <WarrantyLength
                                    label={t('billing.document_warranty.parts')}
                                    value={docWarranty.parts}
                                    units={lineSetup.warranty_units}
                                    onChange={(length) =>
                                        changeWarranty('parts', length)
                                    }
                                    testId="parts-warranty"
                                />
                            )}
                            <p className="text-xs text-muted-foreground">
                                {t('billing.document_warranty.hint')}
                            </p>
                        </div>
                    )}
                </section>

                {/* The report needs the job's photos: not on "New invoice — new customer". */}
                {!job ? null : data.report.enabled ? (
                    <section
                        className="da-card space-y-3 p-4"
                        data-test="document-report"
                    >
                        <div className="flex items-center justify-between gap-2">
                            <h2 className="text-base font-semibold">
                                {t('service_reports.block_title')}
                            </h2>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                className="size-11"
                                aria-label={t('service_reports.remove')}
                                onClick={() =>
                                    form.setData('report', {
                                        ...data.report,
                                        enabled: false,
                                    })
                                }
                                data-test="document-report-remove"
                            >
                                <X />
                            </Button>
                        </div>
                        <ReportText
                            id="report-text"
                            value={data.report.text}
                            jobId={job.id}
                            onChange={(text) =>
                                form.setData('report', { ...data.report, text })
                            }
                        />
                        <h3 className="text-sm font-semibold">
                            {t('service_reports.photos')}
                        </h3>
                        <ReportPhotos
                            jobId={job.id}
                            value={data.report.photos}
                            jobPhotos={jobPhotos}
                            onJobPhotosChange={setJobPhotos}
                            onChange={(photos) =>
                                form.setData('report', {
                                    ...form.data.report,
                                    photos,
                                })
                            }
                        />
                    </section>
                ) : (
                    <button
                        type="button"
                        className="flex min-h-12 w-full items-center justify-center gap-2 rounded-2xl border-2 border-dashed border-primary/30 text-base font-semibold text-primary"
                        onClick={() =>
                            form.setData('report', {
                                ...data.report,
                                enabled: true,
                            })
                        }
                        data-test="document-add-report"
                    >
                        {t('service_reports.add')}
                    </button>
                )}

                {document && (
                    <div className="grid grid-cols-2 gap-2">
                        <Button asChild variant="outline" className="min-h-11">
                            <a
                                // Locked until paid: the preview is what the customer sees.
                                href={
                                    lockedPreview
                                        ? customerView(document.id).url
                                        : pdfUrl
                                }
                                target="_blank"
                                rel="noreferrer"
                                data-test="document-preview-pdf"
                            >
                                <FileText />{' '}
                                {t(
                                    lockedPreview
                                        ? 'documents.customer_view'
                                        : 'service_reports.preview_pdf',
                                )}
                            </a>
                        </Button>
                        <Button asChild variant="outline" className="min-h-11">
                            <a
                                href={`${pdfUrl}?download=1`}
                                data-test="document-download-pdf"
                            >
                                <Download /> {t('service_reports.download_pdf')}
                            </a>
                        </Button>
                        {form.isDirty && (
                            <p className="col-span-2 text-xs text-muted-foreground">
                                {t('service_reports.preview_needs_save')}
                            </p>
                        )}
                    </div>
                )}

                {notesOpen || data.notes !== '' || errors.notes ? (
                    <FormField
                        id="notes"
                        label={t('billing.fields.notes')}
                        hint={t('billing.notes_hint')}
                        error={errors.notes}
                    >
                        <Textarea
                            id="notes"
                            translatable
                            rows={3}
                            maxLength={5000}
                            value={data.notes}
                            onChange={(e) =>
                                form.setData('notes', e.target.value)
                            }
                        />
                    </FormField>
                ) : (
                    <button
                        type="button"
                        className="-mt-3 block min-h-11 text-sm font-medium text-primary"
                        onClick={() => setNotesOpen(true)}
                    >
                        {t('billing.add_notes')}
                    </button>
                )}

                {kind === 'estimate' && (
                    <FormField
                        id="deposit_type"
                        label={t('estimates.fields.deposit')}
                        hint={
                            canTakeDeposit
                                ? t('estimates.deposit_hint')
                                : t('estimates.deposit_no_provider')
                        }
                        error={errors.deposit_value ?? errors.deposit_type}
                    >
                        <div className="flex gap-2">
                            <NativeSelect
                                id="deposit_type"
                                value={data.deposit_type}
                                onChange={(e) =>
                                    form.setData(
                                        'deposit_type',
                                        e.target
                                            .value as FormData['deposit_type'],
                                    )
                                }
                            >
                                <option value="">
                                    {t('estimates.deposit_types.none')}
                                </option>
                                <option value="percent">
                                    {t('estimates.deposit_types.percent')}
                                </option>
                                <option value="amount">
                                    {t('estimates.deposit_types.amount', {
                                        symbol,
                                    })}
                                </option>
                            </NativeSelect>
                            {data.deposit_type && (
                                <Input
                                    aria-label={t('estimates.fields.deposit')}
                                    inputMode="decimal"
                                    className="w-28"
                                    value={data.deposit_value}
                                    onChange={(e) => {
                                        form.clearErrors('deposit_value');
                                        form.setData(
                                            'deposit_value',
                                            e.target.value,
                                        );
                                    }}
                                />
                            )}
                        </div>
                    </FormField>
                )}

                <dl
                    className="da-card space-y-1 p-4 text-sm"
                    aria-label={t('billing.totals')}
                >
                    <div className="flex justify-between">
                        <dt>{t('billing.subtotal')}</dt>
                        <dd className="tabular-nums">
                            {money(totals.subtotal)}
                        </dd>
                    </div>
                    {totals.discount > 0 && (
                        <div className="flex justify-between">
                            <dt>{t('billing.discount')}</dt>
                            <dd className="tabular-nums">
                                −{money(totals.discount)}
                            </dd>
                        </div>
                    )}
                    {totals.taxes.map((tax) => (
                        <div key={tax.name} className="flex justify-between">
                            <dt>
                                {t('billing.tax_line', {
                                    name: tax.name,
                                    rate: tax.rate,
                                })}
                            </dt>
                            <dd className="tabular-nums">
                                {money(tax.amount)}
                            </dd>
                        </div>
                    ))}
                    <div className="flex justify-between border-t pt-2 text-base font-semibold">
                        <dt>{t('billing.total')}</dt>
                        <dd className="tabular-nums">{money(totals.total)}</dd>
                    </div>
                    {kind === 'estimate' && data.deposit_type && (
                        <div className="flex justify-between">
                            <dt>{t('estimates.deposit')}</dt>
                            <dd className="tabular-nums">
                                {money(
                                    depositFor(totals.total, {
                                        currency,
                                        deposit_type: data.deposit_type,
                                        deposit_value: data.deposit_value,
                                    }),
                                )}
                            </dd>
                        </div>
                    )}
                </dl>

                <StickyActionBar className="flex-wrap">
                    <p
                        className="!flex-none basis-full text-sm text-muted-foreground tabular-nums"
                        data-test="sticky-totals"
                    >
                        {[
                            `${t('billing.subtotal')} ${money(totals.subtotal)}`,
                            totals.taxes.length > 0
                                ? `${t('billing.taxes')} ${money(
                                      totals.taxes.reduce(
                                          (sum, tax) => sum + tax.amount,
                                          0,
                                      ),
                                  )}`
                                : null,
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </p>
                    {hasErrors && (
                        <p
                            className="!flex-none basis-full text-sm font-medium text-destructive"
                            role="alert"
                        >
                            {Object.values(blocking)[0] ??
                                Object.values(fieldErrors).find(Boolean) ??
                                t('billing.fix_errors')}
                        </p>
                    )}
                    {/* Cancel and Save side by side, also on a narrow phone. */}
                    <div className="flex w-full gap-2 md:w-auto">
                        <Button
                            type="button"
                            variant="outline"
                            className="min-h-12 shrink-0 md:min-h-11"
                            asChild
                        >
                            <Link href={back}>{t('common.cancel')}</Link>
                        </Button>
                        <Button
                            type="submit"
                            className="min-h-12 min-w-0 flex-1 md:min-h-11 md:flex-none"
                            disabled={form.processing}
                            data-test="document-save"
                        >
                            <span className="truncate">
                                {t('common.save')} · {money(totals.total)}
                            </span>
                        </Button>
                    </div>
                </StickyActionBar>
            </form>

            <PhoneMatchDialog
                open={asking !== null}
                matches={asking ?? []}
                onClose={() => setAsking(null)}
                onUse={save}
                onDifferent={() => save('different')}
                busy={form.processing}
            />
            <AddItemSheet
                open={adding}
                services={services}
                money={money}
                onOpenChange={setAdding}
                onPick={addService}
                onCustom={addCustom}
                estimates={kind === 'invoice' ? estimates : []}
                onEstimate={addEstimate}
            />
        </>
    );
}
