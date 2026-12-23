import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import type { TypedPhone } from '../../resources/js/lib/phone.ts';
import {
    caretAfterDigits,
    formatPhone,
    isPossiblePhone,
    phoneMatches,
    toE164,
    typePhone,
} from '../../resources/js/lib/phone.ts';

type Row = {
    country: string;
    input: string;
    stored: string;
    shown: string;
    readable: boolean;
};

// The same file is read by tests/Feature/Customers/PhoneNumbersTest.php: one rule on the server and on the screens.
const rows = JSON.parse(
    readFileSync(
        new URL('../fixtures/phone-numbers.json', import.meta.url),
        'utf8',
    ),
) as Row[];

void test('every format is read, stored and shown as on the server', () => {
    for (const row of rows) {
        const name = `${row.country} ${row.input}`;
        assert.equal(toE164(row.input, row.country), row.stored, name);
        assert.equal(formatPhone(row.input, row.country), row.shown, name);
        assert.equal(formatPhone(row.stored, row.country), row.shown, name);
        assert.equal(
            isPossiblePhone(row.input, row.country),
            row.readable,
            name,
        );
    }
});

/** Types a text one key at a time at the end of the field. */
const typed = (text: string, country = 'CA', start = '') => {
    let field: TypedPhone = { value: start, addedCode: false };
    for (const key of text) {
        field = typePhone(field, field.value + key, country);
    }

    return field.value;
};

void test('a number takes its form with its tenth digit, not before', () => {
    assert.equal(typed('604555014'), '604555014');
    assert.equal(typed('6045550142'), '+1 (604) 555-0142');
    assert.equal(typed('604-555-0142'), '+1 (604) 555-0142');
    assert.equal(typed('1 604 555 0142'), '+1 (604) 555-0142');
    assert.equal(typed('+16045550142'), '+1 (604) 555-0142');
    // Pasted in one go.
    assert.equal(
        typePhone({ value: '', addedCode: false }, '6045550142', 'US').value,
        '+1 (604) 555-0142',
    );
});

void test('an international number is never lost while it is typed', () => {
    for (const [number, stored] of [
        ['442079460958', '+442079460958'],
        ['011442079460958', '+442079460958'],
        ['+442079460958', '+442079460958'],
        ['00442079460958', '+442079460958'],
        ['380501234567', '+380501234567'],
        ['+380501234567', '+380501234567'],
    ]) {
        assert.equal(toE164(typed(number), 'CA'), stored, number);
    }
});

void test('deleting and editing leave the rest of the number alone', () => {
    const whole = { value: '+1 (604) 555-0142', addedCode: true };
    // Backspace at the end and in the middle: nothing is put back.
    assert.equal(
        typePhone(whole, '+1 (604) 555-014', 'CA').value,
        '+1 (604) 555-014',
    );
    const middle = typePhone(whole, '+1 (604) 55-0142', 'CA');
    assert.equal(middle.value, '+1 (604) 55-0142');
    // The digit typed again in the middle: the same form, the caret after as many digits.
    assert.equal(
        typePhone(middle, '+1 (604) 557-0142', 'CA').value,
        '+1 (604) 557-0142',
    );
    assert.equal(caretAfterDigits('+1 (604) 557-0142', 7), 12);
    // Everything can be deleted, one character at a time.
    let field: TypedPhone = whole;
    while (field.value !== '') {
        const next = typePhone(field, field.value.slice(0, -1), 'CA');
        assert.equal(next.value.length, field.value.length - 1);
        field = next;
    }
});

void test('a search finds a phone by its last digits and in any format', () => {
    for (const search of [
        '0142',
        '6045550142',
        '(604) 555-0142',
        '1 604 555 0142',
    ]) {
        assert.equal(phoneMatches('+1 (604) 555-0142', search, 'CA'), true);
    }
    assert.equal(
        phoneMatches('+442079460958', '011 44 20 7946 0958', 'CA'),
        true,
    );
    assert.equal(phoneMatches('555-0142', '555 0142', 'CA'), true);
    assert.equal(phoneMatches('+16045550142', 'main 0142', 'CA'), false);
});
