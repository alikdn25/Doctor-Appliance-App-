<?php

namespace App\Http\Controllers\Jobs;

use App\Actions\Jobs\CloseJob;
use App\Actions\Jobs\RefundOriginalJob;
use App\Actions\Jobs\VisitWorkflow;
use App\Enums\JobOutcome;
use App\Enums\JobStatus;
use App\Enums\MessageKind;
use App\Enums\PhotoKind;
use App\Enums\SmsMode;
use App\Enums\VisitStatus;
use App\Enums\VisitType;
use App\Http\Controllers\Controller;
use App\Messaging\MessageContext;
use App\Messaging\MessageTemplates;
use App\Messaging\Messenger;
use App\Models\Appliance;
use App\Models\JobPhoto;
use App\Models\JobVisit;
use App\Support\Jobs\JobPresenter;
use App\Support\Maps\DistanceMatrix;
use App\Support\PhoneNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Status buttons in the field: On my way, Start, Finish.
 */
class VisitActionController extends Controller
{
    /**
     * Automatic: the customer gets an SMS at once, with the drive time ("ETA about 18 min") when the phone's position
     * and the job's address are known, else with the arrival window. Off: the same text by email.
     * From technician's phone: the page opens the phone's messages app itself (and records it).
     */
    public function onMyWay(Request $request, JobVisit $visit, VisitWorkflow $workflow, Messenger $messenger, DistanceMatrix $maps): RedirectResponse
    {
        Gate::authorize('work', $visit);

        $input = $request->validate([
            'phone_sms' => ['nullable', 'array'],
            'phone_sms.to' => ['required_with:phone_sms', 'string', 'max:32'],
            'phone_sms.body' => ['required_with:phone_sms', 'string', 'max:1600'],
            // The phone's position, for the drive time in the text.
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);
        $phoneText = $input['phone_sms'] ?? null;

        $workflow->onMyWay($visit, $request->user());

        if (currentCompany()->sms_mode === SmsMode::TechnicianPhone) {
            // The text opened in the technician's messages app is recorded in the same request as the status
            // change: two requests at once made the browser drop the status change.
            if ($phoneText !== null) {
                $job = $visit->job()->with(['customer', 'property'])->firstOrFail();
                $opened = $messenger->openedOnPhone(MessageKind::OnMyWay, $job->customer, $job, $phoneText['to'], $phoneText['body'], $request->user());
                if (PhoneNumber::normalize($phoneText['to']) === Messenger::tenantPhone($job)) {
                    $opened->forceFill(['to_tenant' => true])->save();
                }
            }
        } else {
            $job = $visit->job()->with(['customer', 'brand', 'property'])->firstOrFail();
            // To the tenant of the address when there is one (December 7 task), else to the customer.
            $context = MessageContext::forSite($job, $visit, $request->user());
            // The drive time from where the technician is now to the job (Google, the app's maps key); without an
            // address or a position the text goes without it.
            $address = $job->property?->hasAddress() ? $job->property->fullAddress() : '';
            $minutes = isset($input['lat'], $input['lng']) && $address !== ''
                ? $maps->minutes(round((float) $input['lat'], 6).','.round((float) $input['lng'], 6), $address)
                : null;
            $body = $minutes !== null
                ? MessageTemplates::render(currentCompany(), MessageKind::OnMyWayEta, [...$context, 'eta_minutes' => (string) $minutes])
                : MessageTemplates::render(currentCompany(), MessageKind::OnMyWay, $context);
            $messenger->sendToSite($minutes !== null ? MessageKind::OnMyWayEta : MessageKind::OnMyWay, $job, $body, $request->user(),
                __('messages.email_subject.on_my_way', ['brand' => $job->brand?->name ?? currentCompany()->name]));
        }

        return back();
    }

    public function start(Request $request, JobVisit $visit, VisitWorkflow $workflow): RedirectResponse
    {
        Gate::authorize('work', $visit);

        $workflow->start($visit, $request->user());

        return back();
    }

    /**
     * The Finish visit screen (approved mockup): customer, appliance, work completed / notes, photos and the result.
     */
    public function showFinish(Request $request, JobVisit $visit): Response|RedirectResponse
    {
        Gate::authorize('work', $visit);

        $job = JobCloseController::visitJob($visit)->load(['customer.primaryPhone', 'property', 'appliances', 'photos.user', 'previousJob']);

        // Only a started visit can be finished; afterwards the screen goes back to the job.
        if ($visit->status !== VisitStatus::InProgress || ! $job->status->allowsFinishingVisit()) {
            return to_route('jobs.show', $job);
        }

        $user = $request->user();
        $canUpdate = Gate::allows('update', $job);
        $property = $job->property;

        return Inertia::render('jobs/finish', [
            'visitId' => $visit->id,
            // "Waiting for parts" on the job page opens this screen with "Part needed" chosen.
            'result' => in_array($request->query('result'), ['completed', 'parts', 'not_completed'], true) ? $request->query('result') : 'completed',
            'job' => [
                'id' => $job->id,
                'number' => $job->number,
                'tech_notes' => $job->tech_notes,
                'customer' => [
                    'display_name' => $job->customer->display_name,
                    'avatar_icon' => $job->customer->avatarIcon(),
                    'phone' => $job->customer->primaryPhone?->number,
                ],
                'address' => $property?->fullAddress(),
                'unit' => $property?->unit,
                'gate_code' => $property?->gate_code,
                'appliances' => $job->appliances->map(fn (Appliance $a) => JobPresenter::appliance($a))->values(),
                'photos' => $job->photos->map(fn (JobPhoto $photo) => [
                    'id' => $photo->id,
                    'kind' => $photo->kind->value,
                    'url' => route('jobs.photos.show', [$job, $photo]),
                    'taken_at' => JobPresenter::iso($photo->taken_at),
                    'user' => $photo->user?->name,
                    'can_delete' => $canUpdate || ($photo->user_id === $user->id && Gate::allows('work', $job)),
                ])->values(),
            ],
            'photoKinds' => PhotoKind::takeable(),
            'closureReasons' => [
                'customer_declined' => currentCompany()->closureReasons(JobOutcome::CustomerDeclined),
                'unable_to_repair' => currentCompany()->closureReasons(JobOutcome::UnableToRepair),
                'cancelled' => currentCompany()->closureReasons(JobOutcome::Cancelled),
                'no_charge' => currentCompany()->closureReasons(JobOutcome::NoCharge),
            ],
            'callback' => $job->visit_type === VisitType::Callback && $job->previousJob ? [
                'number' => $job->previousJob->number,
                'refundable' => RefundOriginalJob::refundable($job->previousJob),
                'currency' => $job->previousJob->invoices()->value('currency') ?? currentCompany()->currency,
            ] : null,
        ]);
    }

    /**
     * Finish on site: completed (repaired / fixed under warranty), waiting for parts, or closed without a repair
     * (customer declined, unable to repair, no charge; with a reason). See JobCloseController for the rest.
     */
    public function finish(Request $request, JobVisit $visit, VisitWorkflow $workflow, CloseJob $close, RefundOriginalJob $refund): RedirectResponse
    {
        Gate::authorize('work', $visit);

        $job = JobCloseController::visitJob($visit);
        $data = JobCloseController::validateClose($request, $job, [
            // "Part needed": the old value waiting_for_parts is still accepted from an app not yet updated.
            JobStatus::Completed->value, JobStatus::NeedToOrderParts->value, JobStatus::WaitingForParts->value,
            ...array_map(fn (JobOutcome $o) => $o->value, JobOutcome::closing()),
        ]);
        $note = $data['note'] ?? null;

        // "Work completed / notes" typed on the Finish visit screen is the job's work notes.
        if ($request->has('tech_notes')) {
            $notes = $request->validate(['tech_notes' => ['nullable', 'string', 'max:5000']])['tech_notes'] ?? null;
            $job->forceFill(['tech_notes' => $notes])->save();
        }

        if (in_array($data['outcome'], [JobStatus::NeedToOrderParts->value, JobStatus::WaitingForParts->value], true)) {
            $workflow->finish($visit, $request->user(), JobStatus::NeedToOrderParts, $note);

            return back();
        }

        $outcome = JobOutcome::tryFrom($data['outcome']) ?? JobOutcome::Repaired;

        DB::transaction(function () use ($visit, $workflow, $close, $refund, $request, $outcome, $data, $note, $job) {
            $workflow->finish($visit, $request->user(), JobStatus::Completed, $outcome === JobOutcome::Repaired
                ? $note
                : collect([$outcome->label(), $data['reason'] ?? null, $note])->filter()->implode(' — '));
            $close->close($job, $outcome, $data['reason'] ?? null, $note, $request->user(), $visit);
            JobCloseController::refundOriginal($job, $outcome, $data, $request, $refund);
        });

        return JobCloseController::afterClose($job, $outcome, $request) ?? back();
    }
}
