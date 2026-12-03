import assert from 'node:assert/strict';
import { test } from 'node:test';
import { withServiceCall } from '../../resources/js/lib/service-call.ts';

type Line = { description: string; amount: string; tax_rate_ids: number[] };
const empty = (l: Line) =>
    l.description.trim() === '' && l.amount.trim() === '';
// The company's default: GST (id 1) ticked, PST (id 2) not.
const serviceCall = (): Line => ({
    description: 'Service call / Diagnostic',
    amount: '85.00',
    tax_rate_ids: [1],
});

void test('an empty first line becomes the service call: $85 with GST, no PST', () => {
    const lines = withServiceCall(
        [{ description: '', amount: '', tax_rate_ids: [1] }],
        empty,
        serviceCall,
    );

    assert.equal(lines.length, 1);
    assert.deepEqual(lines[0], {
        description: 'Service call / Diagnostic',
        amount: '85.00',
        tax_rate_ids: [1],
    });
});

void test('a filled first line stays; the service call is added as a new line', () => {
    const lines = withServiceCall(
        [{ description: 'Dryer belt', amount: '120', tax_rate_ids: [1, 2] }],
        empty,
        serviceCall,
    );

    assert.equal(lines.length, 2);
    assert.equal(lines[0].description, 'Dryer belt');
    assert.equal(lines[1].amount, '85.00');
});
