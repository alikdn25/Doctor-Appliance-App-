<?php

use App\Enums\LineKind;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * December 28 task, settings of the owner's own companies only: warranty 12 months on labour and 3 months on parts
 * without a price threshold, a sentence added to the warranty terms (once, the text stays), and PST charged on parts by
 * default. Saved invoices and estimates keep their warranty and taxes.
 */
return new class extends Migration
{
    private const TERMS = 'Labour warranty covers the same repair only. After the parts warranty ends, the customer pays for the replacement part.';

    public function up(): void
    {
        $companies = DB::table('companies')
            ->where(fn ($q) => $q->where('name', 'ilike', '%doctor appliance%')->orWhere('name', 'ilike', '%duct works%'))
            ->get(['id', 'warranty_terms']);

        foreach ($companies as $company) {
            $terms = trim((string) $company->warranty_terms);
            DB::table('companies')->where('id', $company->id)->update([
                'warranty_labor_value' => 12, 'warranty_labor_unit' => 'months',
                'warranty_parts_value' => 3, 'warranty_parts_unit' => 'months',
                'warranty_parts_threshold' => null, 'warranty_parts_above_value' => null, 'warranty_parts_above_unit' => null,
                'warranty_terms' => str_contains($terms, self::TERMS) ? $company->warranty_terms : trim($terms."\n\n".self::TERMS),
            ]);
            $this->chargeOnParts($company->id);
        }
    }

    /** The rate keeps its name, percentage and what it is charged on; parts are added. */
    private function chargeOnParts(int $companyId): void
    {
        $rate = DB::table('tax_rates')->where('company_id', $companyId)->where('name', 'ilike', '%pst%')
            ->orderByDesc('is_active')->orderBy('id')->first();
        if ($rate === null) {
            return;
        }

        // null = every type of line. A rate that was not charged by default is now charged on parts only.
        $kinds = $rate->is_default
            ? ($rate->applies_to === null ? null : (array) json_decode($rate->applies_to, true))
            : [];
        if ($kinds !== null) {
            $kinds = array_values(array_unique([...$kinds, LineKind::Part->value]));
        }

        DB::table('tax_rates')->where('id', $rate->id)->update([
            'is_active' => true, 'is_default' => true, 'applies_to' => $kinds === null ? null : json_encode($kinds),
        ]);
    }

    public function down(): void
    {
        // The earlier values are not known; the settings can be changed in Settings.
    }
};
