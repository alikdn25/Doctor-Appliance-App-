<?php

namespace App\Messaging;

use App\Enums\MessageKind;
use App\Enums\SmsMode;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\JobVisit;
use App\Models\Message;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\Billing\Money;
use App\Support\Billing\PublicDocument;
use App\Support\Jobs\JobPresenter;
use App\Support\Messaging\SendTargets;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;

/**
 * Messaging data for the React pages: the company's SMS mode, whether a text can go to the customer,
 * the ready-made texts for the technician's phone, and the message history. Must run in a tenant context.
 */
class MessagingPresenter
{
    public function __construct(private readonly Messenger $messenger) {}

    /**
     * @return array<string, mixed>
     */
    public function forJob(ServiceJob $job, User $user, ?JobVisit $myVisit): array
    {
        $company = currentCompany();
        $customer = $job->customer;
        $phone = $this->messenger->mobile($customer);
        $context = MessageContext::for($customer, $job, $myVisit ?? $job->visits->sortBy('scheduled_start')->last(), $user);

        return [
            'mode' => $company->sms_mode->value,
            'phone' => $phone?->number,
            'opted_out' => $phone?->sms_opted_out_at !== null,
            // From the technician's phone only a number that cannot be read stops a text.
            'sms_blocked' => $company->sms_mode === SmsMode::Automatic ? $this->messenger->smsBlockedReason($customer) : self::badPhone($phone?->number),
            'texts' => [
                'general' => MessageTemplates::render($company, MessageKind::General, $context),
                // On my way goes to the tenant of the address when there is one (December 7 task).
                'on_my_way' => MessageTemplates::render($company, MessageKind::OnMyWay,
                    MessageContext::forSite($job, $myVisit ?? $job->visits->sortBy('scheduled_start')->last(), $user)),
            ],
            // Null when nobody can be texted: no number, one that cannot be read, or a customer who replied STOP.
            'on_my_way_to' => self::badPhone($to = Messenger::tenantPhone($job) ?? ($phone?->sms_opted_out_at === null ? $phone?->number : null)) === null ? $to : null,
            'messages' => $this->history(Message::query()->where('service_job_id', $job->id)),
            'chat_url' => $this->chatUrl($user, $phone?->number),
        ];
    }

    /**
     * "Open chat" with the customer's mobile in the SMS Inbox, for the people who use the inbox.
     */
    private function chatUrl(User $user, ?string $phone): ?string
    {
        return $phone !== null && PhoneNumber::isPossible($phone) && $user->can('viewAny', Message::class) && currentCompany()->sms_mode !== SmsMode::Off
            ? route('messages.index', ['phone' => $phone])
            : null;
    }

    /** Why a filled phone cannot be texted when its number cannot be read; null when it can (or there is none). */
    private static function badPhone(?string $phone): ?string
    {
        return filled($phone) && ! PhoneNumber::isPossible($phone) ? (string) __('messages.blocked.bad_phone') : null;
    }

    /**
     * The "On my way" text to open in the technician's own messages app, or null when the company
     * texts automatically (or not at all) or the customer has no mobile that accepts texts.
     *
     * @return array{to: string, body: string}|null
     */
    public function onMyWayOnPhone(ServiceJob $job, User $user, JobVisit $visit): ?array
    {
        $company = currentCompany();
        $tenant = Messenger::tenantPhone($job);
        $phone = $this->messenger->mobile($job->customer);

        if ($company->sms_mode !== SmsMode::TechnicianPhone || ($tenant === null && ($phone === null || $phone->sms_opted_out_at !== null))) {
            return null;
        }
        if (self::badPhone($tenant ?? $phone->number) !== null) {
            return null;
        }

        return [
            // The tenant of the address when there is one (December 7 task), else the customer.
            'to' => $tenant ?? $phone->number,
            'body' => MessageTemplates::render($company, MessageKind::OnMyWay, MessageContext::forSite($job, $visit, $user)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function forCustomer(Customer $customer, User $user): array
    {
        $query = Message::query()->where('customer_id', $customer->id)
            ->where(function (Builder $query) use ($customer, $user) {
                $query->whereIn('service_job_id', ServiceJob::query()->visibleTo($user)->select('id'));
                // Customer-level correspondence is office-only; technicians see assigned-job messages.
                if ($user->can('update', $customer)) {
                    $query->orWhereNull('service_job_id');
                }
            });

        return [
            'mode' => currentCompany()->sms_mode->value,
            'messages' => $this->history($query),
            'chat_url' => $this->chatUrl($user, $this->messenger->mobile($customer)?->number),
        ];
    }

    /**
     * "Send by SMS" next to "Send by email" on an estimate. Invoices go by email only (owner's task of November 22).
     *
     * @return array<string, mixed>|null Null for invoices and in Off mode (documents go by email only)
     */
    public function forDocument(Estimate|Invoice $document): ?array
    {
        $company = currentCompany();

        if ($document instanceof Invoice || $company->sms_mode === SmsMode::Off) {
            return null;
        }

        $document->loadMissing(['customer', 'job']);
        $phone = $this->messenger->mobile($document->customer);

        return [
            'mode' => $company->sms_mode->value,
            'phone' => $phone?->number,
            'blocked' => $company->sms_mode === SmsMode::Automatic ? $this->messenger->smsBlockedReason($document->customer) : ($phone === null ? __('messages.blocked.no_phone') : self::badPhone($phone->number)),
            'text' => self::documentText($document),
            'url' => route('estimates.sms', $document),
            'opened_url' => route('jobs.messages.opened', $document->service_job_id),
            'kind' => MessageKind::EstimateLink->value,
        ];
    }

    public static function documentText(Estimate|Invoice $document): string
    {
        $company = currentCompany();
        $document->loadMissing(['customer', 'job']);
        $invoice = $document instanceof Invoice;

        return MessageTemplates::render($company, $invoice ? MessageKind::InvoiceLink : MessageKind::EstimateLink, [
            ...MessageContext::for($document->customer, $document->job),
            'number' => $document->number,
            'amount' => Money::format($invoice ? $document->balance : $document->total, $document->currency, $company->locale),
            'link' => PublicDocument::url($document),
            // The invoice SMS asks for a review too (December 5 task); the line goes when there is no review link.
            'review_link' => $invoice ? SendTargets::reviewLink($document->job) : null,
        ]);
    }

    /**
     * @param  Builder<Message>  $query
     * @return list<array<string, mixed>>
     */
    private function history($query): array
    {
        return $query->with(['user', 'job'])->latest('id')->limit(50)->get()->map(fn (Message $m) => self::item($m))->values()->all();
    }

    public static function item(Message $m): array
    {
        return [
            'id' => $m->id,
            'direction' => $m->direction,
            'channel' => $m->channel,
            'channel_label' => __("messages.channels.{$m->channel}"),
            'kind_label' => $m->kind->label(),
            'body' => $m->body,
            'status' => $m->status,
            'status_label' => __("messages.statuses.{$m->status}"),
            'status_reason' => $m->status_reason,
            'to' => $m->to,
            'from' => $m->from,
            'user' => $m->user?->name,
            'at' => JobPresenter::iso($m->sent_at ?? $m->send_after ?? $m->created_at),
            'job_id' => $m->job?->trashed() ? null : $m->service_job_id,
            // A text to or from the tenant of the job's address (the customer is the landlord).
            'to_tenant' => $m->to_tenant,
        ];
    }
}
