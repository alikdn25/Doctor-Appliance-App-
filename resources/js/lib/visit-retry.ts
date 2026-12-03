/**
 * Network failures of Inertia visits (December 3 task):
 * - reading (GET: background reloads, polling, page loads) is tried again quietly up to 3 times, after 2, 4 and 8
 *   seconds, and never shows a message;
 * - a save the person pressed (POST / PUT / PATCH / DELETE) is sent again once by itself; only when that also fails
 *   does "Not saved. Check the connection" appear.
 */
export const READ_RETRY_DELAYS = [2000, 4000, 8000];
export const SAVE_RETRY_DELAY = 2000;

export type RetryStep = { retryIn: number | null; report: boolean };

/** What to do after the visit has failed `failures` times in a row (1 = the first failure). */
export function nextStep(method: string, failures: number): RetryStep {
    if (method.toLowerCase() === 'get') {
        return {
            retryIn: READ_RETRY_DELAYS[failures - 1] ?? null,
            report: false,
        };
    }

    return failures === 1
        ? { retryIn: SAVE_RETRY_DELAY, report: false }
        : { retryIn: null, report: true };
}

type VisitOptions = {
    method?: string;
    onNetworkError?: (error: unknown) => unknown;
    [key: string]: unknown;
};

type VisitRouter = {
    visit: (href: never, options?: never) => unknown;
};

/**
 * Wraps router.visit (router.get / post / put / patch / delete / reload all go through it) so every visit gets the
 * retry above. `onSaveFailed` shows the message; the global networkError event is never fired by a wrapped visit.
 */
export function installVisitRetry(
    router: VisitRouter,
    onSaveFailed: () => void,
    schedule: (run: () => void, ms: number) => void = (run, ms) => {
        window.setTimeout(run, ms);
    },
): () => void {
    const original = router.visit;
    const call = original.bind(router) as (
        href: unknown,
        options?: VisitOptions,
    ) => unknown;

    const wrapped = (href: unknown, options: VisitOptions = {}) => {
        const method = String(options.method ?? 'get');
        const attempt = (failures: number): unknown =>
            call(href, {
                ...options,
                onNetworkError: (error: unknown) => {
                    if (options.onNetworkError?.(error) === false) {
                        return false;
                    }
                    const step = nextStep(method, failures + 1);
                    if (step.retryIn !== null) {
                        schedule(() => attempt(failures + 1), step.retryIn);
                    } else if (step.report) {
                        onSaveFailed();
                    }

                    return false;
                },
            });

        return attempt(0);
    };

    router.visit = wrapped as VisitRouter['visit'];

    return () => {
        router.visit = original;
    };
}
