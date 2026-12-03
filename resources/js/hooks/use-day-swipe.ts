import { useRef } from 'react';
import type { TouchEvent } from 'react';

/** How far (px) a finger must travel sideways for a swipe, and how much more sideways than up or down. */
const DISTANCE = 60;
const RATIO = 1.5;

/** A swipe that starts in something that scrolls sideways, a field or a dragged card is not a day change. */
function ignored(target: EventTarget | null, root: HTMLElement): boolean {
    let node = target instanceof HTMLElement ? target : null;
    while (node && node !== root) {
        if (
            node.matches(
                'input, textarea, select, [draggable="true"], [data-no-swipe]',
            )
        ) {
            return true;
        }
        const style = window.getComputedStyle(node);
        if (
            node.scrollWidth > node.clientWidth + 1 &&
            (style.overflowX === 'auto' || style.overflowX === 'scroll')
        ) {
            return true;
        }
        node = node.parentElement;
    }

    return false;
}

/**
 * Swipe left / right on the schedule changes the day at once (December 3 task): left = next day, right = previous.
 * Spread the returned handlers on the schedule's container.
 */
export function useDaySwipe(onSwipe: (step: 1 | -1) => void) {
    const start = useRef<{ x: number; y: number } | null>(null);

    return {
        onTouchStart: (e: TouchEvent<HTMLElement>) => {
            const touch = e.touches[0];
            start.current =
                e.touches.length === 1 && !ignored(e.target, e.currentTarget)
                    ? { x: touch.clientX, y: touch.clientY }
                    : null;
        },
        onTouchEnd: (e: TouchEvent<HTMLElement>) => {
            const from = start.current;
            start.current = null;
            const touch = e.changedTouches[0];
            if (!from || !touch) return;
            const dx = touch.clientX - from.x;
            const dy = touch.clientY - from.y;
            if (
                Math.abs(dx) >= DISTANCE &&
                Math.abs(dx) > Math.abs(dy) * RATIO
            ) {
                onSwipe(dx < 0 ? 1 : -1);
            }
        },
        onTouchCancel: () => {
            start.current = null;
        },
    };
}
