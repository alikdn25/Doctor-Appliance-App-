import { expect, test } from '@playwright/test';
import type { Browser, Locator, Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';

/**
 * December 24 task on a 360 and a 412 px phone: the technician's cabinet and the Owner's Technicians — the share, a
 * bonus for a review, Need to close, Paid out. The screenshots go to test-results/december-24.
 */
test.describe.configure({ mode: 'serial' });

const shots = 'test-results/december-24';
const widths = [360, 412];

test.beforeAll(async ({ browserName }, info) => {
    if (info.project.name !== 'mobile' || !browserName) return;
    execFileSync(
        'php',
        [
            'artisan',
            'db:seed',
            '--class=BrowserCabinetSeeder',
            '--force',
            '--no-interaction',
        ],
        { stdio: 'pipe' },
    );
});

const hidePrompt = (page: Page) =>
    page.addInitScript(() =>
        window.sessionStorage.setItem('install-prompt-dismissed', '1'),
    );

test.beforeEach(async ({ page }, info) => {
    test.skip(info.project.name !== 'mobile', 'phone layout');
    mkdirSync(shots, { recursive: true });
    await hidePrompt(page);
});

async function shoot(page: Page, name: string, at?: Locator, full = false) {
    for (const width of widths) {
        await page.setViewportSize({
            width,
            height: width === 360 ? 800 : 915,
        });
        if (at) await at.scrollIntoViewIfNeeded();
        await page.waitForTimeout(150);
        const size = await page.evaluate(() => ({
            page: document.documentElement.scrollWidth,
            view: innerWidth,
        }));
        expect(size.page, `${name} ${width}`).toBeLessThanOrEqual(
            size.view + 1,
        );
        await page.screenshot({
            path: `${shots}/${name}-${width}.png`,
            fullPage: full,
        });
    }
}

/** The technician of this file, signed in on their own phone. */
async function technician(browser: Browser, base: string) {
    const context = await browser.newContext({
        baseURL: base,
        storageState: { cookies: [], origins: [] },
        viewport: { width: 360, height: 800 },
        deviceScaleFactor: 2,
        hasTouch: true,
        isMobile: true,
    });
    const page = await context.newPage();
    await hidePrompt(page);
    await page.goto('/login');
    await page.locator('#email').fill('cabinet-tech@example.com');
    await page.locator('#password').fill('password');
    await page.locator('[data-test="login-button"]').click();
    await expect(page).toHaveURL(/\/today$/);

    return page;
}

const card = (page: Page) =>
    page
        .locator('[data-test="technician-card"]')
        .filter({ hasText: 'Alex Morgan' });

test('the Owner sets the share, changes one job and adds a review bonus', async ({
    page,
}) => {
    await page.goto('/today');
    await page.getByRole('button', { name: 'More' }).last().click();
    await page
        .getByRole('link', { name: 'Technicians', exact: true })
        .first()
        .click();
    await expect(card(page)).toContainText('Set share');
    await card(page).click();
    await expect(page.locator('[data-test="set-share-hint"]')).toBeVisible();
    await expect(
        page.locator('[data-test="settlement-electronic"]'),
    ).toHaveText(/67\.20/);
    await shoot(page, 'owner-set-share');

    await page.locator('[data-test="percent-input"]').fill('42.5');
    await page.locator('[data-test="percent-save"]').click();
    await expect(page.locator('[data-test="set-share-hint"]')).toHaveCount(0);
    await expect(page.locator('[data-test="percent-input"]')).toHaveValue(
        '42.5',
    );

    await page.getByRole('tab', { name: 'Jobs' }).click();
    const job = page
        .locator('[data-test="owner-job"]')
        .filter({ hasText: 'Olivia Chen' });
    // $180.00 × 42.5%.
    await expect(job).toContainText('76.50');
    await job.locator('[data-test="share-input"]').fill('50');
    await job.locator('[data-test="share-input"]').blur();
    await expect(job).toContainText('90.00');
    await expect(job.locator('[data-test="share-reset"]')).toBeVisible();

    await job.locator('[data-test="review-received"]').click();
    const sheet = page.locator('[data-test="review-received-sheet"]');
    await sheet.locator('[data-test="review-bonus"]').fill('20');
    await page.waitForTimeout(400);
    await shoot(page, 'owner-review-received');
    await sheet.locator('[data-test="review-save"]').click();
    await expect(sheet).toHaveCount(0);
    await expect(job).toContainText('20.00');
    await shoot(page, 'owner-jobs', job);

    // The same button on the job; ← returns to the Jobs tab.
    await job.locator('[data-test="owner-job-link"]').click();
    await expect(page).toHaveURL(/\/jobs\/\d+/);
    await expect(
        page.locator('[data-test="review-received"]').first(),
    ).toContainText('Review received');
    await page.locator('[data-test="back-button"]').first().click();
    await expect(page.getByRole('tab', { name: 'Jobs' })).toHaveAttribute(
        'aria-selected',
        'true',
    );
});

test('the technician sees My cabinet and what to close; nothing of the company', async ({
    page: owner,
    browser,
}) => {
    await owner.goto('/today');
    const page = await technician(browser, new URL(owner.url()).origin);
    const ready = page.locator('[data-test="ready-to-be-paid-card"]');
    await expect(ready).toBeVisible();
    await shoot(page, 'technician-today');

    await page.getByRole('button', { name: 'More' }).last().click();
    await expect(
        page.getByRole('link', { name: 'My cabinet' }).first(),
    ).toBeVisible();
    await page.waitForTimeout(400);
    await shoot(page, 'technician-more');
    await page.getByRole('link', { name: 'My cabinet' }).first().click();
    await expect(page).toHaveURL(/\/my-cabinet$/);
    await expect(page.locator('[data-test="cabinet-waiting"]')).toContainText(
        '1 job',
    );
    // 12 paid, 1 waiting, 1 not sent, 1 without an invoice.
    await expect(page.locator('[data-test="stats-jobs"]')).toContainText(
        '10 more to 25',
    );
    await expect(page.locator('[data-test="stats-reviews"]')).toContainText(
        'Earned from reviews',
    );
    await expect(page.locator('body')).not.toContainText(/profit|42\.5/i);
    await shoot(page, 'technician-cabinet');
    await shoot(page, 'technician-cabinet-full', undefined, true);
    await page.getByRole('button', { name: 'Waiting for customer' }).click();
    await expect(page.locator('[data-test="cabinet-job"]')).toHaveCount(1);

    await expect(page.locator('[data-test="need-to-close"]')).toContainText(
        'Need to close: 3',
    );
    await page.locator('[data-test="need-to-close"]').click();
    const rows = page.locator('[data-test="need-row"]');
    await expect(rows).toHaveCount(3);
    await shoot(page, 'technician-need-to-close');

    // "Close job" opens the closing window; closed without a charge the job leaves the list on the way back.
    await rows
        .filter({ hasText: 'Peter Kowalski' })
        .locator('[data-test="need-action"]')
        .click();
    await expect(page.locator('[data-test="close-job-sheet"]')).toBeVisible();
    await page.locator('[data-test="close-no-charge"]').click();
    await page.getByRole('button', { name: 'Done', exact: true }).click();
    await expect(page.locator('[data-test="close-job-sheet"]')).toHaveCount(0);
    // Closing leads to Today; back in the history the list is counted again.
    await expect(page).toHaveURL(/\/today/);
    await page.goBack();
    await expect(page).toHaveURL(/\/jobs\/\d+/);
    await page.goBack();
    await expect(rows).toHaveCount(2);
    await page.locator('[data-test="back-button"]').first().click();
    await expect(page.locator('[data-test="need-to-close"]')).toContainText(
        'Need to close: 2',
    );
    await page.context().close();
});

test('Paid out freezes the amounts and moves the jobs to the history', async ({
    page,
    browser,
}) => {
    await page.goto('/company/technicians');
    await expect(card(page)).toContainText('42.5%');
    await shoot(page, 'owner-technicians');
    await card(page).click();
    await shoot(page, 'owner-overview');
    await shoot(page, 'owner-overview-full', undefined, true);
    await page.getByRole('tab', { name: 'Payouts' }).click();
    const rows = page.locator('[data-test="payout-row"]');
    await expect(rows).toHaveCount(12);
    await rows.filter({ hasText: 'Jack Lee' }).getByRole('checkbox').click();
    await shoot(page, 'owner-payouts');
    await page.locator('[data-test="payout-paid-out"]').click();
    await expect(page.getByLabel('Method')).toHaveValue('e_transfer');
    await page.waitForTimeout(300);
    await shoot(page, 'owner-paid-out');
    await page.locator('[data-test="payout-confirm"]').dblclick();
    await expect(rows).toHaveCount(1);
    await expect(page.locator('[data-test="payout-history"]')).toHaveCount(1);
    await page.locator('[data-test="payout-history"] summary').click();
    await shoot(
        page,
        'owner-history',
        page.locator('[data-test="payout-history"]'),
    );

    const theirs = await technician(browser, new URL(page.url()).origin);
    await theirs.goto('/my-cabinet');
    await expect(theirs.locator('[data-test="payout-history"]')).toHaveCount(1);
    await theirs.context().close();
});
