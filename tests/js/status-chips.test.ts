import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    filterByStatus,
    statusChips,
} from '../../resources/js/lib/status-chips.ts';

const parts = { status: 'needs_parts', status_label: 'Need to order parts' };

void test('a timed job and a "No time" job with the same status count as 2', () => {
    const timed = [{ id: 1, ...parts }];
    const noTime = [{ id: 2, ...parts }];
    const noDate = [{ id: 3, status: 'scheduled', status_label: 'Scheduled' }];
    const chips = statusChips([...timed, ...noTime, ...noDate]);

    assert.equal(chips.total, 3);
    assert.equal(chips.counts.needs_parts, 2);
    assert.equal(chips.counts.scheduled, 1);
    assert.equal(chips.labels.needs_parts, 'Need to order parts');
});

void test('the chip shows every card with that status, timed or not', () => {
    const cards = [
        { id: 1, ...parts },
        { id: 2, ...parts },
        { id: 3, status: 'scheduled', status_label: 'Scheduled' },
    ];

    assert.deepEqual(
        filterByStatus(cards, 'needs_parts', (c) => c.status).map((c) => c.id),
        [1, 2],
    );
    assert.equal(filterByStatus(cards, '', (c) => c.status).length, 3);
});
