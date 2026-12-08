<?php

namespace App\Support\Jobs;

use Carbon\CarbonImmutable;

/**
 * The arrival time named in a booking text, read by code (December 7 task): "7:45", "13:15", "8 PM", "at 3",
 * "between 4 and 6", "tomorrow 5:30", "в 15:30". The exact time is kept, never moved to the nearest window; the end
 * is two hours later unless the text names one. Without AM / PM an hour of 1–6 is in the afternoon (a repair visit
 * at 5:30 is 17:30), 7–11 in the morning. A text with no clear time gives null ("No time"): nothing is guessed.
 */
class SpokenTime
{
    /** Minutes of a window whose end is not named. */
    public const WINDOW_MINUTES = 120;

    private const MERIDIEM = '\s*(a\.?\s?m\.?|p\.?\s?m\.?)';

    /**
     * @return array{start: string, end: string}|null HH:MM, 24-hour.
     */
    public static function find(?string $text): ?array
    {
        $text = mb_strtolower(' '.trim((string) $text).' ');
        if (trim($text) === '') {
            return null;
        }

        $m = self::MERIDIEM;
        $hour = '(\d{1,2})(?::([0-5]\d))?';

        // "between 4 and 6", "from 4 to 6 pm", "4-6pm", "с 4 до 6"
        if (preg_match("/(?:between|from|с)\s+{$hour}(?:{$m})?\s*(?:and|to|till|until|-|–|до)\s*{$hour}(?:{$m})?(?![\d:])/u", $text, $x)
            || preg_match("/(?<![\d:.\/-]){$hour}(?:{$m})?\s*[-–]\s*{$hour}{$m}/u", $text, $x)) {
            $endMeridiem = $x[6] ?? '';
            $start = self::clock($x[1], $x[2] ?? '', ($x[3] ?? '') !== '' ? $x[3] : $endMeridiem);
            $end = self::clock($x[4], $x[5] ?? '', $endMeridiem);
            if ($start !== null && $end !== null) {
                if ($end <= $start && ($x[3] ?? '') === '' && $endMeridiem === '') {
                    $end = null;
                }

                return ['start' => $start, 'end' => $end !== null && $end > $start ? $end : self::plus($start)];
            }
        }

        // "7:45", "13:15", "5:30 pm"
        if (preg_match("/(?<![\d:.\/+-])(\d{1,2}):([0-5]\d)(?:{$m})?(?![\d:])/u", $text, $x)) {
            $start = self::clock($x[1], $x[2], $x[3] ?? '');

            return $start === null ? null : ['start' => $start, 'end' => self::plus($start)];
        }

        // "8 PM", "8pm", "at 3", "at 3 pm", "в 3"
        if (preg_match("/(?<![\d:.\/+-])(\d{1,2}){$m}(?![a-z])/u", $text, $x)) {
            $start = self::clock($x[1], '', $x[2]);

            return $start === null ? null : ['start' => $start, 'end' => self::plus($start)];
        }
        if (preg_match("/\b(?:at|around|by|в|к)\s+(\d{1,2})(?:\s*o'?clock|\s*час\w*)?(?=[\s,.!?;]|$)(?![\s]*(?:st|nd|rd|th|am|pm|floor)\b)/u", $text, $x)) {
            $start = self::clock($x[1], '', '');

            return $start === null ? null : ['start' => $start, 'end' => self::plus($start)];
        }

        return null;
    }

    /** "HH:MM" two hours (a window) later, kept within the day. */
    public static function plus(string $start, int $minutes = self::WINDOW_MINUTES): string
    {
        $time = CarbonImmutable::createFromFormat('H:i', $start);
        $end = $time->addMinutes($minutes);

        return $end->isSameDay($time) ? $end->format('H:i') : '23:59';
    }

    private static function clock(string $hour, string $minute, string $meridiem): ?string
    {
        $h = (int) $hour;
        $min = $minute === '' ? 0 : (int) $minute;
        $meridiem = str_replace(['.', ' '], '', $meridiem);

        if ($h > 23 || $min > 59 || ($meridiem !== '' && ($h < 1 || $h > 12))) {
            return null;
        }

        if ($meridiem === 'pm' && $h < 12) {
            $h += 12;
        } elseif ($meridiem === 'am' && $h === 12) {
            $h = 0;
        } elseif ($meridiem === '' && $h >= 1 && $h <= 6) {
            // No AM / PM: an hour of 1–6 is a visit in the afternoon.
            $h += 12;
        }

        return sprintf('%02d:%02d', $h, $min);
    }
}
