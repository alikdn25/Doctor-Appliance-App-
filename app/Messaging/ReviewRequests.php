<?php

namespace App\Messaging;

use App\Enums\MessageKind;
use App\Mail\ReviewRequestMail;
use App\Models\Customer;
use App\Models\CustomerEmail;
use App\Models\GoogleProfile;
use App\Models\Invoice;
use App\Models\Message;
use App\Models\ReviewRequest;
use App\Models\ReviewRequestSend;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\Jobs\JobPayer;
use App\Support\Mail\MailThread;
use App\Support\Messaging\SendTargets;
use App\Support\Reviews\ReviewText;
use App\Support\Reviews\ReviewTracking;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Google review requests (SPEC §8). The only way to send one: after an invoice is sent or paid, the user answers
 * "Send Google Review request?", picks a location (Google profile) and the customer's email; the request goes by
 * email only (owner's task of November 22), with the review block and the company's picture. Nothing is sent
 * automatically. Every customer gets the same request: no incentive, no "are you happy?" filter. Must run in a
 * tenant context.
 */
class ReviewRequests
{
    public function __construct(private readonly Messenger $messenger) {}

    /**
     * The prompt shown after the invoice is sent or paid: locations with their ready texts, and the customer's email.
     *
     * @return array<string, mixed>
     */
    public function prompt(Invoice $invoice): array
    {
        $invoice->loadMissing(['customer.primaryEmail', 'job.brand']);
        $job = $invoice->job;
        $profiles = GoogleProfile::query()->orderBy('label')->get();
        $default = $job->brand?->google_profile_id;

        return [
            'url' => route('invoices.review-request', $invoice),
            'history' => self::history($job),
            'email' => $invoice->customer?->primaryEmail?->email ?? $invoice->customer?->emails()->value('email'),
            'targets' => SendTargets::for($invoice->customer, null, $job),
            'profiles' => $profiles->map(fn (GoogleProfile $p) => [
                'id' => $p->id,
                'label' => $p->label,
                'text' => self::text($invoice->customer, $job->brand?->name, $p),
                'review_url' => $p->review_url,
            ])->values()->all(),
            'default_profile_id' => match (true) {
                $profiles->contains('id', $default) => $default,
                $profiles->count() === 1 => $profiles->first()->id,
                default => null,
            },
        ];
    }

    /**
     * "Send" in the prompt: an email to the address given (kept on the customer when they had none). The job keeps
     * the latest request.
     */
    public function send(Invoice $invoice, GoogleProfile $profile, string $email, User $user, ?string $text = null): Message
    {
        $invoice->loadMissing(['customer', 'job.brand']);

        return $this->sendForJob($invoice->job, $invoice->customer, $profile, $email, $user, $text, $invoice);
    }

    /**
     * The prompt of a closed job (no invoice needed): the same window, sent for the job.
     *
     * @return array<string, mixed>
     */
    public function promptForJob(ServiceJob $job): array
    {
        $job->loadMissing(['customer.primaryEmail', 'brand']);
        // The request goes to whoever pays for the job (December 23 task).
        $payer = JobPayer::customer($job);
        $profiles = GoogleProfile::query()->orderBy('label')->get();
        $default = $job->brand?->google_profile_id;

        return [
            'url' => route('jobs.review-request', $job),
            'history' => self::history($job),
            'email' => $payer?->primaryEmail?->email ?? $payer?->emails()->value('email'),
            'targets' => SendTargets::for($payer, null, $job),
            'profiles' => $profiles->map(fn (GoogleProfile $p) => [
                'id' => $p->id,
                'label' => $p->label,
                'text' => self::text($payer, $job->brand?->name, $p),
                'review_url' => $p->review_url,
            ])->values()->all(),
            'default_profile_id' => match (true) {
                $profiles->contains('id', $default) => $default,
                $profiles->count() === 1 => $profiles->first()->id,
                default => null,
            },
        ];
    }

    /**
     * Every review request sent for the job (newest first): when, to whom, the location and the link's first click.
     *
     * @return list<array<string, mixed>>
     */
    public static function history(ServiceJob $job): array
    {
        $company = currentCompany();

        return ReviewRequestSend::query()->with('profile:id,label')->where('service_job_id', $job->id)
            ->latest('sent_at')->latest('id')->limit(50)->get()
            ->map(fn (ReviewRequestSend $send) => [
                'id' => $send->id,
                'sent_at' => $send->sent_at->setTimezone($company->timezone)->toIso8601String(),
                'email' => $send->email,
                'location' => $send->profile?->label,
                'clicked_at' => $send->clicked_at?->setTimezone($company->timezone)->toIso8601String(),
            ])->all();
    }

    /**
     * The review request of a job, with or without an invoice (a job closed with No charge).
     */
    public function sendForJob(ServiceJob $job, Customer $customer, GoogleProfile $profile, string $email, ?User $user, ?string $text = null, ?Invoice $invoice = null): Message
    {
        $job->loadMissing('brand');
        $body = self::personal($text, $profile) ?? self::text($customer, $job->brand?->name, $profile);
        self::keepEmail($customer, $email);

        // Every send is kept in the history (December 3 task). The email has the Google review link itself, not one
        // through our address: no click counting in the email (December 8 task).
        ReviewRequestSend::query()->create([
            'service_job_id' => $job->id,
            'invoice_id' => $invoice?->id,
            'google_profile_id' => $profile->id,
            'email' => $email,
            'token' => Str::random(40),
            'sent_at' => now(),
            'created_by' => $user?->id,
        ]);

        $message = self::mail($customer, $job, $email, $body, $user);

        ReviewRequest::query()->updateOrCreate(['service_job_id' => $job->id], [
            'customer_id' => $customer->id,
            'google_profile_id' => $profile->id,
            'status' => ReviewRequest::SENT,
            'channel' => Message::EMAIL,
            'skip_reason' => null,
            'send_after' => null,
            'sent_at' => now(),
            'message_id' => $message->id,
        ]);

        return $message;
    }

    /**
     * The window's Send (December 5 task): to every ticked email and / or by SMS (a short text with the location's
     * review link, from the company number). Each send is in the history; the job remembers the channels, so the one
     * reminder goes the same way.
     *
     * @param  array{emails: list<string>, sms: bool}  $targets
     */
    public function deliver(ServiceJob $job, Customer $customer, GoogleProfile $profile, array $targets, ?User $user, ?string $text = null, ?Invoice $invoice = null): ?Message
    {
        $sms = SendTargets::deliver($targets, $customer, $job, MessageKind::ReviewRequest,
            fn () => self::smsText($customer, $job, $profile),
            function (array $emails) use ($job, $customer, $profile, $user, $text, $invoice) {
                foreach ($emails as $email) {
                    $this->sendForJob($job, $customer, $profile, $email, $user, $text, $invoice);
                }
            },
            $user);

        if ($sms !== null) {
            ReviewRequestSend::query()->create([
                'service_job_id' => $job->id,
                'invoice_id' => $invoice?->id,
                'google_profile_id' => $profile->id,
                'email' => 'SMS '.$sms->to,
                'token' => Str::random(40),
                'sent_at' => now(),
                'created_by' => $user?->id,
            ]);
        }

        $channel = match (true) {
            $sms !== null && $targets['emails'] !== [] => self::EMAIL_AND_SMS,
            $sms !== null => Message::SMS,
            default => Message::EMAIL,
        };

        ReviewRequest::query()->updateOrCreate(['service_job_id' => $job->id], [
            'customer_id' => $customer->id,
            'google_profile_id' => $profile->id,
            'status' => ReviewRequest::SENT,
            'channel' => $channel,
            'skip_reason' => null,
            'send_after' => null,
            'sent_at' => now(),
            ...($sms !== null && $targets['emails'] === [] ? ['message_id' => $sms->id] : []),
        ]);

        return $sms;
    }

    /**
     * The review request email itself (December 8 task): a personal note (ReviewRequestMail) — a reply in the
     * conversation of the receipt sent to this address, when there was one. Also used by the one reminder.
     */
    public static function mail(Customer $customer, ServiceJob $job, string $email, string $body, ?User $user): Message
    {
        $message = Message::query()->create([
            'customer_id' => $customer->id,
            'service_job_id' => $job->id,
            'direction' => Message::OUTBOUND,
            'channel' => Message::EMAIL,
            'kind' => MessageKind::ReviewRequest,
            'to' => $email,
            'body' => $body,
            'status' => 'sent',
            'sent_at' => now(),
            'user_id' => $user?->id,
        ]);

        Mail::to($email)->queue(new ReviewRequestMail(
            $message->id,
            currentCompany()->id,
            ReviewText::customerFirstName($customer),
            MailThread::receipt($job, $email),
        ));

        return $message;
    }

    /** ReviewRequest::channel when the request went by email and SMS. */
    public const EMAIL_AND_SMS = 'email_sms';

    /**
     * The review SMS (Messaging settings → Review request): the customer's name, the brand and the tracked link.
     */
    public static function smsText(Customer $customer, ServiceJob $job, GoogleProfile $profile): string
    {
        $job->loadMissing('brand');

        return MessageTemplates::render(currentCompany(), MessageKind::ReviewRequest, [
            ...MessageContext::for($customer, $job),
            'review_link' => ReviewTracking::link($job, $profile) ?? '',
        ]);
    }

    /**
     * An email typed for a customer who had none is kept on the customer.
     */
    public static function keepEmail(Customer $customer, string $email): void
    {
        $email = mb_strtolower(trim($email));

        if ($customer->is_walk_in || $customer->emails()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            return;
        }

        $row = new CustomerEmail(['email' => $email, 'label' => 'personal']);
        $row->customer()->associate($customer);
        $row->is_primary = ! $customer->emails()->exists();
        $row->save();
    }

    /**
     * The text edited in the prompt for this one customer (the template stays as it is). The review link is what
     * the request is for, so it goes at the end when it was deleted from the text.
     */
    public static function personal(?string $text, GoogleProfile $profile): ?string
    {
        $text = trim((string) $text);

        if ($text === '') {
            return null;
        }

        if ($profile->review_url && ! str_contains($text, $profile->review_url)) {
            $text .= "\n".$profile->review_url;
        }

        return $text;
    }

    /**
     * The ready text (ReviewText): "Hey Josh, …" with the customer's first name, "Thanks for choosing <brand>! …"
     * without a usable one; signed by the owner; the location's review link.
     */
    public static function text(?Customer $customer, ?string $brand, ?GoogleProfile $profile): string
    {
        $company = currentCompany();

        return ReviewText::render(ReviewText::customerFirstName($customer), $brand ?? $company->name, ReviewText::signer($company), $profile?->review_url);
    }
}
