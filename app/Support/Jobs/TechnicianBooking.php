<?php

namespace App\Support\Jobs;

use App\Enums\UserRole;
use App\Enums\VisitStatus;
use App\Models\JobVisit;
use App\Models\ServiceJob;
use App\Models\User;
use App\Notifications\Alerts;
use App\Notifications\AppAlert;
use App\Support\Locale\LocalTime;
use Carbon\CarbonImmutable;
use IntlDateFormatter;

/**
 * A technician booked a job for themselves (December 29 task): the Owners get one push and one line in the
 * notifications, "Anton booked job #1120 (Shez): Tue, Dec 29, 10–12". A tap opens the job. A draft tells nobody until it
 * is finished. Must run in a tenant context.
 */
class TechnicianBooking
{
    public static function tellOwners(ServiceJob $job, User $by): void
    {
        if (! $by->hasRole(UserRole::Technician)) {
            return;
        }
        $job->loadMissing(['customer', 'property']);
        $visit = $job->visits()->whereIn('status', VisitStatus::openValues())->orderBy('scheduled_start')->first();

        Alerts::owners(currentCompany(), new AppAlert(
            kind: 'job_booked',
            title: __('jobs.crew.booked_by', [
                'name' => $by->name, 'number' => $job->number, 'customer' => $job->customer->display_name, 'when' => self::when($job, $visit),
            ]),
            body: collect([$job->property?->fullAddress(), $job->description])->filter()->map(fn (string $text) => mb_substr($text, 0, 200))->implode(' · '),
            url: route('jobs.show', $job),
            mail: false,
        ));
    }

    /** "Tue, Dec 29, 10–12", "Tue, Dec 29, no time" or "no date", in the company's time zone and format. */
    public static function when(ServiceJob $job, ?JobVisit $visit): string
    {
        $company = currentCompany();
        $spell = fn ($at, string $zone, string $pattern) => LocalTime::format($at, $zone, $company->locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, $pattern);

        if ($visit === null) {
            return $job->planned_date !== null
                ? $spell($job->planned_date, 'UTC', 'EEE, MMM d').', '.mb_strtolower(__('calendar.no_time'))
                : mb_strtolower(__('calendar.no_date'));
        }

        // Hours the way the company's region writes them (10, 10:30 or 13:00), without a.m. / p.m.
        $twelve = preg_match('/\p{L}/u', LocalTime::format($visit->scheduled_start, $company->timezone, $company->locale)) === 1;
        $hour = function (CarbonImmutable $at) use ($twelve) {
            $local = $at->setTimezone(currentCompany()->timezone);

            return $twelve ? $local->format((int) $local->format('i') === 0 ? 'g' : 'g:i') : $local->format('H:i');
        };

        return $spell($visit->scheduled_start, $company->timezone, 'EEE, MMM d').', '
            .$hour(CarbonImmutable::instance($visit->scheduled_start)).'–'.$hour(CarbonImmutable::instance($visit->scheduled_end));
    }
}
