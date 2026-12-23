<?php

namespace App\Services\AI;

use App\Models\Company;
use App\Models\User;
use App\Support\Ai\SpokenPayer;
use App\Support\Ai\SpokenPhone;
use App\Support\Jobs\SpokenTime;
use App\Support\Locale\RelativeDate;
use App\Support\Parts\PartNeeded;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;

/**
 * "Quick edit" of a booking (owner's task of November 18): the booking as it is now and what the person said or typed
 * ("move to Thursday after 1, it's Bob not Rob") go to AI_MODEL_BOOKING; only the fields named in the text come back.
 * Nothing is saved: the edit form is filled and highlighted, and the person presses Save.
 */
class BookingEditor
{
    public const FIELDS = ['date', 'arrival', 'technician', 'first_name', 'last_name', 'phone', 'email', 'address', 'problem', 'notes', 'appliances', 'customer_role', 'bill_to', 'together'];

    public function __construct(private readonly AiService $ai) {}

    /**
     * @param  array<string, mixed>  $current  date, start_time, end_time, technician, first_name, last_name, phone, email, address, problem, notes
     * @param  list<array{id: int, name: string}>  $technicians
     * @return array<string, mixed> Only the changed fields (form keys); [] when nothing was understood.
     *
     * @throws AiUnavailable
     */
    public function edit(string $text, array $current, array $technicians, Company $company, User $user): array
    {
        $raw = $this->ai->send(
            AiFeature::BookingEdit,
            $company,
            $user,
            $this->instructions($company, $technicians),
            [['role' => 'user', 'content' => 'Booking now: '.json_encode(array_diff_key($current, ['technician_ids' => true]), JSON_UNESCAPED_UNICODE)."\n\nChange: ".trim($text)]],
            schema: self::schema(),
            maxTokens: 1000,
            effort: 'low',
        )->json();

        return self::normalize($raw, $technicians, $company, $text, $user, $current);
    }

    /**
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        $text = ['type' => 'string'];
        $properties = [
            'changed_fields' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => self::FIELDS]],
            'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD or the words said ("tomorrow", "thursday")'],
            'arrival_start' => ['type' => 'string', 'description' => 'HH:MM'],
            'arrival_end' => ['type' => 'string', 'description' => 'HH:MM'],
            'arrival_now' => ['type' => 'boolean'],
            'technician' => $text,
            'first_name' => $text,
            'last_name' => $text,
            'phone' => $text,
            'email' => $text,
            'address' => $text,
            'problem' => $text,
            'notes' => $text,
            // Several appliances (December 18 task): the whole new list when they change.
            'appliances' => QuickBookingParser::appliancesSchema(),
            // "Part needed" said (December 8 task): the job goes to Need to order parts; the part named, if any.
            'need_parts' => ['type' => 'boolean'],
            'part_name' => $text,
            'part_number' => $text,
            // Who called, who pays and who goes together (December 23 task).
            ...SpokenPayer::schema(),
        ];

        return ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }

    /**
     * @param  list<array{id: int, name: string}>  $technicians
     */
    private function instructions(Company $company, array $technicians): string
    {
        $today = CarbonImmutable::now($company->timezone)->format('Y-m-d (l)');
        $windows = implode(', ', array_map(fn (array $w) => "{$w['start']}-{$w['end']}", $company->arrivalWindows()));
        $people = implode(', ', array_map(fn (array $t) => $t['name'], $technicians)) ?: '(none)';

        $payer = str_replace("\n", "\n            ", SpokenPayer::rules());
        $phones = str_replace("\n", "\n              ", SpokenPhone::RULE);

        return <<<TEXT
            You change an existing booking of a repair company by what the office person says (Russian, English or mixed).
            Return ONLY what they ask to change, in changed_fields; every other field is "" (or false) and is kept as it is.
            - Values in English; names in Cyrillic written in Latin letters; numbers said in words become digits.
            - date: YYYY-MM-DD when sure, otherwise the words said ("tomorrow", "thursday"). Today is {$today}
              (time zone {$company->timezone}).
            - arrival: "arrival" in changed_fields with arrival_start/arrival_end (HH:MM, 24 h) for a new time or window;
              the company's windows are {$windows}; an exact time said ("7:45", "8 PM", "at 3") is kept exactly, never moved to
              a window; arrival_end "" when no end is said; without AM/PM an hour of 1-6 is the afternoon;
              arrival_now = true for "now / right away".
            - phone: the customer's new phone. {$phones}
            - technician: one of these names exactly: {$people}.
            - address: the full new street address as said.
            - problem: appliance and what is wrong ("Dryer not heating").
            - appliances: when they add or remove an appliance or change what is wrong with one, "appliances" in
              changed_fields with the WHOLE new list (the booking's appliances plus the change), each with its own type,
              brand, model, serial_number and problem; "Check" when no problem is named for it. [] when appliances do not
              change. "Also check the garburator" on a booking with [dishwasher: loose] -> [dishwasher "Loose",
              garburator "Check"].
            - notes: the full new note text: only parking, access, pets and when to call. Appliances and problems NEVER
              go into notes.
            - need_parts: true when they say a part is needed or must be ordered ("need a part", "order the drain pump",
              "нужна запчасть", "заказать деталь"); part_name (in English) and part_number of the part named, "" when none.
              need_parts is reported on its own, not in changed_fields.
            {$payer}
            - "customer_role" in changed_fields when they say the customer is a tenant or the owner, "bill_to" when they say who
              pays or give a billing address, "together" when somebody joins the job ("technician" is for giving it to one
              person instead).
            If you cannot tell what to change, return changed_fields [].
            TEXT;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  list<array{id: int, name: string}>  $technicians
     * @param  array<string, mixed>  $current
     * @return array<string, mixed>
     */
    private static function normalize(array $raw, array $technicians, Company $company, string $text = '', ?User $user = null, array $current = []): array
    {
        $fields = array_values(array_intersect(self::FIELDS, array_filter((array) ($raw['changed_fields'] ?? []), 'is_string')));
        // An exact time said ("at 7:45", "8 PM") is kept as said, never moved to a window.
        $spoken = SpokenTime::find($text);
        if ($spoken !== null && ! in_array('arrival', $fields, true)) {
            $fields[] = 'arrival';
        }
        $string = fn (string $key, int $max = 255) => is_string($raw[$key] ?? null) && trim($raw[$key]) !== '' ? mb_substr(trim($raw[$key]), 0, $max) : null;
        $time = fn (string $key) => is_string($raw[$key] ?? null) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $raw[$key]) === 1 ? $raw[$key] : null;
        $changes = [];

        // Who pays and who goes together: what the words say, listed by the AI or not (December 23 task).
        $payer = SpokenPayer::read($raw, $text, $company, $user);
        if (in_array('customer_role', $fields, true) && $payer['customer_role'] !== null) {
            $changes['customer_role'] = $payer['customer_role'];
        }
        if ($payer['bill_to'] !== null) {
            $changes['bill_to'] = $payer['bill_to'];
        }
        if ($payer['together_ids'] !== []) {
            // They join: whoever is on the job stays.
            $changes['technician_ids'] = array_values(array_unique([...array_map('intval', (array) ($current['technician_ids'] ?? [])), ...$payer['together_ids']]));
            $fields = array_values(array_diff($fields, ['technician']));
        }
        $fields = array_values(array_diff($fields, ['customer_role', 'bill_to', 'together']));
        // A new phone the AI gave but did not list as changed.
        $said = SpokenPhone::read($raw['phone'] ?? null, $text, $company->country);
        if ($said !== null && ! in_array('phone', $fields, true)
            && PhoneNumber::key($said, $company->country) !== PhoneNumber::key((string) ($current['phone'] ?? ''), $company->country)) {
            $fields[] = 'phone';
        }

        foreach ($fields as $field) {
            switch ($field) {
                case 'date':
                    if (($date = RelativeDate::resolve($string('date', 40), $company)) !== null) {
                        $changes['date'] = $date;
                    }
                    break;
                case 'arrival':
                    if (($raw['arrival_now'] ?? false) === true) {
                        $now = CarbonImmutable::now($company->timezone);
                        $start = $now->setTime($now->hour, intdiv($now->minute, 15) * 15)->addMinutes(15);
                        $changes += ['date' => $now->toDateString(), 'start_time' => $start->format('H:i'), 'end_time' => $start->addHours(2)->format('H:i'), 'now' => true];
                    } elseif ($spoken !== null) {
                        $end = $time('arrival_end');
                        $changes['start_time'] = $spoken['start'];
                        $changes['end_time'] = $time('arrival_start') === $spoken['start'] && $end !== null && $end > $spoken['start'] ? $end : $spoken['end'];
                    } elseif (($start = $time('arrival_start')) !== null) {
                        $end = $time('arrival_end');
                        $changes['start_time'] = $start;
                        $changes['end_time'] = $end !== null && $end > $start ? $end : SpokenTime::plus($start);
                    }
                    break;
                case 'technician':
                    $name = mb_strtolower((string) $string('technician'));
                    $match = collect($technicians)->first(fn (array $t) => mb_strtolower($t['name']) === $name)
                        ?? collect($technicians)->first(fn (array $t) => $name !== '' && str_contains(mb_strtolower($t['name']), $name));
                    if ($match !== null) {
                        $changes['technician_id'] = (string) $match['id'];
                        $changes['technician_ids'] = [(int) $match['id']];
                    }
                    break;
                case 'appliances':
                    if (($appliances = QuickBookingParser::appliances(['appliances' => $raw['appliances'] ?? []])) !== []) {
                        $changes['appliances'] = $appliances;
                    }
                    break;
                case 'phone':
                    // Never dropped: a number that cannot be read goes into the field as it is, marked as uncertain.
                    if (($phone = SpokenPhone::read($raw['phone'] ?? null, $text, $company->country)) !== null) {
                        $changes['phone'] = $phone;
                    }
                    break;
                case 'email':
                    $email = $string('email');
                    if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        $changes['email'] = mb_strtolower($email);
                    }
                    break;
                default:
                    $value = $string($field, $field === 'problem' || $field === 'notes' ? 5000 : 255);
                    if ($value !== null) {
                        $changes[$field] = $value;
                    }
            }
        }

        // "Part needed" (December 8 task): Need to order parts, with the part named (if any) for Parts → To order.
        if (($raw['need_parts'] ?? false) === true || PartNeeded::said($text)) {
            $changes['need_parts'] = true;
            $name = is_string($raw['part_name'] ?? null) && trim($raw['part_name']) !== '' ? mb_substr(trim($raw['part_name']), 0, 255) : null;
            $number = is_string($raw['part_number'] ?? null) && trim($raw['part_number']) !== '' ? (string) preg_replace('/\s+/u', '', mb_strtoupper(mb_substr(trim($raw['part_number']), 0, 100))) : null;
            if ($name !== null) {
                $changes['parts'] = [['name' => $name, 'part_number' => $number, 'supplier' => null]];
            }
        }

        return $changes;
    }
}
