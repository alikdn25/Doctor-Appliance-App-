import assert from 'node:assert/strict';
import { test } from 'node:test';
import { closeMatches } from '../../resources/js/lib/close-match.ts';

const brands = ['Blomberg', 'Bosch', 'LG', 'Samsung', 'GE'].map((label) => ({
    label,
}));
const found = (text: string) => closeMatches(brands, text).map((b) => b.label);

void test('a misspelt brand is found, a short word only as typed', () => {
    assert.deepEqual(found('Bloomberg'), ['Blomberg']);
    assert.deepEqual(found('sumsung'), ['Samsung']);
    assert.deepEqual(found('LS'), []);
    assert.deepEqual(found('b'), ['Blomberg', 'Bosch']);
    assert.equal(found('').length, 5);
});

void test('what contains the text comes before what only looks like it', () => {
    const list = [{ label: 'Blomberg' }, { label: 'Bloomberg' }];
    assert.deepEqual(
        closeMatches(list, 'bloomberg').map((b) => b.label),
        ['Bloomberg', 'Blomberg'],
    );
});
