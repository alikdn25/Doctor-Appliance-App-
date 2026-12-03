/**
 * The "Service call" chip over the first line (December 3 task): it fills the first line when that line is empty,
 * else adds a new line. The line gets the company's text and price and the default taxes of a new line.
 */
export type ServiceCall = { description: string; amount: string };

export function withServiceCall<T extends { description: string }>(
    lines: T[],
    isEmpty: (line: T) => boolean,
    make: () => T,
): T[] {
    if (lines.length > 0 && isEmpty(lines[0])) {
        return [make(), ...lines.slice(1)];
    }

    return [...lines, make()];
}
