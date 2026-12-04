import { useEffect } from 'react';
import type { RefObject } from 'react';

/**
 * Text fields and the phone keyboard (December 4 task), shared by every field of the app:
 *
 * - `visibleBand(el)`: the part of the screen a field can be seen in — from the bottom of the dark header (or the top
 *   of the window or sheet the field is in) to the top of the keyboard, less a bar docked on top of it (a chat
 *   composer, the pinned action bar). Measured with window.visualViewport, never 100vh.
 * - `keepCaretInView(field)`: after typing, pasting or dictating, the line with the cursor is scrolled into view —
 *   inside the field first (long text scrolls in the field), then the page or the sheet only when the field itself
 *   is out of sight.
 * - `revealField(field)`: a one-line field scrolled into the band when it is focused.
 * - `useKeyboardFill(ref)`: while its field is focused and the keyboard is open, the field takes exactly the band
 *   (Quick booking): its text starts under the header and the docked buttons sit right on top of the keyboard.
 */

const DOCKS = '[data-slot="chat-dock"], [data-slot="sticky-action-bar"]';
const OVERLAYS =
    '[data-slot="dialog-content"], [data-slot="sheet-content"], [role="dialog"]';
/** Room kept around the cursor line. */
const MARGIN = 8;

export type Band = { top: number; bottom: number };

function isShown(element: Element): boolean {
    const style = getComputedStyle(element);

    return style.display !== 'none' && style.visibility !== 'hidden';
}

/** The visible band for a field, in window (layout viewport) coordinates. */
export function visibleBand(field?: Element | null): Band {
    const viewport = window.visualViewport;
    const vTop = viewport?.offsetTop ?? 0;
    let top = vTop;
    let bottom = vTop + (viewport?.height ?? window.innerHeight);

    const overlay = field?.closest(OVERLAYS);

    if (overlay) {
        // A window or sheet lies over the header: its own top is the limit.
        top = Math.max(top, overlay.getBoundingClientRect().top);
    } else {
        const header = document.querySelector('.da-header');

        if (header && isShown(header)) {
            top = Math.max(top, header.getBoundingClientRect().bottom);
        }
    }

    document.querySelectorAll(DOCKS).forEach((dock) => {
        if (field && dock.contains(field)) return;
        if (!isShown(dock) || getComputedStyle(dock).position !== 'fixed') {
            return;
        }
        const rect = dock.getBoundingClientRect();
        if (rect.height > 0 && rect.top < bottom && rect.bottom > top) {
            bottom = Math.min(bottom, rect.top);
        }
    });

    return { top, bottom: Math.max(bottom, top + 1) };
}

/** The nearest ancestor that scrolls vertically, or null for the page itself. */
function scroller(element: Element): HTMLElement | null {
    let node = element.parentElement;

    while (
        node &&
        node !== document.body &&
        node !== document.documentElement
    ) {
        const style = getComputedStyle(node);
        if (
            /(auto|scroll|overlay)/.test(style.overflowY) &&
            node.scrollHeight > node.clientHeight + 1
        ) {
            return node;
        }
        node = node.parentElement;
    }

    return null;
}

/** Scrolls the page (or the sheet the element is in) so [top, bottom] lies inside the band. */
function bringIntoBand(element: Element, top: number, bottom: number): void {
    const band = visibleBand(element);
    let delta = 0;

    if (bottom - top > band.bottom - band.top) {
        delta = top - band.top - MARGIN;
    } else if (top < band.top + MARGIN) {
        delta = top - band.top - MARGIN;
    } else if (bottom > band.bottom - MARGIN) {
        delta = bottom - band.bottom + MARGIN;
    }

    if (Math.abs(delta) < 1) return;

    const box = scroller(element);
    if (box) {
        box.scrollTop += delta;
    } else {
        window.scrollBy({ top: delta, behavior: 'auto' });
    }
}

const MIRRORED = [
    'boxSizing',
    'width',
    'paddingTop',
    'paddingRight',
    'paddingBottom',
    'paddingLeft',
    'borderTopWidth',
    'borderRightWidth',
    'borderBottomWidth',
    'borderLeftWidth',
    'fontFamily',
    'fontSize',
    'fontWeight',
    'fontStyle',
    'letterSpacing',
    'lineHeight',
    'textTransform',
    'wordSpacing',
    'textIndent',
    'tabSize',
] as const;

/** The cursor's line inside a textarea: its top and height, from the top of the text (not scrolled). */
export function caretLine(field: HTMLTextAreaElement): {
    top: number;
    height: number;
} {
    const style = getComputedStyle(field);
    const mirror = document.createElement('div');
    MIRRORED.forEach((key) => {
        mirror.style[key] = style[key];
    });
    mirror.style.position = 'absolute';
    mirror.style.visibility = 'hidden';
    mirror.style.top = '0';
    mirror.style.left = '-9999px';
    mirror.style.whiteSpace = 'pre-wrap';
    mirror.style.overflowWrap = 'break-word';
    mirror.style.overflow = 'hidden';
    mirror.style.height = 'auto';
    mirror.style.width = `${field.clientWidth + parseFloat(style.borderLeftWidth) + parseFloat(style.borderRightWidth)}px`;

    const end = field.selectionEnd ?? field.value.length;
    mirror.textContent = field.value.slice(0, end);
    const marker = document.createElement('span');
    marker.textContent = '​';
    mirror.appendChild(marker);
    document.body.appendChild(mirror);

    const lineHeight =
        parseFloat(style.lineHeight) || parseFloat(style.fontSize) * 1.4 || 20;
    const top = marker.offsetTop - parseFloat(style.borderTopWidth);
    mirror.remove();

    return { top, height: lineHeight };
}

/** Keeps the line with the cursor in view: inside the field, then on the screen. */
export function keepCaretInView(field: HTMLTextAreaElement): void {
    const { top, height } = caretLine(field);
    const style = getComputedStyle(field);
    const padTop = parseFloat(style.paddingTop) || 0;
    const padBottom = parseFloat(style.paddingBottom) || 0;

    // Inside the field: the long text scrolls here, not the page.
    if (field.scrollHeight > field.clientHeight + 1) {
        if (top - padTop < field.scrollTop) {
            field.scrollTop = Math.max(0, top - padTop);
        } else if (
            top + height + padBottom >
            field.scrollTop + field.clientHeight
        ) {
            field.scrollTop = top + height + padBottom - field.clientHeight;
        }
    }

    // On the screen: only when the cursor line itself is out of the band.
    const rect = field.getBoundingClientRect();
    const border = parseFloat(style.borderTopWidth) || 0;
    const lineTop = rect.top + border + top - field.scrollTop;
    bringIntoBand(field, lineTop, lineTop + height);
}

/** A focused one-line field (or a whole short textarea) scrolled into the band. */
export function revealField(field: HTMLElement): void {
    if (field instanceof HTMLTextAreaElement) {
        keepCaretInView(field);

        return;
    }
    const rect = field.getBoundingClientRect();
    bringIntoBand(field, rect.top, rect.bottom);
}

/** Whether the phone keyboard is open (useViewportKeyboard sets this). */
export function keyboardOpen(): boolean {
    return document.documentElement.dataset.keyboard === 'open';
}

/**
 * The field fills the band while it is focused and the keyboard is open (Quick booking). Recomputed on every
 * visualViewport resize and scroll; the page is scrolled so the field starts right under the header.
 */
export function useKeyboardFill(
    ref: RefObject<HTMLTextAreaElement | null>,
    enabled = true,
): void {
    useEffect(() => {
        const field = ref.current;
        const viewport = window.visualViewport;
        if (!enabled || !field) return;

        let frame = 0;
        let filled = false;
        const reset = () => {
            if (!filled) return;
            filled = false;
            field.style.removeProperty('height');
            field.style.removeProperty('min-height');
            delete field.dataset.keyboardFill;
        };
        const fit = () => {
            frame = 0;
            if (!keyboardOpen() || document.activeElement !== field) {
                reset();

                return;
            }
            const style = getComputedStyle(field);
            const gap = 8;
            // Place the field under the header first, then size it to what is left above the dock.
            let band = visibleBand(field);
            const shift = field.getBoundingClientRect().top - band.top - gap;
            if (Math.abs(shift) >= 1) {
                window.scrollBy({ top: shift, behavior: 'auto' });
                band = visibleBand(field);
            }
            const top = field.getBoundingClientRect().top;
            const height = Math.max(
                parseFloat(style.lineHeight) * 3 || 72,
                Math.floor(band.bottom - top - gap),
            );
            filled = true;
            field.dataset.keyboardFill = 'true';
            field.style.minHeight = '0px';
            field.style.height = `${height}px`;
            keepCaretInView(field);
        };
        const schedule = () => {
            if (frame === 0) frame = window.requestAnimationFrame(fit);
        };
        // The keyboard takes a moment to open; check again once it has.
        const onFocus = () => {
            schedule();
            window.setTimeout(schedule, 120);
            window.setTimeout(schedule, 400);
        };

        viewport?.addEventListener('resize', schedule);
        viewport?.addEventListener('scroll', schedule);
        window.addEventListener('resize', schedule);
        window.addEventListener('app:keyboard', schedule);
        field.addEventListener('focus', onFocus);
        field.addEventListener('blur', onFocus);
        schedule();

        return () => {
            window.cancelAnimationFrame(frame);
            viewport?.removeEventListener('resize', schedule);
            viewport?.removeEventListener('scroll', schedule);
            window.removeEventListener('resize', schedule);
            window.removeEventListener('app:keyboard', schedule);
            field.removeEventListener('focus', onFocus);
            field.removeEventListener('blur', onFocus);
            reset();
        };
    }, [ref, enabled]);
}
