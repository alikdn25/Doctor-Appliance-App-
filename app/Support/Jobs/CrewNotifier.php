<?php

namespace App\Support\Jobs;

use App\Enums\JobStatus;
use App\Enums\UserRole;
use App\Enums\VisitStatus;
use App\Http\Controllers\Jobs\JobController;
use App\Models\JobVisit;
use App\Models\Membership;
use App\Models\ServiceJob;
use App\Models\User;
use App\Notifications\Alerts;
use App\Notifications\AppAlert;
use Illuminate\Support\Facades\DB;

/**
 * Tells everyone who goes on a job by push (and in the bell) when they are put on it, when its time changes and when
 * it is called off or given to somebody else (December 23 task). It compares the crew and the time before and after a
 * change, so one save sends one notice to each person, whatever it changed. The person who made the change is not told
 * about it. Drafts tell nobody until "Finish booking". Must run in a tenant context.
 */
class CrewNotifier
{
    /** Jobs being followed right now: the outermost change sends the notices. */
    private static array $following = [];

    /** True while a change tells the Owners itself: one booking, one notice. */
    private static bool $ownersKnow = false;

    /**
     * Runs a change the Owners are told about in another way (a booking of the bot): they get no second notice.
     *
     * @template T
     *
     * @param  \Closure(): T  $change
     * @return T
     */
    public static function ownersKnow(\Closure $change): mixed
    {
        self::$ownersKnow = true;
        try {
            return $change();
        } finally {
            self::$ownersKnow = false;
        }
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $change
     * @return T
     */
    public static function track(ServiceJob $job, ?User $actor, \Closure $change): mixed
    {
        if ($job->id === null || isset(self::$following[$job->id])) {
            return $change();
        }

        self::$following[$job->id] = true;
        try {
            $before = self::state($job);
            $result = $change();
            $after = self::state($job);
        } finally {
            unset(self::$following[$job->id]);
        }

        DB::afterCommit(fn () => self::tell($job->id, $actor?->id, $before, $after));

        return $result;
    }

    /**
     * Who is on the job's open visits (or on the job itself without one) and when it is for each of them.
     *
     * @return array{status: string, people: array<int, string|null>, day: string|null}
     */
    private static function state(ServiceJob $job): array
    {
        $fresh = ServiceJob::query()->withTrashed()->find($job->id);
        if ($fresh === null || $fresh->trashed()) {
            return ['status' => JobStatus::Cancelled->value, 'people' => [], 'day' => null];
        }

        $people = [];
        $visits = JobVisit::query()->where('service_job_id', $fresh->id)->whereIn('status', VisitStatus::openValues())
            ->with('assignees')->orderBy('scheduled_start')->get();
        foreach ($visits as $visit) {
            foreach ($visit->assignees as $person) {
                $people[$person->id] ??= $visit->scheduled_start->toIso8601String().'/'.$visit->scheduled_end->toIso8601String();
            }
        }
        if ($visits->isEmpty()) {
            foreach ($fresh->assignees()->pluck('users.id') as $id) {
                $people[(int) $id] = null;
            }
        }

        return ['status' => $fresh->status->value, 'people' => $people, 'day' => $fresh->planned_date?->toDateString()];
    }

    /**
     * @param  array{status: string, people: array<int, string|null>, day: string|null}  $before
     * @param  array{status: string, people: array<int, string|null>, day: string|null}  $after
     */
    private static function tell(int $jobId, ?int $actorId, array $before, array $after): void
    {
        $draft = JobStatus::Draft->value;
        if ($after['status'] === $draft) {
            return;
        }
        $was = $before['status'] === $draft ? [] : $before['people'];
        $now = $after['people'];
        $cancelled = $after['status'] === JobStatus::Cancelled->value && $before['status'] !== JobStatus::Cancelled->value;

        $notices = [];
        foreach ($was as $id => $time) {
            if ($cancelled || ($now === [] && $time !== null)) {
                $notices[$id] = 'cancelled';
            } elseif (! array_key_exists($id, $now)) {
                $notices[$id] = 'removed';
            } elseif ($now[$id] !== $time || ($time === null && $before['day'] !== $after['day'])) {
                $notices[$id] = 'moved';
            }
        }
        if (! $cancelled) {
            foreach (array_diff_key($now, $was) as $id => $time) {
                $notices[$id] = 'assigned';
            }
        }
        if ($actorId !== null) {
            unset($notices[$actorId]);
        }
        if (self::$ownersKnow && $notices !== []) {
            $owners = Membership::query()->where('role', UserRole::Owner->value)->where('is_active', true)->pluck('user_id');
            $notices = array_diff_key($notices, array_flip($owners->all()));
        }
        if ($notices === []) {
            return;
        }

        $job = ServiceJob::query()->withTrashed()->with(['customer', 'property'])->find($jobId);
        if ($job === null) {
            return;
        }

        $names = User::query()->whereKey(array_keys($now))->orderBy('name')->pluck('name', 'id');
        foreach (User::query()->whereKey(array_keys($notices))->where('is_active', true)->get() as $person) {
            $kind = $notices[$person->id];
            $visit = $job->visits()->whereIn('status', VisitStatus::openValues())
                ->whereHas('assignees', fn ($q) => $q->where('users.id', $person->id))->first();
            $with = $names->except($person->id);

            Alerts::send([$person], new AppAlert(
                kind: "job_{$kind}",
                title: __("jobs.crew.{$kind}", ['number' => $job->number]),
                body: collect([
                    in_array($kind, ['assigned', 'moved'], true) ? JobController::bookedWhen($visit, $job) : null,
                    $job->customer?->display_name,
                    $job->property?->fullAddress(),
                    $kind === 'assigned' && $with->isNotEmpty() ? __('jobs.crew.with', ['names' => $with->implode(', ')]) : null,
                ])->filter()->implode(' · '),
                // Off the job or deleted: there is nothing to open.
                url: $kind === 'removed' || $job->trashed() ? route('jobs.mine') : route('jobs.show', $job),
                mail: false,
            ));
        }
    }
}
