<?php

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\Property;
use App\Models\Service;
use App\Models\ServiceJob;
use App\Models\TaxRate;
use App\Support\Billing\ChargeLines;
use App\Support\Billing\DocumentPrint;
use Illuminate\Support\Facades\DB;

/*
 * Warranty 12 months on labour and 3 months on parts, and the tax charged on parts (December 28 task): defaults of new
 * lines, everything can be changed on the line, and saved documents stay as they were.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['name' => 'Acme Repair', 'country' => 'CA', 'currency' => 'CAD']);
    $this->owner = memberOf($this->company, UserRole::Owner);
    $this->job = ServiceJob::factory()->for(Property::factory()->for(Customer::factory()->for($this->company)->create()))->create();
    $this->gst = TaxRate::factory()->create(['company_id' => $this->company->id, 'name' => 'GST', 'rate' => 5, 'is_default' => true, 'sort_order' => 1])->id;
    $this->pst = TaxRate::factory()->create(['company_id' => $this->company->id, 'name' => 'PST', 'rate' => 7, 'is_default' => true, 'sort_order' => 2, 'applies_to' => ['part']])->id;
    $this->actingAs($this->owner);
});

function warrantyDocument(string $type, array $items): Invoice|Estimate
{
    test()->post(route("{$type}s.store", test()->job), documentPayload(['tax_rate_ids' => [test()->gst, test()->pst], 'items' => $items]))->assertSessionHasNoErrors();

    return ($type === 'invoice' ? Invoice::class : Estimate::class)::withoutCompanyScope()->latest('id')->first();
}

function warrantiesOf(Invoice|Estimate $document): array
{
    return $document->items()->withoutGlobalScopes()->orderBy('position')->get()->map(fn ($item) => $item->warranty_value === null ? null : "{$item->warranty_value} {$item->warranty_unit}")->all();
}

const WORK = ['description' => 'Repair', 'kind' => 'service', 'quantity' => '1', 'unit_price' => '100.00', 'taxable' => true];
const PUMP = ['description' => 'Pump', 'kind' => 'part', 'quantity' => '1', 'unit_price' => '100.00', 'taxable' => true];

test('a new document has 12 months on labour and 3 months on parts, or what was chosen', function (string $type) {
    $document = warrantyDocument($type, [
        WORK, PUMP,
        [...PUMP, 'warranty_value' => 12, 'warranty_unit' => 'months'],
        [...PUMP, 'warranty_value' => 6, 'warranty_unit' => 'weeks'],
        [...WORK, 'warranty_value' => 10, 'warranty_unit' => 'days'],
    ]);

    expect(warrantiesOf($document))->toBe(['12 months', '3 months', '12 months', '6 weeks', '10 days'])
        ->and(collect(inCompany($this->company, fn () => DocumentPrint::data($document))['items'])->pluck('warranty')->take(2)->all())->toBe(['12 months', '3 months']);
})->with(['invoice', 'estimate']);

test('a price book item keeps its own warranty', function () {
    $service = inCompany($this->company, fn () => Service::create(['name' => 'Drain pump', 'price' => 10000, 'kind' => 'part', 'warranty_value' => 24, 'warranty_unit' => 'months']));

    expect(warrantiesOf(warrantyDocument('invoice', [[...PUMP, 'service_id' => $service->id]])))->toBe(['24 months']);
});

test('an invoice from an estimate takes the warranty and taxes of the estimate', function () {
    $estimate = warrantyDocument('estimate', [[...WORK, 'warranty_value' => 6, 'warranty_unit' => 'months'], [...PUMP, 'warranty_value' => 1, 'warranty_unit' => 'months', 'tax_rate_ids' => [$this->gst]]]);
    inCompany($this->company, fn () => $estimate->forceFill(['status' => 'approved'])->save());
    $this->post(route('estimates.convert', $estimate))->assertSessionHasNoErrors();
    $invoice = Invoice::withoutCompanyScope()->latest('id')->first();

    expect(warrantiesOf($invoice))->toBe(['6 months', '1 months'])
        ->and($invoice->items()->withoutGlobalScopes()->orderBy('position')->get()[1]->tax_rate_ids)->toBe([$this->gst]);
});

test('parts are charged both taxes, labour one; a tax switched off on the line stays off', function () {
    $invoice = warrantyDocument('invoice', [WORK, PUMP, [...PUMP, 'tax_rate_ids' => [$this->gst]]]);
    $lines = fn () => $invoice->items()->withoutGlobalScopes()->orderBy('position')->get();

    expect($lines()->pluck('tax_rate_ids')->all())->toBe([[$this->gst], [$this->gst, $this->pst], [$this->gst]])
        // 5% of 300 and 7% of one part.
        ->and($invoice->tax_total)->toBe(1500 + 700);

    // Saved again without a word about taxes or warranty: nothing changes, whatever the settings say by now.
    DB::table('companies')->where('id', $this->company->id)->update(['warranty_parts_value' => 9]);
    $this->put(route('invoices.update', $invoice), documentPayload(['tax_rate_ids' => [$this->gst, $this->pst], 'items' => $lines()->map(fn ($line) => [
        'id' => $line->id, 'description' => $line->description, 'kind' => $line->kind->value, 'quantity' => '1', 'unit_price' => '100.00', 'taxable' => true,
    ])->all()]))->assertSessionHasNoErrors();
    expect($lines()->pluck('tax_rate_ids')->all())->toBe([[$this->gst], [$this->gst, $this->pst], [$this->gst]])
        ->and(warrantiesOf($invoice))->toBe(['12 months', '3 months', '3 months']);
});

test('a line without a type is charged as before: the first tax only', function () {
    inCompany($this->company, fn () => expect(ChargeLines::defaultIds())->toBe([$this->gst]));
});

test('the owner\'s companies get the new settings once, and nobody else', function () {
    $mine = Company::factory()->create([
        'name' => 'Doctor Appliance', 'warranty_labor_value' => 30, 'warranty_labor_unit' => 'days', 'warranty_parts_value' => 90, 'warranty_parts_unit' => 'days',
        'warranty_parts_threshold' => 20000, 'warranty_parts_above_value' => 12, 'warranty_parts_above_unit' => 'months', 'warranty_terms' => 'Our own terms.',
    ]);
    DB::table('companies')->where('id', $this->company->id)->update(['warranty_labor_value' => 30, 'warranty_terms' => 'Theirs.']);
    $rate = fn (int $company, string $name, array $data) => TaxRate::factory()->create(['company_id' => $company, 'name' => $name, ...$data])->id;
    $gst = $rate($mine->id, 'GST', ['is_default' => true]);
    $pst = $rate($mine->id, 'PST', ['rate' => 7, 'is_default' => false]);
    DB::table('tax_rates')->where('id', $this->pst)->update(['is_default' => false]);

    $migration = require database_path('migrations/2026_12_28_000400_set_warranty_and_parts_tax_of_owner_companies.php');
    $migration->up();
    $migration->up();

    $company = DB::table('companies')->find($mine->id);
    $terms = 'Labour warranty covers the same repair only. After the parts warranty ends, the customer pays for the replacement part.';
    expect([$company->warranty_labor_value, $company->warranty_labor_unit, $company->warranty_parts_value, $company->warranty_parts_unit])->toBe([12, 'months', 3, 'months'])
        ->and($company->warranty_parts_threshold)->toBeNull()
        ->and($company->warranty_terms)->toBe("Our own terms.\n\n{$terms}")
        ->and(TaxRate::withoutCompanyScope()->find($pst))->is_default->toBeTrue()->applies_to->toBe(['part'])->rate->toBe('7.0000')
        ->and(TaxRate::withoutCompanyScope()->find($gst)->applies_to)->toBeNull();

    $theirs = DB::table('companies')->find($this->company->id);
    expect($theirs->warranty_labor_value)->toBe(30)->and($theirs->warranty_terms)->toBe('Theirs.')
        ->and(TaxRate::withoutCompanyScope()->find($this->pst)->is_default)->toBeFalse();
});
