<?php

namespace App\Services\AI;

use App\Enums\ApplianceType;
use App\Models\Company;
use App\Models\User;
use App\Support\Ai\SpokenPayer;
use App\Support\Ai\SpokenPhone;
use App\Support\Jobs\JobAppliances;
use App\Support\Jobs\SpokenTime;
use App\Support\Locale\UnitAddress;
use App\Support\Parts\PartNeeded;
use Carbon\CarbonImmutable;

/**
 * Quick booking: a free text (dictated, typed or an SMS from the customer; Russian, English or mixed) and/or up to 5
 * photos (a screenshot of the customer's message, a rating plate) read by the AI
 * (AI_MODEL_BOOKING) into the booking form's fields. Every value comes back in English: names in Cyrillic are written in
 * Latin letters, numbers said in words become digits, letters of a model or serial number said aloud become Latin
 * letters; "today", "tomorrow", "on Monday" count in the company's time zone; phones in E.164. Anything not in the
 * text stays empty. uncertain_fields lists the fields the AI is not sure about (marked "Check" in the form). Nothing is
 * saved here: the person checks the form and presses Save.
 */
class QuickBookingParser
{
    /** Field names the AI may list in uncertain_fields. */
    public const FIELDS = [
        'first_name', 'last_name', 'phone', 'email', 'address', 'unit', 'buzzer', 'appliance_type', 'brand', 'model',
        'serial_number', 'problem', 'date', 'arrival', 'notes', 'tenant', 'bill_to',
    ];

    public function __construct(private readonly AiService $ai) {}

    /**
     * @param  list<array{path: string, media_type: string}>  $photos  Stored photos or screenshots to read as well.
     * @return array<string, mixed>
     *
     * @throws AiUnavailable
     */
    public function parse(string $text, Company $company, User $user, array $photos = []): array
    {
        $text = trim($text);
        $content = $photos === [] ? $text : [
            ...array_map(fn (array $photo) => ['type' => 'image', 'path' => $photo['path'], 'media_type' => $photo['media_type']], array_slice($photos, 0, 5)),
            ['type' => 'text', 'text' => '[Photos attached: '.min(count($photos), 5)."]\n".($text === '' ? '(No text: read the booking from the photos.)' : $text)],
        ];

        $raw = $this->ai->send(
            AiFeature::QuickBooking,
            $company,
            $user,
            $this->instructions($company),
            [['role' => 'user', 'content' => $content]],
            schema: self::schema(),
            maxTokens: 2000,
            effort: 'low',
        )->json();

        return $this->normalize($raw, $company, $text, $user);
    }

    /**
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        // Anthropic structured outputs: no node may combine "enum" with an array "type", so every field is a plain
        // string ("" when missing, "unknown" for an appliance type that is not stated); normalize() maps both to null.
        $text = ['type' => 'string'];
        $properties = [
            'first_name' => $text,
            'last_name' => $text,
            'phone' => $text,
            'email' => $text,
            'address' => [
                'type' => 'object',
                'properties' => ['line1' => $text, 'city' => $text, 'region' => $text, 'postal_code' => $text],
                'required' => ['line1', 'city', 'region', 'postal_code'],
                'additionalProperties' => false,
            ],
            'unit' => $text,
            'buzzer' => $text,
            'appliance_type' => ['type' => 'string', 'enum' => [...array_map(fn (ApplianceType $t) => $t->value, ApplianceType::cases()), 'unknown']],
            'brand' => $text,
            'model' => $text,
            'serial_number' => $text,
            'problem' => $text,
            // Several appliances in one booking (December 18 task), each with its own problem.
            'appliances' => self::appliancesSchema(),
            'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD, or "" when not given'],
            'arrival_now' => ['type' => 'boolean'],
            'arrival_start' => ['type' => 'string', 'description' => 'HH:MM, 24-hour, or "" when not given'],
            'arrival_end' => ['type' => 'string', 'description' => 'HH:MM, 24-hour, or "" when not given'],
            'notes' => $text,
            // The tenant (renter, occupant) living at the job address when someone else (the landlord) pays.
            'tenant_name' => $text,
            'tenant_phone' => $text,
            'tenant_email' => $text,
            // "+ Add part" (December 3 task): parts named for the job.
            'parts' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => ['name' => $text, 'part_number' => $text, 'supplier' => $text],
                    'required' => ['name', 'part_number', 'supplier'],
                    'additionalProperties' => false,
                ],
                'description' => 'Parts named for the job; [] when none',
            ],
            // "Part needed" (December 8 task): the job is saved as Need to order parts.
            'need_parts' => ['type' => 'boolean', 'description' => 'true when the text says a part is needed or must be ordered'],
            // Who called, who pays and who goes together (December 23 task).
            ...SpokenPayer::schema(),
            'uncertain_fields' => [
                'type' => 'array',
                'items' => ['type' => 'string', 'enum' => self::FIELDS],
                'description' => 'Fields whose value you are not sure about; [] when sure of all',
            ],
        ];

        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_keys($properties),
            'additionalProperties' => false,
        ];
    }

    /**
     * The list of appliances named in a booking: [{type, brand, model, serial_number, problem}].
     *
     * @return array<string, mixed>
     */
    public static function appliancesSchema(): array
    {
        $text = ['type' => 'string'];

        return [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'type' => ['type' => 'string', 'enum' => array_map(fn (ApplianceType $t) => $t->value, ApplianceType::cases())],
                    'brand' => $text,
                    'model' => $text,
                    'serial_number' => $text,
                    'problem' => $text,
                ],
                'required' => ['type', 'brand', 'model', 'serial_number', 'problem'],
                'additionalProperties' => false,
            ],
            'description' => 'Every appliance named, in the order named, each with its own problem; [] when none',
        ];
    }

    /**
     * The appliances list of an AI answer: known types only, trimmed, the problem "Check" when none was named; at most
     * 10. Without a list, the single appliance_type / brand / model / problem answer of older prompts becomes one entry.
     *
     * @param  array<string, mixed>  $raw
     * @return list<array{type: string, brand: ?string, model: ?string, serial_number: ?string, problem: string}>
     */
    public static function appliances(array $raw): array
    {
        $string = fn ($value, int $max = 255) => is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $max) : null;
        $serial = fn ($value) => ($s = (string) preg_replace('/\s+/u', '', mb_strtoupper((string) $string($value, 100)))) === '' ? null : $s;
        $rows = is_array($raw['appliances'] ?? null) ? $raw['appliances'] : [];
        if ($rows === [] && ApplianceType::tryFrom((string) ($raw['appliance_type'] ?? '')) !== null) {
            $rows = [['type' => $raw['appliance_type'], 'brand' => $raw['brand'] ?? null, 'model' => $raw['model'] ?? null,
                'serial_number' => $raw['serial_number'] ?? null, 'problem' => $raw['problem'] ?? null]];
        }

        return collect($rows)
            ->filter(fn ($row) => is_array($row) && ApplianceType::tryFrom((string) ($row['type'] ?? '')) !== null)
            ->take(10)
            ->map(fn (array $row) => [
                'type' => (string) $row['type'],
                'brand' => $string($row['brand'] ?? null, 100),
                'model' => self::modelNumber($string($row['model'] ?? null, 100)),
                'serial_number' => $serial($row['serial_number'] ?? null),
                'problem' => $string($row['problem'] ?? null, 2000) ?? JobAppliances::NO_PROBLEM,
            ])->values()->all();
    }

    /**
     * A model number only when it looks like one: one word of Latin capitals and digits (dashes and slashes allowed),
     * at least 3 characters with a digit in it ("yg 502 s" -> "YG502S"). Anything else ("YG.Y", "the old one") is
     * dropped rather than put in the form.
     */
    public static function modelNumber(?string $value): ?string
    {
        $model = preg_replace('/\s+/u', '', mb_strtoupper((string) $value)) ?? '';

        return preg_match('/^(?=.*\d)[A-Z0-9][A-Z0-9\/-]{2,39}$/', $model) === 1 ? $model : null;
    }

    private function instructions(Company $company): string
    {
        $now = CarbonImmutable::now($company->timezone);
        $today = $now->format('Y-m-d (l)');
        $time = $now->format('H:i');
        $windows = implode(', ', array_map(fn (array $w) => "{$w['start']}-{$w['end']}", $company->arrivalWindows()));

        $payer = str_replace("\n", "\n            ", SpokenPayer::rules());
        $phones = str_replace("\n", "\n              ", SpokenPhone::RULE);

        return <<<TEXT
            You fill in the booking form of a repair company (appliance repair, handyman) from a text the office typed, dictated
            or pasted (often an SMS from the customer). The text may be in Russian, English or both.

            Rules:
            - Write every field value in English, whatever the language of the text (Russian, English or mixed).
            - Names written in Cyrillic: write them in Latin letters the way the name is spelled in English
              ("бобби чан" -> first_name "Bobby", last_name "Chan"; "анна ким" -> "Anna" "Kim"). Capitalize names. Street and
              city names in Cyrillic are written in Latin letters the same way ("мейн стрит" -> "Main St").
            - Numbers said in words become digits, also when words and digits are mixed ("двести 30 шесть" -> "236",
              "шесть семь восемь" -> "678", "ноль" -> "0").
            - Use "" (an empty string) for anything that is not in the text. Never guess or invent a value.
            - Ignore filler and command words addressed to you, such as "смотри", "значит", "так", "запиши", "забронируй",
              "пиши на английском", "только на английском", "okay", "book": they never go into any field.
            - The customer is the one who calls or writes (often a landlord or property manager, sometimes the tenant: see
              customer_role below). When a landlord calls, a tenant is someone else who lives at the job address: words like tenant, renter, occupant, resident, "my tenant", жилец, арендатор,
              квартирант mark the tenant. The tenant's name, phone and email go into tenant_name, tenant_phone and tenant_email,
              never into the customer's fields; "" when no tenant is named. "My tenant Anna 604 555 1234" -> tenant_name "Anna",
              tenant_phone "6045551234".
            - phone: the customer's phone without spaces or dashes, with "+" and the country code when it is given (the company
              is in country {$company->country}); the app formats it.
            - {$phones}
            - address: the street address of the job (line1 = house number and street, without the unit). unit = apartment, suite
              or unit number. buzzer = buzzer, entry or gate code. When there is no address, all address fields are "".
              North American addresses are written UNIT-HOUSE STREET: the unit comes first. "67-9715 161 St, Surrey" -> unit "67",
              line1 "9715 161 St" (9715 is the house number, 161 St the street), city "Surrey". The same for "#67 9715 161 St",
              "Unit 67, 9715 161 St", "Apt 67 9715 161 St", "Suite 67 - 9715 161 St", "TH 67 9715 161 St", "9715 161 St #67".
            - appliance_type: one of the listed values. Russian words: духовка/духовой шкаф -> oven, плита -> range,
              холодильник -> refrigerator, посудомойка/посудомоечная машина -> dishwasher, стиралка/стиральная машина -> washer,
              сушилка/сушильная машина -> dryer, варочная панель -> cooktop, микроволновка/микроволновая печь -> microwave,
              морозилка/морозильник -> freezer, вытяжка -> range_hood, винный холодильник -> wine_cooler,
              измельчитель/диспоузер/garbage disposal/garburator -> garburator. If the appliance is not stated, return
              "unknown". With several appliances, appliance_type, brand, model, serial_number and problem describe the first.
            - appliances: EVERY appliance the text names, in the order named, each with its own type, brand, model,
              serial_number and problem ("" when not given). A problem belongs to the appliance it is said about; when no
              problem is named for an appliance, its problem is "Check". "Dishwasher loose, also check dryer and garburator"
              -> [{type "dishwasher", problem "Loose"}, {type "dryer", problem "Check"}, {type "garburator", problem "Check"}].
              Two of the same appliance are two entries. [] when no appliance is named.
            - brand: the manufacturer in its usual English spelling ("элджи" -> "LG", "самсунг" -> "Samsung", "вирпул" -> "Whirlpool").
            - model: only when the text clearly says a model number; "" otherwise (never a guess or a fragment).
              Model and serial numbers: letters said aloud in Russian or English become Latin letters:
              эй/а -> A, би/бэ -> B, си/цэ -> C, ди/дэ -> D, и (as a letter) -> E, эф -> F, джи/гэ/жэ -> G, эйч/аш/ха -> H,
              ай -> I, джей/йот -> J, кей/ка -> K, эл -> L, эм -> M, эн -> N, оу/о -> O, пи/пэ -> P, кью/ку -> Q, ар/эр -> R,
              эс -> S, ти/тэ -> T, ю/у -> U, ви/вэ -> V, дабл ю/дабл в -> W, экс/икс -> X, уай/игрек -> Y, зед/зи/зэт -> Z;
              digits said in words become digits (ноль -> 0). Write the number as one word in capital letters, no spaces
              ("уай джи пять ноль два эс" -> "YG502S").
            - serial_number: only when the text or a photo clearly shows the serial number (S/N), as one word in capitals;
              "" otherwise.
            - problem: a short description of what is wrong, in English ("нужно отремонтировать духовку" -> "Oven repair").
            - Dates: today is {$today}, the time now is {$time} (company time zone {$company->timezone}). Turn "today",
              "tomorrow", "on Monday", "next Friday" into a date (YYYY-MM-DD); a weekday means the next such day after today.
            - Arrival: the company's arrival windows are {$windows}. When the customer's wish fits one window ("morning",
              "after 1"), give that window's start and end. When they name an exact time ("7:45", "13:15", "8 PM", "at 3",
              "between 4 and 6"), give exactly that time, never the nearest window: arrival_start is the time named,
              arrival_end the end named or "" (24-hour HH:MM). Without AM/PM an hour of 1-6 means the afternoon ("at 3" ->
              15:00, "5:30" -> 17:30), 7-11 the morning. When no time is named, arrival_start and arrival_end are "" (never
              guess a time). arrival_now = true only when they want someone right away / as soon as possible today.
            - parts: every part the text names for this job (a part to order or bring), each with name (in English, e.g.
              "drain pump", "door gasket"), part_number (as one word in capitals, "" when not given) and supplier (the store or
              supplier named, "" when not given). [] when no part is named. A part never goes into notes or problem as well.
            - need_parts: true when a part is named in parts, or the text says a part is needed or must be ordered ("need a
              part", "part needed", "order a part", "нужна запчасть", "заказать деталь"); false otherwise.
            - notes: only parking, access (gate, lockbox, key), pets and when to call, in English; "" when nothing. Appliances,
              brands, models and problems NEVER go into notes.
            {$payer}
            - uncertain_fields: the names of the fields whose value you are not sure about (an unclear name spelling, a phone
              with a wrong number of digits, a letter of the model number that could be heard two ways, a guessed appliance
              type). "arrival" stands for arrival_now, arrival_start and arrival_end. [] when you are sure of every value.

            Photos and screenshots: the message may come with photos (a screenshot of the customer's SMS, email or web form, a
            note, an appliance rating plate). Read the customer's first and last name, phone, email, address, appliance, brand,
            model, serial number, problem, date and time from them and from the text together. Take only what you can
            actually read: a value that is cut off, blurred or unreadable is "" and never completed or guessed, except a phone:
            give its digits you can read and put "phone" in uncertain_fields. Ignore the phone's own status bar, the app's buttons and the sender's company
            signature; the customer is the person asking for the repair. Without photos, use the text only.

            Example.
            Text: "Смотри значит забронируй бобби чан только на английском пиши бобби чан телефон двести 30 шесть семь восемь
            восемь пять пять восемь восемь, нужно отремонтировать духовку, номер модели уай джи пять ноль два эс"
            Result: first_name "Bobby", last_name "Chan", phone "2367885588", appliance_type "oven", problem "Oven repair",
            model "YG502S", appliances [{type "oven", brand "", model "YG502S", serial_number "", problem "Oven repair"}],
            customer_role "unknown", bill_to_kind "unknown", together_with [], every other text field "", arrival_now false, uncertain_fields [].
            TEXT;
    }

    /**
     * Known keys only, trimmed strings, a phone in E.164 (as said when it cannot be read), a real date and HH:MM times.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function normalize(array $raw, Company $company, string $text = '', ?User $user = null): array
    {
        $string = fn ($value, int $max = 255) => is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $max) : null;
        $country = $company->country;
        $payer = SpokenPayer::read($raw, $text, $company, $user);
        // A phone is never dropped: what cannot be read is kept as it is and marked as uncertain.
        $phone = SpokenPhone::read($raw['phone'] ?? null, $text, $country);
        $tenantPhone = SpokenPhone::read($raw['tenant_phone'] ?? null, $text, $country);
        $billToPhone = $payer['bill_to']['phone'] ?? null;
        $lost = $phone === null && $tenantPhone === null && blank($billToPhone) ? SpokenPhone::lost($text, $country) : null;
        $uncertain = [
            ...(is_array($raw['uncertain_fields'] ?? null) ? array_intersect(array_filter($raw['uncertain_fields'], 'is_string'), self::FIELDS) : []),
            ...($lost !== null || SpokenPhone::unsure($phone, $country) ? ['phone'] : []),
            ...(SpokenPhone::unsure($tenantPhone, $country) ? ['tenant'] : []),
            ...(SpokenPhone::unsure($billToPhone, $country) ? ['bill_to'] : []),
        ];
        $email = $string($raw['email'] ?? null);
        $hasParts = collect(is_array($raw['parts'] ?? null) ? $raw['parts'] : [])->contains(fn ($part) => is_array($part) && $string($part['name'] ?? null) !== null);
        // "67-9715 161 St": the number before the dash is always the unit (an answer that says otherwise is corrected).
        $fixed = UnitAddress::correct($string($raw['address']['line1'] ?? null), $string($raw['unit'] ?? null, 50), $text);
        $address = is_array($raw['address'] ?? null) && $fixed['line1'] !== null ? [
            'line1' => $fixed['line1'],
            'city' => $string($raw['address']['city'] ?? null, 100),
            'region' => $string($raw['address']['region'] ?? null, 50),
            'postal_code' => $string($raw['address']['postal_code'] ?? null, 20),
        ] : null;
        $date = $string($raw['date'] ?? null, 10);
        $model = $string($raw['model'] ?? null, 100);
        $serial = (string) preg_replace('/\s+/u', '', mb_strtoupper((string) $string($raw['serial_number'] ?? null, 100)));
        $time = fn ($value) => is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1 ? $value : null;
        $start = $time($raw['arrival_start'] ?? null);
        $end = $time($raw['arrival_end'] ?? null);

        if ($date !== null && (CarbonImmutable::canBeCreatedFromFormat($date, 'Y-m-d') === false || CarbonImmutable::createFromFormat('Y-m-d', $date)?->format('Y-m-d') !== $date)) {
            $date = null;
        }

        // The exact time named in the text wins (never the nearest window); a start without an end is a two-hour
        // window; no time named = no time ("No time"), never a guess.
        $spoken = SpokenTime::find($text);
        if ($spoken !== null) {
            $end = $start === $spoken['start'] && $end !== null && $end > $start ? $end : $spoken['end'];
            $start = $spoken['start'];
        } elseif ($start !== null && ($end === null || $end <= $start)) {
            $end = SpokenTime::plus($start);
        } elseif ($start === null) {
            $end = null;
        }

        return [
            'first_name' => $string($raw['first_name'] ?? null, 100),
            'last_name' => $string($raw['last_name'] ?? null, 100),
            'phone' => $phone ?? $lost,
            'email' => $email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_strtolower($email) : null,
            'address' => $address,
            'unit' => $fixed['unit'],
            'buzzer' => $string($raw['buzzer'] ?? null, 100),
            'appliance_type' => ApplianceType::tryFrom((string) ($raw['appliance_type'] ?? ''))?->value,
            'brand' => $string($raw['brand'] ?? null, 100),
            // A model number is one word in capitals ("yg 502 s" -> "YG502S").
            'model' => self::modelNumber($model),
            'serial_number' => $serial === '' ? null : $serial,
            'problem' => $string($raw['problem'] ?? null, 5000),
            'appliances' => self::appliances($raw),
            'date' => $date,
            'arrival_now' => ($raw['arrival_now'] ?? false) === true,
            'arrival_start' => $start,
            'arrival_end' => $end,
            'notes' => $string($raw['notes'] ?? null, 5000),
            'tenant_name' => $string($raw['tenant_name'] ?? null),
            'tenant_phone' => $tenantPhone,
            'tenant_email' => ($tenantEmail = $string($raw['tenant_email'] ?? null)) !== null && filter_var($tenantEmail, FILTER_VALIDATE_EMAIL) ? mb_strtolower($tenantEmail) : null,
            'parts' => collect(is_array($raw['parts'] ?? null) ? $raw['parts'] : [])
                ->filter(fn ($part) => is_array($part) && $string($part['name'] ?? null) !== null)
                ->take(10)
                ->map(fn (array $part) => [
                    'name' => $string($part['name'], 255),
                    'part_number' => ($number = $string($part['part_number'] ?? null, 100)) === null ? null : (string) preg_replace('/\s+/u', '', mb_strtoupper($number)),
                    'supplier' => $string($part['supplier'] ?? null, 255),
                ])->values()->all(),
            'need_parts' => ($raw['need_parts'] ?? false) === true || $hasParts || PartNeeded::said($text),
            ...$payer,
            'uncertain_fields' => array_values(array_unique($uncertain)),
        ];
    }
}
