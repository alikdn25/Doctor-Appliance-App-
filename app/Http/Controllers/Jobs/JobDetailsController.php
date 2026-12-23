<?php

namespace App\Http\Controllers\Jobs;

use App\Actions\Customers\SaveProperty;
use App\Actions\Jobs\AssignJob;
use App\Actions\Jobs\SaveVisit;
use App\Enums\ApplianceType;
use App\Enums\JobStatus;
use App\Enums\VisitStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Jobs\VisitRequest;
use App\Messaging\BookingConfirmation;
use App\Models\Customer;
use App\Models\CustomerEmail;
use App\Models\CustomerPhone;
use App\Models\JobVisit;
use App\Models\ServiceJob;
use App\Support\Jobs\CrewNotifier;
use App\Support\Jobs\JobAppliances;
use App\Support\Jobs\JobPayer;
use App\Support\Parts\JobParts;
use App\Support\PhoneNumber;
use App\Support\Ui\SavedToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The pencil on the job page's customer card (owner's update, October 24): customer name, address, date, arrival
 * window and technician in one sheet, with "Notify client". The updated confirmation goes only when that box is
 * ticked; otherwise nothing is sent.
 */
class JobDetailsController extends Controller
{
    public function __invoke(Request $request, ServiceJob $job, SaveVisit $saveVisit, AssignJob $assign, SaveProperty $saveProperty, BookingConfirmation $confirmation): RedirectResponse
    {
        Gate::authorize('update', $job);
        $customer = $job->customer()->firstOrFail();

        $data = $request->validate([
            'first_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'company_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            // Absent = unchanged; property_id = another address of the customer; "new" = the address fields.
            'address' => ['nullable', 'in:new'],
            'property_id' => ['nullable', 'integer'],
            // Nothing is required: a day without a time makes a "No time" job, a time without a day is today.
            'date' => ['nullable', 'date_format:Y-m-d'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i'],
            'technician_id' => ['sometimes', 'nullable', 'integer'],
            // Several people go together (December 23 task).
            'technician_ids' => ['sometimes', 'array', 'max:10'],
            'technician_ids.*' => ['integer', 'distinct'],
            ...JobPayer::rules(),
            // Quick edit (owner's task of November 18) also changes these.
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'notify' => ['boolean'],
            // Tenant / On-site contact of the job's address (December 7 task): absent = unchanged.
            'occupant' => ['sometimes', 'nullable', 'array'],
            'occupant.enabled' => ['boolean'],
            'occupant.name' => ['nullable', 'string', 'max:255'],
            'occupant.phone' => ['nullable', 'string', 'max:32'],
            'occupant.email' => ['nullable', 'email', 'max:255'],
            'occupant.access_notes' => ['nullable', 'string', 'max:2000'],
            // Edit by voice "need a part" (December 8 task): Need to order parts, the part named to Parts → To order.
            'need_parts' => ['sometimes', 'boolean'],
            'new_parts' => ['sometimes', 'array', 'max:10'],
            'new_parts.*.name' => ['required', 'string', 'max:255'],
            'new_parts.*.part_number' => ['nullable', 'string', 'max:100'],
            // Edit by voice changed the appliances (December 18 task): the whole new list, each with its own problem.
            'appliances' => ['sometimes', 'array', 'max:20'],
            'appliances.*.type' => ['required', Rule::enum(ApplianceType::class)],
            'appliances.*.name' => ['nullable', 'string', 'max:100'],
            'appliances.*.manufacturer' => ['nullable', 'string', 'max:100'],
            'appliances.*.model_number' => ['nullable', 'string', 'max:100'],
            'appliances.*.serial_number' => ['nullable', 'string', 'max:100'],
            'appliances.*.problem' => ['nullable', 'string', 'max:2000'],
        ], [], [...VisitRequest::visitAttributes(), ...JobPayer::attributes(), 'occupant.phone' => __('properties.fields.occupant_phone'), 'occupant.email' => __('properties.fields.occupant_email')]);
        if (filled($data['occupant']['phone'] ?? null) && ($data['occupant']['enabled'] ?? false)
            && ! PhoneNumber::isPossible($data['occupant']['phone'], currentCompany()->country)) {
            throw ValidationException::withMessages(['occupant.phone' => __('customers.invalid_phone')]);
        }

        $renaming = $request->hasAny(['first_name', 'last_name', 'company_name', 'phone', 'email']);
        if ($request->filled('phone') && ! PhoneNumber::isPossible($data['phone'], currentCompany()->country)) {
            throw ValidationException::withMessages(['phone' => __('automation.quick_edit.bad_phone')]);
        }
        if ($renaming) {
            Gate::authorize('update', $customer);
        }
        $reassigning = $request->hasAny(['technician_id', 'technician_ids']);
        if ($reassigning) {
            Gate::authorize('dispatch', ServiceJob::class);
        }

        CrewNotifier::track($job, $request->user(), fn () => DB::transaction(function () use ($request, $data, $job, $customer, $renaming, $reassigning, $saveVisit, $assign, $saveProperty) {
            if ($renaming) {
                foreach (['first_name', 'last_name', 'company_name'] as $field) {
                    if ($request->has($field)) {
                        $customer->{$field} = filled($data[$field] ?? null) ? trim($data[$field]) : null;
                    }
                }
                $customer->save();
                self::contacts($customer, $request, $data);
            }

            foreach (['description', 'notes'] as $field) {
                if ($request->has($field)) {
                    $job->{$field} = filled($data[$field] ?? null) ? trim($data[$field]) : null;
                }
            }
            if ($job->isDirty()) {
                $job->save();
            }

            if (filled($data['property_id'] ?? null) && (int) $data['property_id'] !== $job->property_id) {
                JobAddressController::change($job, ['property_id' => $data['property_id']], $saveProperty);
            } elseif (($data['address'] ?? null) === 'new') {
                JobAddressController::change($job, $request->except(['property_id']), $saveProperty);
            }

            if (is_array($data['appliances'] ?? null)) {
                $rows = JobAppliances::clean(array_map(fn (array $row) => [...$row, 'appliance_id' => null], $data['appliances']));
                JobAppliances::sync($job->refresh(), $rows);
                if ($rows !== []) {
                    $job->forceFill(['description' => JobAppliances::description($rows)])->save();
                }
            }

            // The tenant is kept with the address (after an address change: the new one).
            if (is_array($data['occupant'] ?? null)) {
                $tenant = $data['occupant'];
                $clean = fn ($value) => filled($value) ? trim((string) $value) : null;
                $job->refresh()->property?->fill(($tenant['enabled'] ?? false) ? [
                    'site_contact_name' => $clean($tenant['name'] ?? null),
                    'site_contact_phone' => $clean($tenant['phone'] ?? null),
                    'site_contact_email' => $clean($tenant['email'] ?? null),
                    'access_notes' => $clean($tenant['access_notes'] ?? null),
                ] : ['site_contact_name' => null, 'site_contact_phone' => null, 'site_contact_email' => null])->save();
            }

            // Who booked and who pays (December 23 task), after the address and the tenant.
            JobPayer::save($job->refresh(), $data['customer_role'] ?? null, $data['bill_to'] ?? null);

            // A day without a time on a job with no visit: it shows under No time that day.
            if (filled($data['date'] ?? null) && blank($data['start_time'] ?? null) && self::currentVisit($job) === null) {
                $job->forceFill(['planned_date' => $data['date']])->save();
            }

            if (filled($data['start_time'] ?? null)) {
                $visit = self::currentVisit($job);
                $time = VisitRequest::toVisit([
                    'date' => $data['date'] ?? null,
                    'start_time' => $data['start_time'],
                    'end_time' => $data['end_time'] ?? null,
                    'estimated_duration_minutes' => $visit?->estimated_duration_minutes,
                    'strict_arrival' => $visit?->strict_arrival ?? false,
                ])['attributes'];
                $moved = $visit === null
                    || ! $visit->scheduled_start->equalTo($time['scheduled_start'])
                    || ! $visit->scheduled_end->equalTo($time['scheduled_end']);

                if ($moved) {
                    $ids = $visit?->assignees()->pluck('users.id')->map(fn ($id) => (int) $id)->all()
                        ?? $job->assignees()->pluck('users.id')->map(fn ($id) => (int) $id)->all();
                    $saveVisit->handle($job, $visit, $time, $ids, $request->user());
                }
            }

            if ($request->boolean('need_parts')) {
                $parts = collect($data['new_parts'] ?? [])->map(fn (array $p) => ['name' => $p['name'], 'part_number' => $p['part_number'] ?? null])->all();
                JobParts::booked($job->refresh(), $parts, true, $request->user());
            }

            if ($reassigning) {
                $to = $request->has('technician_ids')
                    ? array_map('intval', $data['technician_ids'])
                    : (isset($data['technician_id']) ? [(int) $data['technician_id']] : []);
                $now = AssignJob::people($job->refresh());
                if (array_diff($now, $to) !== [] || array_diff($to, $now) !== []) {
                    $assign->assign($job, $to, $request->user());
                }
            }
        }));

        $job->refresh();
        if ($request->boolean('notify') && $job->status !== JobStatus::Draft) {
            $sent = $confirmation->send($job, $request->user());
            $visit = self::currentVisit($job);
            // From the technician's phone the "Booked …" sheet opens the messages app with the text ready.
            if ($sent['channel'] === BookingConfirmation::PHONE && $visit !== null) {
                JobController::flashBooked($job, $visit, $sent);
            } else {
                BookingConfirmationController::flashResult($sent);
            }
        } else {
            SavedToast::flash(route('jobs.show', $job), __('jobs.details.saved'));
        }

        return back();
    }

    /**
     * The customer's main phone and email, when the sheet sent them changed.
     *
     * @param  array<string, mixed>  $data
     */
    private static function contacts(Customer $customer, Request $request, array $data): void
    {
        if ($request->filled('phone')) {
            $number = PhoneNumber::normalize($data['phone'], currentCompany()->country);
            $phone = $customer->primaryPhone()->first();
            if ($phone === null || $phone->number_normalized !== $number) {
                $phone ??= new CustomerPhone(['label' => 'mobile', 'is_primary' => true]);
                $phone->number = $number;
                $phone->customer_id = $customer->id;
                $phone->save();
            }
        }

        if ($request->filled('email')) {
            $email = mb_strtolower(trim($data['email']));
            $row = $customer->primaryEmail()->first();
            if ($row === null || mb_strtolower($row->email) !== $email) {
                $row ??= new CustomerEmail(['label' => 'personal', 'is_primary' => true]);
                $row->email = $email;
                $row->customer_id = $customer->id;
                $row->save();
            }
        }
    }

    /** The time the job is booked for now: the latest visit not finished or cancelled. */
    private static function currentVisit(ServiceJob $job): ?JobVisit
    {
        return $job->visits()->whereIn('status', VisitStatus::openValues())
            ->orderByDesc('scheduled_start')->orderByDesc('id')->first();
    }
}
