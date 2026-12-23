<?php

namespace App\Support;

use App\Support\Tenancy\CurrentCompany;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use libphonenumber\ValidationResult;

/**
 * Phone numbers are stored in E.164 (+16045551234, +442079460958) and shown one way everywhere: "+1 (604) 555-1234"
 * for the USA and Canada, "+44 20 7946 0958" for the rest of the world. The same rule is in resources/js/lib/phone.ts;
 * tests/fixtures/phone-numbers.json keeps the two together.
 *
 * How a number is read:
 * - with "+", "011" or "00" it is international;
 * - otherwise a real number of the given country (default: the current company's country), then ten digits that can be
 *   a US or Canadian number;
 * - what is left is tried as an international number typed without its "+" (442079460958).
 * A number that cannot be read is kept as it was typed: it never gets a "+" and never stops anything from being saved.
 */
class PhoneNumber
{
    /** The longest number the columns hold. */
    private const MAX_LENGTH = 32;

    /** The length of customer_phones.number_normalized. */
    private const KEY_LENGTH = 20;

    public static function normalize(?string $number, ?string $country = null): string
    {
        $number = trim((string) $number);

        if (self::digits($number) === '') {
            return '';
        }

        $parsed = self::parse($number, $country);

        return $parsed !== null
            ? PhoneNumberUtil::getInstance()->format($parsed, PhoneNumberFormat::E164)
            : trim(mb_substr($number, 0, self::MAX_LENGTH));
    }

    /**
     * What a number is found and compared by: its E.164 form, or only the digits of a number that cannot be read, so the
     * same number typed another way ("555-0142", "555 0142") is still the same.
     */
    public static function key(?string $number, ?string $country = null): string
    {
        $normalized = self::normalize($number, $country);

        return self::parse($normalized, $country) !== null ? $normalized : substr(self::digits($normalized), -self::KEY_LENGTH);
    }

    /**
     * Whether the number can be read (lenient: the length for its country, no check of real number ranges, so test and
     * new numbers are accepted). Only such a number is texted.
     */
    public static function isPossible(?string $number, ?string $country = null): bool
    {
        return self::parse(trim((string) $number), $country) !== null;
    }

    /**
     * For people to read (screens, texts, PDFs, emails). A number that cannot be read is shown as stored.
     */
    public static function display(?string $number, ?string $country = null): string
    {
        $number = trim((string) $number);
        $parsed = self::parse($number, $country);

        if ($parsed === null) {
            return $number;
        }

        if ($parsed->getCountryCode() === 1) {
            $digits = (string) $parsed->getNationalNumber();

            return '+1 ('.substr($digits, 0, 3).') '.substr($digits, 3, 3).'-'.substr($digits, 6);
        }

        // Groups apart by spaces only, as on the screens (some countries' formats have dashes).
        return (string) preg_replace('/[^\d+]+/', ' ', PhoneNumberUtil::getInstance()->format($parsed, PhoneNumberFormat::INTERNATIONAL));
    }

    public static function digits(?string $value): string
    {
        return preg_replace('/\D+/', '', (string) $value) ?? '';
    }

    /**
     * Digits to look for in stored numbers when searching. A whole number in any format ("011 44 20 7946 0958",
     * "(604) 555-1234") is looked for by the digits it is stored with, a US or Canadian one without its leading "1"; a
     * part of one ("020 7946", "0142") without its trunk or international prefix.
     */
    public static function searchDigits(string $term): string
    {
        $term = trim($term);
        $digits = self::digits($term);
        $parsed = strlen($digits) >= 10 ? self::parse($term, null) : null;

        if ($parsed !== null) {
            $national = (string) $parsed->getNationalNumber();

            return $parsed->getCountryCode() === 1 ? $national : self::digits(self::normalize($term));
        }

        if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
            return substr($digits, 1);
        }

        if (str_starts_with($term, '+')) {
            return $digits;
        }

        // "011 44 20 79": an international number being typed.
        return strlen($digits) > 7 && str_starts_with($digits, '011') ? substr($digits, 3) : ltrim($digits, '0');
    }

    public static function defaultCountry(): string
    {
        return app(CurrentCompany::class)->get()?->country ?? 'US';
    }

    private static function parse(string $number, ?string $country): ?\libphonenumber\PhoneNumber
    {
        $digits = self::digits($number);
        $explicit = str_starts_with($number, '+');

        if ($digits === '') {
            return null;
        }

        if ($explicit) {
            // "+011 44 …" and "+00 44 …": both prefixes typed.
            return self::read($number) ?? self::afterPrefix($digits);
        }

        $country = strtoupper($country ?? self::defaultCountry());
        $util = PhoneNumberUtil::getInstance();

        // Another country's own numbers first: ten digits are a usual length there too.
        $local = $util->getCountryCodeForRegion($country) === 1 ? null : self::read($number, $country);
        if ($local !== null && $util->isValidNumber($local)) {
            return $local;
        }

        if (str_starts_with($digits, '011') || str_starts_with($digits, '00')) {
            return self::afterPrefix($digits) ?? $local;
        }

        $ten = strlen($digits) === 11 && $digits[0] === '1' ? substr($digits, 1) : $digits;

        // An area code and an exchange never start with 0 or 1.
        if (preg_match('/^[2-9]\d{2}[2-9]\d{6}$/', $ten) === 1) {
            return self::read('+1'.$ten);
        }

        $international = self::read('+'.$digits);
        if ($international !== null && $util->isValidNumber($international)) {
            return $international;
        }

        return $local ?? (preg_match('/^[2-9]\d{9}$/', $ten) === 1 ? self::read('+1'.$ten) : null);
    }

    private static function afterPrefix(string $digits): ?\libphonenumber\PhoneNumber
    {
        $rest = preg_replace('/^(?:011|00)/', '', $digits, 1, $cut);

        return $cut === 1 ? self::read('+'.$rest) : null;
    }

    private static function read(string $number, ?string $country = null): ?\libphonenumber\PhoneNumber
    {
        $util = PhoneNumberUtil::getInstance();

        try {
            $parsed = $util->parse($number, $country);
        } catch (NumberParseException) {
            return null;
        }

        if ($util->isPossibleNumberWithReason($parsed) !== ValidationResult::IS_POSSIBLE) {
            return null;
        }

        // A US or Canadian area code never starts with 0 or 1.
        return $parsed->getCountryCode() !== 1 || preg_match('/^[2-9]\d{9}$/', (string) $parsed->getNationalNumber()) === 1 ? $parsed : null;
    }
}
