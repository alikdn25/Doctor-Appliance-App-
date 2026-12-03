<?php

namespace App\Http\Controllers\Jobs;

use App\Http\Controllers\Controller;
use App\Messaging\ReviewRequests;
use App\Models\GoogleProfile;
use App\Models\ServiceJob;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * "Request review" on a closed job (December 3 task): the same window as on the invoice (location, email, text), any
 * number of times; every send is kept in the history with its link clicks.
 */
class JobReviewRequestController extends Controller
{
    public function __invoke(Request $request, ServiceJob $job, ReviewRequests $reviews): RedirectResponse
    {
        Gate::authorize('work', $job);
        abort_unless(self::closed($job) && $job->customer !== null, 422);

        $data = $request->validate([
            'google_profile_id' => ['required', 'integer', Rule::exists('google_profiles', 'id')->where('company_id', currentCompany()->id)],
            'email' => ['required', 'email', 'max:255'],
            'text' => ['nullable', 'string', 'max:1000'],
        ], [], ['google_profile_id' => __('reviews.prompt.location'), 'email' => __('reviews.prompt.email'), 'text' => __('reviews.prompt.text')]);

        $reviews->sendForJob($job, $job->customer, GoogleProfile::query()->findOrFail($data['google_profile_id']), $data['email'], $request->user(), $data['text'] ?? null);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('reviews.prompt.sent', ['email' => $data['email']])]);

        return back();
    }

    /** A closed job: finished (closed) or in one of the billing statuses after the work. */
    public static function closed(ServiceJob $job): bool
    {
        return $job->closed_at !== null && ! $job->trashed();
    }
}
