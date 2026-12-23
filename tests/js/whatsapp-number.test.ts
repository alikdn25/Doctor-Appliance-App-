import assert from 'node:assert/strict';
import { test } from 'node:test';
import { whatsAppNumber } from '../../resources/js/lib/phone.ts';

void test('a US or Canadian number of any format becomes digits with the leading 1', () => {
    for (const country of ['CA', 'US']) {
        for (const phone of [
            '(604) 555-1234',
            '604-555-1234',
            '+1 604 555 1234',
            '6045551234',
        ]) {
            assert.equal(whatsAppNumber(phone, country), '16045551234');
        }
    }
});

void test("another country's number keeps its own code", () => {
    assert.equal(whatsAppNumber('+44 20 7946 0958', 'CA'), '442079460958');
    assert.equal(whatsAppNumber('+380 67 123 4567', 'US'), '380671234567');
    // Written the local way in a company of that country.
    assert.equal(whatsAppNumber('020 7946 0958', 'GB'), '442079460958');
});

void test('no number or an incomplete one gives no link', () => {
    for (const phone of [
        null,
        undefined,
        '',
        '555-1234',
        '604 555',
        'call me',
    ]) {
        assert.equal(whatsAppNumber(phone, 'CA'), null);
    }
});
