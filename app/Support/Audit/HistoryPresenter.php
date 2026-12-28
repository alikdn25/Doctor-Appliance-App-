<?php

namespace App\Support\Audit;

use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\Property;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Billing\DocumentPrint;
use App\Support\Billing\Money;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * Change log entries as they are read: who, when, what, and each changed field with its old and new value.
 */
class HistoryPresenter
{
    /** Columns holding amounts in minor units of the record's currency. */
    private const MONEY = [
        'amount', 'tip_amount', 'processing_fee', 'subtotal', 'tax_total', 'total', 'discount_total', 'deposit_amount',
        'amount_paid', 'balance', 'unit_price', 'unit_cost', 'from', 'to',
    ];

    /** Columns not worth showing to a person (internal links and flags). */
    private const HIDDEN = [
        'revision_root_id', 'revised_from_id', 'assignment_is_explicit', 'number_sequence', 'service_job_id', 'cost_owner_id',
        'review_token', 'public_token', 'signature_path', 'google_place_id', 'latitude', 'longitude', 'client_uuid',
    ];

    /** Money nobody but the Owner reads: costs, profit, shares, bonuses, payouts and fees. */
    private const COMPANY_MONEY = '/cost|profit|percent|share|bonus|payout|reimburs|margin|fee$|_fee|paid_by|expense/';

    /** Columns pointing at a person, a brand, an address or a customer: shown by name. */
    private const NAMES = [
        'brand_id' => Brand::class, 'property_id' => Property::class, 'customer_id' => Customer::class, 'bill_to_customer_id' => Customer::class,
        'paid_by_user_id' => User::class, 'user_id' => User::class, 'created_by' => User::class, 'closed_by' => User::class,
        'signed_by' => User::class, 'deleted_by' => User::class, 'supplier_id' => Supplier::class, 'user_ids' => User::class,
    ];

    /**
     * @param  bool  $moneyOf  false: the company's own money is left out (JobHistory); `hidden` says something was
     * @return array<string, mixed>
     */
    public static function entry(AuditLog $log, bool $moneyOf = true): array
    {
        $changes = $log->changes ?? [];
        $all = count($changes['new'] ?? $changes);
        if (! $moneyOf) {
            $changes = self::withoutMoney($changes);
        }
        $currency = $changes['new']['currency'] ?? $changes['old']['currency'] ?? $changes['currency'] ?? null;

        return [
            'id' => $log->id,
            'at' => $log->created_at?->toIso8601String(),
            'action' => $log->action,
            'event' => Str::afterLast($log->action, '.'),
            'type' => Str::before($log->action, '.'),
            'record' => $changes['label'] ?? $changes['number'] ?? $changes['name'] ?? null,
            'record_id' => $log->auditable_id,
            'who' => self::who($log),
            'source' => $log->source ?? 'web',
            'fields' => self::fields($changes, is_string($currency) ? $currency : null, str_starts_with($log->action, 'job.')),
            ...($moneyOf ? [] : ['hidden' => count($changes['new'] ?? $changes) < $all]),
        ];
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function withoutMoney(array $changes): array
    {
        $keep = fn (array $values) => array_filter($values, fn ($key) => ! preg_match(self::COMPANY_MONEY, (string) $key), ARRAY_FILTER_USE_KEY);
        foreach (['old', 'new'] as $side) {
            if (is_array($changes[$side] ?? null)) {
                $changes[$side] = $keep($changes[$side]);
            }
        }

        return $keep($changes);
    }

    private static function who(AuditLog $log): ?string
    {
        $name = $log->user?->name;

        if ($log->impersonator !== null) {
            return __('history.support_as', ['admin' => $log->impersonator->name, 'name' => $name ?? '—']);
        }

        return $name;
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return list<array{field: string, old: string|null, new: string|null}>
     */
    private static function fields(array $changes, ?string $currency, bool $isJob = true): array
    {
        if (isset($changes['new']) && is_array($changes['new'])) {
            $old = is_array($changes['old'] ?? null) ? $changes['old'] : [];
            $keys = array_keys($changes['new']);

            return collect($keys)
                ->reject(fn (string $key) => in_array($key, self::HIDDEN, true) || ($old === [] && $changes['new'][$key] === null))
                ->map(fn (string $key) => [
                    'field' => $key === 'description' && ! $isJob ? __('history.fields.text') : self::fieldName($key),
                    'old' => array_key_exists($key, $old) ? self::value($key, $old[$key], $currency) : null,
                    'new' => self::value($key, $changes['new'][$key], $currency),
                ])
                ->values()
                ->all();
        }

        // Older entries and named actions keep their own details (e.g. "reason", "amount").
        return collect($changes)
            ->except(['label', 'number', 'name', 'currency'])
            ->reject(fn ($value, $key) => is_array($value) && ! isset(self::NAMES[$key]))
            ->map(fn ($value, string $key) => ['field' => self::fieldName($key), 'old' => null, 'new' => self::value($key, $value, $currency)])
            ->values()
            ->all();
    }

    private static function fieldName(string $key): string
    {
        $translated = __("history.fields.{$key}");

        return $translated === "history.fields.{$key}" ? Str::ucfirst(str_replace('_', ' ', Str::beforeLast($key, '_id') === $key ? $key : Str::beforeLast($key, '_id'))) : $translated;
    }

    private static function value(string $key, mixed $value, ?string $currency): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value)) {
            return $value ? __('history.yes') : __('history.no');
        }

        if (isset(self::NAMES[$key])) {
            return self::names(self::NAMES[$key], (array) $value);
        }

        if (is_string($value) && preg_match('/^\d{4}-\d\d-\d\d(?:[ T](\d\d:\d\d(:\d\d)?)\S*)?$/', $value, $time)) {
            return isset($time[1]) ? DocumentPrint::dateTime(CarbonImmutable::parse($value, 'UTC')) : DocumentPrint::date(CarbonImmutable::parse($value, 'UTC'));
        }

        if (in_array($key, ['number', 'site_contact_phone'], true) && is_string($value) && str_starts_with($value, '+')) {
            return PhoneNumber::display($value, currentCompany()->country) ?: $value;
        }

        if ($currency !== null && in_array($key, self::MONEY, true) && is_numeric($value)) {
            return Money::format((int) $value, $currency);
        }

        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null;
        }

        return (string) $value;
    }

    /**
     * @param  class-string  $class
     * @param  array<int, mixed>  $ids
     */
    private static function names(string $class, array $ids): ?string
    {
        $names = collect($ids)->map(function ($id) use ($class) {
            // Tenant-scoped (people: the entry is the company's own); a deleted record keeps its name.
            $record = in_array(SoftDeletes::class, class_uses_recursive($class), true) ? $class::withTrashed()->find($id) : $class::query()->find($id);

            return match (true) {
                $record === null => "#{$id}",
                $record instanceof Property => $record->fullAddress() ?: '—',
                $record instanceof Customer => $record->display_name,
                default => $record->name,
            };
        });

        return $names->isEmpty() ? null : $names->implode(', ');
    }
}
