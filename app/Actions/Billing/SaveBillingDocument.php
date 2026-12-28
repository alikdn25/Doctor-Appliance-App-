<?php

namespace App\Actions\Billing;

use App\Enums\EstimateStatus;
use App\Enums\LineKind;
use App\Enums\UserRole;
use App\Enums\WarrantyUnit;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\EstimateItem;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JobCostItem;
use App\Models\Payment;
use App\Models\Service;
use App\Models\ServiceJob;
use App\Models\TaxRate;
use App\Models\User;
use App\Support\Billing\BillTo;
use App\Support\Billing\CostAccess;
use App\Support\Billing\DocumentTotals;
use App\Support\Billing\Warranties;
use App\Support\Billing\Warranty;
use App\Support\Jobs\JobPayer;
use App\Support\Locale\Currencies;
use App\Support\Payouts\JobPurchases;
use App\Support\Payouts\PartBuyers;
use App\Support\Reports\ServiceReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates and updates estimates and invoices of a job: line items, discount, taxes and totals.
 * Must run in a tenant context.
 *
 * $data: issued_on, valid_until|due_on, discount_type, discount_value, notes,
 *        tax_rate_ids (list<int>), items (list of description, quantity, unit_price in cents, taxable;
 *        estimates also optional, selected), deposit_type, deposit_value (estimates).
 */
class SaveBillingDocument
{
    public function __construct(
        private readonly NextDocumentNumber $numbers,
        private readonly SyncInvoice $syncInvoice,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function createEstimate(ServiceJob $job, array $data, User $user): Estimate
    {
        return DB::transaction(function () use ($job, $data, $user) {
            $estimate = new Estimate;
            $this->attachToJob($estimate, $job, $user);
            $this->billTo($estimate, $job, $data);
            $this->taxMode($estimate, $data);
            $estimate->number = $this->numbers->estimate();
            $this->fill($estimate, $data, $this->taxSnapshot($data['tax_rate_ids'] ?? []), $user);

            return $estimate;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createInvoice(ServiceJob $job, array $data, User $user, ?Estimate $from = null): Invoice
    {
        return DB::transaction(function () use ($job, $data, $user, $from) {
            // Lines taken from an approved estimate on the form (UX-REDESIGN §21.2): the estimate becomes invoiced.
            $from = $from ? Estimate::query()->lockForUpdate()->findOrFail($from->id) : null;

            if ($from && ($from->status !== EstimateStatus::Approved || $from->service_job_id !== $job->id)) {
                throw ValidationException::withMessages(['estimate_id' => __('estimates.errors.already_invoiced')]);
            }

            $invoice = new Invoice;
            $this->attachToJob($invoice, $job, $user);
            $this->billTo($invoice, $job, $data, $from);
            $this->taxMode($invoice, $data);
            $reserved = is_string($data['reserved_number'] ?? null) ? $data['reserved_number'] : null;
            $invoice->number = $reserved !== null && ! Invoice::query()->withTrashed()->where('number', $reserved)->exists()
                ? $reserved
                : $this->numbers->invoice();
            $invoice->estimate_id = $from?->id;
            $this->fill($invoice, $data, $this->taxSnapshot($data['tax_rate_ids'] ?? []), $user);

            if ($from) {
                $this->markInvoiced($from, $invoice);
            }

            $this->syncInvoice->handle($invoice, $user);

            return $invoice;
        });
    }

    /**
     * The estimate is done; a deposit paid on it counts towards the invoice.
     */
    private function markInvoiced(Estimate $estimate, Invoice $invoice): void
    {
        $estimate->status = EstimateStatus::Invoiced;
        $estimate->save();

        Payment::query()
            ->where('estimate_id', $estimate->id)
            ->whereNull('invoice_id')
            ->update(['invoice_id' => $invoice->id]);
    }

    /**
     * Turns an estimate into an invoice with the same lines, discount and taxes (rates as on the estimate).
     */
    public function convertEstimate(Estimate $estimate, User $user, string $issuedOn): Invoice
    {
        return DB::transaction(function () use ($estimate, $user, $issuedOn) {
            $estimate = Estimate::query()->lockForUpdate()->findOrFail($estimate->id);

            if (! $estimate->status->isOpen()) {
                throw ValidationException::withMessages(['estimate' => __('estimates.errors.already_invoiced')]);
            }

            $invoice = new Invoice;
            $this->attachToJob($invoice, $estimate->job, $user);
            // Billed to whoever the estimate was billed to (a property manager …).
            $invoice->customer_id = $estimate->customer_id;
            $invoice->estimate_id = $estimate->id;
            $invoice->number = $this->numbers->invoice();
            // The invoice keeps the estimate's money settings, even if the company changed them since.
            $invoice->currency = $estimate->currency;
            $invoice->prices_include_tax = $estimate->prices_include_tax;

            // The estimate's report and photos come along (owner's task of November 25).
            $invoice->forceFill(['has_report' => $estimate->has_report, 'report_text' => $estimate->report_text]);

            $this->fill($invoice, [
                'issued_on' => $issuedOn,
                'due_on' => null,
                'discount_type' => $estimate->discount_type,
                'discount_value' => $estimate->discount_value,
                'notes' => $estimate->notes,
                // Optional lines the customer did not pick are left out.
                'items' => $estimate->items
                    ->filter(fn (EstimateItem $item) => $item->isIncluded())
                    ->map(fn (EstimateItem $item) => $item->only(['description', 'quantity', 'unit_price', 'taxable', ...EstimateItem::LINE_FIELDS]))
                    ->values()
                    ->all(),
            ], $estimate->taxes, $user, true);

            ServiceReport::copy($estimate, $invoice);
            $this->markInvoiced($estimate, $invoice);

            $this->syncInvoice->handle($invoice, $user);

            return $invoice;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Estimate|Invoice $document, array $data, User $user): void
    {
        DB::transaction(function () use ($document, $data, $user) {
            $job = $document->job()->first();
            if ($job !== null) {
                $this->billTo($document, $job, $data);
            }
            $this->taxMode($document, $data);
            $this->fill($document, $data, $this->taxSnapshot($data['tax_rate_ids'] ?? [], $document->taxes), $user);

            if ($document instanceof Invoice) {
                $this->syncInvoice->handle($document, $user);
            }

            // A sent document was corrected: the page offers "Resend" until it goes out again.
            if ($document->sent_at !== null) {
                $document->forceFill(['edited_after_send_at' => now()])->saveQuietly();
            }
        });
    }

    /**
     * The "Price includes tax" switch on the form (owner's task of November 22): off = the line prices are without
     * tax and the taxes are added on top; on = the prices already include the ticked taxes. Without the field (AI,
     * charges, conversions) the document keeps its mode, a new one the company's.
     *
     * @param  array<string, mixed>  $data
     */
    private function taxMode(Estimate|Invoice $document, array $data): void
    {
        if (array_key_exists('prices_include_tax', $data)) {
            $document->prices_include_tax = (bool) $data['prices_include_tax'];
        }
    }

    /**
     * "Bill to" on the form (December 18 task): the job's customer or a company; absent = unchanged (a new document of
     * an approved estimate is billed like the estimate).
     *
     * @param  array<string, mixed>  $data
     */
    private function billTo(Estimate|Invoice $document, ServiceJob $job, array $data, ?Estimate $from = null): void
    {
        if (array_key_exists('bill_to', $data)) {
            $always = array_key_exists('bill_to_always', $data) ? (bool) $data['bill_to_always'] : null;
            $document->customer_id = BillTo::resolve($job, $data['bill_to'], $always);
            if ($data['bill_to'] === null && $always === false) {
                BillTo::forget($job);
            }
            // A payer picked on the document of a tenant's job that had none is the job's payer from now on.
            if (JobPayer::missing($job) && $document->customer_id !== $job->customer_id) {
                $job->forceFill([
                    'bill_to_kind' => ($data['bill_to']['kind'] ?? 'company') === 'landlord' ? 'landlord' : 'company',
                    'bill_to_customer_id' => $document->customer_id,
                    'billing_same_as_site' => false,
                ])->save();
                $job->unsetRelation('billToCustomer');
            }
        } elseif ($from !== null) {
            $document->customer_id = $from->customer_id;
        }
    }

    private function attachToJob(Estimate|Invoice $document, ServiceJob $job, User $user): void
    {
        $company = currentCompany();
        $document->currency = $company->currency;
        $document->prices_include_tax = $company->prices_include_tax;
        $document->service_job_id = $job->id;
        $document->brand_id = $job->brand_id;
        // The landlord or company chosen when booking; the form may pick somebody else.
        $document->customer_id = $job->bill_to_kind === null ? $job->customer_id : (JobPayer::customer($job)->id ?? $job->customer_id);
        $document->property_id = $job->property_id;
        $document->created_by = $user->id;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array{tax_rate_id: int|null, name: string, rate: string, compound?: bool}>  $taxes
     */
    private function fill(Estimate|Invoice $document, array $data, array $taxes, User $user, bool $conversion = false): void
    {
        $estimate = $document instanceof Estimate;
        $company = currentCompany();
        // Lines already saved, to keep their cost when the person editing cannot see costs.
        $previous = $document->exists ? $document->items()->get()->keyBy('id') : collect();
        $services = Service::query()->whereIn('id', array_filter(array_column($data['items'], 'service_id')))->get()->keyBy('id');
        $rates = TaxRate::query()->whereIn('id', array_filter(array_column($taxes, 'tax_rate_id')))->get();

        $items = array_values(array_map(function (array $item) use ($estimate, $company, $previous, $services, $user, $conversion, $rates) {
            $kind = $item['kind'] ?? null;
            $kind = $kind instanceof LineKind ? $kind : (LineKind::tryFrom((string) $kind) ?? LineKind::Service);
            $old = isset($item['id']) ? $previous->get($item['id']) : null;
            $ownsCost = $old === null || $old->cost_owner_id === null || CostAccess::owns($user, $old);
            // Only the cost author can replace private values. Conversion preserves their original owner.
            if (! $conversion && ! $ownsCost) {
                foreach (EstimateItem::COST_FIELDS as $field) {
                    unset($item[$field]);
                }
            }
            // A service has no purchase price: a cost typed while the line was a part is dropped.
            if ($kind === LineKind::Service) {
                $item = [...$item, 'supplier' => null, 'unit_cost' => null, 'supplier_taxes' => null, 'cost_owner_id' => null];
            }
            // Paid back to the technician already: the purchase stays as it was paid.
            $paidBack = $old instanceof InvoiceItem && $old->paidBack() && $kind !== LineKind::Service;
            if ($paidBack) {
                $item = [...$item, ...$old->only(['supplier', 'unit_cost', 'supplier_taxes', 'paid_by_user_id'])];
            }
            $costOwner = $conversion ? ($item['cost_owner_id'] ?? null) : ($kind === LineKind::Service ? null : ($old?->cost_owner_id ?? (isset($item['unit_cost']) ? $user->id : null)));
            $line = [
                'description' => trim((string) $item['description']),
                'quantity' => (string) $item['quantity'],
                'unit_price' => (int) $item['unit_price'],
                'taxable' => (bool) $item['taxable'],
                'tax_rate_ids' => array_key_exists('tax_rate_ids', $item) ? $item['tax_rate_ids'] : ($old !== null ? $old->tax_rate_ids : self::defaultTaxIds($rates, $kind)),
                'kind' => $kind,
                'service_id' => $item['service_id'] ?? null,
                'part_number' => $item['part_number'] ?? null,
                'unit' => $kind === LineKind::Material ? ($item['unit'] ?? null) : null,
                'bill_to_customer' => (bool) ($item['bill_to_customer'] ?? true),
                'supplier' => array_key_exists('supplier', $item) ? $item['supplier'] : $old?->supplier,
                'cost_owner_id' => $costOwner,
                'unit_cost' => array_key_exists('unit_cost', $item) ? $item['unit_cost'] : $old?->unit_cost,
                'supplier_taxes' => array_key_exists('supplier_taxes', $item) ? $item['supplier_taxes'] : $old?->supplier_taxes,
                ...($estimate ? self::estimateFlags($item) : []),
            ];
            // Who paid for it (December 28 task); a line without a cost has no buyer.
            $line['paid_by_user_id'] = match (true) {
                $kind === LineKind::Service || $line['unit_cost'] === null => null,
                array_key_exists('paid_by_user_id', $item) && ($old === null || $ownsCost || $user->hasRole(UserRole::Owner, UserRole::Admin)) => $item['paid_by_user_id'],
                $old?->unit_cost !== null => $old->paid_by_user_id,
                default => PartBuyers::default($user),
            };

            // Warranty: as set on the line, else the price book item's, else the company's default.
            $default = Warranty::default($company, $kind, $line['unit_price'], $services->get($line['service_id']));
            // A saved line keeps the warranty it was sold with, whatever the settings say now.
            if ($old?->warranty_value !== null && $old->kind === $kind) {
                $default = ['value' => $old->warranty_value, 'unit' => $old->warranty_unit ?? WarrantyUnit::Days->value];
            }
            $line['warranty_value'] = isset($item['warranty_value']) ? (int) $item['warranty_value'] : $default['value'];
            $line['warranty_unit'] = $item['warranty_unit'] ?? ($line['warranty_value'] === $default['value'] ? $default['unit'] : WarrantyUnit::Days->value);
            // Materials have no warranty; a value saved on the line before stays as it was.
            if ($kind === LineKind::Material) {
                $line['warranty_value'] = $old?->warranty_value;
                $line['warranty_unit'] = $old?->warranty_unit;
            }

            return $line;
        }, $data['items']));

        // Internal lines (not billed) and optional lines not picked are not in the total.
        $totals = DocumentTotals::calculate(
            array_map(fn (array $item) => [...$item, 'included' => ($item['selected'] ?? true) && $item['bill_to_customer']], $items),
            $data['discount_type'] ?? null,
            $data['discount_value'] ?? 0,
            $taxes,
            $document->prices_include_tax,
            Currencies::factor($document->currency),
        );

        if ($totals['total'] < 0) {
            throw ValidationException::withMessages(['items' => __('billing.errors.negative_total')]);
        }

        // The report (owner's task of November 25): absent = unchanged; "enabled" off removes it.
        if (array_key_exists('report', $data) && is_array($data['report'])) {
            $enabled = (bool) ($data['report']['enabled'] ?? false);
            $document->forceFill([
                'has_report' => $enabled,
                'report_text' => $enabled && filled($data['report']['text'] ?? null) ? trim((string) $data['report']['text']) : null,
            ]);
        }

        $document->fill([
            'issued_on' => $data['issued_on'],
            'discount_type' => ($data['discount_type'] ?? null) ?: null,
            'discount_value' => ($data['discount_type'] ?? null) ? ($data['discount_value'] ?? 0) : 0,
            'notes' => $data['notes'] ?? null,
        ]);

        if ($document instanceof Invoice) {
            if (array_key_exists('lock_until_paid', $data)) {
                $document->lock_until_paid = (bool) $data['lock_until_paid'];
            }
            // Empty due date: the customer's payment terms (or the company default) from the invoice date.
            $document->due_on = ($data['due_on'] ?? null)
                ?: $this->dueOn($document, CarbonImmutable::parse($data['issued_on']))->toDateString();
        } else {
            $document->valid_until = $data['valid_until'] ?? null;
            $document->deposit_type = ($data['deposit_type'] ?? null) ?: null;
            $document->deposit_value = $document->deposit_type ? ($data['deposit_value'] ?? 0) : 0;
        }

        $this->applyTotals($document, $totals);
        $document->save();

        if (array_key_exists('report', $data) && is_array($data['report']) && array_key_exists('photos', $data['report'])) {
            ServiceReport::sync($document, $document->service_job_id, $document->has_report ? (array) ($data['report']['photos'] ?? []) : []);
        }

        $document->items()->delete();
        $kept = [];
        foreach ($items as $position => $item) {
            $line = $document->items()->create([...$item, 'position' => $position, 'total' => $totals['item_totals'][$position]]);
            $old = $previous->get($data['items'][$position]['id'] ?? null);
            if ($line instanceof InvoiceItem && $old instanceof InvoiceItem) {
                $kept[] = $old->id;
                $this->keepPurchase($document, $line, $old);
            }
        }
        if ($document instanceof Invoice) {
            $previous->filter(fn (InvoiceItem $old) => $old->paidBack() && ! in_array($old->id, $kept, true))
                ->each(fn (InvoiceItem $old) => $this->keepRemoved($document, $old));
        }
        $document->unsetRelation('items');

        if ($document instanceof Invoice) {
            Warranties::stamp($document);
        }
    }

    /**
     * The lines are written again on every save: a purchase paid back to a technician stays linked to its payout, and
     * another buyer goes to the job's history.
     */
    private function keepPurchase(Invoice $invoice, InvoiceItem $line, InvoiceItem $old): void
    {
        if ($old->paidBack()) {
            if ($line->kind === LineKind::Service) {
                $this->keepRemoved($invoice, $old);
            } else {
                $line->forceFill($old->only(['technician_payout_id', 'reimbursed_amount']))->save();
            }
        } elseif ($line->unit_cost !== null && $old->unit_cost !== null && $line->paid_by_user_id !== $old->paid_by_user_id && $invoice->job !== null) {
            app(JobPurchases::class)->logBuyer($invoice->job, $line->description, $old->paid_by_user_id, $line->paid_by_user_id);
        }
    }

    /** Taken off the invoice after it was paid back: the part was bought all the same, so its cost stays on the job. */
    private function keepRemoved(Invoice $invoice, InvoiceItem $old): void
    {
        $cost = new JobCostItem($old->only(['description', 'part_number', 'supplier', 'quantity', 'unit', 'unit_cost', 'supplier_taxes', 'paid_by_user_id']));
        $cost->kind = $old->kind;
        $cost->forceFill([
            'service_job_id' => $invoice->service_job_id, 'currency' => $invoice->currency, 'created_by' => $old->cost_owner_id,
            ...$old->only(['technician_payout_id', 'reimbursed_amount']),
        ])->save();
    }

    /**
     * Optional / selected of an estimate line.
     *
     * @param  array<string, mixed>  $item
     * @return array{optional: bool, selected: bool}
     */
    private static function estimateFlags(array $item): array
    {
        return [
            'optional' => (bool) ($item['optional'] ?? false),
            'selected' => ! ($item['optional'] ?? false) || (bool) ($item['selected'] ?? false),
        ];
    }

    /**
     * Taxes a new line gets when none were chosen for it: the document's taxes that apply to its type
     * (null = all of them, as before per-type rules).
     *
     * @param  Collection<int, TaxRate>  $rates
     * @return list<int>|null
     */
    private static function defaultTaxIds(Collection $rates, LineKind $kind): ?array
    {
        if ($rates->every(fn (TaxRate $rate) => $rate->applies_to === null)) {
            return null;
        }

        return $rates->filter(fn (TaxRate $rate) => $rate->appliesTo($kind))->pluck('id')->values()->all();
    }

    /**
     * Recalculates an estimate's totals from its lines as they are (e.g. after the customer picked optional lines),
     * with the discount and the tax rates already on it.
     */
    public function recalculate(Estimate $estimate): void
    {
        $estimate->loadMissing('items');

        $totals = DocumentTotals::calculate(
            $estimate->items->map(fn (EstimateItem $item) => [
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'taxable' => $item->taxable,
                'tax_rate_ids' => $item->tax_rate_ids,
                'included' => $item->isIncluded() && $item->bill_to_customer,
            ])->values()->all(),
            $estimate->discount_type,
            $estimate->discount_value,
            $estimate->taxes,
            $estimate->prices_include_tax,
            Currencies::factor($estimate->currency),
        );

        $this->applyTotals($estimate, $totals);
        $estimate->save();
    }

    /**
     * @param  array{subtotal: int, discount_total: int, tax_total: int, total: int, taxes: list<array<string, mixed>>}  $totals
     */
    private function applyTotals(Estimate|Invoice $document, array $totals): void
    {
        $document->subtotal = $totals['subtotal'];
        $document->discount_total = $totals['discount_total'];
        $document->tax_total = $totals['tax_total'];
        $document->total = $totals['total'];
        $document->taxes = $totals['taxes'];

        if ($document instanceof Estimate) {
            $document->deposit_amount = $document->depositFor($document->total, Currencies::factor($document->currency));
        }
    }

    private function dueOn(Invoice $invoice, CarbonImmutable $issuedOn): CarbonImmutable
    {
        $customer = Customer::query()->withTrashed()->find($invoice->customer_id);

        return CarbonImmutable::instance($customer?->paymentTerms()->dueOn($issuedOn) ?? $issuedOn);
    }

    /**
     * Taxes to apply, as name + rate copied at the time. Taxes already on the document keep the rate they had.
     *
     * @param  list<int|string>  $taxRateIds
     * @param  list<array{tax_rate_id: int|null, name: string, rate: string, compound?: bool}>  $current
     * @return list<array{tax_rate_id: int|null, name: string, rate: string, compound: bool}>
     */
    private function taxSnapshot(array $taxRateIds, array $current = []): array
    {
        $ids = array_values(array_unique(array_map('intval', $taxRateIds)));
        $kept = collect($current)->filter(fn (array $tax) => in_array((int) $tax['tax_rate_id'], $ids, true))->keyBy('tax_rate_id');
        // Compound taxes come last: they are charged on the amount plus the other taxes.
        $rates = TaxRate::query()->whereIn('id', $ids)->orderBy('is_compound')->orderBy('sort_order')->orderBy('name')->get();

        // Preserve the order and compound flags already saved, regardless of later settings changes.
        return $kept->values()->map(fn (array $tax) => [
            'tax_rate_id' => $tax['tax_rate_id'], 'name' => $tax['name'], 'rate' => (string) $tax['rate'], 'compound' => (bool) ($tax['compound'] ?? false),
        ])->concat($rates->reject(fn (TaxRate $rate) => $kept->has($rate->id))->map(fn (TaxRate $rate) => [
            'tax_rate_id' => $rate->id, 'name' => $rate->name, 'rate' => (string) $rate->rate, 'compound' => $rate->is_compound,
        ]))->sortBy('compound')
            ->values()
            ->all();
    }
}
