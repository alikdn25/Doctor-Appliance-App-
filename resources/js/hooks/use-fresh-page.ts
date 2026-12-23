import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

const shown = new Set<string>();

/**
 * ← restores a screen as it was, with the old amounts. A screen whose stamp was shown before loads again, so what was
 * done on the job is already counted. Returns whether the screen on open is an old one.
 */
export function useFreshPage(stamp: string): boolean {
    const [old] = useState(() => shown.has(stamp));

    useEffect(() => {
        shown.add(stamp);
    }, [stamp]);

    useEffect(() => {
        if (old) {
            router.reload();
        }
    }, [old]);

    return old;
}
