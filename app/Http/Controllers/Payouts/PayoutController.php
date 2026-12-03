<?php

namespace App\Http\Controllers\Payouts;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\Locale\Currencies;
use App\Support\Payouts\TechnicianPayouts;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Team → technician → Payouts (Owner only) and the technician's own My earnings (view only).
 */
class PayoutController extends Controller
{
    public const METHODS = ['e_transfer', 'cash', 'cheque', 'bank_transfer', 'other'];

    public function show(Request $request, Membership $membership): Response
    {
        $technician = $this->technician($membership);
        [$from, $to] = $this->period($request);

        return Inertia::render('team/payouts', [
            'member' => ['id' => $membership->id, 'name' => $technician->name],
            'period' => ['from' => $from, 'to' => $to],
            'pending' => TechnicianPayouts::pending($technician, $from, $to),
            'history' => TechnicianPayouts::history($technician),
            'methods' => array_map(fn (string $m) => ['value' => $m, 'label' => __("payouts.methods.{$m}")], self::METHODS),
            'currency' => currentCompany()->currency,
            'today' => CarbonImmutable::now(currentCompany()->timezone)->toDateString(),
        ]);
    }

    public function share(Request $request, Membership $membership, ServiceJob $job): RedirectResponse
    {
        $technician = $this->technician($membership);
        abort_unless(ServiceJob::query()->assignedTo($technician)->whereKey($job->id)->exists(), 404);

        $data = $request->validate([
            'share_type' => ['required', Rule::in(['percent', 'amount'])],
            'share_value' => ['nullable', 'numeric', 'min:0', $request->input('share_type') === 'percent' ? 'max:100' : 'max:10000000'],
        ]);

        TechnicianPayouts::setShare($technician, $job, $data['share_type'], isset($data['share_value']) ? (string) $data['share_value'] : null);

        return back();
    }

    public function store(Request $request, Membership $membership): RedirectResponse
    {
        $technician = $this->technician($membership);
        $data = $request->validate([
            'job_ids' => ['required', 'array', 'min:1'],
            'job_ids.*' => ['integer'],
            'paid_on' => ['required', 'date'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'method' => ['required', Rule::in(self::METHODS)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        TechnicianPayouts::payOut(
            $technician,
            $request->user(),
            array_map('intval', $data['job_ids']),
            $data['paid_on'],
            isset($data['amount']) ? Currencies::toMinor((string) $data['amount'], currentCompany()->currency) : null,
            $data['method'],
            $data['from'] ?? null,
            $data['to'] ?? null,
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('payouts.paid_out_done')]);

        return back();
    }

    /**
     * My earnings: the technician's own jobs, shares, status and payouts. View only.
     */
    public function earnings(Request $request): Response
    {
        abort_unless($request->user()->hasRole(UserRole::Technician), 403);

        return Inertia::render('team/earnings', TechnicianPayouts::earnings($request->user()));
    }

    private function technician(Membership $membership): User
    {
        Gate::authorize('managePayouts');
        abort_unless($membership->role === UserRole::Technician, 404);

        return $membership->user;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function period(Request $request): array
    {
        [$from, $to] = TechnicianPayouts::currentWeek();
        $validated = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']]);

        return [$validated['from'] ?? $from, $validated['to'] ?? $to];
    }
}
