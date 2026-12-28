<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Models\Concerns\BelongsToCompany;
use Database\Factories\MembershipFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A user's membership in a company. Carries the role.
 *
 * @property int $id
 * @property int $company_id
 * @property int $user_id
 * @property UserRole $role
 * @property bool $is_active
 * @property bool $shows_in_calendar
 * @property bool $can_edit_jobs A technician may correct the jobs they are on (Owner sets it)
 * @property bool $can_book_jobs A technician may book jobs for themselves (Owner and Admin set it, off by default)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property bool $morning_summary_enabled
 * @property string $morning_summary_time HH:MM, company time
 * @property Carbon|null $morning_summary_sent_on
 * @property Carbon|null $day_route_drafted_on
 * @property string|null $payout_share_percent "Share, %" of a technician: Owner only, never sent to anybody else
 * @property array<string, array{key: string, amount: int}>|null $payout_records Records already congratulated
 * @property-read User $user
 * @property-read Company $company
 */
class Membership extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<MembershipFactory> */
    use HasFactory;

    protected $table = 'company_user';

    protected $fillable = ['company_id', 'user_id', 'role', 'is_active', 'trip_start_address', 'shows_in_calendar', 'morning_summary_enabled', 'morning_summary_time', 'today_panes'];

    protected $attributes = [
        'is_active' => true,
        'can_edit_jobs' => true,
        'can_book_jobs' => false,
    ];

    protected $hidden = ['payout_share_percent', 'payout_records'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => UserRole::class,
            'is_active' => 'boolean',
            'shows_in_calendar' => 'boolean',
            'can_edit_jobs' => 'boolean',
            'can_book_jobs' => 'boolean',
            'morning_summary_enabled' => 'boolean',
            'morning_summary_sent_on' => 'date:Y-m-d',
            'day_route_drafted_on' => 'date:Y-m-d',
            'payout_records' => 'array',
        ];
    }

    protected static function booted(): void
    {
        // People who go on calls (Owners and Technicians) are offered as the technician when booking, unless set.
        static::creating(function (Membership $membership) {
            if (! array_key_exists('shows_in_calendar', $membership->getAttributes())) {
                $membership->shows_in_calendar = in_array($membership->role, [UserRole::Owner, UserRole::Technician], true);
            }
        });

        // A technician always goes on calls (December 3 task): always in the calendar and offered when booking.
        static::saving(function (Membership $membership) {
            if ($membership->role === UserRole::Technician) {
                $membership->shows_in_calendar = true;
            }
        });

        // More than one active person: the company no longer works alone (December 23 task), whoever added them.
        static::saved(function (Membership $membership) {
            if ($membership->is_active && self::withoutCompanyScope()->where('company_id', $membership->company_id)->where('is_active', true)->count() > 1) {
                Company::query()->whereKey($membership->company_id)->where('works_alone', true)->update(['works_alone' => false]);
            }
        });
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Active members who can be assigned to job visits (Owners and Admins go on calls too).
     *
     * @param  Builder<Membership>  $query
     */
    public function scopeAssignable(Builder $query): void
    {
        $query->where('is_active', true)
            ->whereIn('role', [UserRole::Owner->value, UserRole::Admin->value, UserRole::Technician->value]);
    }

    /**
     * Assignable members who go on calls ("Shows in calendar"): the technicians offered when booking.
     *
     * @param  Builder<Membership>  $query
     */
    public function scopeInCalendar(Builder $query): void
    {
        $query->assignable()->where('shows_in_calendar', true);
    }
}
