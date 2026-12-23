<?php

namespace App\Http\Controllers\Payouts;

use App\Http\Controllers\Controller;
use App\Models\ServiceJob;
use App\Support\Billing\MoneyInput;
use App\Support\Locale\Currencies;
use App\Support\Payouts\ReviewBonuses;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * "Review received" on a closed job (Owner only): date, bonus and note, all optional; on a shared job who gets it and
 * how much. Can be changed or removed until it is paid out.
 */
class ReviewReceivedController extends Controller
{
    public function update(Request $request, ServiceJob $job): RedirectResponse
    {
        Gate::authorize('managePayouts');
        abort_unless(ReviewBonuses::allowed($job), 404);

        $request->replace(MoneyInput::cleanPaths($request->input(), ['people.*.amount']));
        $data = $request->validate([
            'received_on' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:2000'],
            'people' => ['present', 'array', 'max:20'],
            'people.*.user_id' => ['required', 'integer'],
            'people.*.amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
        ], [], ['people.*.amount' => __('cabinet.review.bonus')]);

        ReviewBonuses::save($job, $request->user(), $data['received_on'] ?? null, $data['note'] ?? null,
            collect($data['people'])->mapWithKeys(fn (array $person) => [
                (int) $person['user_id'] => isset($person['amount']) ? Currencies::toMinor((string) $person['amount'], currentCompany()->currency) : null,
            ])->all());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('cabinet.review.saved')]);

        return back();
    }

    public function destroy(Request $request, ServiceJob $job): RedirectResponse
    {
        Gate::authorize('managePayouts');
        ReviewBonuses::save($job, $request->user(), null, null, []);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('cabinet.review.removed')]);

        return back();
    }
}
