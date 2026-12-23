<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Messaging\ReviewRequests;
use App\Models\GoogleProfile;
use App\Models\Invoice;
use App\Support\Jobs\JobPayer;
use App\Support\Messaging\SendTargets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * "Send Google Review request?" after an invoice is sent or paid (SPEC §8): the review link of the chosen location
 * goes to the customer by email only (owner's task of November 22), with the text as edited for this customer and the
 * review block with the company's picture. An email typed here is kept on the customer. Everyone who can send the
 * invoice can send it.
 */
class InvoiceReviewRequestController extends Controller
{
    public function __invoke(Request $request, Invoice $invoice, ReviewRequests $reviews): RedirectResponse
    {
        Gate::authorize('view', $invoice);
        abort_if($invoice->isVoid(), 422);

        JobPayer::required($invoice->job);
        $data = $request->validate([
            'google_profile_id' => ['required', 'integer', Rule::exists('google_profiles', 'id')->where('company_id', currentCompany()->id)],
            'text' => ['nullable', 'string', 'max:1000'],
        ], [], ['google_profile_id' => __('reviews.prompt.location'), 'text' => __('reviews.prompt.text')]);
        // The ticked emails and / or SMS (December 5 task); older screens send one "email".
        $targets = SendTargets::read($request);

        $invoice->loadMissing(['customer', 'job']);
        abort_if($invoice->customer === null || $invoice->job === null, 422);
        $sms = $reviews->deliver($invoice->job, $invoice->customer, GoogleProfile::query()->findOrFail($data['google_profile_id']), $targets, $request->user(), $data['text'] ?? null, $invoice);

        Inertia::flash('toast', SendTargets::toast('reviews.prompt.sent', [], $targets, $sms));

        return back();
    }
}
