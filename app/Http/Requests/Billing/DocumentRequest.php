<?php

namespace App\Http\Requests\Billing;

use App\Enums\LineKind;
use App\Enums\WarrantyUnit;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\TaxRate;
use App\Rules\MoneyAmount;
use App\Support\Billing\CostAccess;
use App\Support\Billing\MoneyInput;
use App\Support\Locale\Currencies;
use App\Support\Payouts\PartBuyers;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Estimate or invoice form: dates, line items (prices in major units of the document currency, e.g. dollars),
 * discount, taxes and notes. Estimates also have optional lines and a deposit asked on approval.
 * Access is checked in the controller (it depends on the job or document in the route).
 */
class DocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->replace(MoneyInput::cleanPaths($this->input(), [
            'items.*.unit_price', 'items.*.unit_cost', 'items.*.supplier_taxes.*.amount', 'items.*.quantity', 'discount_value', 'deposit_value',
        ]));

        // Nothing is required (owner's task of November 25): no date is today; a line left completely empty is
        // dropped; a line with something in it gets "Untitled", quantity 1 and price 0 where they are empty.
        $blank = fn (array $item) => collect(['description', 'quantity', 'unit_price', 'service_id', 'part_number', 'unit_cost'])
            ->every(fn (string $field) => blank($item[$field] ?? null));
        $items = collect(is_array($this->input('items')) ? $this->input('items') : [])
            ->filter(fn ($item) => is_array($item) && ! $blank($item))
            ->map(fn (array $item) => [
                ...$item,
                'description' => filled($item['description'] ?? null) ? $item['description'] : __('common.untitled'),
                'quantity' => filled($item['quantity'] ?? null) ? $item['quantity'] : '1',
                'unit_price' => filled($item['unit_price'] ?? null) ? $item['unit_price'] : '0',
                'supplier_taxes' => array_values(array_filter(
                    (array) ($item['supplier_taxes'] ?? []),
                    fn ($tax) => is_array($tax) && filled($tax['tax_rate_id'] ?? null) && filled($tax['amount'] ?? null),
                )),
            ])
            ->values()
            ->all();

        $this->merge([
            'items' => $items,
            'issued_on' => $this->input('issued_on') ?: CarbonImmutable::now(currentCompany()->timezone)->toDateString(),
        ]);
        if (blank($this->input('deposit_value'))) {
            $this->merge(['deposit_type' => null]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $document = $this->route('invoice') ?? $this->route('estimate') ?? $this->route('job');
        $brandId = $document instanceof Model ? (int) $document->brand_id : 0;
        // Preserve references on existing documents even if catalogue availability changed later.
        $existingServices = $document instanceof Invoice || $document instanceof Estimate
            ? $document->items()->whereNotNull('service_id')->pluck('service_id')->all()
            : [];

        $existingTaxes = $document instanceof Invoice || $document instanceof Estimate ? array_column($document->taxes, 'tax_rate_id') : [];

        return [
            'issued_on' => ['nullable', 'date_format:Y-m-d'],
            'valid_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:issued_on'],
            'due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:issued_on'],
            // A new invoice made from the lines of an approved estimate of the job.
            'estimate_id' => ['nullable', 'integer'],
            'discount_type' => ['nullable', Rule::in(['amount', 'percent'])],
            'discount_value' => [
                'nullable', 'numeric', 'min:0',
                $this->input('discount_type') === 'percent' ? 'max:100' : 'max:9999999',
            ],
            'notes' => ['nullable', 'string', 'max:5000'],
            // Invoices: "Lock until paid" — the customer sees only the amount and Pay until it is paid (absent = unchanged).
            'lock_until_paid' => ['sometimes', 'boolean'],
            // "+ Add report" (owner's task of November 25): text and the job's photos with captions, in order.
            'report' => ['nullable', 'array'],
            'report.enabled' => ['nullable', 'boolean'],
            'report.text' => ['nullable', 'string', 'max:20000'],
            'report.photos' => ['nullable', 'array', 'max:40'],
            'report.photos.*.job_photo_id' => ['nullable', 'integer'],
            'report.photos.*.caption' => ['nullable', 'string', 'max:300'],
            // "Bill to" (December 18 task): null = the job's customer; otherwise a saved company (customer_id) or a new one.
            'bill_to' => ['sometimes', 'nullable', 'array'],
            'bill_to.kind' => ['nullable', Rule::in(['landlord', 'company'])],
            'bill_to.customer_id' => ['nullable', 'integer'],
            'bill_to.company_name' => ['nullable', 'string', 'max:255'],
            'bill_to.manager' => ['nullable', 'string', 'max:200'],
            'bill_to.email' => ['nullable', 'email', 'max:254'],
            'bill_to.phone' => ['nullable', 'string', 'max:40'],
            'bill_to.billing' => ['nullable', 'array'],
            'bill_to.billing.*' => ['nullable', 'string', 'max:255'],
            'bill_to_always' => ['sometimes', 'boolean'],
            // "Price includes tax" switch under the lines: off = taxes added on top of the line amounts.
            'prices_include_tax' => ['sometimes', 'boolean'],
            'tax_rate_ids' => ['array'],
            'tax_rate_ids.*' => [
                'integer', 'distinct',
                Rule::exists('tax_rates', 'id')->where('company_id', currentCompany()->id)
                    ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $existingTaxes)),
            ],
            'items' => ['array', 'max:100'],
            'items.*.description' => ['nullable', 'string', 'max:500'],
            'items.*.quantity' => ['nullable', 'numeric', 'gt:0', 'max:99999', 'regex:/^\d+(\.\d{1,2})?$/'],
            'items.*.unit_price' => ['nullable', 'numeric', self::moneyRule($this->currency(), negative: true)],
            'items.*.taxable' => ['boolean'],
            'items.*.tax_rate_ids' => ['nullable', 'array'],
            'items.*.tax_rate_ids.*' => ['integer', Rule::in(is_array($this->input('tax_rate_ids')) ? $this->input('tax_rate_ids') : [])],
            'items.*.id' => ['nullable', 'integer'],
            'items.*.kind' => ['nullable', Rule::enum(LineKind::class)],
            'items.*.service_id' => [
                'nullable', 'integer',
                Rule::exists('services', 'id')->where('company_id', currentCompany()->id)
                    ->where(fn ($q) => $q->whereJsonLength('brand_ids', 0)->orWhereJsonContains('brand_ids', $brandId)->orWhereIn('id', $existingServices)),
            ],
            'items.*.part_number' => ['nullable', 'string', 'max:100'],
            'items.*.supplier' => ['nullable', 'string', 'max:150'],
            'items.*.unit' => ['nullable', 'string', 'max:20'],
            'items.*.unit_cost' => ['nullable', 'numeric', self::moneyRule($this->currency())],
            // "Who paid" for the part: a technician's id, or null / "company".
            'items.*.paid_by' => ['nullable'],
            'items.*.supplier_taxes' => ['nullable', 'array'],
            'items.*.supplier_taxes.*.tax_rate_id' => ['nullable', 'integer', Rule::exists('tax_rates', 'id')->where('company_id', currentCompany()->id)],
            'items.*.supplier_taxes.*.amount' => ['nullable', 'numeric', self::moneyRule($this->currency())],
            'items.*.bill_to_customer' => ['boolean'],
            'items.*.warranty_value' => ['nullable', 'integer', 'min:0', 'max:999'],
            'items.*.warranty_unit' => ['nullable', Rule::enum(WarrantyUnit::class)],
            ...($this->isEstimate() ? [
                'items.*.optional' => ['boolean'],
                'items.*.selected' => ['boolean'],
                'deposit_type' => ['nullable', Rule::in(['amount', 'percent'])],
                'deposit_value' => [
                    'nullable', 'numeric', 'min:0',
                    ...($this->input('deposit_type') === 'percent' ? ['max:100'] : [self::moneyRule($this->currency())]),
                ],
            ] : []),
        ];
    }

    public function isEstimate(): bool
    {
        return $this->routeIs('estimates.*');
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'items.*.description' => __('billing.fields.description'),
            'items.*.quantity' => __('billing.fields.quantity'),
            'items.*.unit_price' => __('billing.fields.unit_price'),
            'discount_value' => __('billing.fields.discount'),
            'valid_until' => __('estimates.fields.valid_until'),
            'due_on' => __('invoices.fields.due_on'),
            'deposit_value' => __('estimates.fields.deposit'),
            'issued_on' => __('billing.fields.issued_on'),
            'bill_to.email' => __('billing.bill_to.email'),
            'bill_to.phone' => __('billing.bill_to.phone'),
        ];
    }

    /**
     * Validated data with prices in cents, as SaveBillingDocument expects it.
     *
     * @return array<string, mixed>
     */
    public function document(): array
    {
        $data = $this->validated();

        $currency = $this->currency();
        $costs = CostAccess::canEnterPrivate($this->user());
        $rates = TaxRate::query()->get()->keyBy('id');

        $data['items'] = array_map(fn (array $item) => [
            'id' => isset($item['id']) ? (int) $item['id'] : null,
            'description' => $item['description'],
            'quantity' => (string) $item['quantity'],
            'unit_price' => Currencies::toMinor($item['unit_price'], $currency),
            'taxable' => (bool) ($item['taxable'] ?? true),
            ...(array_key_exists('tax_rate_ids', $item) ? ['tax_rate_ids' => $item['tax_rate_ids'] === null ? null : array_map('intval', $item['tax_rate_ids'])] : []),
            'kind' => $item['kind'] ?? LineKind::Service->value,
            'service_id' => $item['service_id'] ?? null,
            'part_number' => $item['part_number'] ?? null,
            'unit' => $item['unit'] ?? null,
            'bill_to_customer' => (bool) ($item['bill_to_customer'] ?? true),
            'warranty_value' => isset($item['warranty_value']) ? (int) $item['warranty_value'] : null,
            'warranty_unit' => $item['warranty_unit'] ?? null,
            // Absent = unchanged, or the default of who enters the cost.
            ...($costs && array_key_exists('paid_by', $item) ? ['paid_by_user_id' => PartBuyers::resolve($this->user(), $item['paid_by'])] : []),
            // Without access to costs these are left out, and the saved line keeps what it had.
            ...($costs ? [
                'supplier' => $item['supplier'] ?? null,
                'unit_cost' => isset($item['unit_cost']) && $item['unit_cost'] !== '' ? Currencies::toMinor($item['unit_cost'], $currency) : null,
                'supplier_taxes' => array_values(array_map(fn (array $tax) => [
                    'tax_rate_id' => (int) $tax['tax_rate_id'],
                    'name' => $rates[(int) $tax['tax_rate_id']]?->name,
                    'amount' => Currencies::toMinor($tax['amount'], $currency),
                    'recoverable' => (bool) ($rates[(int) $tax['tax_rate_id']]?->is_recoverable ?? true),
                ], array_filter($item['supplier_taxes'] ?? [], fn (array $tax) => (float) $tax['amount'] > 0))) ?: null,
            ] : []),
            ...($this->isEstimate() ? [
                'optional' => (bool) ($item['optional'] ?? false),
                'selected' => ! ($item['optional'] ?? false) || (bool) ($item['selected'] ?? false),
            ] : []),
        ], $data['items'] ?? []);
        $data['tax_rate_ids'] ??= [];
        if (array_key_exists('prices_include_tax', $data)) {
            $data['prices_include_tax'] = (bool) $data['prices_include_tax'];
        }

        return $data;
    }

    /**
     * An amount typed in major units with at most the currency's decimals ("12.50" USD, "1200" JPY).
     */
    public static function moneyRule(string $currency, bool $negative = false): MoneyAmount
    {
        return new MoneyAmount($currency, $negative);
    }

    /**
     * Currency of the document being edited, or of the company for a new one.
     */
    public function currency(): string
    {
        $document = $this->route('invoice') ?? $this->route('estimate');

        return $document instanceof Model ? $document->currency : currentCompany()->currency;
    }
}
