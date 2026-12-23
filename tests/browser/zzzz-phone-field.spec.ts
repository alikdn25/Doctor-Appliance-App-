import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

/**
 * The phone field on a 360 px phone: a number takes its form with its tenth digit, deleting and editing in the middle
 * keep the caret, an international number is shown the international way when the field is left, and a number that
 * cannot be read is no error.
 */
test.use({ viewport: { width: 360, height: 800 } });

test.beforeEach(async ({ page }, info) => {
    test.skip(info.project.name !== 'mobile', 'phone layout');
    await page.addInitScript(() =>
        window.sessionStorage.setItem('install-prompt-dismissed', '1'),
    );
    await page.goto('/jobs/create?book=1');
    await expect(page.locator('#booking-phone')).toBeVisible();
});

const field = (page: Page) => page.locator('#booking-phone');
const caret = (page: Page) =>
    field(page).evaluate((el: HTMLInputElement) => el.selectionStart);
const caretTo = (page: Page, at: number) =>
    field(page).evaluate(
        (el: HTMLInputElement, at) => el.setSelectionRange(at, at),
        at,
    );

test('a local number is formatted with its tenth digit and can be deleted', async ({
    page,
}, info) => {
    await field(page).click();
    await page.keyboard.type('604555014');
    await expect(field(page)).toHaveValue('604555014');
    await page.keyboard.type('2');
    await expect(field(page)).toHaveValue('+1 (604) 555-0142');
    expect(await caret(page)).toBe(17);
    const width = await page.evaluate(() => ({
        page: document.documentElement.scrollWidth,
        view: innerWidth,
    }));
    expect(width.page).toBeLessThanOrEqual(width.view + 1);
    await page.screenshot({ path: info.outputPath('360-phone-field.png') });

    for (let left = 16; left >= 0; left--) {
        await page.keyboard.press('Backspace');
        expect(await field(page).inputValue()).toHaveLength(left);
    }
});

test('an edit in the middle keeps the caret where it was', async ({ page }) => {
    await field(page).click();
    await page.keyboard.type('6045550142');
    await expect(field(page)).toHaveValue('+1 (604) 555-0142');

    // Behind the last 5 of "555": deleted, and 7 typed in its place.
    await caretTo(page, 12);
    await page.keyboard.press('Backspace');
    await expect(field(page)).toHaveValue('+1 (604) 55-0142');
    expect(await caret(page)).toBe(11);
    await page.keyboard.type('7');
    await expect(field(page)).toHaveValue('+1 (604) 557-0142');
    expect(await caret(page)).toBe(12);

    // A letter never gets in and moves nothing.
    await page.keyboard.type('x');
    await expect(field(page)).toHaveValue('+1 (604) 557-0142');
    expect(await caret(page)).toBe(12);
});

test('international and unreadable numbers are kept, without an error', async ({
    page,
}) => {
    for (const [typed, shown] of [
        ['442079460958', '+44 20 7946 0958'],
        ['011442079460958', '+44 20 7946 0958'],
        ['+380501234567', '+380 50 123 4567'],
        ['380501234567', '+380 50 123 4567'],
        ['555-0142', '555-0142'],
    ]) {
        await field(page).fill('');
        await field(page).click();
        await page.keyboard.type(typed);
        await field(page).blur();
        await expect(field(page)).toHaveValue(shown);
        await expect(field(page)).not.toHaveAttribute('aria-invalid', 'true');
    }
});
