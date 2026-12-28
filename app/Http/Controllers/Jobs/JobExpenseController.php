<?php

namespace App\Http\Controllers\Jobs;

use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\DocumentRequest;
use App\Models\BusinessExpense;
use App\Models\ServiceJob;
use App\Services\AuditLogger;
use App\Support\Accounting\JobExpenses;
use App\Support\Billing\MoneyInput;
use App\Support\Locale\Currencies;
use App\Support\Payouts\JobPurchases;
use App\Support\Payouts\PartBuyers;
use App\Support\Ui\SavedToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * "My expenses" block of a job (owner's task of November 24): one total without a name, or several lines (name +
 * amount). Each line is a business expense linked to the job. The Owner and the technicians assigned to the job.
 */
class JobExpenseController extends Controller
{
    public function store(Request $request, ServiceJob $job, JobExpenses $expenses): RedirectResponse
    {
        abort_unless(JobExpenses::canSee($request->user(), $job), 403);
        $currency = currentCompany()->currency;
        $request->replace(MoneyInput::cleanPaths($request->input(), ['lines.*.amount']));
        $data = $request->validate([
            'lines' => ['nullable', 'array', 'max:20'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.amount' => ['nullable', 'numeric', 'min:0', DocumentRequest::moneyRule($currency)],
            'lines.*.paid_by' => ['nullable'],
        ]);
        // Nothing is required (owner's task of November 25): a line with a description or an amount is saved.
        $lines = collect($data['lines'] ?? [])
            ->filter(fn (array $line) => filled($line['description'] ?? null) || filled($line['amount'] ?? null))
            ->map(fn (array $line) => [...(array_key_exists('paid_by', $line) ? ['paid_by' => PartBuyers::resolve($request->user(), $line['paid_by'])] : []), 'description' => $line['description'] ?? null, 'amount' => Currencies::toMinor(filled($line['amount'] ?? null) ? (string) $line['amount'] : '0', $currency)])
            ->values()->all();

        if ($lines !== []) {
            DB::transaction(fn () => $expenses->add($job, $request->user(), $lines));
        }
        SavedToast::flash(route('jobs.show', $job), __('expenses.job_block.saved'));

        return back();
    }

    public function update(Request $request, ServiceJob $job, BusinessExpense $expense, JobExpenses $expenses): RedirectResponse
    {
        $this->authorizeLine($request, $job, $expense, 'update');
        $request->replace(MoneyInput::cleanPaths($request->input(), ['amount']));
        $data = $request->validate([
            'description' => ['nullable', 'string', 'max:255'],
            'amount' => ['nullable', 'numeric', 'min:0', DocumentRequest::moneyRule($expense->currency)],
            'paid_by' => ['nullable'],
        ]);

        $expenses->update($expense, $data['description'] ?? null, Currencies::toMinor(filled($data['amount'] ?? null) ? (string) $data['amount'] : '0', $expense->currency), $change = $request->has('paid_by'), $change ? PartBuyers::resolve($request->user(), $data['paid_by'] ?? null) : null);

        return back();
    }

    public function destroy(Request $request, ServiceJob $job, BusinessExpense $expense, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeLine($request, $job, $expense, 'delete');
        $expense->assertNotPaidBack();
        $expense->delete();
        $audit->record('business_expense.deleted', $expense, ['description' => $expense->description]);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('expenses.job_block.removed')]);

        return back();
    }

    /** "Who paid" of any purchase of the job: an expense, an invoice line or a cost on no invoice. */
    public function buyer(Request $request, ServiceJob $job, string $type, int $id, JobPurchases $purchases): RedirectResponse
    {
        abort_unless(JobExpenses::canSee($request->user(), $job), 403);
        $data = $request->validate(['paid_by' => ['nullable']]);
        $purchases->setBuyer($job, $type, $id, PartBuyers::resolve($request->user(), $data['paid_by'] ?? null), $request->user());

        return back();
    }

    /** "Same part entered twice?" → "Remove one". */
    public function removeDuplicate(Request $request, ServiceJob $job, JobPurchases $purchases): RedirectResponse
    {
        abort_unless(JobExpenses::canSee($request->user(), $job), 403);
        $types = Rule::in([JobPurchases::EXPENSE, JobPurchases::INVOICE, JobPurchases::COST]);
        $data = $request->validate([
            'type' => ['required', $types], 'id' => ['required', 'integer'],
            'keep_type' => ['required', $types], 'keep_id' => ['required', 'integer'],
        ]);
        $purchases->removeDuplicate($job, $data['type'], (int) $data['id'], $data['keep_type'], (int) $data['keep_id'], $request->user());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('expenses.duplicate.removed')]);

        return back();
    }

    private function authorizeLine(Request $request, ServiceJob $job, BusinessExpense $expense, string $ability): void
    {
        abort_unless(JobExpenses::canSee($request->user(), $job), 403);
        abort_unless($expense->service_job_id === $job->id, 404);
        Gate::authorize($ability, $expense);
    }
}
