<?php

namespace Database\Seeders;

use App\Actions\Billing\SaveBillingDocument;
use App\Enums\InvoiceStatus;
use App\Enums\JobStatus;
use App\Enums\UserRole;
use App\Models\Brand;
use App\Models\BusinessExpense;
use App\Models\BusinessExpenseCategory;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Database\Seeder;
use LogicException;

/** A technician with a few weeks of jobs for the cabinet scenarios. Runs after BrowserSmokeSeeder, never on a live installation. */
class BrowserCabinetSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing')) {
            throw new LogicException('Browser fixtures require APP_ENV=testing.');
        }

        $company = Company::query()->where('slug', 'browser-appliance')->sole();
        $owner = User::query()->where('email', 'browser-owner@example.com')->sole();
        $tech = User::factory()->memberOf($company, UserRole::Technician)->create(['name' => 'Alex Morgan', 'email' => 'cabinet-tech@example.com']);

        app(CurrentCompany::class)->runAs($company, function () use ($company, $owner, $tech) {
            $category = BusinessExpenseCategory::query()->firstOrCreate(['normalized_name' => 'tools'], ['name' => 'Tools']);
            $names = [['Olivia', 'Chen'], ['Noah', 'Martin'], ['Emma', 'Tremblay'], ['Liam', 'Singh'], ['Ava', 'Wilson'], ['Ethan', 'Roy'],
                ['Mia', 'Campbell'], ['Lucas', 'Park'], ['Sophia', 'Bouchard-Vandenberghe'], ['Jack', 'Lee'], ['Isla', 'Brown'], ['Leo', 'Davis']];

            // Paid jobs over the last weeks.
            foreach ($names as $i => $name) {
                $job = $this->job($company, $tech, $name, 3 * $i + 1);
                $this->invoice($job, $owner, 18000 + 2500 * $i, 3 * $i + 1, paid: true);
                if ($i === 1) {
                    $expense = new BusinessExpense(['service_job_id' => $job->id, 'category_id' => $category->id, 'spent_on' => now()->toDateString(),
                        'description' => 'Drain pump', 'amount' => 6400, 'tax_amount' => 320, 'paid_by_user_id' => $tech->id]);
                    $expense->forceFill(['currency' => $company->currency, 'created_by' => $tech->id])->save();
                }
                $this->close($job, JobStatus::Paid, 3 * $i + 1);
            }

            $waiting = $this->job($company, $tech, ['Hannah', 'Scott'], 1);
            $this->invoice($waiting, $owner, 42000, 1, paid: false);
            $this->close($waiting, JobStatus::AwaitingPayment, 1);

            $unsent = $this->job($company, $tech, ['Owen', 'Fraser'], 1);
            $this->invoice($unsent, $owner, 26000, 1, paid: false, sent: false);
            $this->close($unsent, JobStatus::Invoiced, 1);

            $this->close($this->job($company, $tech, ['Ruby', 'Nguyen'], 2), JobStatus::Completed, 2);
            $this->job($company, $tech, ['Peter', 'Kowalski'], 2);
        });
    }

    /**
     * @param  array{0: string, 1: string}  $name
     */
    private function job(Company $company, User $tech, array $name, int $daysAgo): ServiceJob
    {
        $customer = Customer::factory()->for($company)->create(['first_name' => $name[0], 'last_name' => $name[1]]);
        $day = now()->subDays($daysAgo)->startOfDay();

        return ServiceJob::factory()->for(Property::factory()->for($customer))->withVisit($tech, [
            'scheduled_start' => $day->copy()->setTime(9, 0), 'scheduled_end' => $day->copy()->setTime(11, 0),
        ])->create(['brand_id' => Brand::query()->value('id')]);
    }

    private function invoice(ServiceJob $job, User $owner, int $price, int $daysAgo, bool $paid, bool $sent = true): void
    {
        $at = now()->subDays($daysAgo);
        $invoice = app(SaveBillingDocument::class)->createInvoice($job, ['issued_on' => $at->toDateString(), 'tax_rate_ids' => [],
            'items' => [['description' => 'Repair', 'quantity' => '1', 'unit_price' => $price, 'taxable' => false]]], $owner);
        $invoice->forceFill([
            'sent_at' => $sent ? $at : null,
            ...($paid ? ['amount_paid' => $invoice->total, 'balance' => 0, 'status' => InvoiceStatus::Paid, 'paid_at' => $at] : []),
        ])->save();
    }

    private function close(ServiceJob $job, JobStatus $status, int $daysAgo): void
    {
        $at = now()->subDays($daysAgo)->startOfDay()->setTime(11, 0);
        $job->refresh()->forceFill(['status' => $status, 'completed_at' => $at, 'closed_at' => $at])->save();
    }
}
