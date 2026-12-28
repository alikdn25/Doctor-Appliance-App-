<?php

namespace App\Http\Controllers\Customers;

use App\Actions\Customers\SaveCustomer;
use App\Enums\ApplianceType;
use App\Enums\CustomerType;
use App\Enums\EmailLabel;
use App\Enums\InvoiceStatus;
use App\Enums\LeadSource;
use App\Enums\PaymentTerms;
use App\Enums\PhoneLabel;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Customers\CustomerRequest;
use App\Messaging\MessagingPresenter;
use App\Models\Appliance;
use App\Models\Customer;
use App\Models\CustomerEmail;
use App\Models\CustomerPhone;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\JobNote;
use App\Models\JobPhoto;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\SquareInvoice;
use App\Models\User;
use App\Support\Billing\BillingPresenter;
use App\Support\Customers\PhoneMatches;
use App\Support\Customers\PossibleDuplicate;
use App\Support\Customers\SiteAddress;
use App\Support\Locale\Countries;
use App\Support\NameAvatar;
use App\Support\PhoneNumber;
use App\Support\Ui\SavedToast;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class CustomerController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Customer::class);

        $search = trim((string) $request->query('search', ''));
        $type = CustomerType::tryFrom((string) $request->query('type'));
        $tag = trim((string) $request->query('tag', ''));
        [$sort, $dir] = self::sorting($request, ['name', 'type', 'jobs', 'last_job'], 'name');

        $customers = Customer::query()
            // Sales: only their own customers.
            ->when($request->user()->hasRole(UserRole::Sales), fn ($q) => $q->ownedBySales($request->user()))
            ->search($search)
            ->when($type, fn ($q) => $q->where('type', $type))
            ->when($tag !== '', fn ($q) => $q->whereJsonContains('tags', $tag))
            ->with(['primaryPhone', 'primaryProperty'])
            // Jobs and the last one for the desktop table (UX-REDESIGN §13).
            ->withCount(['jobs' => fn ($q) => $q->visibleTo($request->user())])
            ->withMax(['jobs as last_job_at' => fn ($q) => $q->visibleTo($request->user())], 'created_at')
            ->when($sort === 'jobs', fn ($q) => $q->orderBy('jobs_count', $dir))
            ->when($sort === 'last_job', fn ($q) => $q->orderByRaw('last_job_at '.($dir === 'asc' ? 'asc nulls first' : 'desc nulls last')))
            ->when($sort === 'type', fn ($q) => $q->orderBy('type', $dir))
            ->orderBy('display_name', $sort === 'name' ? $dir : 'asc')
            ->orderBy('id')
            ->paginate(25)
            ->withQueryString();
        // "Owes $X" on each row (UX-REDESIGN §8.1): open balances of the page's customers, per currency.
        $owes = Invoice::query()
            ->whereIn('customer_id', Gate::allows('viewAny', Invoice::class) ? $customers->getCollection()->modelKeys() : [])
            ->where('status', '!=', InvoiceStatus::Void->value)
            ->where('balance', '>', 0)
            ->selectRaw('customer_id, currency, sum(balance) as owed')
            ->groupBy('customer_id', 'currency')
            ->get()
            ->groupBy('customer_id');
        $customers->through(fn (Customer $customer) => [
            'id' => $customer->id,
            'display_name' => $customer->display_name,
            'avatar_icon' => $customer->avatarIcon(),
            'type' => $customer->type->value,
            'type_label' => $customer->type->label(),
            'phone' => $customer->primaryPhone?->number,
            'address' => $customer->primaryProperty?->fullAddress(),
            'tags' => $customer->tags,
            'jobs_count' => (int) $customer->jobs_count,
            'last_job_at' => $customer->last_job_at ? CarbonImmutable::parse($customer->last_job_at)->toIso8601String() : null,
            'owes' => ($owes[$customer->id] ?? collect())
                ->map(fn ($row) => ['currency' => $row->currency, 'amount' => (int) $row->owed])
                ->values(),
        ]);

        return Inertia::render('customers/index', [
            'customers' => $customers,
            'filters' => ['search' => $search, 'type' => $type?->value ?? '', 'tag' => $tag, 'sort' => $sort, 'dir' => $dir],
            'types' => CustomerType::options(),
            'tags' => $this->tags(),
        ]);
    }

    public function avatar(Request $request): JsonResponse
    {
        Gate::authorize('create', Customer::class);
        $data = $request->validate(['first_name' => ['nullable', 'string', 'max:100']]);

        return response()->json(['icon' => NameAvatar::suggest($data['first_name'] ?? null)]);
    }

    public function create(): Response
    {
        Gate::authorize('create', Customer::class);

        return Inertia::render('customers/form', [
            'customer' => null,
            ...$this->formOptions(),
        ]);
    }

    public function store(CustomerRequest $request, SaveCustomer $save): RedirectResponse
    {
        // Sales typing the phone of a customer who already exists: linked to that customer, nothing else is shown.
        if ($request->user()->hasRole(UserRole::Sales) && ($existing = $this->existingByPhone($request->validated('phones', []))) !== null) {
            DB::table('sales_customer_links')->insertOrIgnore([
                'company_id' => currentCompany()->id, 'customer_id' => $existing->id, 'user_id' => $request->user()->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            Inertia::flash('toast', ['type' => 'success', 'message' => __('customers.linked_existing')]);

            return to_route('customers.show', $existing);
        }

        // "Use this customer" on Add customer: nobody new; an address typed here is added to them as another one.
        if ($request->filled('customer_id')) {
            $known = Customer::query()->where('is_walk_in', false)->findOrFail($request->integer('customer_id'));
            Gate::authorize('update', $known);
            if ($request->propertyAttributes() !== null) {
                app(SiteAddress::class)->for($known, null, $request->propertyAttributes());
            }

            return to_route('customers.show', $known);
        }

        // "Already a customer" (December 29 task): the same card and question as on a booking. Sales are linked instead.
        $different = $request->boolean('different_person');
        foreach ($different ? [] : $request->validated('phones', []) as $phone) {
            PhoneMatches::ask((string) $phone['number'], null);
        }

        $customer = $save->handle(
            null,
            $request->customerAttributes(),
            $request->validated('phones', []),
            $request->validated('emails', []),
            $request->propertyAttributes(),
        );

        SavedToast::flash(route('customers.show', $customer), __('customers.created'));

        return to_route('customers.show', $customer);
    }

    /**
     * "Not a duplicate" on a customer marked "Possible duplicate".
     */
    public function notDuplicate(Customer $customer): RedirectResponse
    {
        Gate::authorize('update', $customer);
        $customer->forceFill(['possible_duplicate_of_id' => null])->saveQuietly();

        return back();
    }

    /**
     * Everybody with this whole phone number, for the forms outside a booking (New charge, New invoice, Add customer).
     */
    public function phoneMatches(Request $request): JsonResponse
    {
        Gate::authorize('takeCharges');
        $phone = (string) $request->validate(['phone' => ['nullable', 'string', 'max:40']])['phone'];
        $user = $request->user();

        return response()->json(['matches' => PhoneMatches::complete($phone) || ! $user->hasRole(UserRole::Technician)
            ? PhoneMatches::present(PhoneMatches::find($phone), $user) : []]);
    }

    /**
     * @param  list<array<string, mixed>>  $phones
     */
    private function existingByPhone(array $phones): ?Customer
    {
        $numbers = collect($phones)->pluck('number')->filter()->map(fn ($n) => PhoneNumber::key((string) $n))->filter()->values()->all();

        if ($numbers === []) {
            return null;
        }

        return Customer::query()->whereHas('phones', fn ($q) => $q->whereIn('number_normalized', $numbers))->orderBy('id')->first();
    }

    public function show(Request $request, Customer $customer): Response
    {
        Gate::authorize('view', $customer);

        $user = $request->user();
        $jobs = ServiceJob::query()
            ->visibleTo($user)
            ->where('customer_id', $customer->id)
            ->with(['customer.primaryPhone', 'property', 'brand', 'appliances', 'visits.assignees', 'invoices'])
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $customer->load(['phones', 'emails', 'properties.appliances']);

        // Technicians (and Sales) only see the properties of their own jobs.
        if (Gate::denies('update', $customer) || $user->hasRole(UserRole::Sales)) {
            $propertyIds = $jobs->pluck('property_id')->unique();
            $customer->setRelation('properties', $customer->properties->whereIn('id', $propertyIds)->values());
        }

        return Inertia::render('customers/show', [
            'possibleDuplicate' => $user->hasRole(UserRole::Owner, UserRole::Admin) ? PossibleDuplicate::present($customer) : null,
            'messaging' => app(MessagingPresenter::class)->forCustomer($customer, $user),
            'customer' => [
                ...$this->customerData($customer),
                'type_label' => $customer->type->label(),
                'lead_source_label' => $customer->lead_source?->label(),
                'payment_terms_label' => $customer->payment_terms?->label(),
                'created_at' => $customer->created_at?->timezone(currentCompany()->timezone)->toDateString(),
                'properties' => $customer->properties->map(fn (Property $property) => [
                    ...self::propertyData($property),
                    'full_address' => $property->fullAddress(),
                    'nav_address' => $property->navAddress(),
                    'appliances' => $property->appliances->map(fn (Appliance $appliance) => [
                        'id' => $appliance->id,
                        'type' => $appliance->type->value,
                        'type_label' => $appliance->type->label(),
                        'manufacturer' => $appliance->manufacturer,
                        'model_number' => $appliance->model_number,
                        'serial_number' => $appliance->serial_number,
                        'under_warranty' => $appliance->isUnderWarranty(),
                    ])->values(),
                ])->values(),
            ],
            'history' => $jobs->map(fn (ServiceJob $job) => self::historyRow($job))->values(),
            // Invoice history brought from Square (read-only, "Imported from Square").
            'importedInvoices' => Gate::allows('viewAny', Invoice::class) ? SquareInvoice::query()->where('customer_id', $customer->id)
                ->orderByDesc('issued_on')->orderByDesc('id')->limit(200)->get()
                ->map(fn (SquareInvoice $i) => [
                    'id' => $i->id,
                    'number' => $i->number,
                    'status' => $i->status,
                    'issued_on' => $i->issued_on?->toDateString(),
                    'total' => $i->total,
                    'amount_paid' => $i->amount_paid,
                    'currency' => $i->currency,
                    'items' => collect($i->items)->pluck('name')->take(3)->implode(', '),
                ])->values() : [],
            // Notes tab: the team notes of the jobs (the customer's own notes are on the customer).
            'jobNotes' => $jobs->filter(fn (ServiceJob $job) => filled($job->notes))
                ->map(fn (ServiceJob $job) => ['job_id' => $job->id, 'number' => $job->number, 'notes' => $job->notes])
                ->values(),
            // Every team note of the customer's jobs: date, author, job number, text (newest first).
            'teamNotes' => JobNote::query()->whereIn('service_job_id', ServiceJob::query()->visibleTo($user)->where('customer_id', $customer->id)->select('id'))
                ->with(['user', 'job' => fn ($q) => $q->withTrashed()])->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get()
                ->map(fn (JobNote $note) => [
                    'id' => $note->id,
                    'job_id' => $note->service_job_id,
                    'number' => $note->job?->number,
                    'author' => $note->user?->name,
                    'at' => $note->created_at?->toIso8601String(),
                    'body' => $note->body,
                ])->values(),
            // Files tab: photos of the jobs the user can see, newest first.
            'files' => JobPhoto::query()
                ->whereIn('service_job_id', $jobs->modelKeys())
                ->orderByDesc('id')
                ->limit(60)
                ->get()
                ->map(fn (JobPhoto $photo) => [
                    'id' => $photo->id,
                    'url' => route('jobs.photos.show', [$photo->service_job_id, $photo->id]),
                    'job_id' => $photo->service_job_id,
                    'job_number' => $jobs->firstWhere('id', $photo->service_job_id)?->number,
                    'kind' => $photo->kind->value,
                    'taken_at' => $photo->taken_at?->toIso8601String(),
                ])
                ->values(),
            'summary' => self::summary($customer, $user),
            // Estimates and invoices of the jobs the user can see.
            'estimates' => Estimate::query()
                ->where('customer_id', $customer->id)
                ->whereIn('service_job_id', ServiceJob::query()->visibleTo($user)->select('id'))
                ->orderByDesc('id')
                ->limit(50)
                ->get()
                ->map(fn (Estimate $e) => BillingPresenter::row($e))
                ->values(),
            'invoices' => Invoice::query()
                ->where('customer_id', $customer->id)
                ->whereIn('service_job_id', ServiceJob::query()->visibleTo($user)->select('id'))
                ->orderByDesc('id')
                ->limit(50)
                ->get()
                ->map(fn (Invoice $i) => BillingPresenter::row($i))
                ->values(),
            'canUpdate' => Gate::allows('update', $customer),
            'canDelete' => Gate::allows('delete', $customer),
            'canCreateJob' => Gate::allows('create', ServiceJob::class),
            'applianceTypes' => ApplianceType::options(),
            'manufacturers' => self::manufacturers(),
            'countries' => Countries::options(),
        ]);
    }

    /**
     * One line of the customer's job history: when, which appliance, what was done, how much and whether it is paid.
     *
     * @return array<string, mixed>
     */
    private static function historyRow(ServiceJob $job): array
    {
        $invoices = $job->invoices->reject(fn (Invoice $i) => $i->isVoid())->values();
        $last = $job->visits->sortBy('scheduled_start')->last();
        $owed = $invoices->sum('balance');

        return [
            'id' => $job->id,
            'number' => $job->number,
            'date' => ($last?->scheduled_start ?? $job->created_at)?->timezone(currentCompany()->timezone)->toDateString(),
            'appliances' => $job->appliances->map(fn (Appliance $a) => $a->label())->values(),
            'work' => $job->tech_notes ?: $job->description,
            'status' => $job->status->value,
            'status_label' => $job->status->label(),
            // Amounts of a job's invoices share one currency in practice; the first one is shown with them.
            'currency' => $invoices->first()?->currency,
            'total' => $invoices->isEmpty() ? null : (int) $invoices->sum('total'),
            'payment' => match (true) {
                $invoices->isEmpty() => null,
                $owed <= 0 => 'paid',
                $invoices->sum('amount_paid') > 0 => 'partial',
                default => 'unpaid',
            },
            'invoice_id' => $invoices->first()?->id,
        ];
    }

    /**
     * Totals over all jobs the user can see: number of jobs, paid and owed, one row per currency.
     *
     * @return array{jobs: int, money: list<array{currency: string, paid: int, owed: int}>}
     */
    private static function summary(Customer $customer, User $user): array
    {
        $jobIds = ServiceJob::query()->visibleTo($user)->where('customer_id', $customer->id)->select('id');
        $money = Invoice::query()
            ->where('customer_id', $customer->id)
            ->whereIn('service_job_id', $jobIds)
            ->where('status', '!=', InvoiceStatus::Void->value)
            ->get(['currency', 'amount_paid', 'balance'])
            ->groupBy('currency')
            ->map(fn ($group, string $currency) => [
                'currency' => $currency,
                'paid' => (int) $group->sum('amount_paid'),
                'owed' => (int) $group->sum(fn (Invoice $i) => max(0, $i->balance)),
            ])
            ->sortBy('currency')
            ->values()
            ->all();

        return [
            'jobs' => ServiceJob::query()->visibleTo($user)->where('customer_id', $customer->id)->count(),
            'money' => $money,
        ];
    }

    public function edit(Customer $customer): Response
    {
        Gate::authorize('update', $customer);

        $customer->load(['phones', 'emails', 'primaryProperty']);
        $main = $customer->primaryProperty;

        return Inertia::render('customers/form', [
            'customer' => [
                ...$this->customerData($customer),
                // The main address, edited right on the form; an empty one is shown empty and filled in.
                'property' => $main ? self::propertyData($main) : null,
            ],
            ...$this->formOptions(),
        ]);
    }

    public function update(CustomerRequest $request, Customer $customer, SaveCustomer $save): RedirectResponse
    {
        $save->handle(
            $customer,
            $request->customerAttributes(),
            $request->validated('phones', []),
            $request->validated('emails', []),
            $request->propertyAttributes(),
            // The form edits the main address in place.
            $request->propertyId() ?? $customer->primaryProperty()->value('id'),
        );

        SavedToast::flash(route('customers.show', $customer), __('customers.updated'));

        return to_route('customers.show', $customer);
    }

    /** "About the customer", edited right on the Notes tab. */
    public function updateNotes(Request $request, Customer $customer): RedirectResponse
    {
        Gate::authorize('update', $customer);
        $data = $request->validate(['notes' => ['nullable', 'string', 'max:10000']]);
        $customer->update(['notes' => filled($data['notes'] ?? null) ? trim($data['notes']) : null]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('customers.notes_saved')]);

        return back();
    }

    /** Quick icon choice from the avatar (man / woman / neutral / automatic). */
    public function updateAvatar(Request $request, Customer $customer): RedirectResponse
    {
        Gate::authorize('update', $customer);
        $data = $request->validate(['avatar_style' => ['required', 'in:auto,man,woman,couple']]);
        $customer->update(['avatar_style' => $data['avatar_style']]);

        return back();
    }

    public function destroy(Customer $customer): RedirectResponse
    {
        Gate::authorize('delete', $customer);

        if (ServiceJob::query()->where('customer_id', $customer->id)->exists()) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('customers.has_jobs')]);

            return to_route('customers.show', $customer);
        }

        $customer->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('customers.deleted')]);

        return to_route('customers.index');
    }

    /**
     * Existing customers with the same phone or email (duplicate warning, never a block).
     */
    public function duplicates(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Customer::class);

        $validated = $request->validate([
            'phones' => ['array', 'max:10'],
            'phones.*' => ['nullable', 'string', 'max:32'],
            'emails' => ['array', 'max:10'],
            'emails.*' => ['nullable', 'string', 'max:255'],
            'ignore' => ['nullable', 'integer'],
        ]);

        $phones = collect($validated['phones'] ?? [])
            ->map(fn ($p) => PhoneNumber::key($p))
            // A part of a number still being typed is nobody's phone.
            ->filter(fn (string $p) => strlen($p) >= 7)
            ->unique()
            ->values();
        $emails = collect($validated['emails'] ?? [])
            ->map(fn ($e) => mb_strtolower(trim((string) $e)))
            ->filter(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))
            ->unique()
            ->values();

        $matches = collect();

        if ($phones->isNotEmpty()) {
            CustomerPhone::query()
                ->whereIn('number_normalized', $phones)
                ->whereHas('customer')
                ->with('customer')
                ->get()
                ->each(fn (CustomerPhone $p) => $matches->push(['customer' => $p->customer, 'match' => $p->number]));
        }

        if ($emails->isNotEmpty()) {
            CustomerEmail::query()
                ->whereIn('email', $emails)
                ->whereHas('customer')
                ->with('customer')
                ->get()
                ->each(fn (CustomerEmail $e) => $matches->push(['customer' => $e->customer, 'match' => $e->email]));
        }

        $ignore = isset($validated['ignore']) ? (int) $validated['ignore'] : null;

        return response()->json([
            'duplicates' => $matches
                ->reject(fn ($m) => $m['customer']->id === $ignore)
                ->groupBy(fn ($m) => $m['customer']->id)
                ->map(fn ($group) => [
                    'id' => $group->first()['customer']->id,
                    'display_name' => $group->first()['customer']->display_name,
                    'matches' => $group->pluck('match')->unique()->values(),
                ])
                ->take(5)
                ->values(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function customerData(Customer $customer): array
    {
        return [
            'id' => $customer->id,
            'type' => $customer->type->value,
            'first_name' => $customer->first_name,
            'last_name' => $customer->last_name,
            'company_name' => $customer->company_name,
            'display_name' => $customer->display_name,
            'avatar_style' => $customer->avatar_style,
            'avatar_icon' => $customer->avatarIcon(),
            'lead_source' => $customer->lead_source?->value,
            'payment_terms' => $customer->payment_terms?->value,
            'tags' => $customer->tags,
            'notes' => $customer->notes,
            // Null = the same as the primary address.
            'billing' => $customer->billingAddressParts(),
            'billing_address' => $customer->billingAddress(),
            'phones' => $customer->phones->map(fn (CustomerPhone $p) => [
                'id' => $p->id,
                'label' => $p->label->value,
                'label_text' => $p->label->label(),
                'contact_name' => $p->contact_name,
                'number' => $p->number,
                'is_primary' => $p->is_primary,
                'sms_opted_out_at' => $p->sms_opted_out_at?->toIso8601String(),
            ])->values(),
            'emails' => $customer->emails->map(fn (CustomerEmail $e) => [
                'id' => $e->id,
                'label' => $e->label->value,
                'label_text' => $e->label->label(),
                'email' => $e->email,
                'is_primary' => $e->is_primary,
            ])->values(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function propertyData(Property $property): array
    {
        return $property->only([
            'id', 'label', 'line1', 'line2', 'unit', 'city', 'region', 'postal_code', 'country',
            'access_notes', 'gate_code', 'site_contact_name', 'site_contact_phone', 'site_contact_email', 'is_primary',
            'google_place_id', 'latitude', 'longitude',
        ]);
    }

    /**
     * Manufacturers already used by the company plus common ones, for autocomplete.
     *
     * @return list<string>
     */
    public static function manufacturers(): array
    {
        return Appliance::query()
            ->whereNotNull('manufacturer')
            ->distinct()
            ->pluck('manufacturer')
            ->merge(config('fieldservice.appliance_manufacturers'))
            ->unique(fn ($name) => mb_strtolower($name))
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function tags(): array
    {
        return Customer::query()
            ->selectRaw('distinct jsonb_array_elements_text(tags) as tag')
            ->orderBy('tag')
            ->pluck('tag')
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return [
            'types' => CustomerType::options(),
            'leadSources' => LeadSource::options(),
            'paymentTerms' => PaymentTerms::options(),
            'defaultPaymentTerms' => currentCompany()->default_payment_terms->label(),
            'phoneLabels' => PhoneLabel::options(),
            'emailLabels' => EmailLabel::options(),
            'tags' => $this->tags(),
            'countries' => Countries::options(),
        ];
    }
}
