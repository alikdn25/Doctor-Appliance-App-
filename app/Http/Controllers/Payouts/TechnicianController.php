<?php

namespace App\Http\Controllers\Payouts;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Services\AuditLogger;
use App\Support\Billing\MoneyInput;
use App\Support\Payouts\TechnicianCabinet;
use App\Support\Payouts\TechnicianLedger;
use App\Support\Payouts\TechnicianPayouts;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * More → Technicians (Owner only, December 24 task): what is to be paid to each technician, and each one's cabinet with
 * Overview (what the technician sees, and "Share, %"), Jobs and Payouts.
 */
class TechnicianController extends Controller
{
    public const TABS = ['overview', 'jobs', 'payouts'];

    public function index(): Response
    {
        Gate::authorize('managePayouts');

        $cards = Membership::query()->where('role', UserRole::Technician->value)->with('user')->get()
            ->sortBy(fn (Membership $m) => mb_strtolower($m->user->name))
            ->map(fn (Membership $m) => TechnicianCabinet::card($m))
            // Left the team: only while money is still owed, expected or in their hands.
            ->filter(fn (array $card) => $card['is_active'] || $card['due'] > 0 || $card['waiting_count'] > 0 || $card['open'])
            ->sortByDesc('is_active')->values();

        return Inertia::render('cabinet/technicians', [
            'total' => TechnicianCabinet::money((int) $cards->sum('due')),
            'technicians' => $cards,
        ]);
    }

    public function show(Request $request, Membership $membership): Response
    {
        self::authorizeTechnician($membership);
        $ledger = new TechnicianLedger($membership);
        $tab = (string) $request->query('tab');

        return Inertia::render('cabinet/technician', [
            'member' => [
                'id' => $membership->id,
                'name' => $membership->user->name,
                'percent' => TechnicianCabinet::percent($membership),
                'can_edit_jobs' => $membership->can_edit_jobs,
                'can_book_jobs' => $membership->can_book_jobs,
            ],
            'tab' => in_array($tab, self::TABS, true) ? $tab : 'overview',
            'cabinet' => TechnicianCabinet::view($ledger, forOwner: true),
            'handedOver' => TechnicianCabinet::handedOver($membership),
            'jobs' => TechnicianCabinet::ownerJobs($ledger),
            'payables' => TechnicianCabinet::payables($ledger),
            'methods' => array_map(fn (string $m) => ['value' => $m, 'label' => __("payouts.methods.{$m}")], PayoutController::METHODS),
            'today' => CarbonImmutable::now(currentCompany()->timezone)->toDateString(),
        ]);
    }

    public function needToClose(Membership $membership): Response
    {
        self::authorizeTechnician($membership);

        return Inertia::render('cabinet/need-to-close', [
            'jobs' => TechnicianCabinet::needToClose((new TechnicianLedger($membership, unpaidOnly: true))->rows()),
            'stamp' => str()->random(12),
            'back' => route('technicians.show', $membership),
            'name' => $membership->user->name,
        ]);
    }

    public function percent(Request $request, Membership $membership): RedirectResponse
    {
        self::authorizeTechnician($membership);
        $request->replace(MoneyInput::cleanPaths($request->input(), ['percent']));
        $data = $request->validate(['percent' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100']], [], ['percent' => __('cabinet.percent.label')]);

        TechnicianPayouts::setPercent($membership, isset($data['percent']) ? (string) $data['percent'] : null);
        $this->saved($membership, __('cabinet.percent.saved'));

        return back();
    }

    /** "Can edit jobs" (December 28 task): whether this technician may correct the jobs they are on. */
    public function editJobs(Request $request, Membership $membership, AuditLogger $audit): RedirectResponse
    {
        self::authorizeTechnician($membership);
        $allowed = $request->validate(['can_edit_jobs' => ['required', 'boolean']])['can_edit_jobs'];

        if ($membership->can_edit_jobs !== (bool) $allowed) {
            $audit->record('member.updated', $membership->user, ['old' => ['can_edit_jobs' => $membership->can_edit_jobs], 'new' => ['can_edit_jobs' => (bool) $allowed], 'label' => $membership->user->name]);
            $membership->forceFill(['can_edit_jobs' => (bool) $allowed])->save();
        }

        return back();
    }

    public function applyPercent(Membership $membership): RedirectResponse
    {
        self::authorizeTechnician($membership);
        TechnicianPayouts::applyToUnpaid($membership);
        $this->saved($membership, __('cabinet.percent.applied'));

        return back();
    }

    /** Saved; shared jobs where the shares together pass 100% are pointed out, never refused. */
    private function saved(Membership $membership, string $message): void
    {
        $rows = (new TechnicianLedger($membership->refresh(), unpaidOnly: true))->rows()->reject(fn (array $row) => $row['share_paid']);
        $over = TechnicianPayouts::overShared($rows->mapWithKeys(fn (array $row) => [$row['job']->id => $row['profit']])->all());

        Inertia::flash('toast', $over === []
            ? ['type' => 'success', 'message' => $message]
            : ['type' => 'warning', 'message' => $message, 'description' => __('cabinet.over.jobs', ['numbers' => $rows->whereIn('job.id', array_keys($over))->map(fn (array $row) => $row['job']->displayNumber())->take(5)->implode(', ')])]);
    }

    public static function authorizeTechnician(Membership $membership): void
    {
        Gate::authorize('managePayouts');
        abort_unless($membership->role === UserRole::Technician, 404);
    }
}
