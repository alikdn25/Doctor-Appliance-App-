<?php

namespace App\Actions\Billing;

use App\Actions\Customers\SaveCustomer;
use App\Actions\Customers\SaveProperty;
use App\Actions\Jobs\ChangeJobStatus;
use App\Actions\Jobs\SaveJob;
use App\Actions\Jobs\SaveVisit;
use App\Enums\JobOutcome;
use App\Enums\JobStatus;
use App\Enums\VisitStatus;
use App\Models\Brand;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\Customers\CustomerFinder;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "+" → Invoice → "New invoice — new customer" (December 18 task): on save, the customer typed on the invoice (name,
 * phone, email, address; all optional) and a job for the work, already completed, with a finished visit of the person
 * invoicing. Must run in a tenant context.
 */
class NewCustomerInvoiceJob
{
    public function __construct(
        private readonly SaveCustomer $saveCustomer,
        private readonly SaveProperty $saveProperty,
        private readonly SaveJob $saveJob,
        private readonly SaveVisit $saveVisit,
        private readonly ChangeJobStatus $changeStatus,
    ) {}

    /**
     * @param  array{name?: string|null, phone?: string|null, email?: string|null, property?: array<string, mixed>|null}  $data
     */
    public function handle(array $data, User $user): ServiceJob
    {
        return DB::transaction(function () use ($data, $user) {
            $company = currentCompany();
            $name = preg_split('/\s+/u', trim((string) ($data['name'] ?? '')), 2) ?: [];
            // A number that cannot be read is kept as typed.
            $phone = PhoneNumber::normalize((string) ($data['phone'] ?? ''), $company->country);
            $email = mb_strtolower(trim((string) ($data['email'] ?? '')));

            $customer = CustomerFinder::same($phone, ['first_name' => $name[0] ?? '', 'last_name' => $name[1] ?? '']) ?? $this->saveCustomer->handle(
                null,
                ['type' => 'residential', 'first_name' => filled($name[0] ?? null) ? $name[0] : null, 'last_name' => filled($name[1] ?? null) ? $name[1] : null],
                $phone !== '' ? [['number' => $phone, 'label' => 'mobile']] : [],
                $email !== '' ? [['email' => $email, 'label' => 'personal']] : [],
            );

            $address = is_array($data['property'] ?? null) ? $data['property'] : [];
            $property = filled($address['line1'] ?? null)
                ? $this->saveProperty->handle($customer, null, [...$address, 'country' => strtoupper((string) (($address['country'] ?? null) ?: $company->country))])
                : $this->saveProperty->empty($customer);

            $limited = $user->limitedBrandIds();
            $brand = Brand::query()->where('is_active', true)
                ->when($limited !== [], fn ($q) => $q->whereIn('id', $limited))
                ->orderBy('id')->first()
                ?? throw ValidationException::withMessages(['customer' => __('assistant.invoice.no_brand')]);

            $job = $this->saveJob->create($customer, [
                'brand_id' => $brand->id,
                'property_id' => $property->id,
                'job_type' => $company->vertical->jobTypes()[0]->value,
            ], [], [], null, null, $user);

            // The work is done: a finished visit of the person invoicing, so the job is theirs to see.
            $now = CarbonImmutable::now($company->timezone);
            $visit = $this->saveVisit->handle($job, null, ['scheduled_start' => $now->utc(), 'scheduled_end' => $now->addMinutes(30)->utc()], [$user->id], $user);
            $visit->forceFill(['status' => VisitStatus::Completed, 'started_at' => $now->utc(), 'finished_at' => now()])->save();

            $job->refresh();
            $job->outcome = JobOutcome::Repaired;
            $this->changeStatus->handle($job, JobStatus::Completed, $user, $visit);

            return $job->refresh();
        });
    }
}
