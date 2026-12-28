import { expect, test } from '@playwright/test';
import type { Browser, Locator, Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';

/**
 * December 28 task on a 360 and a 412 px phone: who bought the part, the customer's invoice before and after payment,
 * a technician correcting a job, its history, the search filters, warranty and tax on parts. Runs after December 26
 * (the settlement itself). The screenshots go to test-results/december-28.
 */
test.describe.configure({ mode: 'serial' });

const shots = 'test-results/december-28';
const testing = 'storage/framework/testing/browser-december-28';
let ids: { job: number; number: number; invoice: number; token: string };

test.beforeAll(async ({ browserName }, info) => {
    if (info.project.name !== 'mobile' || !browserName) return;
    execFileSync(
        'php',
        [
            'artisan',
            'db:seed',
            '--class=BrowserDecember28Seeder',
            '--force',
            '--no-interaction',
        ],
        { stdio: 'pipe' },
    );
    ids = JSON.parse(readFileSync(`${testing}.json`, 'utf8'));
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

async function shoot(page: Page, name: string, at?: Locator, fullPage = false) {
    for (const width of [360, 412]) {
        await page.setViewportSize({
            width,
            height: width === 360 ? 800 : 915,
        });
        if (at) await at.scrollIntoViewIfNeeded();
        await page.waitForTimeout(350);
        const size = await page.evaluate(() => ({
            page: document.documentElement.scrollWidth,
            view: innerWidth,
        }));
        expect(size.page, `${name} ${width}`).toBeLessThanOrEqual(
            size.view + 1,
        );
        await page.screenshot({
            path: `${shots}/${name}-${width}.png`,
            fullPage,
        });
    }
}

/** A phone of its own: nobody signed in, or the technician. */
async function phone(browser: Browser, base: string, email?: string) {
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
    if (email) {
        await page.goto('/login');
        await page.locator('#email').fill(email);
        await page.locator('#password').fill('password');
        await page.locator('[data-test="login-button"]').click();
        await expect(page).toHaveURL(/\/today$/);
    }

    return page;
}

test('the part bought by the technician shows on the job and can be changed', async ({
    page,
}) => {
    await page.goto(`/jobs/${ids.job}`);
    const buyer = page
        .locator('[data-test="purchase-buyer"]')
        .filter({ hasText: 'Peter Stone', visible: true })
        .first();
    await expect(buyer).toHaveText('Paid by Peter Stone');
    await buyer.locator('[data-test="purchase-buyer-change"]').click();
    const choice = page
        .locator('[data-test="who-paid"]')
        .filter({ visible: true })
        .first();
    await expect(choice.locator('option').first()).toHaveText(/Company/);
    await shoot(page, 'who-paid', choice);
});

test('the customer sees the lines before payment and everything after it', async ({
    page,
    browser,
    baseURL,
}) => {
    const theirs = await phone(browser, baseURL!);
    await theirs.goto(`/d/${ids.token}`);
    await expect(
        theirs.locator('[data-test="locked-appliance"]'),
    ).toContainText('Blomberg');
    await expect(
        theirs.locator('[data-test="locked-group-service"]'),
    ).toContainText('12 months');
    const part = theirs.locator('[data-test="locked-group-part"]');
    await expect(part).toContainText('Thermal fuse');
    await expect(part).toContainText('3 months');
    await expect(theirs.locator('[data-test="locked-totals"]')).toContainText(
        'PST',
    );
    await expect(theirs.locator('body')).toContainText(
        'The work report, photos and PDF open here after payment.',
    );
    for (const hidden of ['WP3392519', 'cleaned the vent', 'DV17542'])
        await expect(theirs.locator('body')).not.toContainText(hidden);
    await shoot(theirs, 'invoice-before-payment', undefined, true);

    const mail = await browser.newPage({ deviceScaleFactor: 2 });
    await mail.setContent(readFileSync(`${testing}.html`, 'utf8'));
    await expect(mail.locator('body')).toContainText('Thermal fuse');
    await shoot(mail, 'invoice-email', undefined, true);
    await mail.close();

    await page.goto(`/invoices/${ids.invoice}?pay=1`);
    const mark = page.getByRole('dialog');
    await mark.getByRole('radio', { name: 'E-transfer' }).click();
    await mark.getByRole('button', { name: /Mark as paid · / }).click();
    await expect(mark.getByRole('radio', { name: 'E-transfer' })).toHaveCount(
        0,
    );
    await theirs.goto(`/d/${ids.token}`);
    await expect(theirs.locator('body')).toContainText('WP3392519');
    await expect(theirs.locator('[data-test="public-report"]')).toContainText(
        'cleaned the vent',
    );
    await shoot(theirs, 'invoice-after-payment', undefined, true);
    await theirs.context().close();
});

test('the technician corrects the job and everybody reads it in History', async ({
    page,
    browser,
    baseURL,
}) => {
    await page.goto('/company/technicians');
    await page
        .locator('[data-test="technician-card"]')
        .filter({ hasText: 'Peter Stone' })
        .click();
    const allowed = page
        .locator('[data-test="can-edit-jobs"]')
        .filter({ visible: true });
    await expect(allowed).toHaveAttribute('aria-checked', 'true');
    await shoot(page, 'can-edit-jobs', allowed);

    const theirs = await phone(browser, baseURL!, 'edit-tech@example.com');
    await theirs.goto(`/jobs/${ids.job}`);
    await theirs.getByRole('button', { name: 'Edit job details' }).click();
    const sheet = theirs.locator('[data-test="job-edit-sheet"]');
    await expect(sheet.locator('[data-test="edit-technicians"]')).toHaveCount(
        0,
    );
    await sheet.getByLabel('First name').fill('Ruthie');
    await sheet.locator('#edit-gate-code').fill('#42');
    await sheet.locator('[data-test="edit-fix-address-open"]').click();
    await shoot(
        theirs,
        'technician-edits-job',
        sheet.locator('#edit-gate-code'),
    );
    await sheet.locator('[data-test="job-edit-save"]').click();
    await expect(sheet).toHaveCount(0);

    await theirs.goto(`/jobs/${ids.job}?tab=history`);
    const entries = theirs.locator('[data-test="history-entry"]');
    await expect(entries.filter({ hasText: 'Gate code' })).toContainText('#42');
    await expect(entries.filter({ hasText: 'Ruthie' }).first()).toContainText(
        'Peter Stone',
    );
    await expect(
        theirs.locator('[data-test="record-history"]'),
    ).not.toContainText(/profit|share/i);
    await shoot(theirs, 'technician-job-history', entries.first());
    await theirs.context().close();

    await page.goto(`/jobs/${ids.job}?tab=history`);
    await expect(
        page
            .locator('[data-test="history-entry"]')
            .filter({ hasText: 'Gate code' }),
    ).toBeVisible();
    await shoot(
        page,
        'owner-job-history',
        page.locator('[data-test="history-entry"]').first(),
    );
});

test('Filters narrow a job search on the three screens', async ({ page }) => {
    for (const [name, url] of [
        ['jobs', '/jobs'],
        ['calendar', '/calendar'],
        ['my-jobs', '/today'],
    ]) {
        await page.goto(url);
        if (name === 'my-jobs')
            await page
                .getByRole('button', { name: 'Search', exact: true })
                .click();
        await page.locator('[data-test="job-filters-open"]').click();
        const sheet = page.locator('[data-test="job-filters"]');
        await sheet.locator('[data-test="job-filter-brand"]').click();
        await sheet
            .locator('[data-test="job-filter-brand-search"]')
            .fill('Bloomberg');
        if (name === 'jobs') await shoot(page, 'filters-brand');
        await sheet
            .locator('[data-test="job-filter-item"]')
            .filter({ hasText: 'Blomberg' })
            .click();
        await expect(
            page.locator('[data-test="job-filters-count"]'),
        ).toHaveText('1');
        await sheet.locator('[data-test="job-filter-city"]').click();
        await sheet
            .locator('[data-test="job-filter-item"]')
            .filter({ hasText: 'Maple Ridge' })
            .click();
        await expect(
            page.locator('[data-test="job-filters-count"]'),
        ).toHaveText('2');
        if (name === 'jobs') await shoot(page, 'filters');
        await sheet.locator('[data-test="job-filters-show"]').click();
        await expect(
            page.locator('[data-test="job-search-result"]'),
        ).toHaveCount(1);
        await expect(page.locator('[data-test="job-search-found"]')).toHaveText(
            '1 job found',
        );
        await shoot(
            page,
            `filters-${name}`,
            page.locator('[data-test="job-search-result"]'),
        );
        await page.locator('[data-test="job-filter-chip-brand"]').click();
        await expect(
            page.locator('[data-test="job-filters-count"]'),
        ).toHaveText('1');
        await page.locator('[data-test="job-filters-clear"]').click();
        await expect(
            page.locator('[data-test="job-filter-chips"]'),
        ).toHaveCount(0);
        await expect(
            page.locator('[data-test="job-search-result"]'),
        ).toHaveCount(0);
    }
});

test('parts get both taxes and 3 months, labour one tax and 12 months', async ({
    page,
}) => {
    await page.goto(`/jobs/${ids.job}/invoices/create`);
    const line = page.locator('[data-test="line-sheet"]');
    const add = async (kind: string, name: string) => {
        await page.getByRole('button', { name: 'Add item' }).click();
        await page
            .getByRole('dialog')
            .getByRole('button', { name: kind, exact: true })
            .click();
        await line.getByLabel('Description', { exact: true }).fill(name);
        await line.getByLabel('Price', { exact: true }).fill('100');
    };
    await add('Labour', 'Repair');
    await line.getByRole('button', { name: 'Done' }).click();
    await expect(page.locator('[data-test="parts-warranty"]')).toHaveCount(0);
    await add('Part', 'Drain pump');
    await line.getByRole('button', { name: 'More', exact: true }).click();
    await expect(line.locator('[data-test="line-warranty-3"]')).toHaveAttribute(
        'aria-checked',
        'true',
    );
    await shoot(
        page,
        'line-warranty-and-tax',
        line.locator('[data-test="line-warranty"]'),
    );
    await line.getByRole('button', { name: 'Done' }).click();

    const parts = page.locator('[data-test="parts-warranty"]');
    await expect(page.locator('[data-test="document-warranty"]')).toContainText(
        '12 months',
    );
    await parts.locator('[data-test="parts-warranty-12"]').click();
    await expect(
        parts.locator('[data-test="parts-warranty-12"]'),
    ).toHaveAttribute('aria-checked', 'true');
    await parts.locator('[data-test="parts-warranty-custom"]').click();
    await parts.locator('[data-test="parts-warranty-value"]').fill('6');
    await shoot(page, 'invoice-warranty-custom', parts);
    await parts.locator('[data-test="parts-warranty-3"]').click();
    await shoot(page, 'invoice-warranty', parts);
    const totals = page.getByLabel('Totals');
    // $200.00 × 5% and the part's $100.00 × 7%.
    await expect(totals).toContainText('$10.00');
    await expect(totals).toContainText('$7.00');
    await shoot(page, 'invoice-taxes', totals);
});

test('another line type brings its taxes; taxes ticked by hand stay, also after saving', async ({
    page,
}) => {
    await page.goto(`/jobs/${ids.job}/invoices/create`);
    const line = page.locator('[data-test="line-sheet"]');
    const pst = line.getByRole('checkbox', { name: /^PST/ });
    const change = (kind: string) =>
        line.getByRole('button', { name: kind, exact: true }).click();
    await page.getByRole('button', { name: 'Add item' }).click();
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Labour', exact: true })
        .click();
    await line.getByLabel('Description', { exact: true }).fill('Door seal');
    await line.getByLabel('Price', { exact: true }).fill('100');
    await line.getByRole('button', { name: 'More', exact: true }).click();
    await expect(pst).not.toBeChecked();

    await change('Part');
    await expect(pst).toBeChecked();
    await change('Labour');
    await expect(pst).not.toBeChecked();

    // Switched off by hand on a part: another type and saving keep it off.
    await change('Part');
    await pst.click();
    await expect(pst).not.toBeChecked();
    await change('Labour');
    await change('Part');
    await expect(pst).not.toBeChecked();
    await line.getByRole('button', { name: 'Done' }).click();
    await expect(page.getByLabel('Totals')).not.toContainText('PST');
    await page.getByRole('button', { name: /Save · / }).click();
    await expect(page).toHaveURL(/\/invoices\/\d+$/);
    await expect(page.locator('main').last()).toContainText('Door seal');
    await page.goto(`${page.url()}/edit`);
    await expect(page.getByLabel('Totals')).toContainText('GST');
    await expect(page.getByLabel('Totals')).not.toContainText('PST');
});
