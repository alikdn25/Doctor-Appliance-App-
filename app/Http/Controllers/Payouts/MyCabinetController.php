<?php

namespace App\Http\Controllers\Payouts;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\User;
use App\Support\Payouts\TechnicianCabinet;
use App\Support\Payouts\TechnicianLedger;
use App\Support\Payouts\TechnicianStats;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * My cabinet (December 24 task): the technician's own money, jobs to close and statistics. View only.
 */
class MyCabinetController extends Controller
{
    public function show(Request $request): Response
    {
        $membership = self::own($request->user());
        $ledger = new TechnicianLedger($membership);
        $records = TechnicianStats::records($ledger->rows());

        return Inertia::render('cabinet/mine', [
            'cabinet' => TechnicianCabinet::view($ledger),
            // A new record: a short congratulation, once.
            'newRecords' => TechnicianStats::fresh($records, $membership),
            'recordsToSee' => $membership->payout_records === null || TechnicianStats::seen($records, $membership) != $membership->payout_records,
        ]);
    }

    public function needToClose(Request $request): Response
    {
        return Inertia::render('cabinet/need-to-close', [
            'jobs' => TechnicianCabinet::needToClose((new TechnicianLedger(self::own($request->user()), unpaidOnly: true))->rows()),
            'stamp' => str()->random(12),
            'back' => route('cabinet.index'),
            'name' => null,
        ]);
    }

    /**
     * The records on the screen were seen: they are not congratulated again.
     */
    public function recordsSeen(Request $request): HttpResponse
    {
        $membership = self::own($request->user());
        $records = TechnicianStats::records((new TechnicianLedger($membership))->rows());
        $membership->forceFill(['payout_records' => TechnicianStats::seen($records, $membership)])->save();

        return response()->noContent();
    }

    /**
     * The result for the card on Today; null for everyone who is not a technician.
     *
     * @return array{electronic: string, owes: string}|null
     */
    public static function today(User $user): ?array
    {
        return $user->hasRole(UserRole::Technician) ? TechnicianCabinet::today(self::own($user)) : null;
    }

    private static function own(User $user): Membership
    {
        abort_unless($user->hasRole(UserRole::Technician), 403);

        return Membership::query()->where('user_id', $user->id)->firstOrFail();
    }
}
