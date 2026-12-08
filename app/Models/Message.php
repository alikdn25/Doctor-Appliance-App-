<?php

namespace App\Models;

use App\Enums\MessageKind;
use App\Enums\UserRole;
use App\Messaging\SmsThreads;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One message to or from a customer: an SMS (sent by the platform or received), an email, or an SMS opened on a
 * technician's phone. Shown on the customer and job timelines.
 *
 * @property int $id
 * @property int $company_id
 * @property int|null $customer_id
 * @property int|null $service_job_id
 * @property string $direction outbound or inbound
 * @property string $channel sms, email or technician_phone
 * @property MessageKind $kind
 * @property string|null $to
 * @property string|null $from
 * @property string $body
 * @property string $status scheduled, sending, sent, delivered, failed, blocked, received or opened
 * @property string|null $status_reason
 * @property string|null $provider_message_id
 * @property Carbon|null $send_after
 * @property Carbon|null $sent_at
 * @property int|null $user_id
 * @property array<string, mixed>|null $ai_triage What the AI read from an incoming text (SmsTriage)
 * @property list<array{path: string, media_type: string}>|null $media MMS photos (private files)
 * @property bool $no_reply_expected "Not waiting for a reply" on one of our texts
 * @property bool $to_tenant A text to or from the tenant of the job's address (the customer is the landlord)
 * @property Carbon|null $created_at
 * @property-read Customer|null $customer
 * @property-read ServiceJob|null $job
 * @property-read User|null $user
 */
class Message extends Model
{
    use BelongsToCompany;

    public const OUTBOUND = 'outbound';

    public const INBOUND = 'inbound';

    public const SMS = 'sms';

    public const EMAIL = 'email';

    public const TECHNICIAN_PHONE = 'technician_phone';

    protected $fillable = [
        'customer_id', 'service_job_id', 'direction', 'channel', 'kind', 'to', 'from', 'body',
        'status', 'status_reason', 'provider_message_id', 'send_after', 'sent_at', 'user_id', 'ai_triage', 'media',
        'no_reply_expected', 'to_tenant',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => MessageKind::class,
            'send_after' => 'datetime',
            'sent_at' => 'datetime',
            'ai_triage' => 'array',
            'media' => 'array',
            'no_reply_expected' => 'boolean',
            'to_tenant' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // A person texted this number: the wait for a reply (and its reminders) ends. Texts the app sends by
        // itself (no user) never count as a reply.
        static::created(function (Message $message) {
            if ($message->direction === self::OUTBOUND && $message->user_id !== null && $message->to !== null
                && in_array($message->channel, [self::SMS, self::TECHNICIAN_PHONE], true)) {
                SmsThreads::answered($message->to, (int) $message->company_id);
                // A text a person typed starts the wait for the customer's answer ("customer is quiet").
                SmsThreads::waitForCustomer($message);
            }
        });
    }

    /** Correspondence follows job visibility; unassigned conversations belong to the office. */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where(function (Builder $query) use ($user) {
            $query->whereIn('service_job_id', ServiceJob::query()->withTrashed()->visibleTo($user)->select('id'));
            if ($user->hasRole(UserRole::Owner, UserRole::Admin)) {
                $query->orWhereNull('service_job_id');
            }
            // Sales: texts with their own customers only.
            if ($user->hasRole(UserRole::Sales)) {
                $query->orWhere(fn (Builder $q) => $q->whereNull('service_job_id')
                    ->whereIn('customer_id', Customer::query()->ownedBySales($user)->select('customers.id')));
            }
        });
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    /**
     * @return BelongsTo<ServiceJob, $this>
     */
    public function job(): BelongsTo
    {
        return $this->belongsTo(ServiceJob::class, 'service_job_id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
