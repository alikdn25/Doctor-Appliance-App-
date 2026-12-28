<?php

namespace App\Support\Payouts;

use App\Enums\UserRole;
use App\Models\CashMovement;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use App\Support\Billing\CashOnHand;
use App\Support\Tenancy\CurrentCompany;

/**
 * Once, for the cash handed over and taken off payouts before December 28: writes down the jobs it came from. The cash the
 * technician had to hand over goes first, the oldest jobs first. No amount changes.
 */
class CashParts
{
    public static function record(): void
    {
        $companies = CashMovement::withoutCompanyScope()->whereIn('type', [CashMovement::DEPOSIT, CashMovement::OFFSET])
            ->whereDoesntHave('parts', fn ($q) => $q->withoutGlobalScopes())->distinct()->pluck('company_id');

        foreach (Company::withoutGlobalScopes()->whereKey($companies)->get() as $company) {
            app(CurrentCompany::class)->runAs($company, function () {
                $holders = CashMovement::query()->whereIn('type', [CashMovement::DEPOSIT, CashMovement::OFFSET])->distinct()->pluck('user_id');

                foreach (User::withoutGlobalScopes()->whereKey($holders)->get() as $holder) {
                    self::recordFor($holder);
                }
            });
        }
    }

    private static function recordFor(User $holder): void
    {
        $membership = Membership::query()->where('user_id', $holder->id)->where('role', UserRole::Technician->value)->first();
        $keeps = $membership === null ? [] : (new TechnicianLedger($membership, unpaidOnly: true))->rows()->pluck('keep_limit', 'job.id')->all();

        foreach ((new CashOnHand($holder, $keeps))->unrecorded() as $movementId => $parts) {
            CashMovement::query()->findOrFail($movementId)->parts()->createMany($parts);
        }
    }
}
