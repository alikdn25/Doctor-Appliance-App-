<?php

namespace App\Messaging;

use App\Enums\JobStatus;
use App\Enums\MessageKind;
use App\Enums\SmsMode;
use App\Models\Customer;
use App\Models\CustomerPhone;
use App\Models\Message;
use App\Models\MessageRead;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\SmsThread;
use App\Models\User;
use App\Services\AI\Sms\NudgeWriter;
use App\Services\AI\Sms\SmsActions;
use App\Support\Jobs\JobPresenter;
use App\Support\Jobs\PossibleWarranty;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/** Conversations are grouped by the actual phone number, including unknown callers. */
class SmsInbox
{
    private const PEER = "CASE WHEN messages.direction = 'inbound' THEN messages.\"from\" ELSE messages.\"to\" END";

    public function __construct(private readonly Messenger $messenger) {}

    public static function messages(User $user): Builder
    {
        // Texts from the company number, and those opened on a technician's phone (shown, replies go to the phone).
        return Message::query()->visibleTo($user)->whereIn('channel', [Message::SMS, Message::TECHNICIAN_PHONE])
            ->whereRaw(self::PEER.' IS NOT NULL');
    }

    public static function unread(User $user): Builder
    {
        return self::messages($user)->where('direction', Message::INBOUND)
            ->whereNotIn('messages.id', MessageRead::query()->where('user_id', $user->id)->select('message_id'));
    }

    public static function unreadCount(User $user): int
    {
        return self::unread($user)->count();
    }

    public static function forPhone(User $user, string $phone): Builder
    {
        return self::messages($user)->whereRaw(self::PEER.' = ?', [$phone]);
    }

    /** Texts with this number that the user may not see (another brand's job): never open them as a new chat. */
    public static function hiddenFrom(User $user, string $phone): bool
    {
        return ! self::forPhone($user, $phone)->exists()
            && Message::query()->whereIn('channel', [Message::SMS, Message::TECHNICIAN_PHONE])->whereRaw(self::PEER.' = ?', [$phone])->exists();
    }

    /** A number no customer has and no earlier text links to a customer: it can be texted as it is. */
    public function unlinked(User $user, string $phone): bool
    {
        return self::forPhone($user, $phone)->whereNotNull('customer_id')->doesntExist()
            && CustomerPhone::query()->with('customer')->where('number_normalized', $phone)->get()
                ->filter(fn (CustomerPhone $phone) => $phone->customer !== null)->isEmpty();
    }

    public function threads(User $user, string $search, bool $unreadOnly): LengthAwarePaginator
    {
        $query = self::messages($user);
        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $matching = self::messages($user)->selectRaw(self::PEER)->where(function (Builder $query) use ($like) {
                $query->where('body', 'ilike', $like)->orWhereRaw(self::PEER.' ILIKE ?', [$like])
                    ->orWhereHas('customer', fn (Builder $customer) => $customer->where('display_name', 'ilike', $like));
            });
            // Filter whole conversations: retain their latest message and full unread count.
            $query->whereIn(DB::raw(self::PEER), $matching);
        }
        if ($unreadOnly) {
            $query->whereIn(DB::raw(self::PEER), self::unread($user)->selectRaw(self::PEER));
        }

        // Urgent conversations (the AI's red mark, until someone replies or presses Done) always come first.
        $urgent = 'BOOL_OR(EXISTS (SELECT 1 FROM sms_threads WHERE sms_threads.company_id = ? AND sms_threads.urgent AND sms_threads.phone = '.self::PEER.'))';
        $threads = $query->selectRaw(self::PEER.' AS phone, MAX(messages.id) AS latest_id')
            ->selectRaw("SUM(CASE WHEN direction = 'inbound' AND NOT EXISTS (SELECT 1 FROM message_reads WHERE message_reads.message_id = messages.id AND message_reads.user_id = ? AND message_reads.company_id = ?) THEN 1 ELSE 0 END) AS unread_count", [$user->id, currentCompany()->id])
            ->selectRaw($urgent.' AS urgent', [currentCompany()->id])
            ->groupByRaw(self::PEER)->orderByRaw($urgent.' DESC', [currentCompany()->id])->orderByRaw('MAX(messages.id) DESC')
            ->paginate(25)->withQueryString();
        $latest = self::messages($user)->with(['customer', 'user', 'job'])
            ->whereIn('id', $threads->getCollection()->pluck('latest_id'))->get()->keyBy('id');

        return $threads->through(function ($thread) use ($latest) {
            $message = $latest->get($thread->latest_id);

            return [
                'phone' => $thread->phone,
                // A tenant's chat says whose tenant it is.
                'customer_name' => $message->to_tenant && $message->customer !== null
                    ? __('messages.tenant_of', ['name' => $message->customer->display_name])
                    : $message->customer?->display_name,
                'preview' => mb_substr($message->body, 0, 160),
                'unread_count' => (int) $thread->unread_count,
                'urgent' => (bool) $thread->urgent,
                'latest' => MessagingPresenter::item($message),
            ];
        });
    }

    /**
     * The tenant behind a number that is no customer's (December 7 task): the address where it is the tenant phone,
     * its landlord (the customer) and the job there — the open one first, else the latest. Null when it is nobody's
     * tenant phone.
     *
     * @return array{property: Property, customer: Customer|null, job: ServiceJob|null, name: string|null}|null
     */
    public static function tenantOf(string $phone): ?array
    {
        $property = Property::query()->with('customer')->where('site_contact_phone', $phone)->latest('id')->first();

        if ($property === null || $property->customer === null) {
            return null;
        }

        $jobs = ServiceJob::query()->where('property_id', $property->id)->latest('id');
        $job = (clone $jobs)->whereNotIn('status', [JobStatus::Paid->value, JobStatus::Cancelled->value, JobStatus::Completed->value])->first()
            ?? $jobs->first();

        return ['property' => $property, 'customer' => $property->customer, 'job' => $job, 'name' => $property->site_contact_name];
    }

    /** "Tenant of {landlord}" for a tenant's number, null for anyone else. */
    public static function tenantLabel(string $phone): ?string
    {
        $tenant = self::tenantOf($phone);

        return $tenant === null ? null : (string) __('messages.tenant_of', ['name' => $tenant['customer']->display_name]);
    }

    /** Never guess between customers sharing a phone, or switch to their primary number. */
    public function recipient(User $user, string $phone): ?CustomerPhone
    {
        $customers = self::forPhone($user, $phone)->whereNotNull('customer_id')->select('customer_id');
        $phones = CustomerPhone::query()->with('customer')->where('number_normalized', $phone)
            ->get()->filter(fn (CustomerPhone $phone) => $phone->customer !== null);
        if ($phones->pluck('customer_id')->unique()->count() !== 1) {
            return null;
        }
        $recipient = $phones->first();

        return ! $customers->exists() || (clone $customers)->where('customer_id', $recipient->customer_id)->exists()
            ? $recipient : null;
    }

    public function job(User $user, string $phone, CustomerPhone $recipient): ?ServiceJob
    {
        $id = self::forPhone($user, $phone)->where('customer_id', $recipient->customer_id)
            ->whereNotNull('service_job_id')->latest('id')->value('service_job_id');

        return $id === null ? null : ServiceJob::query()->visibleTo($user)->find($id);
    }

    public function conversation(User $user, string $phone, bool $nudge = false): array
    {
        // A number without texts yet opens as a new, empty conversation.
        abort_if(self::hiddenFrom($user, $phone), 404);
        $recipient = $this->recipient($user, $phone);
        // The tenant of a customer's address: texted as the tenant, on the landlord's job.
        $tenant = $recipient === null ? self::tenantOf($phone) : null;
        $unlinked = $recipient === null && $tenant === null && $this->unlinked($user, $phone);
        $messages = self::forPhone($user, $phone)->with(['user', 'job'])->latest('id')
            ->paginate(50, ['*'], 'message_page')->withQueryString();
        $unreadIds = self::unread($user)->whereIn('id', $messages->getCollection()->pluck('id'))->pluck('id')->all();
        $blocked = match (true) {
            currentCompany()->sms_mode !== SmsMode::Automatic => __('messages.inbox.automatic_required'),
            $unlinked, $tenant !== null => $this->messenger->numberBlockedReason($phone),
            $recipient === null => __('messages.inbox.link_customer'),
            default => $this->messenger->smsBlockedReason($recipient->customer, $recipient),
        };

        $job = $recipient ? $this->job($user, $phone, $recipient) : ($tenant !== null ? $tenant['job'] : null);
        if ($tenant !== null && $job !== null && ! ServiceJob::query()->visibleTo($user)->whereKey($job->id)->exists()) {
            $job = null;
        }
        $thread = SmsThread::query()->where('phone', $phone)->first();
        $awaiting = $thread?->awaiting_since !== null;
        $lastInbound = self::forPhone($user, $phone)->where('direction', Message::INBOUND)->latest('id')->first();

        return [
            'phone' => $phone,
            'sms_mode' => currentCompany()->sms_mode->value,
            'customer' => $recipient ? $recipient->customer->only(['id', 'display_name'])
                : ($tenant !== null ? $tenant['customer']->only(['id', 'display_name']) : null),
            // "Tenant of {landlord}" (December 7 task): the number is the tenant's at the landlord's address.
            'tenant_of' => $tenant !== null ? __('messages.tenant_of', ['name' => $tenant['customer']->display_name]) : null,
            'tenant_name' => $tenant !== null ? $tenant['name'] : null,
            'job' => $job ? ['id' => $job->id, 'number' => $job->number] : null,
            'templates' => $recipient ? $this->templates($recipient->customer, $job, $user) : [],
            'blocked' => $blocked,
            'messages' => $messages->through(fn (Message $message) => self::item($message)),
            'unread_ids' => $unreadIds,
            // A reply is owed (reminders run until a reply or Done); the AI's draft goes into the reply box.
            'awaiting' => $awaiting,
            'urgent' => (bool) $thread?->urgent,
            'draft' => $awaiting ? ($lastInbound?->ai_triage['reply_draft'] ?? null)
                // "Text again" on a "customer is quiet" reminder: a short follow-up in the box (one tap to send).
                : ($nudge && $thread?->silent_since !== null ? app(NudgeWriter::class)->draft($thread, currentCompany(), $user) : null),
            // Our text that waits for the customer's answer ("customer is quiet").
            // Russian in the box becomes English before sending (Prices and answers).
            'translate' => currentCompany()->translate_to_english,
            'quiet_since' => $thread?->silent_since ? JobPresenter::iso($thread->silent_since) : null,
            'warranty' => $recipient ? PossibleWarranty::for($recipient->customer_id, currentCompany()) : null,
        ];
    }

    /**
     * Older messages of a conversation, loaded while scrolling up (newest first, like the first page).
     *
     * @return list<array<string, mixed>>
     */
    public function older(User $user, string $phone, int $beforeId): array
    {
        abort_if(self::hiddenFrom($user, $phone), 404);

        return self::forPhone($user, $phone)->with(['user', 'job'])->where('messages.id', '<', $beforeId)
            ->latest('id')->limit(50)->get()
            ->map(fn (Message $message) => self::item($message))->values()->all();
    }

    /**
     * A chat message with the AI card (incoming texts) and its MMS photos.
     *
     * @return array<string, mixed>
     */
    public static function item(Message $message): array
    {
        return [
            ...MessagingPresenter::item($message),
            'ai' => $message->direction === Message::INBOUND ? SmsActions::card($message) : null,
            // "Not waiting for a reply" on our texts that expect one.
            'awaits_answer' => $message->direction === Message::OUTBOUND && $message->channel === Message::SMS
                && in_array($message->kind, SmsThreads::AWAITS_ANSWER, true),
            'no_reply_expected' => $message->no_reply_expected,
            'photos' => array_map(fn (int $index) => route('messages.media', [$message, $index]), array_keys((array) $message->media)),
        ];
    }

    /**
     * Ready texts next to the reply box (On my way, Reminder, General; invoices go by email only), filled in for the customer and
     * their latest job.
     *
     * @return list<array{key: string, label: string, text: string}>
     */
    private function templates(Customer $customer, ?ServiceJob $job, User $user): array
    {
        $company = currentCompany();
        $visit = $job?->visits()->orderByDesc('scheduled_start')->first();
        $context = MessageContext::for($customer, $job, $visit, $user);
        $kinds = array_filter([
            $visit ? MessageKind::OnMyWay : null,
            $visit ? MessageKind::VisitReminder : null,
            MessageKind::General,
        ]);

        return array_map(fn (MessageKind $kind) => [
            'key' => $kind->value,
            'label' => $kind->label(),
            'text' => MessageTemplates::render($company, $kind, $context),
        ], array_values($kinds));
    }

    public function markRead(User $user, string $phone, array $ids): void
    {
        $visibleIds = self::forPhone($user, $phone)->where('direction', Message::INBOUND)->whereIn('id', $ids)->pluck('id');
        $now = now();
        // Bulk insertion explicitly supplies the current tenant after filtering every message.
        MessageRead::query()->insertOrIgnore($visibleIds->map(fn (int $id) => [
            'company_id' => currentCompany()->id, 'user_id' => $user->id, 'message_id' => $id,
            'read_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ])->all());
    }
}
