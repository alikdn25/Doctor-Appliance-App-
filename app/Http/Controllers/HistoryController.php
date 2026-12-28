<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\CustomerEmail;
use App\Models\CustomerPhone;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Support\Audit\HistoryPresenter;
use App\Support\Audit\JobHistory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The change log: the history of one record (on its page) and the whole company's log (Settings → Change log), for the
 * Owner; the history of a job for everyone who can open the job (JobHistory). Nothing here changes an entry.
 */
class HistoryController extends Controller
{
    /** type in the URL => model class */
    public const TYPES = [
        'customer' => Customer::class,
        'job' => ServiceJob::class,
        'estimate' => Estimate::class,
        'invoice' => Invoice::class,
    ];

    /** type => [model class, column pointing at the record] whose changes show in the record's history. */
    private const RELATED = [
        'customer' => [
            [Property::class, 'customer_id'],
            [CustomerPhone::class, 'customer_id'],
            [CustomerEmail::class, 'customer_id'],
        ],
    ];

    public function show(Request $request, string $type, int $id): JsonResponse
    {
        abort_unless(isset(self::TYPES[$type]), 404);

        // A job's history: everyone who can open the job (December 28 task). All other history is the Owner's.
        if ($type === 'job') {
            $job = ServiceJob::withTrashed()->findOrFail($id);
            abort_unless($request->user()->hasRole(UserRole::Owner) || Gate::allows('view', $job), 403);

            return response()->json(['entries' => JobHistory::entries($job, $request->user())]);
        }
        $this->authorizeOwner($request);

        $class = self::TYPES[$type];
        // The record must be the company's own (the global scope); deleted ones keep their history.
        $record = $class::withTrashed()->findOrFail($id);

        $logs = $this->companyLogs()
            ->where(function (Builder $query) use ($record, $type) {
                $query->where(fn (Builder $q) => $q->where('auditable_type', $record->getMorphClass())->where('auditable_id', $record->getKey()));

                // An invoice's history includes its payments.
                if ($type === 'invoice') {
                    $paymentIds = Payment::withTrashed()->where('invoice_id', $record->getKey())->pluck('id');
                    $query->orWhere(fn (Builder $q) => $q->where('auditable_type', (new Payment)->getMorphClass())->whereIn('auditable_id', $paymentIds));
                }

                // A customer's history includes its addresses, phones and emails (owner's task of November 25: every
                // correction is logged).
                foreach (self::RELATED[$type] ?? [] as [$class, $column]) {
                    $ids = $class::query()->when(method_exists($class, 'bootSoftDeletes'), fn ($q) => $q->withTrashed())
                        ->where($column, $record->getKey())->pluck('id');
                    if ($ids->isNotEmpty()) {
                        $query->orWhere(fn (Builder $q) => $q->where('auditable_type', (new $class)->getMorphClass())->whereIn('auditable_id', $ids));
                    }
                }
            })
            ->limit(200)
            ->get();

        return response()->json(['entries' => $logs->map(fn (AuditLog $log) => HistoryPresenter::entry($log))->values()]);
    }

    public function index(Request $request): Response
    {
        $this->authorizeOwner($request);

        $filters = $request->validate([
            'type' => ['nullable', Rule::in(['customer', 'job', 'estimate', 'invoice', 'payment', 'assistant', 'square_import', 'property', 'visit', 'task', 'part', 'expense', 'trip', 'note', 'cost', 'report', 'phone', 'email', 'appliance'])],
            'source' => ['nullable', Rule::in(['web', 'bot', 'ai_assistant', 'public', 'console'])],
            'user' => ['nullable', 'integer'],
        ]);

        $logs = $this->companyLogs()
            ->when($filters['type'] ?? null, fn (Builder $q, string $type) => $q->where('action', 'like', "{$type}.%"))
            ->when($filters['source'] ?? null, fn (Builder $q, string $source) => $q->where('source', $source))
            ->when($filters['user'] ?? null, fn (Builder $q, int $user) => $q->where('user_id', $user))
            ->paginate(50)
            ->withQueryString();

        return Inertia::render('company/change-log', [
            'entries' => $logs->through(fn (AuditLog $log) => HistoryPresenter::entry($log)),
            'filters' => [
                'type' => $filters['type'] ?? null,
                'source' => $filters['source'] ?? null,
                'user' => isset($filters['user']) ? (int) $filters['user'] : null,
            ],
            'people' => currentCompany()->users()->orderBy('name')->get(['users.id', 'users.name'])
                ->map(fn ($user) => ['id' => $user->id, 'name' => $user->name])->values(),
        ]);
    }

    /**
     * @return Builder<AuditLog>
     */
    private function companyLogs(): Builder
    {
        return AuditLog::query()
            ->where('company_id', currentCompany()->id)
            ->with(['user', 'impersonator'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    private function authorizeOwner(Request $request): void
    {
        abort_unless($request->user()?->hasRole(UserRole::Owner), 403);
    }
}
