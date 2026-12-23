import { usePage } from '@inertiajs/react';
import type { CountryCode } from 'libphonenumber-js/min';
import {
    AsYouType,
    getCountryCallingCode,
    isSupportedCountry,
    parsePhoneNumberFromString,
} from 'libphonenumber-js/min';
import { useCallback } from 'react';

/**
 * Phones are stored in E.164 (+16045550142). On screen they are shown in the national format of the company's
 * country ("(604) 555-0142"); numbers with another calling code in international format ("+44 20 7946 0958").
 * Links (tel:, sms:) keep using the E.164 value.
 */
export function formatPhone(
    value: string | null | undefined,
    country: string,
): string {
    if (!value) {
        return '';
    }

    const region = isSupportedCountry(country)
        ? (country as CountryCode)
        : undefined;
    const parsed = parsePhoneNumberFromString(value, region);

    if (!parsed) {
        return value;
    }

    return region && parsed.countryCallingCode === getCountryCallingCode(region)
        ? parsed.formatNational()
        : parsed.formatInternational();
}

/** Keeps only characters a phone number can contain: digits, +, spaces, dashes, dots and brackets. */
export function phoneCharacters(value: string): string {
    return value.replace(/[^\d+\-().\s]/g, '');
}

/** Formats a number while it is typed, in the company's country style ("(604) 555-01"). */
export function formatAsYouType(value: string, country: string): string {
    const region = isSupportedCountry(country)
        ? (country as CountryCode)
        : undefined;

    return new AsYouType(region).input(phoneCharacters(value));
}

/** Whether the typed number can be a real phone number (read in the company's country when it has no +). */
export function isPossiblePhone(value: string, country: string): boolean {
    const region = isSupportedCountry(country)
        ? (country as CountryCode)
        : undefined;
    const parsed = parsePhoneNumberFromString(value, region);

    return !!parsed && parsed.isPossible();
}

/**
 * The number for a WhatsApp link (https://wa.me/{number}): international, digits only. A number without "+" is read in
 * the company's country; ten digits elsewhere than such a country are a US or Canadian number (+1). Null when there is
 * no number or it is not a whole one: no button then.
 */
export function whatsAppNumber(
    value: string | null | undefined,
    country: string,
): string | null {
    if (!value) {
        return null;
    }

    const region = isSupportedCountry(country)
        ? (country as CountryCode)
        : 'US';
    let parsed = parsePhoneNumberFromString(value, region);
    if (
        !parsed?.isPossible() &&
        !value.trim().startsWith('+') &&
        value.replace(/\D/g, '').length === 10
    ) {
        parsed = parsePhoneNumberFromString(value, 'US');
    }

    if (!parsed?.isPossible()) {
        return null;
    }
    // A US or Canadian number without its area code ("555-1234") is not a whole one.
    if (
        parsed.countryCallingCode === '1' &&
        parsed.nationalNumber.length !== 10
    ) {
        return null;
    }

    return parsed.number.replace(/\D/g, '');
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

/** The typed number in E.164 (read in the company's country when it has no +), or the input as typed. */
export function toE164(value: string, country: string): string {
    const region = isSupportedCountry(country)
        ? (country as CountryCode)
        : undefined;
    const parsed = parsePhoneNumberFromString(value, region);

    return parsed ? parsed.format('E.164') : value;
}
