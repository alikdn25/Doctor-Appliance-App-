import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    windowMinutes,
    withWindowDuration,
} from '../../resources/js/lib/window-duration.ts';

void test('the duration is the length of the window', () => {
    assert.equal(windowMinutes('08:00', '10:00'), 120);
    assert.equal(windowMinutes('08:30', '10:30'), 120);
    assert.equal(windowMinutes('09:15', '10:00'), 45);
    assert.equal(windowMinutes('10:00', '09:00'), null);
    assert.equal(windowMinutes('', '10:00'), null);
});

void test('changing the end of the window recalculates the duration', () => {
    const visit = {
        start_time: '08:00',
        end_time: '10:00',
        estimated_duration_minutes: '60',
    };

    assert.deepEqual(withWindowDuration(visit, { end_time: '11:30' }), {
        end_time: '11:30',
        estimated_duration_minutes: '210',
    });
    assert.deepEqual(
        withWindowDuration(visit, { start_time: '08:30', end_time: '10:30' }),
        {
            start_time: '08:30',
            end_time: '10:30',
            estimated_duration_minutes: '120',
        },
    );
    // An end before the start leaves the duration as typed.
    assert.deepEqual(withWindowDuration(visit, { end_time: '07:00' }), {
        end_time: '07:00',
    });
});
