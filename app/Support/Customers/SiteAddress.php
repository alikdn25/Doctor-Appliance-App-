<?php

namespace App\Support\Customers;

use App\Actions\Customers\SaveProperty;
use App\Models\Customer;
use App\Models\Property;

/**
 * The address of a customer picked on the "Already a customer" card (December 29 task): the one chosen, the typed one
 * when they have it already, else the typed one added as another address (the old ones stay). Must run in a tenant
 * context.
 */
class SiteAddress
{
    public function __construct(private readonly SaveProperty $save) {}

    /**
     * @param  array<string, mixed>|null  $typed
     */
    public function for(Customer $customer, ?int $propertyId = null, ?array $typed = null): Property
    {
        $chosen = $propertyId === null ? null : $customer->properties()->find($propertyId);
        if ($chosen !== null) {
            return $chosen;
        }

        $line1 = trim((string) ($typed['line1'] ?? ''));
        if ($line1 === '') {
            return $customer->primaryProperty()->first() ?? $customer->properties()->orderBy('id')->first() ?? $this->save->empty($customer);
        }

        $unit = trim((string) ($typed['unit'] ?? ''));
        $same = $customer->properties()->whereRaw('LOWER(line1) = ?', [mb_strtolower($line1)])
            ->whereRaw("LOWER(COALESCE(unit, '')) = ?", [mb_strtolower($unit)])->orderBy('id')->first();
        // An address still empty ("No address") is filled in, never doubled.
        $empty = $customer->properties()->where(fn ($q) => $q->whereNull('line1')->orWhere('line1', ''))->orderBy('id')->first();

        return $same ?? $this->save->handle($customer, $empty, [
            ...$typed, 'is_primary' => false, 'line1' => $line1, 'country' => strtoupper((string) (($typed['country'] ?? null) ?: currentCompany()->country)),
        ]);
    }
}
