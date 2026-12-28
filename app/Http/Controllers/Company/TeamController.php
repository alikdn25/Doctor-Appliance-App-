<?php

namespace App\Http\Controllers\Company;

use App\Actions\Members\AddMember;
use App\Actions\Members\RemoveMember;
use App\Actions\Members\UpdateMember;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Company\MemberRequest;
use App\Models\Brand;
use App\Models\Membership;
use App\Notifications\MemberInvited;
use App\Services\AuditLogger;
use App\Support\AccountEmail;
use App\Support\PhoneNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TeamController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Membership::class);

        $company = currentCompany();

        // A never-used account is not necessarily an invitation. Only show the
        // badge while an invitation/reset token still awaits acceptance.
        $pendingEmails = DB::table(config('auth.passwords.'.config('auth.defaults.passwords').'.table'))
            ->whereIn('email', Membership::query()->with('user')->get()->pluck('user.email'))
            ->pluck('email')->all();

        $brandLinks = DB::table('brand_user')
            ->where('company_id', $company->id)
            ->get(['user_id', 'brand_id'])
            ->groupBy('user_id')
            ->map(fn ($rows) => $rows->pluck('brand_id')->all());

        $members = Membership::query()
            ->with('user')
            ->get()
            ->sortBy(fn (Membership $m) => mb_strtolower($m->user->name))
            ->values()
            ->map(fn (Membership $m) => [
                'id' => $m->id,
                'user_id' => $m->user_id,
                'name' => $m->user->name,
                'email' => $m->user->email,
                'phone' => $m->user->phone ? PhoneNumber::display($m->user->phone) : null,
                'role' => $m->role->value,
                'role_label' => $m->role->label(),
                'is_active' => $m->is_active,
                'shows_in_calendar' => $m->shows_in_calendar,
                'can_book_jobs' => $m->can_book_jobs,
                'brand_ids' => $brandLinks->get($m->user_id, []),
                'invitation_pending' => $m->user->last_login_at === null && in_array($m->user->email, $pendingEmails, true),
                'is_self' => $m->user_id === $request->user()->id,
                'can_manage' => $request->user()->can('update', $m),
                // Owner: Reset password of a technician, and the technician's Payouts.
                'can_reset_password' => $request->user()->hasRole(UserRole::Owner) && $m->role === UserRole::Technician && $m->user_id !== $request->user()->id,
                'can_view_payouts' => $request->user()->can('managePayouts') && $m->role === UserRole::Technician,
            ]);

        return Inertia::render('team/index', [
            'members' => $members,
            // Only the Owner adds people now: technicians get the password the Owner sets.
            'roles' => $request->user()->hasRole(UserRole::Owner) ? UserRole::assignableOptions() : [],
            'brands' => Brand::query()->orderBy('name')->get(['id', 'name']),
            'emailAvailable' => AccountEmail::deliveryEnabled(),
        ]);
    }

    public function store(MemberRequest $request, AddMember $addMember): RedirectResponse
    {
        $addMember->handle(
            currentCompany(),
            $request->validated('name'),
            $request->validated('email'),
            $request->role(),
            $request->brandIds(),
            $request->validated('password'),
            $request->phone(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('team.added')]);

        return to_route('team.index');
    }

    public function update(MemberRequest $request, Membership $membership, UpdateMember $update): RedirectResponse
    {
        $update->handle($membership, $request->role(), $request->boolean('is_active'), $request->brandIds());

        if ($request->has('shows_in_calendar')) {
            $membership->update(['shows_in_calendar' => $request->boolean('shows_in_calendar')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('team.updated')]);

        return to_route('team.index');
    }

    /** "Can book jobs" of a technician (December 29 task): the Owner and Admins. */
    public function bookJobs(Request $request, Membership $membership, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('update', $membership);
        abort_unless($membership->role === UserRole::Technician, 404);
        $allowed = (bool) $request->validate(['can_book_jobs' => ['required', 'boolean']])['can_book_jobs'];

        if ($membership->can_book_jobs !== $allowed) {
            $audit->record('member.updated', $membership->user, ['old' => ['can_book_jobs' => $membership->can_book_jobs], 'new' => ['can_book_jobs' => $allowed], 'label' => $membership->user->name]);
            $membership->forceFill(['can_book_jobs' => $allowed])->save();
        }

        return back();
    }

    public function destroy(Membership $membership, RemoveMember $remove): RedirectResponse
    {
        Gate::authorize('delete', $membership);

        $remove->handle($membership);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('team.removed')]);

        return to_route('team.index');
    }

    /**
     * The Owner sets a new password for a technician (technicians never change it themselves).
     */
    public function resetPassword(Request $request, Membership $membership): RedirectResponse
    {
        Gate::authorize('update', $membership);
        abort_unless($request->user()->hasRole(UserRole::Owner) && $membership->role === UserRole::Technician, 403);

        $data = $request->validate(['password' => ['required', 'string', 'confirmed', PasswordRule::defaults()]]);

        $user = $membership->user;
        $user->forceFill(['password' => $data['password'], 'email_verified_at' => $user->email_verified_at ?? now()])->save();
        // Signed in elsewhere with the old password: those sessions end.
        DB::table('sessions')->where('user_id', $user->id)->delete();
        Password::broker()->deleteToken($user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('team.password_reset_done', ['name' => $user->name])]);

        return to_route('team.index');
    }

    public function resendInvitation(Membership $membership): RedirectResponse
    {
        Gate::authorize('update', $membership);

        if (! AccountEmail::deliveryEnabled()) {
            throw ValidationException::withMessages(['member' => __('auth.email_unavailable')]);
        }

        $user = $membership->user;

        abort_if($user->last_login_at !== null, 422);

        $user->notify(new MemberInvited(currentCompany()->name, Password::broker()->createToken($user)));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('team.invitation_resent')]);

        return to_route('team.index');
    }
}
