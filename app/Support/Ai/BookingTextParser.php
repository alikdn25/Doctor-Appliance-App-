<?php

namespace App\Support\Ai;

use App\Enums\ApplianceType;
use App\Models\Company;
use App\Models\User;
use App\Services\AI\AiFeature;
use App\Services\AI\AiService;
use App\Services\AI\AiUnavailable;
use App\Support\Locale\UnitAddress;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Log;

/**
 * "Paste from message": any text (an SMS, an email, a note from a call) split into the booking form's fields —
 * customer (who pays), occupant, phones, address, appliance and the problem. The AI reads it (AiService,
 * AI_MODEL_BOOKING); without a key, over the daily limit or when it fails, a basic parser picks out what it can. The person checks the form and saves it.
 */
class BookingTextParser
{
    /** Words that mark the occupant (someone else living at the job address). */
    private const OCCUPANT_WORDS = '/\b(my tenant|tenant|occupant|resident|renter|lives there|on site|onsite|homeowner|owner of the unit|жилец|жильца|жилица|арендатор|арендатора|квартирант|квартиранта)\b/iu';

    /** A street line, with or without its unit ("9715 161 St", "67-9715 161 St", "#67 9715 161 St"). */
    private const STREET_LINE = '/^(?:(?:unit|apt\.?|suite|th|#)\s*#?\s*\w+[\s,-]*|[A-Z]?\d+[A-Z]?\s*-\s*)?\d+[A-Z]?\s+.+?\b(st|street|ave|avenue|rd|road|dr|drive|blvd|boulevard|way|cres|crescent|pl|place|ct|court|lane|ln|hwy|highway|terrace|trail|close|gate|row)\b/i';

    public function __construct(private readonly AiService $ai) {}

    /**
     * @return array{source: string, fields: array<string, mixed>}
     */
    public function parse(string $text, Company $company, ?User $user = null): array
    {
        $text = trim($text);

        if ($this->ai->configured()) {
            try {
                $answer = $this->ai->send(
                    AiFeature::PasteMessage,
                    $company,
                    $user,
                    $this->instructions($company),
                    [['role' => 'user', 'content' => $text]],
                    schema: self::schema(),
                    maxTokens: 2000,
                    effort: 'low',
                )->json();

                return ['source' => 'ai', 'fields' => $this->normalize($answer, $company, $text, $user)];
            } catch (AiUnavailable $e) {
                Log::warning('AI booking parser unavailable, using the basic parser', ['company' => $company->id, 'error' => $e->getMessage()]);
            }
        }

        return ['source' => 'basic', 'fields' => $this->normalize($this->basic($text), $company, $text, $user)];
    }

    /**
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        // Anthropic structured outputs: no node may combine "enum" with an array "type", so every field is a plain
        // string ("" when missing, "unknown" for an appliance type that is not stated); normalize() maps both to null.
        $text = ['type' => 'string'];
        $address = [
            'type' => 'object',
            'properties' => [
                'line1' => $text, 'unit' => $text, 'city' => $text, 'region' => $text, 'postal_code' => $text,
            ],
            'required' => ['line1', 'unit', 'city', 'region', 'postal_code'],
            'additionalProperties' => false,
        ];
        $properties = [
            'first_name' => $text,
            'last_name' => $text,
            'company_name' => $text,
            'phone' => $text,
            'email' => $text,
            'job_address' => $address,
            'billing_address' => $address,
            'occupant_name' => $text,
            'occupant_phone' => $text,
            'occupant_email' => $text,
            'access_notes' => $text,
            'appliance_type' => ['type' => 'string', 'enum' => [...array_map(fn (ApplianceType $t) => $t->value, ApplianceType::cases()), 'unknown']],
            'appliance_brand' => $text,
            'problem' => $text,
            // Who called and who pays (December 23 task).
            ...SpokenPayer::schema(),
        ];

        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_keys($properties),
            'additionalProperties' => false,
        ];
    }

    private function instructions(Company $company): string
    {
        $payer = str_replace("\n", "\n            ", SpokenPayer::rules());
        $phones = str_replace("\n", "\n            ", SpokenPhone::RULE);

        return <<<TEXT
            You fill in a booking form of an appliance repair company from a message the office pasted (an SMS, an email or call notes).
            The customer is the person or company who calls or writes and pays (for example a landlord or property manager). The
            occupant is the tenant: someone else who lives at the job address. Words like tenant, renter, occupant, resident,
            "my tenant", жилец, арендатор mark the tenant; the tenant's name, phone and email go into occupant_name, occupant_phone
            and occupant_email, never into the customer's fields. Leave occupant fields "" when nobody else is mentioned. The job
            address is where the work is done. North American addresses are written UNIT-HOUSE STREET, the unit first:
            "67-9715 161 St, Surrey" -> unit "67", line1 "9715 161 St", city "Surrey" (also "#67 9715 161 St", "Unit 67, 9715 161 St",
            "Apt 67 9715 161 St", "Suite 67 - 9715 161 St", "TH 67 9715 161 St", "9715 161 St #67"); billing_address only when the payer's own address is given and differs from it (otherwise all its fields
            are ""). Phone numbers as written, with the country code when known (the company is in country {$company->country}).
            appliance_type is one of the listed values. If the appliance is not stated, return "unknown". problem is a short
            description of what is wrong, in the message's words. Use "" (an empty string) for anything not in the message; never
            invent details.
            {$phones}
            {$payer}
            TEXT;
    }

    /**
     * What a basic reading finds: emails, phones, a street address, an appliance and the rest as the problem.
     *
     * @return array<string, mixed>
     */
    private function basic(string $text): array
    {
        $fields = array_fill_keys(array_keys(self::schema()['properties']), null);
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []), fn ($l) => $l !== ''));
        $used = [];

        if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $text, $m)) {
            $fields['email'] = $m[0];
        }

        // Phones: the first is the customer's; one on a line about the tenant is the occupant's.
        foreach ($lines as $i => $line) {
            if (! preg_match_all('/\+?\d[\d\s().-]{7,}\d/', $line, $matches)) {
                continue;
            }
            foreach ($matches[0] as $number) {
                // A number that cannot be read is a phone only where the line says so ("phone 555 0142 99").
                if (! PhoneNumber::isPossible($number) && ! preg_match('/\b(phone|cell|mobile|tel|call|text)\b|телефон|тел\.|\+\d/iu', $line)) {
                    continue;
                }
                if (preg_match(self::OCCUPANT_WORDS, $line) && $fields['occupant_phone'] === null) {
                    $fields['occupant_phone'] = $number;
                    $name = trim((string) preg_replace(['/\+?\d[\d\s().-]{7,}\d/', self::OCCUPANT_WORDS, '/[:,\-–]|\b(is|name|phone|cell|tel)\b/i'], ' ', $line));
                    $fields['occupant_name'] = $name !== '' && ! preg_match('/\d/', $name) ? (string) preg_replace('/\s+/', ' ', $name) : null;
                    $used[$i] = true;
                } elseif ($fields['phone'] === null) {
                    $fields['phone'] = $number;
                    $rest = $this->aroundPhone($line, $number, $fields);
                    if ($rest !== $line) {
                        $lines[$i] = $line = $rest;
                    }
                    $used[$i] = $used[$i] ?? ($rest === '' || $this->onlyContact($rest));
                }
            }
        }

        // The address: a line starting with a house number and a street word, or one labelled "Address".
        foreach ($fields['job_address'] === null ? $lines : [] as $i => $line) {
            $value = preg_replace('/^(job\s+)?address\s*[:\-]\s*/i', '', $line, 1, $labelled);
            if ($labelled || preg_match(self::STREET_LINE, $line)) {
                // "Unit 67, 9715 161 St, Surrey": the unit is read first, the rest is street, city, region.
                $split = UnitAddress::split((string) $value);
                $parts = array_map('trim', explode(',', $split['street']));
                $fields['job_address'] = [
                    'line1' => $parts[0],
                    'unit' => $split['unit'],
                    'city' => $parts[1] ?? null,
                    'region' => null,
                    'postal_code' => null,
                ];
                if (isset($parts[2]) && preg_match('/^([A-Za-z]{2})\s*(.*)$/', $parts[2], $rest)) {
                    $fields['job_address']['region'] = strtoupper($rest[1]);
                    $fields['job_address']['postal_code'] = trim($rest[2]) ?: null;
                }
                $used[$i] = true;
                break;
            }
        }

        // The name: "Name: …", or a short first line of words only.
        foreach ($fields['first_name'] === null ? $lines : [] as $i => $line) {
            if (preg_match('/^(customer|name|client)\s*[:\-]\s*(.+)$/i', $line, $m) || ($i === 0 && preg_match('/^(\p{Lu}[\p{L}\'.-]+)(\s+\p{Lu}[\p{L}\'.-]+){0,2}$/u', $line) && ! isset($used[$i]))) {
                $name = trim($m[2] ?? $line);
                $name = trim((string) preg_replace('/\+?\d[\d\s().-]{7,}\d|[A-Z0-9._%+-]+@\S+/i', '', $name), ' ,-');
                $parts = preg_split('/\s+/u', $name, 2) ?: [];
                $fields['first_name'] = $parts[0] ?? null;
                $fields['last_name'] = $parts[1] ?? null;
                $used[$i] = true;
                break;
            }
        }

        $lower = mb_strtolower($text);
        foreach ([
            'washer_dryer_combo' => '/washer[\s\/-]*dryer combo|combo washer/',
            'dishwasher' => '/dish\s?washer/',
            'refrigerator' => '/fridge|refrigerator/',
            'wine_cooler' => '/wine (cooler|fridge)/',
            'freezer' => '/freezer/',
            'washer' => '/washer|washing machine/',
            'dryer' => '/dryer/',
            'range_hood' => '/range hood|hood fan|exhaust hood/',
            'microwave' => '/microwave/',
            'cooktop' => '/cooktop|stovetop|hob/',
            'oven' => '/wall oven|oven/',
            'range' => '/range|stove/',
        ] as $type => $pattern) {
            if (preg_match($pattern, $lower)) {
                $fields['appliance_type'] = $type;
                break;
            }
        }

        $rest = array_values(array_filter($lines, fn ($line, $i) => ! isset($used[$i]) || ! $used[$i], ARRAY_FILTER_USE_BOTH));
        $problem = trim(implode("\n", array_map(fn ($l) => trim((string) preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '', $l)), $rest)));
        $fields['problem'] = $problem !== '' ? $problem : null;

        return $fields;
    }

    /**
     * A one-line message such as "John Smith 604-555-0123, 123 Main St, Vancouver. Fridge not cooling": the words before
     * the phone are the name; the text after it up to the first period is the address when it starts with a house number.
     * Returns what is left of the line (the problem).
     *
     * @param  array<string, mixed>  $fields
     */
    private function aroundPhone(string $line, string $number, array &$fields): string
    {
        $at = mb_strpos($line, $number);
        if ($at === false) {
            return $line;
        }

        $before = trim(mb_substr($line, 0, $at), " \t,;:-");
        $after = ltrim(mb_substr($line, $at + mb_strlen($number)), " \t,;:-");
        $before = trim((string) preg_replace('/^(customer|name|client)\s*[:\-]?\s*/i', '', $before));
        $before = trim((string) preg_replace('/(^|\s*\b)(call|text|phone|cell|mobile|tel|contact|number)\s*[:#]?$/i', '', $before), " \t,;:-");
        $leftBefore = $before;

        if (preg_match('/^\p{Lu}[\p{L}\'.-]+(\s+\p{Lu}[\p{L}\'.-]+){0,2}$/u', $before)) {
            $parts = preg_split('/\s+/u', $before, 2) ?: [];
            $fields['first_name'] = $parts[0] ?? null;
            $fields['last_name'] = $parts[1] ?? null;
            $leftBefore = '';
        }

        if (preg_match('/^(?:[A-Z]?\d+[A-Z]?\s*-\s*)?\d+[A-Z]?\s+\D/u', $after)) {
            $end = preg_match('/\.(\s|$)/u', $after, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : strlen($after);
            $address = trim(substr($after, 0, $end), " \t,");
            $after = trim(substr($after, $end + 1));
            $split = UnitAddress::split($address);
            $parts = array_values(array_filter(array_map('trim', explode(',', $split['street'])), fn ($p) => $p !== ''));
            $fields['job_address'] = ['line1' => $parts[0], 'unit' => $split['unit'], 'city' => $parts[1] ?? null, 'region' => null, 'postal_code' => null];
            if (isset($parts[2]) && preg_match('/^([A-Za-z]{2})\s*(.*)$/', $parts[2], $rest)) {
                $fields['job_address']['region'] = strtoupper($rest[1]);
                $fields['job_address']['postal_code'] = trim($rest[2]) ?: null;
            }
        }

        return trim($leftBefore.' '.$after);
    }

    /** A line that holds nothing but a phone (and maybe a label) is used up by it. */
    private function onlyContact(string $line): bool
    {
        return trim((string) preg_replace(['/\+?\d[\d\s().-]{7,}\d/', '/\b(phone|cell|mobile|tel|number|call)\b|[:#]/i'], '', $line)) === '';
    }

    /**
     * Cleans the answer: known keys only, trimmed strings, phones in E.164 (as written when they cannot be read), an appliance type the app knows.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function normalize(array $raw, Company $company, string $text = '', ?User $user = null): array
    {
        $string = fn ($value, int $max = 255) => is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $max) : null;
        // A phone is never dropped: what cannot be read is kept as it is and marked as uncertain.
        $country = $company->country;
        $phone = SpokenPhone::read($raw['phone'] ?? null, $text, $country);
        $occupantPhone = SpokenPhone::read($raw['occupant_phone'] ?? null, $text, $country);
        $address = function ($value) use ($string, $text) {
            if (! is_array($value) || $string($value['line1'] ?? null) === null) {
                return null;
            }
            // "67-9715 161 St": the number before the dash is always the unit (an answer that says otherwise is corrected).
            $fixed = UnitAddress::correct($string($value['line1']), $string($value['unit'] ?? null, 50), $text);

            return [
                'line1' => $fixed['line1'],
                'unit' => $fixed['unit'],
                'city' => $string($value['city'] ?? null, 100),
                'region' => $string($value['region'] ?? null, 50),
                'postal_code' => $string($value['postal_code'] ?? null, 20),
            ];
        };
        $email = $string($raw['email'] ?? null);
        // The payer's own address is the billing address of "Bill to".
        if (blank($raw['bill_to_address']['line1'] ?? null) && is_array($raw['billing_address'] ?? null)) {
            $raw['bill_to_address'] = $raw['billing_address'];
        }

        $payer = SpokenPayer::read($raw, $text, $company, $user);
        $billToPhone = $payer['bill_to']['phone'] ?? null;
        $lost = $phone === null && $occupantPhone === null && blank($billToPhone) ? SpokenPhone::lost($text, $country) : null;

        return [
            ...$payer,
            'first_name' => $string($raw['first_name'] ?? null, 100),
            'last_name' => $string($raw['last_name'] ?? null, 100),
            'company_name' => $string($raw['company_name'] ?? null),
            'phone' => $phone ?? $lost,
            'email' => $email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_strtolower($email) : null,
            'job_address' => $address($raw['job_address'] ?? null),
            'billing_address' => $address($raw['billing_address'] ?? null),
            'occupant_name' => $string($raw['occupant_name'] ?? null),
            'occupant_phone' => $occupantPhone,
            'occupant_email' => ($occupantEmail = $string($raw['occupant_email'] ?? null)) !== null && filter_var($occupantEmail, FILTER_VALIDATE_EMAIL) ? mb_strtolower($occupantEmail) : null,
            'access_notes' => $string($raw['access_notes'] ?? null, 2000),
            'appliance_type' => ApplianceType::tryFrom((string) ($raw['appliance_type'] ?? ''))?->value,
            'appliance_brand' => $string($raw['appliance_brand'] ?? null, 100),
            'problem' => $string($raw['problem'] ?? null, 5000),
            // The form marks these fields for a check (the names of QuickBookingParser::FIELDS).
            'uncertain_fields' => [
                ...($lost !== null || SpokenPhone::unsure($phone, $country) ? ['phone'] : []),
                ...(SpokenPhone::unsure($occupantPhone, $country) ? ['tenant'] : []),
                ...(SpokenPhone::unsure($billToPhone, $country) ? ['bill_to'] : []),
            ],
        ];
    }
}
