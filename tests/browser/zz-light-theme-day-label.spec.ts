import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

/**
 * December 16 task: the app is always light, whatever the phone uses; on My Jobs the day between the arrows is
 * shown whole on one row with "Day | Completed" (48×48 arrows, 32 px icon); the chosen option of every switch has
 * dark text (#1f2a3d), the others #3d4b60.
 */
test.use({ colorScheme: 'dark' });

/**
 * Android draws the app's system-ui font as Roboto. The CI runner's default sans-serif is DejaVu Sans, about 15 %
 * wider than any phone font, so the widths are measured with Roboto, or Liberation Sans (Arial metrics, close to
 * Roboto) where Roboto is not installed.
 */
async function phoneFont(page: Page) {
    await page.addStyleTag({
        content: `body, body * { font-family: Roboto, 'Liberation Sans', Arial, sans-serif !important; }`,
    });
}

async function expectDayLabelWhole(page: Page, width: number) {
    const label = page.locator('[data-test="day-label"]');
    await expect(label).toBeVisible();
    // Not cut: the text fits its box, no ellipsis, and the box sits fully between the arrows.
    const fits = await label.evaluate(
        (el) =>
            el.scrollWidth <= el.clientWidth + 1 &&
            getComputedStyle(el).textOverflow !== 'ellipsis',
    );
    expect(fits).toBe(true);
    const box = (await label.boundingBox())!;
    const previous = (await page
        .locator('[data-test="day-previous"]')
        .boundingBox())!;
    const next = (await page.locator('[data-test="day-next"]').boundingBox())!;
    expect(box.x).toBeGreaterThanOrEqual(previous.x + previous.width - 1);
    expect(box.x + box.width).toBeLessThanOrEqual(next.x + 1);
    expect(next.x + next.width).toBeLessThanOrEqual(width);
    // Inside the page's side padding too: nothing runs off the row.
    const row = (await page
        .locator('[data-test="mine-top-row"]')
        .boundingBox())!;
    expect(next.x + next.width).toBeLessThanOrEqual(row.x + row.width + 1);
    // One row: tabs, arrows and the label share a line.
    const tabs = (await page
        .locator('[data-test="mine-top-row"]')
        .getByRole('radiogroup')
        .boundingBox())!;
    for (const item of [box, previous, next]) {
        expect(
            Math.abs(item.y + item.height / 2 - (tabs.y + tabs.height / 2)),
        ).toBeLessThan(12);
    }
    expect(Math.round(previous.width)).toBe(48);
    expect(Math.round(next.height)).toBe(48);
    const icon = (await page
        .locator('[data-test="day-next"] svg')
        .boundingBox())!;
    expect(Math.round(icon.width)).toBe(32);
}

for (const width of [360, 412]) {
    test(`My Jobs at ${width} px with the phone in dark mode: light, the day label whole`, async ({
        page,
    }, info) => {
        await page.setViewportSize({ width, height: 800 });
        // An old choice saved on the device is replaced by "light".
        await page.addInitScript(() => {
            if (!sessionStorage.getItem('seeded')) {
                localStorage.setItem('appearance', 'dark');
                sessionStorage.setItem('seeded', '1');
            }
        });
        await page.goto('/today');
        await phoneFont(page);
        const html = page.locator('html');
        await expect(html).not.toHaveClass(/dark/);
        expect(
            await page.evaluate(() => localStorage.getItem('appearance')),
        ).toBe('light');
        await expect(page.locator('meta[name="color-scheme"]')).toHaveAttribute(
            'content',
            'light',
        );

        await expect(page.locator('[data-test="day-label"]')).toHaveText(
            'Today',
        );
        await expectDayLabelWhole(page, width);
        await page.screenshot({
            path: info.outputPath(`my-jobs-${width}-dark-phone-today.png`),
        });

        // Another day: "Wed, Dec 17" style label and the Today button, still whole and on one row.
        await page.locator('[data-test="day-next"]').click();
        await expect(page.locator('[data-test="day-label"]')).not.toHaveText(
            'Today',
        );
        await phoneFont(page);
        const todayButton = page.locator('[data-test="day-today"]');
        await expect(todayButton).toBeVisible();
        await expect(html).not.toHaveClass(/dark/);
        await expectDayLabelWhole(page, width);
        // "Today" sits under the › arrow, on the next row, fully on the screen.
        const todayBox = (await todayButton.boundingBox())!;
        const nextBox = (await page
            .locator('[data-test="day-next"]')
            .boundingBox())!;
        expect(todayBox.y).toBeGreaterThanOrEqual(
            nextBox.y + nextBox.height - 1,
        );
        expect(todayBox.x + todayBox.width).toBeLessThanOrEqual(width);
        expect(
            await page.evaluate(() => document.documentElement.scrollWidth),
        ).toBeLessThanOrEqual(width);
        await page.screenshot({
            path: info.outputPath(`my-jobs-${width}-dark-phone-next-day.png`),
        });

        // The switch: chosen option dark, the other #3d4b60.
        const tabs = page
            .locator('[data-test="mine-top-row"]')
            .getByRole('radio');
        await expect(tabs.nth(0)).toHaveAttribute('aria-checked', 'true');
        await expect(tabs.nth(0)).toHaveCSS('color', 'rgb(31, 42, 61)');
        await expect(tabs.nth(1)).toHaveCSS('color', 'rgb(61, 75, 96)');
    });
}

test('no theme switch in Settings', async ({ page }) => {
    await page.goto('/settings/profile');
    await expect(
        page.getByRole('link', { name: 'Appearance', exact: true }),
    ).toHaveCount(0);
});
