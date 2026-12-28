<?php

namespace App\Http\Requests\Accounting;

use App\Enums\UserRole;
use App\Http\Requests\Billing\DocumentRequest;
use App\Models\BusinessExpense;
use App\Models\ServiceJob;
use App\Models\TaxRate;
use App\Support\Billing\MoneyInput;
use App\Support\Locale\Currencies;
use App\Support\Payouts\PartBuyers;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BusinessExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        $expense = $this->route('expense');

        return $expense instanceof BusinessExpense
            ? $this->user()->can('update', $expense)
            : $this->user()->can('create', BusinessExpense::class);
    }

    protected function prepareForValidation(): void
    {
        $this->replace(MoneyInput::cleanPaths($this->input(), ['amount', 'tax_amount', 'tax_amounts.*']));
        $this->merge([
            'description' => is_string($this->description) ? trim($this->description) : $this->description,
            'new_category' => is_string($this->new_category) ? trim($this->new_category) : $this->new_category,
        ]);
    }

    public function rules(): array
    {
        $expense = $this->route('expense');
        $currency = $expense instanceof BusinessExpense ? $expense->currency : currentCompany()->currency;

        $keptTaxes = $expense instanceof BusinessExpense ? array_column($expense->taxes ?? [], 'tax_rate_id') : [];

        return [
            // Nothing is required (owner's task of November 25): no category is "Other", no day is today, no
            // description is "Untitled", no amount is 0.
            'category_id' => [
                'nullable', 'integer',
                Rule::exists('business_expense_categories', 'id')->where('company_id', currentCompany()->id)
                    ->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $expense?->category_id ?? 0)),
            ],
            'new_category' => ['nullable', 'string', 'max:80'],
            // Optional: the job it was for (one the person may see); kept when it is the job saved before.
            'service_job_id' => ['nullable', 'integer', function (string $attribute, mixed $value, \Closure $fail) use ($expense) {
                $kept = $expense instanceof BusinessExpense && (int) $expense->service_job_id === (int) $value;
                if (! $kept && ! ServiceJob::query()->visibleTo($this->user())->whereKey((int) $value)->exists()) {
                    $fail(__('expenses.job_invalid'));
                }
            }],
            'spent_on' => ['nullable', 'date_format:Y-m-d'],
            'description' => ['nullable', 'string', 'max:255'],
            'merchant' => ['nullable', 'string', 'max:150'],
            'amount' => ['nullable', 'numeric', DocumentRequest::moneyRule($currency)],
            // Technicians enter only what they paid (My expenses has no taxes).
            'tax_amount' => ['nullable', 'numeric', DocumentRequest::moneyRule($currency)],
            'use_named_taxes' => ['boolean'],
            'tax_rate_ids' => ['array'],
            'tax_rate_ids.*' => ['integer', 'distinct', Rule::exists('tax_rates', 'id')->where('company_id', currentCompany()->id)
                ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $keptTaxes))],
            'tax_amounts' => ['array'],
            'tax_amounts.*' => ['nullable', 'numeric', DocumentRequest::moneyRule($currency)],
            'paid_by' => ['nullable'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'receipt' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,heic,pdf', 'max:15360'],
        ];
    }

    public function expenseData(): array
    {
        $data = $this->safe()->except(['receipt', 'new_category', 'use_named_taxes', 'tax_rate_ids', 'tax_amounts', 'paid_by']);
        $expense = $this->route('expense');
        $currency = $expense instanceof BusinessExpense ? $expense->currency : currentCompany()->currency;

        $data['service_job_id'] = isset($data['service_job_id']) ? (int) $data['service_job_id'] : null;
        // "Who paid" of an expense for a job; without a job there is nobody to pay back.
        if ($data['service_job_id'] === null) {
            $data['paid_by_user_id'] = null;
        } elseif ($this->has('paid_by')) {
            $data['paid_by_user_id'] = PartBuyers::resolve($this->user(), $this->input('paid_by'));
        } elseif (! $expense instanceof BusinessExpense || $expense->service_job_id === null) {
            $data['paid_by_user_id'] = PartBuyers::default($this->user());
        }
        $data['amount'] = Currencies::toMinor(filled($data['amount'] ?? null) ? (string) $data['amount'] : '0', $currency);
        $data['description'] = filled($data['description'] ?? null) ? $data['description'] : __('common.untitled');
        $data['spent_on'] = $data['spent_on'] ?? ($expense instanceof BusinessExpense
            ? $expense->spent_on->toDateString()
            : CarbonImmutable::now(currentCompany()->timezone)->toDateString());

        // My expenses (technicians): only what was paid; taxes are the office's. Taxes the office split off an
        // entry before are kept out of the total.
        if (! $this->user()->hasRole(UserRole::Owner, UserRole::Admin)) {
            $tax = $expense instanceof BusinessExpense && $expense->tax_amount <= $data['amount'] ? $expense->tax_amount : 0;
            $data['taxes'] = $tax > 0 ? $expense->taxes : null;
            $data['tax_amount'] = $tax;
            $data['amount'] -= $tax;

            return $data;
        }
        if ($this->boolean('use_named_taxes')) {
            $kept = collect($expense?->taxes ?? [])->keyBy('tax_rate_id');
            $rates = TaxRate::query()->whereIn('id', $this->validated('tax_rate_ids', []))
                ->orderBy('is_compound')->orderBy('sort_order')->orderBy('name')->get();
            $amounts = $this->validated('tax_amounts', []);
            $data['taxes'] = $rates->map(fn (TaxRate $rate) => [
                'tax_rate_id' => $rate->id,
                'name' => $kept[$rate->id]['name'] ?? $rate->name,
                'rate' => $kept[$rate->id]['rate'] ?? (string) $rate->rate,
                'compound' => $kept[$rate->id]['compound'] ?? $rate->is_compound,
                'amount' => Currencies::toMinor(filled($amounts[$rate->id] ?? null) ? (string) $amounts[$rate->id] : '0', $currency),
            ])->all();
            $data['tax_amount'] = array_sum(array_column($data['taxes'], 'amount'));
        } else {
            $data['taxes'] = null;
            $data['tax_amount'] = Currencies::toMinor(filled($data['tax_amount'] ?? null) ? (string) $data['tax_amount'] : '0', $currency);
        }

        return $data;
    }
}
