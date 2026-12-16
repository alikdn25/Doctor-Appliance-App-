import { CalendarDays, ChevronLeft, ChevronRight } from "lucide-react";
import { useRef } from "react";
import { Button } from "@/components/ui/button";

/**
 * The day switcher of My Jobs, the map and the calendar (December 3 task): big ‹ › arrows (64×64, 40 px icon) that
 * move one day at once, the day as plain text (a tap on it opens nothing), a small "Today" when another day is
 * shown, and a separate calendar icon, at least 24 px away from the arrows, to pick any date. The day between the
 * arrows is always shown whole ("Today", "Wed, Dec 17"): never cut, never an ellipsis. `compact` (My Jobs): 48×48
 * arrows with a 32 px icon, and the "Today" button is drawn by the page under the row (`showToday={false}`), so the
 * row fits a 360 px phone.
 */
export function DayNav({
    date,
    label,
    isToday,
    onPrevious,
    onNext,
    onToday,
    onPick,
    labels,
    labelTestId = "day-label",
    className = "",
    compact = false,
    showToday = true,
}: {
    date: string;
    label: string;
    isToday: boolean;
    onPrevious: () => void;
    onNext: () => void;
    onToday: () => void;
    /** Only the calendar picks any date; My Jobs and the map move by day only (no calendar icon). */
    onPick?: (date: string) => void;
    labels: { previous: string; next: string; today: string; pick?: string };
    labelTestId?: string;
    className?: string;
    compact?: boolean;
    showToday?: boolean;
}) {
    const input = useRef<HTMLInputElement>(null);
    const arrow = `da-press flex shrink-0 items-center justify-center ${
        compact ? "size-12 rounded-xl" : "size-16 rounded-2xl"
    }`;
    const icon = compact ? "size-8" : "size-10";

    return (
        <div
            className={`flex min-w-0 shrink-0 items-center ${className}`}
            data-test="day-nav"
        >
            <button
                type="button"
                aria-label={labels.previous}
                className={arrow}
                onClick={onPrevious}
                data-test="day-previous"
            >
                <ChevronLeft className={icon} strokeWidth={3} />
            </button>
            <span
                className="shrink-0 px-1 text-center text-sm font-semibold whitespace-nowrap select-none"
                data-test={labelTestId}
            >
                {label}
            </span>
            <button
                type="button"
                aria-label={labels.next}
                className={arrow}
                onClick={onNext}
                data-test="day-next"
            >
                <ChevronRight className={icon} strokeWidth={3} />
            </button>
            {showToday && !isToday && (
                <Button
                    variant="tertiary"
                    size="sm"
                    onClick={onToday}
                    data-test="day-today"
                >
                    {labels.today}
                </Button>
            )}
            {onPick && (
                <span className="relative ml-6 shrink-0">
                    <button
                        type="button"
                        aria-label={labels.pick}
                        className="da-press flex size-12 items-center justify-center rounded-xl text-link"
                        onClick={() => {
                            const field = input.current;
                            if (!field) return;
                            try {
                                field.showPicker();
                            } catch {
                                // Older browsers: focusing the field opens their picker.
                                field.focus();
                                field.click();
                            }
                        }}
                        data-test="day-pick"
                    >
                        <CalendarDays className="size-6" />
                    </button>
                    <input
                        ref={input}
                        type="date"
                        value={date}
                        tabIndex={-1}
                        aria-hidden
                        data-update-ignore
                        data-test="day-pick-input"
                        className="pointer-events-none absolute bottom-0 left-0 size-px opacity-0"
                        onChange={(e) =>
                            e.target.value && onPick(e.target.value)
                        }
                    />
                </span>
            )}
        </div>
    );
}
