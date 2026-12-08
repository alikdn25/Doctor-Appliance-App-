<?php

namespace App\Mail;

use App\Models\Brand;
use App\Models\Company;
use App\Models\Message;
use App\Support\Reviews\ReviewText;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * The Google review request by email (December 8 task), written as a personal note from the owner, not a mailing:
 * from "Alex, Doctor Appliance", replies to the same live address, a personal subject ("Josh, quick favor"), the
 * owner's text as it is with one plain link (the Google review link), sent as text/plain and the simplest HTML
 * (paragraphs and bold only: no pictures, logo, buttons, colours, layout tables or footer), without bulk-mail
 * headers or tracking. After a receipt to the same address it is a reply in that conversation ("Re: …").
 */
class ReviewRequestMail extends Mailable implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array{message_id: string, subject: string}|null  $thread  the receipt this replies to
     */
    public function __construct(
        public int $messageId,
        public int $companyId,
        public ?string $firstName,
        public ?array $thread = null,
    ) {}

    public function envelope(): Envelope
    {
        return $this->inCompany(function () {
            $brand = $this->message()->job?->brand;
            $company = Company::query()->find($this->companyId);
            $brandName = self::brandName($brand, $company);
            $sender = self::sender($brand, $company);

            return new Envelope(
                from: $sender,
                replyTo: [$sender],
                subject: $this->thread !== null
                    ? 'Re: '.preg_replace('/^(re:\s*)+/i', '', $this->thread['subject'])
                    : self::subjectFor($this->firstName, $brandName),
            );
        });
    }

    /**
     * "Josh, quick favor"; without a usable first name "Quick favor from Doctor Appliance".
     */
    public static function subjectFor(?string $firstName, string $brandName): string
    {
        return $firstName !== null
            ? __('reviews.email.subject_named', ['first_name' => $firstName])
            : __('reviews.email.subject_unnamed', ['brand' => $brandName]);
    }

    /**
     * From and Reply-To: "{owner's first name}, {brand}" at the company's own address when it is on the domain mail
     * is sent from (so the provider signs it), else at the sending address with replies to the company's address.
     */
    public static function sender(?Brand $brand, ?Company $company): Address
    {
        $name = self::fromName($brand, $company);
        $from = (string) config('mail.from.address');
        $own = $brand?->sender_email ?: $brand?->email;
        if (blank($own) && $company !== null) {
            $first = Brand::withoutCompanyScope()->where('company_id', $company->id)->where('is_active', true)->orderBy('id')->first();
            $own = $first?->sender_email ?: $first?->email;
        }
        $sameDomain = filled($own) && str_contains($from, '@')
            && mb_strtolower(substr((string) strrchr((string) $own, '@'), 1)) === mb_strtolower(substr((string) strrchr($from, '@'), 1));

        return new Address($sameDomain ? (string) $own : $from, $name);
    }

    public static function fromName(?Brand $brand, ?Company $company): string
    {
        $brandName = self::brandName($brand, $company);
        $signer = $company === null ? null : ReviewText::signer($company);

        return $signer === null ? $brandName : "{$signer}, {$brandName}";
    }

    public function headers(): Headers
    {
        if ($this->thread === null) {
            return new Headers;
        }

        return new Headers(
            references: [$this->thread['message_id']],
            text: ['In-Reply-To' => '<'.$this->thread['message_id'].'>'],
        );
    }

    public function content(): Content
    {
        return $this->inCompany(function () {
            $body = $this->message()->body;

            return new Content(
                view: 'mail.review-request',
                text: 'mail.review-request-text',
                with: [
                    'paragraphs' => self::paragraphs($body),
                    'plain' => self::plain($body),
                ],
            );
        });
    }

    /**
     * The text without the <b> marks, for text/plain.
     */
    public static function plain(string $body): string
    {
        return trim((string) preg_replace('~</?b>~i', '', $body));
    }

    /**
     * HTML paragraphs: escaped text, line breaks kept, only <b>…</b> bold, and the link as a plain link (its own
     * address as the words).
     *
     * @return list<string>
     */
    public static function paragraphs(string $body): array
    {
        return collect(preg_split('/\n\s*\n|\n/', trim($body)) ?: [])
            ->map(fn (string $line) => trim($line))
            ->filter(fn (string $line) => $line !== '')
            ->map(function (string $line) {
                $html = (string) preg_replace('~(https?://(?:(?!&lt;|&gt;|&quot;)[^\s<])+)~', '<a href="$1">$1</a>', e($line));

                return (string) preg_replace('~&lt;b&gt;(.+?)&lt;/b&gt;~s', '<b>$1</b>', $html);
            })
            ->values()
            ->all();
    }

    private static function brandName(?Brand $brand, ?Company $company): string
    {
        return (string) ($brand?->name ?: ($company?->name ?: config('mail.from.name')));
    }

    private function message(): Message
    {
        return Message::query()->with('job.brand')->findOrFail($this->messageId);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function inCompany(callable $callback): mixed
    {
        return app(CurrentCompany::class)->runAs(Company::query()->findOrFail($this->companyId), $callback(...));
    }
}
