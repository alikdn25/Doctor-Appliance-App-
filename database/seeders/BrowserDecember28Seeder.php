<?php

namespace Database\Seeders;

use App\Actions\Billing\SaveBillingDocument;
use App\Enums\UserRole;
use App\Mail\DocumentMail;
use App\Models\Appliance;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\JobCostItem;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\TaxRate;
use App\Models\User;
use App\Support\Billing\PublicDocument;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Database\Seeder;
use LogicException;

/** One technician's job with a locked invoice, a part bought for it and a warranty. Runs after BrowserSmokeSeeder, never on a live installation. */
class BrowserDecember28Seeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing')) {
            throw new LogicException('Browser fixtures require APP_ENV=testing.');
        }

        $company = Company::query()->where('slug', 'browser-appliance')->sole();
        $owner = User::query()->where('email', 'browser-owner@example.com')->sole();
        $tech = User::factory()->memberOf($company, UserRole::Technician)->create(['name' => 'Peter Stone', 'email' => 'edit-tech@example.com']);

        app(CurrentCompany::class)->runAs($company, function () use ($company, $owner, $tech) {
            $tech->membershipFor($company)->forceFill(['payout_share_percent' => 50])->save();
            // As in the owner's companies: PST by default on parts only.
            TaxRate::query()->where('name', 'PST')->update(['applies_to' => ['part']]);
            $taxes = TaxRate::query()->where('is_active', true)->where('is_default', true)->orderBy('sort_order')->pluck('id')->all();
            $customer = Customer::factory()->for($company)->withPhone('604-555-0142')->withEmail('ruth@example.com')->create(['first_name' => 'Ruth', 'last_name' => 'Baker']);
            $home = Property::factory()->for($customer)->create(['line1' => '88 Cedar Road', 'city' => 'Maple Ridge', 'unit' => '4', 'country' => 'CA']);
            $dryer = Appliance::factory()->for($home)->create(['type' => 'dryer', 'manufacturer' => 'Blomberg', 'model_number' => 'DV17542', 'serial_number' => 'SN-998877']);
            $day = now()->addDays(20)->startOfDay();
            $job = ServiceJob::factory()->for($home)->withAppliances([$dryer])->withVisit($tech, [
                'scheduled_start' => $day->copy()->setTime(17, 0), 'scheduled_end' => $day->copy()->setTime(19, 0),
            ])->create(['brand_id' => Brand::query()->value('id'), 'description' => 'No heat']);

            $cost = new JobCostItem(['description' => 'Thermal fuse', 'quantity' => '1', 'unit_cost' => 4000]);
            $cost->forceFill(['service_job_id' => $job->id, 'currency' => $company->currency, 'created_by' => $owner->id, 'paid_by_user_id' => $tech->id])->save();

            $invoice = app(SaveBillingDocument::class)->createInvoice($job, ['issued_on' => now()->toDateString(), 'tax_rate_ids' => $taxes, 'lock_until_paid' => true, 'items' => [
                ['description' => 'Dryer repair', 'kind' => 'service', 'quantity' => '1', 'unit_price' => 15000, 'taxable' => true, 'tax_rate_ids' => array_slice($taxes, 0, 1)],
                ['description' => 'Thermal fuse WP3392519', 'part_number' => 'WP3392519', 'kind' => 'part', 'quantity' => '1', 'unit_price' => 8000, 'taxable' => true, 'tax_rate_ids' => $taxes],
                ['description' => 'Vent tape', 'kind' => 'material', 'quantity' => '1', 'unit_price' => 500, 'taxable' => false],
            ], 'report' => ['enabled' => true, 'text' => 'Replaced the thermal fuse and cleaned the vent.', 'photos' => []]], $owner);

            file_put_contents(storage_path('framework/testing/browser-december-28.html'), (new DocumentMail($invoice, 'Thank you for choosing us.'))->render());
            file_put_contents(storage_path('framework/testing/browser-december-28.json'), json_encode([
                'job' => $job->id, 'number' => $job->number, 'invoice' => $invoice->id, 'token' => PublicDocument::token($invoice),
            ], JSON_THROW_ON_ERROR));
        });
    }
}
