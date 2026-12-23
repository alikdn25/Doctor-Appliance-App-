<?php

namespace App\Support\Messaging;

use App\Enums\MessageKind;
use App\Enums\SmsMode;
use App\Messaging\Messenger;
use App\Messaging\ReviewRequests;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\GoogleProfile;
use App\Models\Invoice;
use App\Models\Message;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\Jobs\JobPayer;
use App\Support\Reviews\ReviewTracking;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Who a document goes to (December 5 task): the customer's emails as ticks (the primary one ticked) plus "Add email",
 * and the channels Email and SMS, both on by default when the customer has an email / a phone. Every email typed is
 * kept on the customer. The SMS is a short text with the link to the document's online page, from the company number
 * (Automatic SMS mode only). Must run in a tenant context.
 */
class SendTargets
{
    /**
     * The window's setup for a customer; `payer_missing` when the job has nobody chosen to pay yet.
     *
     * @return array{emails: list<array{email: string, primary: bool, checked: bool}>, phone: string|null, sms: bool, payer_missing?: array{url: string, tenant: string|null}}
     */
    public static function for(?Customer $customer, ?string $preferred = null, ?ServiceJob $job = null): array
    {
        // Booked by a tenant and nobody chosen to pay (December 23 task): the window asks who pays before anything goes.
        if ($job !== null && JobPayer::missing($job)) {
            return ['emails' => [], 'phone' => null, 'sms' => false, 'payer_missing' => [
                'url' => route('jobs.payer', $job),
                'tenant' => $job->customer?->hasName() ? $job->customer->display_name : null,
            ]];
        }

        if ($customer === null || $customer->is_walk_in) {
            return ['emails' => [], 'phone' => null, 'sms' => false];
        }

        $preferred = $preferred === null ? null : mb_strtolower(trim($preferred));
        $emails = $customer->emails()->orderByDesc('is_primary')->orderBy('id')->get(['email', 'is_primary']);
        $hasPreferred = $preferred !== null && $emails->contains(fn ($row) => mb_strtolower($row->email) === $preferred);
        $phone = $customer->phones()->whereNull('sms_opted_out_at')->orderByDesc('is_primary')->orderBy('id')->value('number');

        return [
            'emails' => $emails->values()->map(fn ($row, int $i) => [
                'email' => (string) $row->email,
                'primary' => (bool) $row->is_primary,
                // The primary one is ticked (or the last address this kind of document went to).
                'checked' => $hasPreferred ? mb_strtolower($row->email) === $preferred : $i === 0,
            ])->all(),
            'phone' => $phone,
            'sms' => $phone !== null && self::smsAvailable(),
        ];
    }

    /**
     * The send window of an estimate or invoice: billed to a company (December 18 task), the manager's emails come
     * first and ticked, then the job's customer's emails, not ticked.
     *
     * @return array{emails: list<array{email: string, primary: bool, checked: bool}>, phone: string|null, sms: bool}
     */
    public static function forDocument(Estimate|Invoice $document): array
    {
        $job = $document->job;
        $targets = self::for($document->customer, null, $job);

        if ($job === null || isset($targets['payer_missing']) || $document->customer_id === $job->customer_id) {
            return $targets;
        }

        $known = array_map(fn (array $row) => mb_strtolower($row['email']), $targets['emails']);
        foreach (self::for($job->customer)['emails'] as $row) {
            if (! in_array(mb_strtolower($row['email']), $known, true)) {
                $targets['emails'][] = [...$row, 'primary' => false, 'checked' => false];
            }
        }

        return $targets;
    }

    public static function smsAvailable(): bool
    {
        return currentCompany()->sms_mode === SmsMode::Automatic;
    }

    /**
     * Reads the window: ticked emails (`emails[]`, and the old single `email`) and channels (`channels[]`; without
     * it, email only, as older screens send).
     *
     * @return array{emails: list<string>, sms: bool}
     */
    public static function read(Request $request): array
    {
        $data = Validator::make($request->all(), [
            'emails' => ['nullable', 'array', 'max:10'],
            'emails.*' => ['nullable', 'email', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'channels' => ['nullable', 'array'],
            'channels.*' => ['in:email,sms'],
        ], [], ['emails.*' => __('documents.to'), 'email' => __('documents.to')])->validate();

        $channels = $request->has('channels') ? array_values(array_unique($data['channels'] ?? [])) : ['email'];
        $emails = collect([...($data['emails'] ?? []), $data['email'] ?? null])
            ->filter(fn ($email) => filled($email))
            ->map(fn ($email) => mb_strtolower(trim((string) $email)))
            ->unique()->values()->all();
        $byEmail = in_array('email', $channels, true);
        $sms = in_array('sms', $channels, true);

        if (! $byEmail && ! $sms) {
            throw ValidationException::withMessages(['channels' => __('documents.targets.no_channel')]);
        }

        if ($byEmail && $emails === []) {
            throw ValidationException::withMessages(['emails' => __('documents.targets.no_email'), 'email' => __('documents.targets.no_email')]);
        }

        if ($sms && ! self::smsAvailable()) {
            throw ValidationException::withMessages(['channels' => __('documents.targets.sms_off')]);
        }

        return ['emails' => $byEmail ? $emails : [], 'sms' => $sms];
    }

    /**
     * Every email typed is kept on the customer (the first one becomes primary when they had none).
     *
     * @param  list<string>  $emails
     */
    public static function keep(?Customer $customer, array $emails): void
    {
        if ($customer === null) {
            return;
        }

        foreach ($emails as $email) {
            ReviewRequests::keepEmail($customer, $email);
        }
    }

    /**
     * Sends by the ticked channels: the SMS first (from the company number, seen in the customer's SMS chat), then
     * the emails, and keeps every email on the customer. A blocked SMS (no phone, opted out, no number) is refused
     * with its reason when it was the only channel; next to emails it only warns (flashed as a toast).
     *
     * @param  array{emails: list<string>, sms: bool}  $targets
     * @param  callable(): string  $smsBody
     * @param  callable(list<string>): void  $sendEmails
     */
    public static function deliver(array $targets, ?Customer $customer, ?ServiceJob $job, MessageKind $kind, callable $smsBody, callable $sendEmails, ?User $user): ?Message
    {
        $message = null;

        if ($targets['sms']) {
            if ($customer === null) {
                throw ValidationException::withMessages(['channels' => __('messages.blocked.no_phone')]);
            }

            $message = app(Messenger::class)->sms($kind, $customer, $job, $smsBody(), $user);

            if ($message->status === 'blocked') {
                if ($targets['emails'] === []) {
                    throw ValidationException::withMessages(['channels' => __('documents.targets.sms_blocked', ['reason' => $message->status_reason])]);
                }

                session()->flash('sms_warning', __('documents.targets.sms_blocked', ['reason' => $message->status_reason]));
                $message = null;
            }
        }

        if ($targets['emails'] !== []) {
            $sendEmails($targets['emails']);
            // Billed to a company: the job's customer's own emails stay on the customer, not on the company.
            $theirs = $job !== null && $customer !== null && $job->customer_id !== $customer->id
                ? $job->customer()->withTrashed()->first()?->emails()->pluck('email')->map(fn ($e) => mb_strtolower($e))->all() ?? []
                : [];
            self::keep($customer, array_values(array_filter($targets['emails'], fn (string $email) => ! in_array($email, $theirs, true))));
        }

        return $message;
    }

    /**
     * The toast after a send: "Sent to a@x.com, +16045551234", or the SMS warning when the text could not go.
     *
     * @param  array{emails: list<string>, sms: bool}  $targets
     */
    public static function toast(string $sentKey, array $replace, array $targets, ?Message $sms): array
    {
        $warning = session()->pull('sms_warning');

        return [
            'type' => $warning ? 'warning' : 'success',
            'message' => trim(__($sentKey, [...$replace, 'email' => self::summary($targets['emails'], $sms)]).($warning ? ' '.$warning : '')),
        ];
    }

    /**
     * The review link for an SMS: the job brand's Google location (else the only one), tracked through the job.
     */
    public static function reviewLink(?ServiceJob $job, ?GoogleProfile $profile = null): ?string
    {
        $job?->loadMissing('brand');
        $profile ??= ($job?->brand?->google_profile_id ? GoogleProfile::query()->find($job->brand->google_profile_id) : null);

        if ($profile === null) {
            $profiles = GoogleProfile::query()->limit(2)->get();
            $profile = $profiles->count() === 1 ? $profiles->first() : null;
        }

        return $profile === null ? null : ReviewTracking::link($job, $profile);
    }

    /**
     * The "Sent to" line: one address, or "a@x.com, b@y.com", and "SMS (604) 555-1234".
     *
     * @param  list<string>  $emails
     */
    public static function summary(array $emails, ?Message $sms): string
    {
        return implode(', ', array_filter([...$emails, $sms?->to]));
    }
}
