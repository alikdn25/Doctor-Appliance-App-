<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Customers\SaveProperty;
use App\Actions\Jobs\ChangeJobStatus;
use App\Actions\Jobs\SaveJob;
use App\Enums\JobOutcome;
use App\Enums\JobStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Customer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Sales (December 3 task, section 3): "New invoice" / "New estimate" for one of their customers. Every document
 * belongs to a job, so a job is made for it (by the salesperson, never on the schedule): an invoice's job is done
 * at once; an estimate's job waits for the office to book the work. Then the usual invoice or estimate form opens.
 */
class SalesDocumentController extends Controller
{
    public function __invoke(Request $request, Customer $customer, SaveJob $saveJob, SaveProperty $saveProperty, ChangeJobStatus $changeStatus): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->hasRole(UserRole::Sales), 403);
        Gate::authorize('view', $customer);
        $data = $request->validate(['kind' => ['required', Rule::in(['invoice', 'estimate'])]]);

        $property = $customer->primaryProperty()->first()
            ?? $customer->properties()->orderBy('id')->first()
            ?? $saveProperty->empty($customer);
        $limited = $user->limitedBrandIds();
        $brand = Brand::query()->where('is_active', true)
            ->when($limited !== [], fn ($q) => $q->whereIn('id', $limited))
            ->orderBy('id')->first()
            ?? throw ValidationException::withMessages(['brand' => __('assistant.invoice.no_brand')]);

        $job = $saveJob->create($customer, [
            'brand_id' => $brand->id,
            'property_id' => $property->id,
            'job_type' => currentCompany()->vertical->jobTypes()[0]->value,
            'description' => null,
        ], [], [], null, null, $user);
        $job->forceFill(['created_by' => $user->id])->save();

        if ($data['kind'] === 'invoice') {
            $job->outcome = JobOutcome::Repaired;
            $changeStatus->handle($job, JobStatus::Completed, $user, null);

            return to_route('invoices.create', ['job' => $job->id]);
        }

        return to_route('estimates.create', ['job' => $job->id]);
    }
}
