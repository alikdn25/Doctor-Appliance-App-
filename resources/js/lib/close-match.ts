/** Letters to change, add or drop to turn one word into the other. */
function distance(a: string, b: string): number {
    let row = Array.from({ length: b.length + 1 }, (_, i) => i);
    for (let i = 1; i <= a.length; i++) {
        const next = [i];
        for (let j = 1; j <= b.length; j++) {
            next[j] = Math.min(
                row[j] + 1,
                next[j - 1] + 1,
                row[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1),
            );
        }
        row = next;
    }

    return row[b.length];
}

/**
 * Items of a list the text finds: those that contain it first, then those spelled almost like it ("Bloomberg" finds
 * "Blomberg"). Short words must match as typed. The server has the same rule (JobFilters::closeBrands).
 */
export function closeMatches<T extends { label: string }>(
    items: T[],
    text: string,
): T[] {
    const word = text.trim().toLowerCase();
    if (word === '') return items;

    const exact = items.filter((i) => i.label.toLowerCase().includes(word));
    if (word.length < 5) return exact;
    const allowed = word.length >= 8 ? 2 : 1;

    return [
        ...exact,
        ...items.filter(
            (i) =>
                !exact.includes(i) &&
                i.label.length >= 5 &&
                distance(word, i.label.toLowerCase()) <= allowed,
        ),
    ];
}
