/**
 * Status filter chips of Today / My Jobs (December 3 task): every card of the feed counts — timed jobs, "No time"
 * and "No date" — so the number on a chip always equals the cards that carry that status.
 */
export type StatusCard = { status: string; status_label: string };

export function statusChips(cards: StatusCard[]): {
    total: number;
    counts: Record<string, number>;
    labels: Record<string, string>;
} {
    const counts: Record<string, number> = {};
    const labels: Record<string, string> = {};
    cards.forEach((card) => {
        counts[card.status] = (counts[card.status] ?? 0) + 1;
        labels[card.status] = card.status_label;
    });

    return { total: cards.length, counts, labels };
}

/** The cards a chip shows: all of them for "" (All), else those with that status. */
export function filterByStatus<T>(
    items: T[],
    status: string,
    statusOf: (item: T) => string,
): T[] {
    return status === ''
        ? items
        : items.filter((item) => statusOf(item) === status);
}
