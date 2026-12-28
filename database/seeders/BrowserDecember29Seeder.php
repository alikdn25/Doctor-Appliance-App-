<?php

namespace Database\Seeders;

use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\SaveBillingDocument;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Models\Appliance;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\PaymentProviderConnection;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Database\Seeder;
use LogicException;

/** A technician who may book, a customer with earlier jobs and a 500 invoice to pay in parts. Runs after BrowserSmokeSeeder, never on a live installation. */
class BrowserDecember29Seeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing')) {
            throw new LogicException('Browser fixtures require APP_ENV=testing.');
        }

        $company = Company::query()->where('slug', 'browser-appliance')->sole();
        $owner = User::query()->where('email', 'browser-owner@example.com')->sole();
        $tech = User::factory()->memberOf($company, UserRole::Technician)->create(['name' => 'Anton Field', 'email' => 'book-tech@example.com']);

        app(CurrentCompany::class)->runAs($company, function () use ($company, $owner, $tech) {
            $brand = Brand::query()->value('id');
            $customer = Customer::factory()->for($company)->withPhone('604-555-0188')->withEmail('shez@example.com')->create(['first_name' => 'Shez', 'last_name' => 'Khan']);
            $home = Property::factory()->for($customer)->create(['line1' => '12 Main Street', 'city' => 'Surrey', 'country' => 'CA', 'is_primary' => true]);
            $rental = Property::factory()->for($customer)->create(['line1' => '450 Oak Avenue', 'city' => 'Burnaby', 'country' => 'CA', 'is_primary' => false]);
            $dryer = Appliance::factory()->for($home)->create(['type' => 'dryer', 'manufacturer' => 'Blomberg']);
            $washer = Appliance::factory()->for($rental)->create(['type' => 'washer', 'manufacturer' => 'LG']);
            $documents = app(SaveBillingDocument::class);
            $invoiceOf = fn (ServiceJob $job, string $what, int $price) => $documents->createInvoice($job, [
                'issued_on' => now()->toDateString(), 'tax_rate_ids' => [],
                'items' => [['description' => $what, 'kind' => 'service', 'quantity' => '1', 'unit_price' => $price, 'taxable' => false]],
            ], $owner);

            foreach ([[$home, $dryer, 'No heat', 'Replaced the thermal fuse and cleaned the vent.', 40], [$rental, $washer, 'Does not drain', 'Replaced the drain pump.', 200]] as [$place, $appliance, $problem, $done, $ago]) {
                $past = ServiceJob::factory()->for($place)->withAppliances([$appliance])->withVisit($owner, [
                    'scheduled_start' => now()->subDays($ago)->setTime(10, 0), 'scheduled_end' => now()->subDays($ago)->setTime(12, 0), 'status' => 'completed',
                ])->create(['brand_id' => $brand, 'description' => $problem, 'tech_notes' => $done, 'status' => 'completed']);
                $invoiceOf($past, $problem, 23000);
            }

            // The job of the day after tomorrow: 500 to pay.
            $day = now()->addDays(2)->startOfDay();
            $job = ServiceJob::factory()->for($home)->withAppliances([$dryer])->withVisit($tech, [
                'scheduled_start' => $day->copy()->setTime(17, 0), 'scheduled_end' => $day->copy()->setTime(19, 0),
            ])->create(['brand_id' => $brand, 'description' => 'Dryer stops after five minutes']);
            $invoice = $invoiceOf($job, 'Dryer repair', 50000);

            PaymentProviderConnection::query()->firstOrCreate(['provider' => 'square'], [
                'account_id' => 'MBROWSER', 'account_name' => 'Browser Appliance', 'location_id' => 'LBROWSER', 'location_name' => 'Main', 'currency' => $company->currency,
                'access_token' => 'browser-only', 'refresh_token' => 'browser-only', 'token_expires_at' => now()->addDays(30),
            ]);

            // One more, a card and cash taken already: the list of payments.
            $parts = ServiceJob::factory()->for($rental)->withAppliances([$washer])->withVisit($tech, [
                'scheduled_start' => $day->copy()->addDay()->setTime(10, 0), 'scheduled_end' => $day->copy()->addDay()->setTime(12, 0),
            ])->create(['brand_id' => $brand, 'description' => 'Leaks from the door']);
            $partly = $invoiceOf($parts, 'Washer repair', 50000);
            $record = app(RecordPayment::class);
            $record->fromProvider($partly, 'square', 'BROWSERPAY1', 20000, now()->subMinutes(10), 'Visa •••• 4242', $company->currency, 0, PaymentMethod::CardReader, $tech)
                ->forceFill(['card_brand' => 'Visa', 'card_last4' => '4242', 'card_device' => 'phone'])->save();
            $record->manual($partly, 15000, PaymentMethod::Cash, null, null, now()->subMinutes(5), $tech);

            file_put_contents(storage_path('framework/testing/browser-december-29.json'), json_encode([
                'job' => $job->id, 'number' => $job->number, 'invoice' => $invoice->id, 'parts_job' => $parts->id, 'parts_invoice' => $partly->id,
                'member' => $tech->membershipFor($company)->id, 'date' => $day->toDateString(),
            ], JSON_THROW_ON_ERROR));
        });
    }
}
