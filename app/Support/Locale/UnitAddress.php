<?php

namespace App\Support\Locale;

/**
 * Splits the unit (apartment, suite, townhouse) out of a typed street line, North American style (December 7 task):
 *
 *   "67-9715 161 St"            -> unit 67, street "9715 161 St" (UNIT-HOUSE STREET: the number before the dash is
 *                                  always the unit, the one after it the house number)
 *   "#67 9715 161 St"           "Unit 67, 9715 161 St"     "Apt 67 9715 161 St"
 *   "Suite 67 - 9715 161 St"    "TH 67 9715 161 St"        "9715 161 St #67"        "9715 161 St Unit 67"
 *
 * Whatever follows the street (", Surrey, BC") is kept as it is. A line without a unit comes back unchanged.
 */
class UnitAddress
{
    /** Words that name a unit: unit, apartment, suite, townhouse, "#". */
    private const WORD = '(?:unit|apt\.?|apartment|suite|ste\.?|th|townhouse|#)';

    /** A unit number: "67", "204B", "B2", "PH1". */
    private const UNIT = '([A-Za-z]{0,2}\d+[A-Za-z]?|[A-Za-z])';

    /** A house number followed by the street ("9715 161 St"). */
    private const STREET = '(\d+[A-Za-z]?\s+\S.*)';

    /**
     * @return array{unit: string|null, street: string}
     */
    public static function split(?string $line): array
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', (string) $line));
        $segments = array_values(array_filter(array_map('trim', explode(',', $line)), fn (string $s) => $s !== ''));

        if ($segments === []) {
            return ['unit' => null, 'street' => $line];
        }

        $word = self::WORD;
        $unit = self::UNIT;
        $street = self::STREET;
        $found = null;

        // "Unit 67, 9715 161 St": the unit on its own before the street.
        if (count($segments) > 1 && preg_match("/^{$word}\s*#?\s*{$unit}$/i", $segments[0], $m) && preg_match("/^{$street}$/", $segments[1])) {
            $found = $m[1];
            array_shift($segments);
        } elseif (preg_match("/^{$word}\s*#?\s*{$unit}\s*(?:[-–,]\s*)?{$street}$/iu", $segments[0], $m)) {
            // "#67 9715 161 St", "Apt 67 9715 161 St", "Suite 67 - 9715 161 St", "TH 67 9715 161 St"
            $found = $m[1];
            $segments[0] = $m[2];
        } elseif (preg_match("/^{$unit}\s*[-–]\s*{$street}$/u", $segments[0], $m)) {
            // "67-9715 161 St": UNIT-HOUSE STREET, the unit always first.
            $found = $m[1];
            $segments[0] = $m[2];
        } elseif (preg_match("/^(\d+[A-Za-z]?\s+\S.*?)\s*(?:\s(?:unit|apt\.?|apartment|suite|ste\.?)\s*#?|#)\s*{$unit}$/iu", $segments[0], $m)) {
            // "9715 161 St #67", "9715 161 St Unit 67"
            $found = $m[2];
            $segments[0] = trim($m[1]);
        } elseif (count($segments) > 1 && preg_match("/^{$street}$/", $segments[0]) && preg_match("/^{$word}\s*#?\s*{$unit}$/i", $segments[1], $m)) {
            // "9715 161 St, Unit 67, Surrey"
            $found = $m[1];
            array_splice($segments, 1, 1);
        }

        if ($found === null) {
            return ['unit' => null, 'street' => $line];
        }

        return ['unit' => strtoupper($found), 'street' => implode(', ', $segments)];
    }

    /**
     * A parsed street line and unit made consistent: the unit read from the line wins over a unit given beside it
     * (an AI answer that put the house number into the unit is corrected here).
     *
     * @return array{unit: string|null, line1: string|null}
     */
    public static function fix(?string $line1, ?string $unit): array
    {
        $split = self::split($line1);

        if ($split['unit'] !== null) {
            return ['unit' => $split['unit'], 'line1' => $split['street']];
        }

        $unit = trim((string) $unit);

        return ['unit' => $unit === '' ? null : $unit, 'line1' => $line1 === null ? null : trim($line1)];
    }

    /**
     * An AI answer checked against the text it was read from: when the text says "67-9715 161 St", the unit is 67
     * and the house number 9715 whatever the answer says (an answer that put 9715 into the unit, or dropped the unit,
     * is corrected). Without such a line in the text the answer is only made consistent (fix()).
     *
     * @return array{unit: string|null, line1: string|null}
     */
    public static function correct(?string $line1, ?string $unit, ?string $text): array
    {
        $fixed = self::fix($line1, $unit);

        if ($fixed['line1'] === null || ! preg_match('/(?<![\d+\-\/])([A-Za-z]?\d{1,5}[A-Za-z]?)\s*-\s*(\d{1,6}[A-Za-z]?)\s+([A-Za-z0-9][^,\n]*?)\s*(?=,|\n|$|\.(?:\s|$))/u', (string) $text, $m)) {
            return $fixed;
        }

        [, $textUnit, $house, $street] = $m;
        $answer = mb_strtolower($fixed['line1'].' '.$fixed['unit']);
        $firstWord = mb_strtolower((string) strtok($street, ' '));

        // Only the address the answer is about (never a phone number or another pair of numbers in the text).
        if (! str_contains($answer, mb_strtolower($house)) && ! str_contains($answer, $firstWord)) {
            return $fixed;
        }

        if (strtoupper($textUnit) === strtoupper((string) $fixed['unit']) && str_starts_with($fixed['line1'], $house.' ')) {
            return $fixed;
        }

        return ['unit' => strtoupper($textUnit), 'line1' => trim("{$house} {$street}")];
    }

    /**
     * The street line shown with its unit: "67-9715 161 St" where units go first with a dash (US, Canada), else
     * "Unit 67, 9715 161 St".
     */
    public static function join(?string $unit, string $street, ?string $country): string
    {
        $unit = self::bare($unit);

        if ($unit === '') {
            return $street;
        }

        if (self::dashed($unit, $street, $country)) {
            return "{$unit}-{$street}";
        }

        return __('properties.unit_prefix', ['unit' => $unit]).', '.$street;
    }

    /**
     * Whether this unit is written before the house number with a dash ("67-9715 161 St"): in the US and Canada, for
     * a short unit and a street line that starts with the house number.
     */
    public static function dashed(?string $unit, string $street, ?string $country): bool
    {
        $unit = self::bare($unit);

        return $unit !== '' && (Countries::addressFormat($country)['unit'] ?? 'prefix') === 'dash'
            && preg_match('/^\d/', trim($street)) === 1 && preg_match('/^[\p{L}\d]{1,8}$/u', $unit) === 1;
    }

    /** "Unit 4" (as an import may keep it) is the unit "4". */
    private static function bare(?string $unit): string
    {
        return trim((string) preg_replace('/^(?:unit|apt\.?|apartment|suite|ste\.?|#)\s*#?\s*/i', '', trim((string) $unit)));
    }
}
