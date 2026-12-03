import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    installVisitRetry,
    nextStep,
} from '../../resources/js/lib/visit-retry.ts';

/** A router whose every visit fails for lack of network (or succeeds after `failFirst` failures). */
function fakeRouter(failFirst = Infinity) {
    const calls: { href: unknown; method: string }[] = [];
    const router = {
        visit(href: never, options: never) {
            const opts = options as unknown as {
                method?: string;
                onNetworkError?: (e: unknown) => unknown;
            };
            calls.push({ href, method: opts?.method ?? 'get' });
            if (calls.length <= failFirst) {
                const handled = opts?.onNetworkError?.(new Error('offline'));
                if (handled !== false) router.globalEvents++;
            }
        },
        globalEvents: 0,
    };

    return { router, calls };
}

void test('a background GET is retried quietly after 2, 4 and 8 seconds', () => {
    const { router, calls } = fakeRouter();
    const delays: number[] = [];
    let shown = 0;
    installVisitRetry(
        router,
        () => shown++,
        (run, ms) => {
            delays.push(ms);
            run();
        },
    );
    router.visit('/today' as never, { method: 'get' } as never);

    assert.equal(calls.length, 4);
    assert.deepEqual(delays, [2000, 4000, 8000]);
    assert.equal(shown, 0, 'no "Not saved" for a read');
    assert.equal(
        router.globalEvents,
        0,
        'the global network error is not fired',
    );
});

void test('a save is sent again once; the message only when the retry fails too', () => {
    const { router, calls } = fakeRouter();
    let shown = 0;
    installVisitRetry(
        router,
        () => shown++,
        (run) => run(),
    );
    router.visit('/jobs/1' as never, { method: 'put' } as never);

    assert.equal(calls.length, 2);
    assert.equal(shown, 1);
});

void test('a save whose retry goes through shows nothing', () => {
    const { router, calls } = fakeRouter(1);
    let shown = 0;
    installVisitRetry(
        router,
        () => shown++,
        (run) => run(),
    );
    router.visit('/jobs/1' as never, { method: 'post' } as never);

    assert.equal(calls.length, 2);
    assert.equal(shown, 0);
});

void test('the plan per method', () => {
    assert.deepEqual(nextStep('get', 1), { retryIn: 2000, report: false });
    assert.deepEqual(nextStep('get', 4), { retryIn: null, report: false });
    assert.deepEqual(nextStep('delete', 1), { retryIn: 2000, report: false });
    assert.deepEqual(nextStep('patch', 2), { retryIn: null, report: true });
});
