import assert from 'node:assert/strict';
import test from 'node:test';
import {
    isPhoneReader,
    phoneProblem,
} from '../../resources/js/lib/card-reader.ts';
import type { PhoneReadiness } from '../../resources/js/lib/card-reader.ts';

const ready: PhoneReadiness = {
    configured: true,
    authorized: true,
    android_ok: true,
    android_min: '9',
    nfc: 'on',
    capable: true,
    status: 'ready',
    paired: 0,
    detail: null,
};

void test('a phone with everything on has no problem', () => {
    assert.equal(phoneProblem(ready), null);
    // Before the company is authorized Square says nothing about the phone.
    assert.equal(phoneProblem({ ...ready, capable: null }), null);
});

void test('each thing missing is its own reason, the first one first', () => {
    const reason = (more: Partial<PhoneReadiness>) =>
        phoneProblem({ ...ready, ...more })?.reason;
    assert.equal(reason({ configured: false }), 'not_configured');
    assert.equal(reason({ android_ok: false, nfc: 'off' }), 'android_old');
    assert.equal(reason({ nfc: 'none' }), 'nfc_none');
    assert.equal(reason({ nfc: 'off', capable: false }), 'nfc_off');
    assert.equal(reason({ capable: false }), 'not_supported');
});

void test('the phone is told from a Square reader by its model', () => {
    const reader = { id: '1', status: 'ready' } as never as Parameters<
        typeof isPhoneReader
    >[0];
    assert.equal(isPhoneReader({ ...reader, model: 'TAP_TO_PAY' }), true);
    assert.equal(
        isPhoneReader({ ...reader, model: 'CONTACTLESS_AND_CHIP' }),
        false,
    );
});
