<?php

namespace App\Http\Controllers\Jobs;

use App\Actions\Customers\SaveProperty;
use App\Http\Controllers\Controller;
use App\Http\Requests\Customers\PropertyRequest;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Support\Jobs\JobCorrections;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * The job's address from the job page: "Add address" when it has none (saved on the job and on the customer), or
 * another address of the same customer.
 */
class JobAddressController extends Controller
{
    private const FIELDS = ['line1', 'unit', 'city', 'region', 'postal_code', 'country', 'google_place_id', 'latitude', 'longitude'];

    public function __invoke(Request $request, ServiceJob $job, SaveProperty $save): RedirectResponse
    {
        Gate::authorize('work', $job);

        if ($request->filled('property_id')) {
            Gate::authorize('update', $job);
        } elseif ($job->property?->hasAddress()) {
            // An address already there is a correction; filling an empty one is work on the job.
            Gate::authorize('correct', $job);
        }

        $message = JobCorrections::track($job, $request->user(), fn () => self::change($job, $request->all(), $save));
        Inertia::flash('toast', ['type' => 'success', 'message' => __($message)]);

        return back();
    }

    /**
     * Puts the job at another address of its customer (property_id) or at a new one (address fields). Returns the
     * toast's translation key.
     *
     * @param  array<string, mixed>  $input
     */
    public static function change(ServiceJob $job, array $input, SaveProperty $save): string
    {
        $customer = $job->customer()->firstOrFail();

        if (filled($input['property_id'] ?? null)) {
            // Tenant-scoped, and only an address of this customer.
            $property = Property::query()->where('customer_id', $customer->id)->find((int) $input['property_id']);
            if ($property === null || blank($property->line1)) {
                throw ValidationException::withMessages(['property_id' => __('jobs.errors.invalid_property')]);
            }
            $job->forceFill(['property_id' => $property->id])->save();

            return 'jobs.address.changed';
        }

        $address = self::fields($input);

        // Saved with no street (nothing is required): the job keeps the address it has.
        if (blank($address['line1'] ?? null)) {
            return 'jobs.address.saved';
        }

        DB::transaction(function () use ($job, $customer, $address, $save) {
            $current = $job->property;
            // The job's empty address is filled (it is the customer's too); otherwise the customer gets a new one.
            $property = $current !== null && blank($current->line1) ? $current : null;
            $property = $save->handle($customer, $property, $address);
            $job->forceFill(['property_id' => $property->id])->save();
        });

        return 'jobs.address.saved';
    }

    /**
     * A mistake in the address the job is at, corrected in place (December 28 task).
     *
     * @param  array<string, mixed>  $input
     */
    public static function correct(ServiceJob $job, array $input, SaveProperty $save): void
    {
        $address = self::fields($input);

        if (filled($address['line1'])) {
            $save->handle($job->customer()->firstOrFail(), $job->property, $address);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function fields(array $input): array
    {
        $input['country'] = strtoupper((string) ($input['country'] ?? currentCompany()->country));
        $rules = collect(PropertyRequest::addressRules())->only(self::FIELDS)->all();
        $data = Validator::make($input, $rules, [], PropertyRequest::addressAttributes())->validate();

        return collect(self::FIELDS)->mapWithKeys(fn (string $f) => [$f => filled($data[$f] ?? null) ? $data[$f] : null])->all();
    }
}
