<?php

namespace App\Http\Controllers\Jobs;

use App\Http\Controllers\Controller;
use App\Messaging\ReviewRequests;
use App\Models\GoogleProfile;
use App\Models\ServiceJob;
use App\Support\Jobs\JobPayer;
use App\Support\Messaging\SendTargets;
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

        JobPayer::required($job);
        $data = $request->validate([
            'google_profile_id' => ['required', 'integer', Rule::exists('google_profiles', 'id')->where('company_id', currentCompany()->id)],
            'text' => ['nullable', 'string', 'max:1000'],
        ], [], ['google_profile_id' => __('reviews.prompt.location'), 'text' => __('reviews.prompt.text')]);
        // The ticked emails and / or SMS (December 5 task); older screens send one "email".
        $targets = SendTargets::read($request);

        $sms = $reviews->deliver($job, JobPayer::customer($job) ?? $job->customer, GoogleProfile::query()->findOrFail($data['google_profile_id']), $targets, $request->user(), $data['text'] ?? null);

        Inertia::flash('toast', SendTargets::toast('reviews.prompt.sent', [], $targets, $sms));

        return back();
    }

    /** A closed job: finished (closed) or in one of the billing statuses after the work. */
    public static function closed(ServiceJob $job): bool
    {
        return $job->closed_at !== null && ! $job->trashed();
    }
}
