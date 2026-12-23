<?php

namespace App\Support\Ai;

use App\Support\PhoneNumber;

/**
 * A phone number dictated, pasted or read from a photo is never dropped: one that cannot be read goes into the phone
 * field as it is, and the field is marked as uncertain. A country code said or written in the text is kept.
 */
class SpokenPhone
{
    /** Seven digits and more, with the punctuation phones are written with; not a part of a word or of an email. */
    private const NUMBER = '/(?<![\p{L}\p{N}@.\/_-])\+?\(?\d[\d ().\x{00A0}-]{5,}\d(?![\p{L}\p{N}@])/u';

    /** The rule for the AI prompts. */
    public const RULE = <<<'TEXT'
        Phone numbers: never leave out a phone number that is said, written or shown in a photo, whatever its country and
        however many digits it has; when digits look missing or extra, or one is hard to read, give the digits there are
        and list the field as uncertain where such a list exists. A country code that is said or written is kept, with
        "+" before it ("плюс сорок четыре двадцать ..." -> "+4420...", "011 44 20 ..." -> "+4420...", "a Ukrainian number
        050 123 45 67" -> "+380501234567"). Never add a country code that is neither said nor written.
        TEXT;

    /**
     * The number for the phone field: E.164, or as written when it cannot be read. Null when there is none.
     */
    public static function read(mixed $value, string $text, ?string $country): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $number = PhoneNumber::normalize(self::withCode(trim((string) $value), $text), $country);

        return $number === '' ? null : $number;
    }

    /**
     * A phone written in the text that the AI's answer lost.
     */
    public static function lost(string $text, ?string $country): ?string
    {
        // Dates ("2026-12-24 10:30") have as many digits as a phone.
        $text = (string) preg_replace('/\b\d{4}-\d{1,2}-\d{1,2}\b|\b\d{1,2}:\d{2}\b/', ' | ', $text);
        preg_match_all(self::NUMBER, $text, $matches);

        foreach ($matches[0] as $number) {
            if (strlen(PhoneNumber::digits($number)) >= 10 && PhoneNumber::isPossible($number, $country)) {
                return PhoneNumber::normalize($number, $country);
            }
        }

        return null;
    }

    /**
     * Whether a phone field is filled with a number that cannot be read.
     */
    public static function unsure(?string $number, ?string $country): bool
    {
        return filled($number) && ! PhoneNumber::isPossible($number, $country);
    }

    /**
     * Gives back the country code the text has and the answer lost ("+45 12 34 56 78" answered as "12345678").
     */
    private static function withCode(string $number, string $text): string
    {
        $digits = PhoneNumber::digits($number);
        if (str_starts_with($number, '+') || strlen($digits) < 6) {
            return $number;
        }

        preg_match_all('/(?<![\d+])(?:\+|011|00)[\d ().\x{00A0}-]{7,}\d/u', $text, $matches);
        foreach ($matches[0] as $written) {
            $all = (string) preg_replace('/^(?:011|00)/', '', PhoneNumber::digits($written));
            foreach (array_unique([$digits, ltrim($digits, '0')]) as $national) {
                $at = $national === '' ? false : strpos($all, $national);
                if ($at !== false && $at >= 1 && $at <= 4) {
                    return '+'.substr($all, 0, $at).$national;
                }
                if ($at === 0) {
                    return '+'.$national;
                }
            }
        }

        return $number;
    }
}
