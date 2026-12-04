import { expect, test } from '@playwright/test';

/**
 * Fields and the phone keyboard (December 4 task), on a 390×844 phone. The keyboard is emulated the way Chrome on
 * Android shows it in the app (interactive-widget=resizes-content): the window gets shorter while a field is focused.
 * Quick booking: 30 pasted lines — the field fills the room between the header and the keyboard, the line with the
 * cursor stays in view inside the field, nothing is under the header, and Parse sits right on top of the keyboard.
 */
test.use({ viewport: { width: 390, height: 844 } });

const KEYBOARD = 336;
const VISIBLE = 844 - KEYBOARD;

test('Quick booking: 30 pasted lines keep the cursor line in view, under the header, Parse over the keyboard', async ({
    page,
}) => {
    await page.goto('/jobs/quick-booking');
    const field = page.locator('[data-test="quick-booking-text"]');
    await expect(field).toBeVisible();
    await field.click();

    // The keyboard opens: the visible window ends at its top.
    await page.setViewportSize({ width: 390, height: VISIBLE });
    await expect(page.locator('html')).toHaveAttribute('data-keyboard', 'open');

    const lines = Array.from(
        { length: 30 },
        (_, i) =>
            `Line ${i + 1}: customer message text that is long enough to wrap`,
    ).join('\n');
    await page.keyboard.insertText(lines);
    await page.waitForTimeout(500);

    const box = async (selector: string) =>
        (await page.locator(selector).first().boundingBox())!;
    const header = await box('.da-header');
    const text = await box('[data-test="quick-booking-text"]');
    const dock = await box('[data-slot="chat-dock"]');
    const parse = await box('[data-test="quick-booking-parse"]');

    // The text starts under the header and ends above the docked row.
    expect(text.y).toBeGreaterThanOrEqual(header.y + header.height - 1);
    expect(text.y + text.height).toBeLessThanOrEqual(dock.y + 1);
    // The row with Parse sits right on top of the keyboard.
    expect(dock.y + dock.height).toBeLessThanOrEqual(VISIBLE + 1);
    expect(dock.y + dock.height).toBeGreaterThanOrEqual(VISIBLE - 2);
    expect(parse.y + parse.height).toBeLessThanOrEqual(VISIBLE);
    // The field takes the room it has: at least most of the band.
    expect(text.height).toBeGreaterThan(
        (dock.y - (header.y + header.height)) * 0.8,
    );

    // The long text scrolls inside the field, and the cursor line (the last one) is in view.
    const state = await field.evaluate((el: HTMLTextAreaElement) => ({
        scrollTop: el.scrollTop,
        clientHeight: el.clientHeight,
        scrollHeight: el.scrollHeight,
        caretAtEnd: el.selectionEnd === el.value.length,
        lineHeight: parseFloat(getComputedStyle(el).lineHeight) || 24,
    }));
    expect(state.caretAtEnd).toBe(true);
    expect(state.scrollHeight).toBeGreaterThan(state.clientHeight);
    expect(state.scrollTop + state.clientHeight).toBeGreaterThanOrEqual(
        state.scrollHeight - state.lineHeight,
    );

    // The cursor moved to the top line: that line comes into view inside the field.
    await field.evaluate((el: HTMLTextAreaElement) => {
        el.setSelectionRange(0, 0);
        el.dispatchEvent(new Event('input', { bubbles: true }));
    });
    await page.waitForTimeout(100);
    expect(await field.evaluate((el) => el.scrollTop)).toBeLessThanOrEqual(1);

    // The header is still on screen (the page itself did not scroll it away).
    const headerAfter = await box('.da-header');
    expect(headerAfter.y).toBeGreaterThanOrEqual(-1);

    // The keyboard closes: the field goes back to its normal size.
    await page.locator('[data-test="quick-booking-parse"]').focus();
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(page.locator('html')).not.toHaveAttribute(
        'data-keyboard',
        'open',
    );
    await expect(field).not.toHaveAttribute('data-keyboard-fill', 'true');
});
