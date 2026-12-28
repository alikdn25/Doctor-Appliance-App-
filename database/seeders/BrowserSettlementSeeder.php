<?php

namespace Database\Seeders;

use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\SaveBillingDocument;
use App\Enums\JobStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Database\Seeder;
use LogicException;

/** A technician with one job paid by transfer and two to be paid in cash. Runs after BrowserSmokeSeeder, never on a live installation. */
class BrowserSettlementSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing')) {
            throw new LogicException('Browser fixtures require APP_ENV=testing.');
        }

        $company = Company::query()->where('slug', 'browser-appliance')->sole();
        $owner = User::query()->where('email', 'browser-owner@example.com')->sole();
        $tech = User::factory()->memberOf($company, UserRole::Technician)->create(['name' => 'Anton Reed', 'email' => 'cash-tech@example.com']);

        app(CurrentCompany::class)->runAs($company, function () use ($company, $owner, $tech) {
            $tech->membershipFor($company)->forceFill(['payout_share_percent' => 40])->save();

            $paid = $this->job($company, $tech, ['Grace', 'Miller']);
            app(RecordPayment::class)->manual($this->invoice($paid, $owner, 61000), 61000, PaymentMethod::BankTransfer, null, null, now()->subDay(), $owner);
            $paid->refresh()->forceFill(['status' => JobStatus::Paid, 'completed_at' => now()->subDay(), 'closed_at' => now()->subDay()])->save();

            $cash = $this->job($company, $tech, ['Henry', 'Lopez']);
            $this->invoice($cash, $owner, 31500);
            // Its visit is still ahead at any hour of the day: a payment does not close the job.
            $second = $this->job($company, $tech, ['Nora', 'Kim'], 1);
            $invoice = $this->invoice($second, $owner, 20000);

            file_put_contents(storage_path('framework/testing/browser-settlement.json'), json_encode([
                'cash_job' => $cash->id, 'second_job' => $second->id, 'second_invoice' => $invoice->id,
            ], JSON_THROW_ON_ERROR));
        });
    }

    /**
     * @param  array{0: string, 1: string}  $name
     */
    private function job(Company $company, User $tech, array $name, int $daysAhead = 0): ServiceJob
    {
        $customer = Customer::factory()->for($company)->create(['first_name' => $name[0], 'last_name' => $name[1]]);
        $day = now()->startOfDay()->addDays($daysAhead);

        return ServiceJob::factory()->for(Property::factory()->for($customer))->withVisit($tech, [
            'scheduled_start' => $day->copy()->setTime(17, 0), 'scheduled_end' => $day->copy()->setTime(19, 0),
        ])->create(['brand_id' => Brand::query()->value('id')]);
    }

    private function invoice(ServiceJob $job, User $owner, int $price): Invoice
    {
        $invoice = app(SaveBillingDocument::class)->createInvoice($job, ['issued_on' => now()->toDateString(), 'tax_rate_ids' => [],
            'items' => [['description' => 'Repair', 'quantity' => '1', 'unit_price' => $price, 'taxable' => false]]], $owner);
        $invoice->forceFill(['sent_at' => now()])->save();

        return $invoice;
    }
}
