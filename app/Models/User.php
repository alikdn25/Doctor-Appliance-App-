<?php

namespace App\Models;

use App\Enums\CompanyStatus;
use App\Enums\UserRole;
use App\Models\Scopes\CompanyScope;
use App\Notifications\VerifyEmail;
use App\Support\AccountEmail;
use App\Support\Tenancy\CurrentCompany;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * Users are global (not tenant-owned). Access to companies goes through
 * memberships (company_user), which carry the role.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $phone
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property bool $is_super_admin
 * @property bool $is_active
 * @property bool $is_bot The website booking bot's user: never signs in to the app
 * @property string|null $menu_mode "field" or "office" bottom menu (UX-REDESIGN §22); null = the role's default
 * @property int|null $current_company_id
 * @property Carbon|null $last_login_at
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'phone', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SoftDeletes, TwoFactorAuthenticatable;

    protected $attributes = [
        'is_super_admin' => false,
        'is_active' => true,
    ];

    public function sendEmailVerificationNotification(): void
    {
        if (! AccountEmail::deliveryEnabled()) {
            return;
        }

        $this->notify(new VerifyEmail);
        Cache::put($this->verificationDeliveryKey(), true, now()->addMinutes(15));
    }

    public function verificationDeliveryKey(): string
    {
        return 'account-verification-sent:'.$this->id.':'.sha1($this->email);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'is_super_admin' => 'boolean',
            'is_active' => 'boolean',
            'is_bot' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }

    /**
     * Emails are unique platform-wide and compared case-insensitively.
     *
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::set(fn (string $value) => mb_strtolower(trim($value)));
    }

    /**
     * All memberships of this user across companies. A user's own memberships
     * are always visible to them, so the tenant scope is lifted here.
     *
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class)->withoutGlobalScope(CompanyScope::class);
    }

    /**
     * @return BelongsToMany<Company, $this>
     */
    public function companies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class)
            ->withPivot(['id', 'role', 'is_active'])
            ->withTimestamps();
    }

    /**
     * Companies this user can currently work in (active membership, active company).
     *
     * @return Collection<int, Company>
     */
    public function accessibleCompanies(): Collection
    {
        return $this->companies()
            ->wherePivot('is_active', true)
            ->where('companies.status', CompanyStatus::Active->value)
            ->orderBy('companies.name')
            ->get();
    }

    /**
     * Brands this user is limited to in the current company. Empty means all brands.
     *
     * @return BelongsToMany<Brand, $this>
     */
    public function brands(): BelongsToMany
    {
        return $this->belongsToMany(Brand::class)->withTimestamps();
    }

    /**
     * IDs of the brands this user is limited to in the current company. Empty means all brands.
     *
     * @return list<int>
     */
    public function limitedBrandIds(): array
    {
        // A soft-deleted brand must not turn a restricted membership into access to every brand.
        return $this->brands()->withTrashed()->pluck('brands.id')->map(fn ($id) => (int) $id)->all();
    }

    public function membershipFor(Company|int|null $company): ?Membership
    {
        if ($company === null) {
            return null;
        }

        $companyId = $company instanceof Company ? $company->id : $company;

        return $this->memberships()->where('company_id', $companyId)->first();
    }

    /**
     * The membership for the company of the current request (cached per request).
     */
    public function currentMembership(): ?Membership
    {
        $companyId = app(CurrentCompany::class)->id();

        if ($companyId === null) {
            return null;
        }

        $cached = $this->relationLoaded('currentMembership') ? $this->getRelation('currentMembership') : null;

        if ($cached instanceof Membership && $cached->company_id === $companyId) {
            return $cached;
        }

        $membership = $this->memberships()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->first();

        $this->setRelation('currentMembership', $membership);

        return $membership;
    }

    public function currentRole(): ?UserRole
    {
        return $this->currentMembership()?->role;
    }

    /**
     * The bottom menu this person uses (UX-REDESIGN §22): Field (works on calls) or Office (runs the team). Only the
     * office roles can choose; everybody else works in the field. Office is the default for Owners and Admins.
     */
    public function menuMode(): string
    {
        if (! $this->canChooseMenu()) {
            return 'field';
        }

        return in_array($this->menu_mode, ['field', 'office'], true) ? $this->menu_mode : 'office';
    }

    public function canChooseMenu(): bool
    {
        return $this->hasRole(UserRole::Owner, UserRole::Admin);
    }

    /**
     * Technicians never change their own password (no Change password, no "Forgot password"): the Owner sets it and
     * resets it in Team. True when every active membership of the person is a Technician one.
     */
    public function passwordManagedByOwner(): bool
    {
        $roles = $this->memberships()->where('is_active', true)->pluck('role')
            ->map(fn ($role) => $role instanceof UserRole ? $role : UserRole::from($role));

        return $roles->isNotEmpty() && $roles->every(fn (UserRole $role) => $role === UserRole::Technician);
    }

    /**
     * No reset link for people whose password the Owner manages.
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        if ($this->passwordManagedByOwner()) {
            return;
        }

        parent::sendPasswordResetNotification($token);
    }

    public function hasRole(UserRole ...$roles): bool
    {
        $role = $this->currentRole();

        return $role !== null && in_array($role, $roles, true);
    }

    public function isSuperAdmin(): bool
    {
        return $this->is_super_admin;
    }

    /**
     * @param  Builder<User>  $query
     */
    public function scopeSuperAdmins(Builder $query): void
    {
        $query->where('is_super_admin', true);
    }
}
