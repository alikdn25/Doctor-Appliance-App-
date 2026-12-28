<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Http\Controllers\Billing\InvoiceController;
use App\Messaging\SmsInbox;
use App\Models\Brand;
use App\Models\BusinessExpense;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\Message;
use App\Models\ServiceJob;
use App\Models\Task;
use App\Models\TaxRate;
use App\Models\User;
use App\Services\Impersonation;
use App\Support\AppVersion;
use App\Support\Jobs\JobBacklog;
use App\Support\Tenancy\CurrentCompany;
use App\Support\Translations;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;

class HandleInertiaRequests extends Middleware
{
    /**
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Background JSON requests of the app (address suggestions, the version check, lookups) must not use up the
     * flash meant for the page the browser is about to load: a request that slips in between a form's redirect and
     * the page it leads to would otherwise eat "Booked #1005 · Today" and other one-time messages.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = parent::handle($request, $next);

        if ($request->hasSession() && ! $request->header('X-Inertia')
            && ($response instanceof JsonResponse || $request->expectsJson() || $response->getStatusCode() === 204)) {
            $request->session()->reflash();
        }

        return $response;
    }

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Shared props are closures so they resolve at render time, after the
     * tenant middleware has set the current company.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => fn () => $this->auth($request),
            'impersonation' => fn () => $this->impersonation($request),
            'unfinishedJobs' => Inertia::always(function () use ($request) {
                $user = $request->user();

                return $user !== null && app(CurrentCompany::class)->get() !== null && $user->can('viewMine', ServiceJob::class)
                    ? JobBacklog::summary($user)
                    : null;
            }),
            'locale' => app()->getLocale(),
            // The version this page was built with; the app compares it with /app-version (New version available).
            'appVersion' => fn () => AppVersion::current(),
            'unreadMessages' => Inertia::always(function () use ($request) {
                $user = $request->user();

                return $user !== null && app(CurrentCompany::class)->get() !== null && $user->can('viewAny', Message::class)
                    ? SmsInbox::unreadCount($user)
                    : null;
            }),
            // Keyed by locale, so a change of the company's regional format (Labor / Labour) reaches the browser.
            'translations' => Inertia::once(fn () => Translations::forLocale(app()->getLocale()))->as('translations.'.app()->getLocale()),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function auth(Request $request): array
    {
        /** @var User|null $user */
        $user = $request->user();

        if ($user === null) {
            return ['user' => null, 'company' => null, 'role' => null, 'companies' => [], 'can' => []];
        }

        $company = app(CurrentCompany::class)->get();
        $role = $user->currentRole();

        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'menu_mode' => $company ? $user->menuMode() : 'field',
                'can_choose_menu' => $company !== null && $user->canChooseMenu(),
                'is_super_admin' => $user->is_super_admin,
                'two_factor_enabled' => $user->hasEnabledTwoFactorAuthentication(),
                // The language of the app's microphone (RU / EN), the person's own choice, else the company's.
                'dictation_language' => $user->dictation_language ?? $company?->default_dictation_language ?? 'en',
            ],
            'company' => $company ? [
                ...$company->only(['id', 'name']),
                ...$company->formatSettings(),
                // Browser key for Google Places address suggestions; null = addresses are typed by hand.
                'google_maps_map_id' => config('services.google_maps.map_id'),
                'google_maps_key' => config('services.google_maps.browser_key') ?: null,
                // Address suggestions are limited to this box (Company → Service area); null = whole country.
                'service_area' => $company->serviceArea(),
                // The Owner's browser fills in the time zone of a new company.
                'timezone_pending' => $company->timezone_pending && $user->can('update', $company),
            ] : null,
            'role' => $role ? ['value' => $role->value, 'label' => $role->label()] : null,
            'companies' => $user->accessibleCompanies()->map(fn (Company $c) => ['id' => $c->id, 'name' => $c->name])->values(),
            'can' => $company === null ? [] : [
                'createJobs' => $user->can('create', ServiceJob::class),
                // Book customer: the office, and a technician with "Can book jobs" (for themselves).
                'bookJobs' => $user->can('book', ServiceJob::class),
                // Quick booking (AI): Owner and Office.
                'quickBooking' => $user->can('useQuickBooking'),
                'useAssistant' => $user->can('useAssistant'),
                'runAppReview' => $user->can('runAppReview'),
                'createTasks' => $user->can('create', Task::class),
                'takeCharges' => $user->can('takeCharges'),
                'viewCustomers' => $user->can('viewAny', Customer::class),
                'viewMessageInbox' => $user->can('viewAny', Message::class),
                'viewBusinessExpenses' => $user->can('viewAny', BusinessExpense::class),
                'viewJobs' => $user->can('viewAny', ServiceJob::class),
                'viewInvoices' => $user->can('viewAny', Invoice::class),
                // "+" → Invoice (December 18 task): everyone who invoices jobs.
                'createInvoices' => InvoiceController::canStart($user),
                'viewMyJobs' => $user->can('viewMine', ServiceJob::class),
                'viewCalendar' => $user->can('viewCalendar', ServiceJob::class),
                'viewMap' => $user->can('viewMap', ServiceJob::class),
                'manageCatalog' => $user->can('manageCatalog'),
                'manageCompany' => $user->can('update', $company),
                'viewBrands' => $user->can('viewAny', Brand::class),
                'manageTeam' => $user->can('viewAny', Membership::class),
                'viewTaxes' => $user->can('viewAny', TaxRate::class),
                // Data protection: Deleted items (office), the change log and the booking bot (Owner).
                'viewTrash' => $user->hasRole(UserRole::Owner, UserRole::Admin),
                'viewChangeLog' => $user->hasRole(UserRole::Owner),
                // A technician's My cabinet; the Owner's Technicians; everyone's own Shopping list.
                'viewCabinet' => $user->hasRole(UserRole::Technician),
                'managePayouts' => $user->can('managePayouts'),
                'useShoppingList' => true,
                // Sales: New invoice / New estimate from a customer; no payments.
                'isSales' => $user->hasRole(UserRole::Sales),
            ],
            'unreadNotifications' => $user->unreadNotifications()->count(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function impersonation(Request $request): ?array
    {
        $impersonation = app(Impersonation::class);

        if (! $impersonation->isActive() || $request->user() === null) {
            return null;
        }

        return [
            'userName' => $request->user()->name,
            'companyName' => Company::find($impersonation->companyId())?->name,
        ];
    }
}
