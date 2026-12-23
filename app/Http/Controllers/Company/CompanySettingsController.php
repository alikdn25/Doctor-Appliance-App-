<?php

namespace App\Http\Controllers\Company;

use App\Actions\Jobs\AssignJob;
use App\Enums\JobOutcome;
use App\Enums\PaymentTerms;
use App\Enums\WarrantyUnit;
use App\Http\Controllers\Controller;
use App\Http\Requests\Company\CompanySettingsRequest;
use App\Models\Brand;
use App\Models\GoogleProfile;
use App\Models\Membership;
use App\Models\Service;
use App\Models\TaxRate;
use App\Payments\PaymentProvider;
use App\Payments\PaymentProviders;
use App\Services\AuditLogger;
use App\Support\Billing\Money;
use App\Support\Locale\Countries;
use App\Support\Locale\Currencies;
use App\Support\Locale\Timezones;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class CompanySettingsController extends Controller
{
    /** The short pages of Company settings (UX-REDESIGN §12.1). */
    public const SECTIONS = ['region', 'invoices', 'scheduling', 'jobs', 'warranty', 'mileage', 'payments'];

    /**
     * The settings hub (no section) or one section's page.
     */
    public function edit(PaymentProviders $providers, ?string $section = null): Response
    {
        $company = currentCompany();

        Gate::authorize('update', $company);
        abort_if($section !== null && ! in_array($section, self::SECTIONS, true), 404);

        return Inertia::render('company/settings', [
            'section' => $section,
            // The current state of the other settings pages, for the hub's list.
            'hub' => $section === null ? [
                'taxes' => TaxRate::query()->where('is_active', true)->count(),
                'services' => Service::query()->where('is_active', true)->count(),
                'brands' => Brand::query()->count(),
                'team' => Membership::query()->where('is_active', true)->count(),
                'google_profiles' => GoogleProfile::query()->count(),
                'sms_mode' => __("messages.modes.{$company->sms_mode->value}"),
            ] : null,
            'company' => $company->only([
                'id', 'name', 'country', 'timezone', 'currency', 'locale', 'prices_include_tax',
                'invoice_prefix', 'invoice_next_number', 'online_tips',
                'estimate_prefix', 'estimate_next_number', 'travel_buffer_minutes', 'payment_provider',
                'estimate_valid_days', 'estimate_followup_days', 'parts_stale_days', 'estimate_stale_days', 'technicians_can_delete_jobs', 'works_alone', 'diagnostic_service_id', 'strict_arrival_reminder_minutes',
                'warranty_labor_value', 'warranty_labor_unit', 'warranty_parts_value', 'warranty_parts_unit',
                'warranty_parts_above_value', 'warranty_parts_above_unit', 'warranty_terms', 'technicians_see_costs', 'accepts_cash',
            ]) + [
                // The "Service call" chip: the price and text in use (the defaults until changed).
                'service_call_price' => Money::input($company->serviceCall()['amount'], $company->currency),
                'service_call_description' => $company->serviceCall()['description'],
                'warranty_parts_threshold' => $company->warranty_parts_threshold === null ? null
                    : $company->warranty_parts_threshold / Currencies::factor($company->currency),
                // Reasons per outcome as edited (one per line); defaults shown when the company has none.
                'closure_reasons' => collect(JobOutcome::cases())
                    ->filter(fn (JobOutcome $o) => $o->needsReason())
                    ->mapWithKeys(fn (JobOutcome $o) => [$o->value => $company->closureReasons($o)])
                    ->all(),
                'business_hours' => $company->business_hours ?? $company::defaultBusinessHours(),
                'arrival_windows' => $company->arrivalWindows(),
                'default_payment_terms' => $company->default_payment_terms->value,
                'vertical' => $company->vertical->label(),
                'distance_unit' => $company->distance_unit,
                'mileage_rate' => $company->mileage_rate === null ? null
                    : rtrim(rtrim(number_format($company->mileage_rate / Currencies::factor($company->currency), Currencies::decimals($company->currency), '.', ''), '0'), '.'),
            ],
            'paymentProviders' => $providers->options($company),
            // Providers the company can connect in its country (Square: US, CA, UK, IE, AU, JP, FR, ES).
            'providerConnections' => array_values(array_map(fn (PaymentProvider $provider) => [
                'key' => $provider->key(),
                'label' => $provider->label(),
                'connected' => $provider->connectionSummary($company),
            ], $providers->availableFor($company))),
            // Providers for the company's country that this installation has not set up yet ("coming soon").
            'providersComingSoon' => array_values(array_map(
                fn (PaymentProvider $provider) => $provider->label(),
                $providers->comingSoonFor($company),
            )),
            'timezones' => Timezones::options(),
            'currencies' => Currencies::options(),
            'countries' => Countries::options(),
            'locales' => Countries::localeOptions(),
            'paymentTerms' => PaymentTerms::options(),
            'warrantyUnits' => WarrantyUnit::options(),
            'services' => Service::query()->orderBy('name')->get()
                ->map(fn (Service $service) => ['value' => (string) $service->id, 'label' => $service->name])->values(),
        ]);
    }

    public function update(CompanySettingsRequest $request, AuditLogger $audit, AssignJob $assign): RedirectResponse
    {
        $company = currentCompany();
        $company->fill($request->settings());
        if ($company->works_alone && $company->hasTeam()) {
            $company->works_alone = false;
        }
        $changes = $company->getDirty();
        $company->save();

        // Switched to working alone: open visits nobody has go to the Owner.
        if (array_key_exists('works_alone', $changes) && $company->works_alone) {
            $assign->giveUnassignedToSoloWorker($request->user());
        }

        if ($changes !== []) {
            $audit->record('company.settings_updated', $company, ['fields' => array_keys($changes)]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('company.saved')]);

        // Back to the page the change was made on.
        $section = $request->input('section');

        return in_array($section, self::SECTIONS, true)
            ? to_route('company.settings.section', $section)
            : to_route('company.settings.edit');
    }
}
