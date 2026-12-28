<?php

namespace App\Http\Controllers\Jobs;

use App\Actions\Jobs\SaveJob;
use App\Enums\ApplianceType;
use App\Http\Controllers\Controller;
use App\Models\Appliance;
use App\Models\ServiceJob;
use App\Support\Jobs\JobAppliances;
use App\Support\Jobs\JobCorrections;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Field work on a job by anyone assigned to it (and the office): work notes and appliance details.
 */
class JobWorkController extends Controller
{
    public function notes(Request $request, ServiceJob $job): RedirectResponse|JsonResponse
    {
        Gate::authorize('work', $job);

        $job->update($request->validate([
            'tech_notes' => ['nullable', 'string', 'max:5000'],
        ]));

        // Autosave on the job page (UX-REDESIGN §6.2): no page reload and no toast, the field shows "Saved".
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['saved' => true]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('jobs.notes_saved')]);

        return back();
    }

    /**
     * Instructions for the technician (the job's team notes), written by the office (or corrected by the technician) right under the main block of
     * the job page and saved by themselves.
     */
    public function instructions(Request $request, ServiceJob $job): RedirectResponse|JsonResponse
    {
        Gate::authorize('correct', $job);

        $notes = $request->validate(['notes' => ['nullable', 'string', 'max:5000']])['notes'] ?? null;
        JobCorrections::track($job, $request->user(), fn () => $job->update(['notes' => filled($notes) ? $notes : null]));

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['saved' => true]);
        }

        return back();
    }

    /**
     * Adds a new appliance at the job's property, or links one that is already there.
     */
    public function storeAppliance(Request $request, ServiceJob $job, SaveJob $save): RedirectResponse
    {
        Gate::authorize('work', $job);

        if ($request->filled('appliance_id')) {
            $appliance = Appliance::query()
                ->where('property_id', $job->property_id)
                ->findOrFail($request->integer('appliance_id'));

            $job->appliances()->syncWithoutDetaching([$appliance->id]);
        } else {
            $data = $request->validate([
                'type' => ['required', Rule::enum(ApplianceType::class)],
                ...self::detailRules(),
            ]);
            $appliance = $save->addAppliance($job, collect($data)->except(['name', 'problem'])->all());
            $appliance->forceFill(['name' => $data['type'] === ApplianceType::Other->value ? ($data['name'] ?? null) : null])->save();
        }

        // Its own problem (December 18 task), after the appliances already on the job.
        $problem = $request->validate(['problem' => ['nullable', 'string', 'max:2000']])['problem'] ?? null;
        $job->appliances()->updateExistingPivot($appliance->id, [
            'problem' => filled($problem) ? trim($problem) : null,
            'position' => (int) DB::table('job_appliance')->where('service_job_id', $job->id)->max('position') + 1,
        ]);
        JobAppliances::refreshDescription($job->refresh());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('appliances.created')]);

        return back();
    }

    /**
     * Manufacturer, model and serial number of an appliance on the job (e.g. read off the rating plate).
     */
    public function updateAppliance(Request $request, ServiceJob $job, Appliance $appliance): RedirectResponse
    {
        Gate::authorize('work', $job);

        abort_unless($job->appliances()->whereKey($appliance->id)->exists(), 404);

        // The type can be corrected too: a job booked as a washer may turn out to be a fridge.
        $data = $request->validate([
            'type' => ['sometimes', Rule::enum(ApplianceType::class)],
            ...self::detailRules(),
        ]);
        $problem = $job->appliances()->whereKey($appliance->id)->first()?->pivot->problem;
        // Reading the plate fills what is empty; changing what is written there is a correction.
        $rewrites = collect($data)->except('name')->contains(function ($value, string $field) use ($appliance, $problem) {
            $now = $field === 'problem' ? $problem : $appliance->getRawOriginal($field);

            return filled($now) && (string) $now !== (string) $value;
        });
        if ($rewrites) {
            Gate::authorize('correct', $job);
        }

        JobCorrections::track($job, $request->user(), fn () => $this->saveAppliance($job, $appliance, $data));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('appliances.updated')]);

        return back();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function saveAppliance(ServiceJob $job, Appliance $appliance, array $data): void
    {
        $appliance->fill(collect($data)->except(['name', 'problem'])->all());
        if (array_key_exists('name', $data) || array_key_exists('type', $data)) {
            $appliance->name = $appliance->type === ApplianceType::Other ? ($data['name'] ?? $appliance->name) : null;
        }
        $appliance->save();

        // The problem card's row of this appliance (December 18 task): its own problem, and the job's description.
        if (array_key_exists('problem', $data)) {
            $job->appliances()->updateExistingPivot($appliance->id, ['problem' => filled($data['problem']) ? trim($data['problem']) : null]);
            JobAppliances::refreshDescription($job->refresh());
        }
    }

    /**
     * @return array<string, list<string>>
     */
    private static function detailRules(): array
    {
        return [
            'manufacturer' => ['nullable', 'string', 'max:100'],
            'model_number' => ['nullable', 'string', 'max:100'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'name' => ['nullable', 'string', 'max:100'],
            'problem' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
