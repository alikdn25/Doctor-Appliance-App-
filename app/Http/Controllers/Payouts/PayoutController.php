<?php

namespace App\Http\Controllers\Payouts;

use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\ServiceJob;
use App\Support\Billing\MoneyInput;
use App\Support\Locale\Currencies;
use App\Support\Payouts\TechnicianLedger;
use App\Support\Payouts\TechnicianPayouts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * The share of one job and "Paid out" (Owner only). The screens are in TechnicianController.
 */
class PayoutController extends Controller
{
    public const METHODS = ['e_transfer', 'cash', 'cheque', 'bank_transfer', 'other'];

    /** Team → Payouts opens the technician's cabinet on its Payouts tab. */
    public function show(Membership $membership): RedirectResponse
    {
        TechnicianController::authorizeTechnician($membership);

        return to_route('technicians.show', ['membership' => $membership, 'tab' => 'payouts']);
    }

    public function share(Request $request, Membership $membership, ServiceJob $job): RedirectResponse
    {
        TechnicianController::authorizeTechnician($membership);
        abort_unless(ServiceJob::query()->assignedTo($membership->user)->whereKey($job->id)->exists(), 404);

        $request->replace(MoneyInput::cleanPaths($request->input(), ['share_value']));
        $data = $request->validate([
            'share_type' => ['required', Rule::in(['percent', 'amount'])],
            'share_value' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', $request->input('share_type') === 'percent' ? 'max:100' : 'max:10000000'],
        ], [], ['share_value' => __('payouts.columns.share')]);

        TechnicianPayouts::setShare($membership, $job, $data['share_type'], isset($data['share_value']) ? (string) $data['share_value'] : null);

        $row = (new TechnicianLedger($membership, unpaidOnly: true))->rows()->firstWhere('job.id', $job->id);
        $over = $row === null ? [] : TechnicianPayouts::overShared([$job->id => $row['profit']]);
        if ($over !== []) {
            Inertia::flash('toast', ['type' => 'warning', 'message' => __('cabinet.over.job', ['number' => $job->number, 'percent' => $over[$job->id]])]);
        }

        return back();
    }

    public function store(Request $request, Membership $membership): RedirectResponse
    {
        TechnicianController::authorizeTechnician($membership);
        $request->replace(MoneyInput::cleanPaths($request->input(), ['amount']));
        $data = $request->validate([
            'job_ids' => ['present', 'array'],
            'job_ids.*' => ['integer'],
            'paid_on' => ['required', 'date'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'method' => ['required', Rule::in(self::METHODS)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            // The total on the screen (minor units) and the key of this tap.
            'expected' => ['nullable', 'integer'],
            'expected_transfer' => ['nullable', 'integer'],
            // "Deduct cash owed from the transfer", off by default.
            'deduct_cash' => ['nullable', 'boolean'],
            'request_key' => ['nullable', 'string', 'max:64'],
        ]);

        // A window opened before the two amounts counted the transfer another way.
        if ($request->has('expected_cash') && ! isset($data['expected_transfer'])) {
            throw ValidationException::withMessages(['amount' => __('cabinet.errors.changed')]);
        }

        TechnicianPayouts::payOut(
            $membership,
            $request->user(),
            array_map('intval', $data['job_ids']),
            $data['paid_on'],
            isset($data['amount']) ? Currencies::toMinor((string) $data['amount'], currentCompany()->currency) : null,
            $data['method'],
            $data['from'] ?? null,
            $data['to'] ?? null,
            $data['request_key'] ?? null,
            isset($data['expected']) ? (int) $data['expected'] : null,
            (bool) ($data['deduct_cash'] ?? false),
            isset($data['expected_transfer']) ? (int) $data['expected_transfer'] : null,
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('payouts.paid_out_done')]);

        return back();
    }
}
