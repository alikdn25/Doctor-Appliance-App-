<?php

namespace App\Http\Controllers\Jobs;

use App\Http\Controllers\Controller;
use App\Models\ServiceJob;
use App\Support\Billing\BillTo;
use App\Support\Jobs\JobPayer;
use App\Support\Ui\SavedToast;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * "Bill to" of a job (December 23 task): "+ Add landlord or company" on the job page, and "Add landlord", "Add
 * company" or "Bill the tenant" before a document is sent. People who work on the job may set it too: the invoice is
 * often sent on site.
 */
class JobPayerController extends Controller
{
    public function __invoke(Request $request, ServiceJob $job): RedirectResponse
    {
        Gate::any(['update', 'work'], $job) || abort(403);
        $data = $request->validate(JobPayer::rules(), [], JobPayer::attributes());

        JobPayer::save($job, $data['customer_role'] ?? null, $data['bill_to'] ?? null);
        SavedToast::flash(route('jobs.show', $job), __('jobs.payer.saved'));

        return back();
    }

    /**
     * Saved companies for "Company" in the booking forms, Edit job and on the job page.
     */
    public function companies(): JsonResponse
    {
        Gate::any(['create', 'viewAny'], ServiceJob::class) || abort(403);

        return response()->json(['companies' => BillTo::options()]);
    }
}
