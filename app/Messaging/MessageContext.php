<?php

namespace App\Messaging;

use App\Models\Customer;
use App\Models\JobVisit;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\Locale\LocalTime;
use Carbon\CarbonInterface;
use IntlDateFormatter;

/**
 * Values for the template placeholders, formatted in the company's regional format and time zone.
 * Must run in a tenant context.
 */
class MessageContext
{
    /**
     * @return array<string, string|null>
     */
    public static function for(Customer $customer, ?ServiceJob $job = null, ?JobVisit $visit = null, ?User $tech = null): array
    {
        $company = currentCompany();
        $job?->loadMissing(['brand', 'property']);

        return [
            'customer_first_name' => $customer->first_name ?: ($customer->hasName() ? $customer->display_name : ''),
            'customer_name' => $customer->hasName() ? $customer->display_name : '',
            'brand' => $job?->brand?->name ?? $company->name,
            'company' => $company->name,
            'tech_name' => $tech?->name ? strtok($tech->name, ' ') : null,
            'visit_date' => $visit ? self::date($visit->scheduled_start) : null,
            'arrival_window' => $visit ? self::window($visit) : null,
            'address' => $job?->property?->fullAddress(),
        ];
    }

    /**
     * The values for a text to the place of the job: to its tenant (their name, when the address has a tenant phone or
     * email), otherwise to the customer.
     *
     * @return array<string, string|null>
     */
    public static function forSite(ServiceJob $job, ?JobVisit $visit = null, ?User $tech = null): array
    {
        $job->loadMissing(['customer', 'property']);
        $context = self::for($job->customer, $job, $visit, $tech);
        $property = $job->property;

        if ($property !== null && ! $job->bookedByTenant() && (filled($property->site_contact_phone) || filled($property->site_contact_email))) {
            $name = trim((string) $property->site_contact_name);
            $context['customer_name'] = $name;
            $context['customer_first_name'] = $name === '' ? '' : (string) strtok($name, ' ');
        }

        return $context;
    }

    public static function date(?CarbonInterface $at): ?string
    {
        if ($at === null) {
            return null;
        }

        $company = currentCompany();

        return self::plain(LocalTime::format($at, $company->timezone, $company->locale, IntlDateFormatter::FULL, IntlDateFormatter::NONE, 'EEEE, MMM d'));
    }

    public static function time(?CarbonInterface $at): ?string
    {
        if ($at === null) {
            return null;
        }

        $company = currentCompany();

        return self::plain(LocalTime::format($at, $company->timezone, $company->locale));
    }

    public static function window(JobVisit $visit): string
    {
        return trim(self::time($visit->scheduled_start).' - '.self::time($visit->scheduled_end), ' -');
    }

    /**
     * ICU puts narrow/no-break spaces in times ("1:00 p.m."); texts use plain spaces so they stay in the
     * GSM-7 alphabet (a single non-GSM character makes every SMS segment shorter and dearer).
     */
    private static function plain(string $text): string
    {
        return str_replace(["\u{202F}", "\u{00A0}", "\u{2009}"], ' ', $text);
    }
}
