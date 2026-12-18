<?php

namespace App\Http\Controllers\Jobs;

use App\Enums\JobStatus;
use App\Enums\VisitStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Tasks\TaskController;
use App\Messaging\SmsThreads;
use App\Models\Appliance;
use App\Models\Company;
use App\Models\JobVisit;
use App\Models\Membership;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\Jobs\DispatchConflicts;
use App\Support\Jobs\JobPresenter;
use App\Support\Jobs\UnscheduledJobs;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Dispatch calendar: visits by day or week in per-person lanes, jobs waiting to be scheduled,
 * and each person's route for the day. Times are laid out in the company's timezone.
 */
class CalendarController extends Controller
{
    public function __invoke(Request $request): Response
    {
        Gate::authorize('dispatch', ServiceJob::class);

        $user = $request->user();
        $company = currentCompany();
        $timezone = $company->timezone;
        $view = in_array($request->query('view'), ['day', 'week', 'map'], true) ? $request->query('view') : 'day';
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $anchor = $this->date($request->query('date'), $timezone) ?? $today;
        $from = $view === 'week' ? $anchor->startOfWeek(CarbonImmutable::MONDAY) : $anchor;
        $to = $from->addDays($view === 'week' ? 7 : 1);

        $visits = JobVisit::query()
            ->where('status', '!=', VisitStatus::Cancelled->value)
            // A visit belongs to the day it starts on.
            ->where('scheduled_start', '>=', $from->utc())
            ->where('scheduled_start', '<', $to->utc())
            // Awaiting payment is off the schedule (owner's task of November 25).
            ->whereHas('job', fn ($q) => $q->visibleTo($user)->where('status', '!=', JobStatus::AwaitingPayment->value))
            ->with(['assignees', 'job.customer', 'job.property', 'job.appliances'])
            ->orderBy('scheduled_start')
            ->orderBy('id')
            ->get();

        $conflicts = DispatchConflicts::find($visits, $company->travel_buffer_minutes);
        $unread = SmsThreads::unreadByCustomer($user, $visits->pluck('job.customer_id')->filter()->unique()->values()->all());
        $brandIds = $user->limitedBrandIds();

        // The same search as Jobs (owner's task of November 25): any job, every status, with or without a time,
        // deleted ones marked.
        $search = trim((string) $request->query('search', ''));

        return Inertia::render('calendar/index', [
            'search' => $search,
            'searchResults' => $search !== '' ? JobController::searchJobs($user, $search) : null,
            'view' => $view,
            'date' => $anchor->format('Y-m-d'),
            'today' => $today->format('Y-m-d'),
            'days' => collect(range(0, $view === 'week' ? 6 : 0))
                ->map(fn (int $i) => $from->addDays($i)->format('Y-m-d'))
                ->all(),
            'previous' => ($view === 'week' ? $anchor->subWeek() : $anchor->subDay())->format('Y-m-d'),
            'next' => ($view === 'week' ? $anchor->addWeek() : $anchor->addDay())->format('Y-m-d'),
            'hours' => $this->hours($company, $from, $to, $visits, $timezone),
            'travelBuffer' => $company->travel_buffer_minutes,
            'lanes' => $this->lanes($visits),
            // The red "now" line (§9.2): minutes since the company's midnight, on today's day view.
            'nowMinutes' => (int) $today->diffInMinutes(CarbonImmutable::now($timezone)),
            // Tasks ("+ → Task") of the shown days, in their own colour.
            'tasks' => TaskController::between($user, $from, $to),
            'visits' => $visits->map(fn (JobVisit $visit) => [
                ...$this->visit($visit, $timezone, $unread),
                'conflict' => in_array($visit->id, $conflicts, true),
                'movable' => $visit->status === VisitStatus::Scheduled
                    && $visit->job->status->allowsVisitWork()
                    && ($brandIds === [] || in_array($visit->job->brand_id, $brandIds, true)),
            ])->values(),
            'unscheduled' => $this->unscheduled($user),
            // Jobs with a day but no time: a "No time" strip above the hours of their day (owner's task of November 25).
            'noTime' => UnscheduledJobs::noTime($user, $from, $to)
                ->groupBy(fn (ServiceJob $job) => $job->planned_date->toDateString())
                ->map(fn ($jobs) => $jobs->map(fn (ServiceJob $job) => UnscheduledJobs::card($job))->values())
                ->all(),
            // Jobs with no day and no time: in the strip above today until they get a day.
            'noDate' => $today->greaterThanOrEqualTo($from) && $today->lessThan($to)
                ? UnscheduledJobs::noDate($user)->map(fn (ServiceJob $job) => UnscheduledJobs::card($job))->values()->all()
                : [],
            'assignableUsers' => Membership::query()->assignable()->with('user')->get()
                ->filter(fn (Membership $m) => $m->user !== null)
                ->sortBy(fn (Membership $m) => mb_strtolower($m->user->name))
                ->map(fn (Membership $m) => ['id' => $m->user->id, 'name' => $m->user->name, 'role' => $m->role->label()])
                ->values(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * @param  array<int, int>  $unread  Unread texts per customer (new-message badge).
     */
    private function visit(JobVisit $visit, string $timezone, array $unread = []): array
    {
        $job = $visit->job;
        $start = $visit->scheduled_start->setTimezone($timezone);
        $end = $visit->scheduled_end->setTimezone($timezone);
        $dayStart = $start->startOfDay();

        return [
            ...JobPresenter::visit($visit, null, $timezone),
            // Minutes from the start of the visit's local day, for placing it on the grid.
            'start_minutes' => (int) $dayStart->diffInMinutes($start),
            'end_minutes' => (int) min($dayStart->diffInMinutes($end), 24 * 60),
            'on_site_minutes' => (int) $start->diffInMinutes(DispatchConflicts::endOnSite($visit)->setTimezone($timezone)),
            'assignee_ids' => $visit->assignees->pluck('id')->values(),
            // The order of the person's day saved on the map ("Apply"); null = by the window.
            'route_position' => $visit->route_position,
            'job' => [
                'id' => $job->id,
                'number' => $job->number,
                'status' => $job->status->value,
                'status_label' => $job->status->label(),
                'job_type_label' => $job->job_type->label(),
                'customer' => $job->customer?->display_name,
                'address' => $job->property?->fullAddress(),
                'nav_address' => $job->property?->hasAddress() ? $job->property->navAddress() : null,
                'coordinates' => $job->property?->latitude !== null && $job->property?->longitude !== null
                    ? ['lat' => (float) $job->property->latitude, 'lng' => (float) $job->property->longitude]
                    : null,
                'appliances' => $job->appliances->map(fn (Appliance $a) => $a->label())->values(),
                // The first appliance's problem (December 18 task).
                'problem' => JobPresenter::cardProblem($job),
                'new_messages' => JobPresenter::isOpen($job) ? ($unread[$job->customer_id] ?? 0) : 0,
                // Booked by the customer from a self-booking link: its own colour.
                'self_booked' => (bool) $job->self_booked,
            ],
        ];
    }

    /**
     * Lanes (UX-REDESIGN §9.2): the people who go on calls ("Shows in calendar"), plus anyone else with a shown
     * visit (so no visit disappears; marked inactive when they can no longer be assigned), plus "unassigned" last.
     * People with work in the shown days come first.
     *
     * @param  Collection<int, JobVisit>  $visits
     * @return list<array{id: int|null, name: string|null, inactive: bool}>
     */
    private function lanes(Collection $visits): array
    {
        $assignable = Membership::query()->assignable()->with('user')->get()
            ->filter(fn (Membership $m) => $m->user !== null);
        $onCalls = $assignable->where('shows_in_calendar', true)->map(fn (Membership $m) => $m->user);
        $busy = $visits->flatMap(fn (JobVisit $v) => $v->assignees)->unique('id');

        $lanes = $onCalls
            ->concat($busy->reject(fn (User $u) => $onCalls->contains('id', $u->id)))
            ->unique('id')
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'inactive' => ! $assignable->contains('user_id', $u->id),
                'busy' => $busy->contains('id', $u->id),
            ])
            ->sortBy(fn (array $lane) => [$lane['busy'] ? 0 : 1, mb_strtolower($lane['name'])])
            ->map(fn (array $lane) => ['id' => $lane['id'], 'name' => $lane['name'], 'inactive' => $lane['inactive']])
            ->values();

        // Working alone there is nobody to leave a job to: no "Unassigned" lane unless a visit is in it.
        if (currentCompany()->works_alone && $visits->every(fn (JobVisit $v) => $v->assignees->isNotEmpty())) {
            return $lanes->all();
        }

        return $lanes->push(['id' => null, 'name' => null, 'inactive' => false])->all();
    }

    /**
     * Open jobs with no upcoming visit: new jobs and jobs that need or wait for parts.
     *
     * @return list<array<string, mixed>>
     */
    private function unscheduled(User $user): array
    {
        return ServiceJob::query()
            ->visibleTo($user)
            ->whereIn('status', [JobStatus::New->value, JobStatus::NeedToOrderParts->value, JobStatus::WaitingForParts->value, JobStatus::PartsReady->value])
            ->whereDoesntHave('visits', fn ($q) => $q->whereIn('status', VisitStatus::openValues()))
            ->with(['customer', 'property', 'appliances'])
            ->orderBy('id')
            ->limit(50)
            ->get()
            ->map(fn (ServiceJob $job) => [
                'id' => $job->id,
                'number' => $job->number,
                'status' => $job->status->value,
                'status_label' => $job->status->label(),
                'job_type_label' => $job->job_type->label(),
                'customer' => $job->customer?->display_name,
                'address' => $job->property?->fullAddress(),
                'nav_address' => $job->property?->hasAddress() ? $job->property->navAddress() : null,
                'appliances' => $job->appliances->map(fn (Appliance $a) => $a->label())->values(),
                // The first appliance's problem (December 18 task).
                'problem' => JobPresenter::cardProblem($job),
            ])
            ->all();
    }

    /**
     * Visible hours: the company's business hours on the shown days, widened to fit every visit.
     *
     * @param  Collection<int, JobVisit>  $visits
     * @return array{start: int, end: int}
     */
    private function hours(Company $company, CarbonImmutable $from, CarbonImmutable $to, Collection $visits, string $timezone): array
    {
        $open = null;
        $close = null;
        $businessHours = $company->business_hours ?? Company::defaultBusinessHours();

        for ($day = $from; $day->lessThan($to); $day = $day->addDay()) {
            $hours = $businessHours[strtolower($day->format('D'))] ?? null;

            if ($hours === null || ($hours['closed'] ?? true) || ! $hours['open'] || ! $hours['close']) {
                continue;
            }

            $open = min($open ?? PHP_INT_MAX, $this->minutes($hours['open']));
            $close = max($close ?? 0, $this->minutes($hours['close']));
        }

        $start = $open ?? 8 * 60;
        $end = $close ?? 17 * 60;

        foreach ($visits as $visit) {
            $localStart = $visit->scheduled_start->setTimezone($timezone);
            $localEnd = DispatchConflicts::endOnSite($visit)->setTimezone($timezone);
            $start = min($start, $localStart->hour * 60 + $localStart->minute);
            $end = max($end, $localEnd->isSameDay($localStart) ? $localEnd->hour * 60 + $localEnd->minute : 24 * 60);
        }

        return [
            'start' => max(0, intdiv($start, 60)),
            'end' => min(24, (int) ceil($end / 60)),
        ];
    }

    private function minutes(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', $time));

        return $h * 60 + $m;
    }

    private function date(mixed $value, string $timezone): ?CarbonImmutable
    {
        $value = (string) $value;

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, $timezone);

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
