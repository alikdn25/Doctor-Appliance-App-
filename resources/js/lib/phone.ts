import { usePage } from '@inertiajs/react';
import type { CountryCode, PhoneNumber } from 'libphonenumber-js/max';
import {
    getCountryCallingCode,
    isSupportedCountry,
    parsePhoneNumberFromString,
} from 'libphonenumber-js/max';
import { useCallback } from 'react';

/**
 * Phones are stored in E.164 (+16045550142) and shown one way everywhere: "+1 (604) 555-0142" for the USA and Canada,
 * "+44 20 7946 0958" for the rest of the world. Links (tel:, sms:, WhatsApp) use the E.164 value.
 *
 * The same rule is on the server (app/Support/PhoneNumber.php); tests/fixtures/phone-numbers.json keeps the two
 * together. With "+", "011" or "00" a number is international; otherwise a real number of the company's country, then
 * ten digits that can be a US or Canadian number; what is left is tried as an international number typed without its
 * "+". A number that cannot be read stays as typed. (The "max" metadata: the same number ranges as the server's.)
 */
const digitsOf = (value: string) => value.replace(/\D/g, '');

function read(value: string, country?: CountryCode): PhoneNumber | null {
    const parsed = parsePhoneNumberFromString(value, country);

    if (!parsed?.isPossible()) {
        return null;
    }

    // A whole US or Canadian number has its area code, which never starts with 0 or 1.
    return parsed.countryCallingCode === '1' &&
        !/^[2-9]\d{9}$/.test(parsed.nationalNumber)
        ? null
        : parsed;
}

function afterPrefix(digits: string): PhoneNumber | null {
    const prefix = /^(?:011|00)/.exec(digits)?.[0];

    return prefix ? read(`+${digits.slice(prefix.length)}`) : null;
}

/** Whether a number without a country code is first read as a US or Canadian one. */
const isNorthAmerican = (country: string) =>
    !isSupportedCountry(country) || getCountryCallingCode(country) === '1';

export function parsePhone(
    value: string | null | undefined,
    country: string,
): PhoneNumber | null {
    const typed = (value ?? '').trim();
    const digits = digitsOf(typed);

    if (!digits) {
        return null;
    }
    if (typed.startsWith('+')) {
        return read(typed) ?? afterPrefix(digits);
    }

    // Another country's own numbers first: ten digits are a usual length there too.
    const local = isNorthAmerican(country)
        ? null
        : read(typed, country as CountryCode);
    if (local?.isValid()) {
        return local;
    }
    if (/^(?:011|00)/.test(digits)) {
        return afterPrefix(digits) ?? local;
    }

    const ten =
        digits.length === 11 && digits.startsWith('1')
            ? digits.slice(1)
            : digits;
    // An area code and an exchange never start with 0 or 1.
    if (/^[2-9]\d{2}[2-9]\d{6}$/.test(ten)) {
        return read(`+1${ten}`);
    }

    const international = read(`+${digits}`);
    if (international?.isValid()) {
        return international;
    }

    return local ?? (/^[2-9]\d{9}$/.test(ten) ? read(`+1${ten}`) : null);
}

/** For people to read; a number that cannot be read is shown as it is. */
export function formatPhone(
    value: string | null | undefined,
    country: string,
): string {
    const parsed = parsePhone(value, country);

    if (!parsed) {
        return value ?? '';
    }
    if (parsed.countryCallingCode !== '1') {
        return parsed.formatInternational();
    }

    const n = parsed.nationalNumber;

    return `+1 (${n.slice(0, 3)}) ${n.slice(3, 6)}-${n.slice(6)}`;
}

/** Keeps only characters a phone number can contain: digits, +, spaces, dashes, dots and brackets. */
export function phoneCharacters(value: string): string {
    return value.replace(/[^\d+\-().\s]/g, '');
}

/** What a phone field shows after a change, and whether its "+1" was added by the field and not typed. */
export type TypedPhone = { value: string; addedCode: boolean };

/**
 * The value of a phone field while it is typed. A US or Canadian number takes its form when the last of its digits is
 * there; a part of a number, a deletion and an edit of a whole number are left alone, so nothing jumps. When more
 * digits follow a number the field has given its "+1" (380501234567 passes through 3805012345), the "+1" goes again.
 */
export function typePhone(
    before: TypedPhone,
    next: string,
    country: string,
): TypedPhone {
    const typed = phoneCharacters(next);
    const digits = digitsOf(typed);
    const grew = digits.length > digitsOf(before.value).length;
    const addedCode = before.addedCode && typed.startsWith('+1');

    if (!grew) {
        return { value: typed, addedCode };
    }
    if (addedCode && digits.length > 11) {
        return typed.startsWith(before.value)
            ? { value: digits.slice(1), addedCode: false }
            : { value: typed, addedCode };
    }

    const plus = typed.trim().startsWith('+');
    const whole = plus
        ? /^1[2-9]\d{2}[2-9]\d{6}$/.test(digits)
        : isNorthAmerican(country) && /^1?[2-9]\d{2}[2-9]\d{6}$/.test(digits);

    return whole
        ? {
              value: formatPhone(typed, country),
              addedCode: addedCode || (!plus && digits.length === 10),
          }
        : { value: typed, addedCode };
}

/** Where the caret goes in the new text: after as many digits as were before it. */
export function caretAfterDigits(value: string, count: number): number {
    if (count <= 0) {
        return 0;
    }

    let seen = 0;
    for (let i = 0; i < value.length; i++) {
        if (/\d/.test(value[i]) && ++seen === count) {
            return i + 1;
        }
    }

    return value.length;
}

/** Whether a phone holds what was typed in a search: the whole number in any format, or a part of its digits. */
export function phoneMatches(
    phone: string | null | undefined,
    typed: string,
    country: string,
): boolean {
    const digits = digitsOf(typed);

    return (
        digits.length >= 3 &&
        /^[\d+\-().\s]+$/.test(typed) &&
        (digitsOf(toE164(phone ?? '', country)).includes(digits) ||
            toE164(phone ?? '', country) === toE164(typed, country))
    );
}

/** Whether the number can be read (only such a number can be texted). */
export function isPossiblePhone(value: string, country: string): boolean {
    return parsePhone(value, country) !== null;
}

/**
 * The number for a WhatsApp link (https://wa.me/{number}): international, digits only. Null when there is no number or
 * it cannot be read: no button then.
 */
export function whatsAppNumber(
    value: string | null | undefined,
    country: string,
): string | null {
    const parsed = parsePhone(value, country);

    return parsed ? digitsOf(parsed.number) : null;
}

/** Formatter bound to the current company's country. */
export function usePhone() {
    const { auth } = usePage().props;
    const country = auth.company?.country ?? 'US';

    return useCallback(
        (value: string | null | undefined) => formatPhone(value, country),
        [country],
    );
}

/** The typed number in E.164, or the input as typed when it cannot be read. */
export function toE164(value: string, country: string): string {
    return parsePhone(value, country)?.number ?? value;
}
