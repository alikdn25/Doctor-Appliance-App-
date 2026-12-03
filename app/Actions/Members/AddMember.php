<?php

namespace App\Actions\Members;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use App\Notifications\AddedToCompany;
use App\Notifications\MemberInvited;
use App\Services\AuditLogger;
use App\Support\AccountEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

/**
 * Adds a person to a company. Emails are unique platform-wide: an existing user
 * simply gets a new membership; a new user is created and invited to set a password.
 * Must run in the context of $company (CurrentCompany).
 */
class AddMember
{
    public function __construct(
        private readonly SyncMemberBrands $syncBrands,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<int>  $brandIds
     */
    public function handle(Company $company, string $name, string $email, UserRole $role, array $brandIds = [], ?string $initialPassword = null, ?string $phone = null): Membership
    {
        $email = Str::lower(trim($email));

        // Technicians get the password the Owner typed (no invitation; they never set or change it themselves).
        $ownerSetsPassword = $role === UserRole::Technician && filled($initialPassword);

        return DB::transaction(function () use ($company, $name, $email, $role, $brandIds, $initialPassword, $phone, $ownerSetsPassword) {
            $user = User::withTrashed()->where('email', $email)->first();

            if ($user?->isSuperAdmin() && ! ($user->id === auth()->id() && $role === UserRole::Owner)) {
                throw ValidationException::withMessages(['email' => __('team.errors.super_admin')]);
            }

            if ($user !== null && $user->membershipFor($company) !== null) {
                throw ValidationException::withMessages(['email' => __('team.errors.already_member')]);
            }

            $isNew = $user === null;

            if ($isNew) {
                if (! AccountEmail::deliveryEnabled() || $ownerSetsPassword) {
                    validator(['password' => $initialPassword], ['password' => ['required', 'string', PasswordRule::defaults()]])->validate();
                }
                $user = User::create([
                    'name' => $name,
                    'email' => $email,
                    'phone' => $phone,
                    'password' => AccountEmail::deliveryEnabled() && ! $ownerSetsPassword ? Str::password(32) : $initialPassword,
                ]);
                if ($ownerSetsPassword) {
                    // The Owner vouches for the login; there is no email step for technicians.
                    $user->forceFill(['email_verified_at' => now()])->save();
                }
            } elseif ($user->trashed()) {
                $user->restore();
            }

            $membership = Membership::create([
                'company_id' => $company->id,
                'user_id' => $user->id,
                'role' => $role,
                'is_active' => true,
            ]);

            $this->syncBrands->handle($membership, $brandIds);

            // The first person added next to the Owner switches the company to "with a team".
            if ($company->works_alone && Membership::withoutCompanyScope()->where('company_id', $company->id)->where('is_active', true)->count() > 1) {
                $company->forceFill(['works_alone' => false])->save();
            }

            $this->audit->record('member.added', $membership, [
                'user_id' => $user->id,
                'email' => $user->email,
                'role' => $role->value,
            ], $company->id);

            DB::afterCommit(function () use ($user, $company, $isNew, $ownerSetsPassword) {
                if (! AccountEmail::deliveryEnabled() || ($isNew && $ownerSetsPassword)) {
                    return;
                }
                $isNew
                    ? $user->notify(new MemberInvited($company->name, Password::broker()->createToken($user)))
                    : $user->notify(new AddedToCompany($company->name));
            });

            return $membership;
        });
    }
}
