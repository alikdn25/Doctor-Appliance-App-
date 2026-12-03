/**
 * Minutes between the start and the end of an arrival window ("08:30"–"10:30" → 120), or null when the end is not
 * after the start.
 */
export function windowMinutes(start: string, end: string): number | null {
    const toMinutes = (time: string): number | null => {
        const match = /^(\d{1,2}):(\d{2})/.exec(time);

        return match ? Number(match[1]) * 60 + Number(match[2]) : null;
    };
    const from = toMinutes(start);
    const to = toMinutes(end);

    if (from === null || to === null || to <= from) {
        return null;
    }

    return to - from;
}

/**
 * A visit window change with the estimated duration set from the window (own time picked by hand).
 */
export function withWindowDuration<
    T extends { start_time: string; end_time: string },
>(
    current: T,
    patch: Partial<T>,
): Partial<T> & { estimated_duration_minutes?: string } {
    const minutes = windowMinutes(
        patch.start_time ?? current.start_time,
        patch.end_time ?? current.end_time,
    );

    return minutes === null
        ? patch
        : { ...patch, estimated_duration_minutes: String(minutes) };
}
