import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';

const fixture = JSON.parse(
    readFileSync('storage/framework/testing/browser-fixture.json', 'utf8'),
);

/**
 * December 3 task on a 390×844 phone: day arrows without a date picker, one microphone per field, "Add part" with one
 * plus, "Who takes the job?" with its buttons in sight, "+ Add report" and "Service call" on Invoice for …, and no
 * "Not saved" when a background read fails.
 */
test.use({ viewport: { width: 390, height: 844 } });

test('Today: the day label opens nothing; › shows the next day at once; Today comes back', async ({
    page,
}) => {
    await page.goto('/today');
    const label = page.locator('[data-test="day-label"]');
    await expect(label).toHaveText('Today');

    // The label is plain text: nothing (no hidden date field) lies on top of it.
    const onTop = await label.evaluate((el) => {
        const box = el.getBoundingClientRect();
        const hit = document.elementFromPoint(
            box.x + box.width / 2,
            box.y + box.height / 2,
        );

        return hit === el || el.contains(hit);
    });
    expect(onTop).toBe(true);
    await label.click();
    await expect(page).toHaveURL(/\/today$/);

    // On My Jobs the arrows are 48×48 (December 16 task) and move one day without any window.
    const next = page.locator('[data-test="day-next"]');
    const box = (await next.boundingBox())!;
    expect(Math.round(box.width)).toBe(48);
    expect(Math.round(box.height)).toBe(48);
    await next.click({ position: { x: 4, y: 4 } });
    await expect(label).not.toHaveText('Today');
    await expect(page).toHaveURL(/date=/);

    // My Jobs has no calendar icon (only the calendar page picks any date); Today brings the day back.
    await expect(page.locator('[data-test="day-pick"]')).toHaveCount(0);
    const todayButton = page.locator('[data-test="day-today"]');
    await expect(todayButton).toBeVisible();

    await todayButton.click();
    await expect(label).toHaveText('Today');
});

test('My Jobs: "Day | Completed" and "‹ Today ›" on one row, no calendar icon', async ({
    page,
}) => {
    await page.goto('/today');
    const row = page.locator('[data-test="mine-top-row"]');
    const tabs = (await row.getByRole('radiogroup').boundingBox())!;
    const previous = (await page
        .locator('[data-test="day-previous"]')
        .boundingBox())!;
    const next = (await page.locator('[data-test="day-next"]').boundingBox())!;
    // Same row: the arrows sit level with the Day | Completed switch, to its right, and fit in the screen.
    expect(
        Math.abs(previous.y + previous.height / 2 - (tabs.y + tabs.height / 2)),
    ).toBeLessThan(12);
    expect(previous.x).toBeGreaterThanOrEqual(tabs.x + tabs.width - 1);
    expect(next.x + next.width).toBeLessThanOrEqual(390);
    // No empty space on the right: the › arrow ends at the row's right edge.
    const rowBox = (await row.boundingBox())!;
    expect(rowBox.x + rowBox.width - (next.x + next.width)).toBeLessThan(4);
    await expect(page.locator('[data-test="day-pick"]')).toHaveCount(0);
});

test('a background read that fails for lack of network shows no "Not saved"', async ({
    page,
}) => {
    await page.goto('/today');
    // Every Inertia read fails as if offline.
    await page.route('**/today**', (route) =>
        route.request().headers()['x-inertia'] &&
        route.request().method() === 'GET'
            ? route.abort('internetdisconnected')
            : route.continue(),
    );
    await page.locator('[data-test="day-next"]').click();
    await page.waitForTimeout(2500);
    await expect(page.getByText(/Not saved/)).toHaveCount(0);
    await page.unroute('**/today**');
});

test('New charge report: one microphone and one RU | EN', async ({ page }) => {
    await page.goto('/charges/new');
    await page.locator('[data-test="charge-add-report"]').click();
    const report = page.locator('[data-test="charge-report"]');
    await expect(report).toBeVisible();
    await expect(report.locator('[data-test="mic-button"]')).toHaveCount(1);
    await expect(report.locator('[data-test="mic-language"]')).toHaveCount(1);
});

test('Book customer: "Add part" carries one plus (the icon)', async ({
    page,
}) => {
    await page.goto('/jobs/create');
    const add = page.locator('[data-test="booking-add-part"]').first();
    await expect(add).toBeVisible();
    await expect(add).toHaveText('Add part');
    await expect(add.locator('svg')).toHaveCount(1);
});

test('Who takes the job?: Cancel and Confirm are in sight, over the tab bar and the "+"', async ({
    page,
}, info) => {
    await page.goto(`/jobs/${fixture.job_id}`);
    await page.locator('[data-test="handoff-open"]').click();
    const sheet = page.locator('[data-test="handoff-sheet"]');
    await expect(sheet).toBeVisible();

    const actions = sheet.locator('[data-test="handoff-actions"]');
    const box = (await actions.boundingBox())!;
    expect(box.y).toBeGreaterThan(0);
    expect(box.y + box.height).toBeLessThanOrEqual(844);
    await expect(
        actions.getByRole('button', { name: 'Cancel' }),
    ).toBeInViewport({ ratio: 1 });
    await expect(page.locator('[data-test="handoff-confirm"]')).toBeInViewport({
        ratio: 1,
    });

    // The tab bar and the "+" step aside while the panel is open.
    await expect(page.locator('[data-test="create-fab"]')).toBeHidden();
    await expect(page.locator('.da-tabbar')).toBeHidden();
    await page.screenshot({ path: info.outputPath('390-handoff.png') });

    await actions.getByRole('button', { name: 'Cancel' }).click();
    await expect(sheet).toHaveCount(0);
});

test('Invoice for …: "+ Add report" and "Service call" adds $85 with GST, no PST', async ({
    page,
}) => {
    await page.goto(`/jobs/${fixture.edit_job_id}/take-payment`);
    await expect(page.locator('[data-test="charge-add-report"]')).toBeVisible();

    await page.locator('[data-test="service-call-chip"]').click();
    const lines = page.locator('[data-test="charge-line"]');
    const last = lines.last();
    await expect(last.locator('[data-test="charge-what"]')).toHaveValue(
        'Service call / Diagnostic',
    );
    await expect(last.locator('[data-test="charge-amount"]')).toHaveValue(
        '85.00',
    );
    await expect(
        last.locator(`[data-test="charge-tax-${fixture.gst_id}"]`),
    ).toHaveAttribute('aria-checked', 'true');
    await expect(
        last.locator(`[data-test="charge-tax-${fixture.pst_id}"]`),
    ).toHaveAttribute('aria-checked', 'false');
    await expect(page.locator('[data-test="charge-total"]')).toHaveText(
        /89\.25/,
    );

    // The report block: one microphone, Camera and Gallery.
    await page.locator('[data-test="charge-add-report"]').click();
    const report = page.locator('[data-test="charge-report"]');
    await expect(report.locator('[data-test="mic-button"]')).toHaveCount(1);
    await expect(report.getByText('Camera')).toBeVisible();
    await expect(report.getByText('Gallery')).toBeVisible();
});

test('Part window: "+" at Qty keeps the cursor in the field (the keyboard stays up)', async ({
    page,
}) => {
    await page.goto(`/jobs/${fixture.job_id}/invoices/create`);
    await page.getByRole('button', { name: 'Add item' }).click();
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Part', exact: true })
        .click();
    const line = page.locator('[data-test="line-sheet"]');
    const name = line.getByLabel('Description', { exact: true });
    await name.click();
    await name.fill('Drain pump');
    await expect(name).toBeFocused();

    await line.locator('[data-test="qty-more"]').click();
    await expect(line.getByLabel('Qty', { exact: true })).toHaveValue('2');
    await expect(name).toBeFocused();
    await line.locator('[data-test="qty-less"]').click();
    await expect(line.getByLabel('Qty', { exact: true })).toHaveValue('1');
    await expect(name).toBeFocused();
});
