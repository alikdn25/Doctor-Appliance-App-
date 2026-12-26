import { expect, test } from '@playwright/test';
import type { Browser, Locator, Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';

/**
 * December 26 task on a 360 and a 412 px phone: the cash of a job and who has it, the settlement card of the Owner and
 * of the technician, "Cash handed over" and the Paid out window. The screenshots go to test-results/december-26.
 */
test.describe.configure({ mode: 'serial' });

const shots = 'test-results/december-26';
const widths = [360, 412];
let ids: { cash_job: number; second_job: number; second_invoice: number };

test.beforeAll(async ({ browserName }, info) => {
    if (info.project.name !== 'mobile' || !browserName) return;
    execFileSync(
        'php',
        [
            'artisan',
            'db:seed',
            '--class=BrowserSettlementSeeder',
            '--force',
            '--no-interaction',
        ],
        { stdio: 'pipe' },
    );
    ids = JSON.parse(
        readFileSync(
            'storage/framework/testing/browser-settlement.json',
            'utf8',
        ),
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

async function shoot(page: Page, name: string, at?: Locator) {
    for (const width of widths) {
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
        await page.screenshot({ path: `${shots}/${name}-${width}.png` });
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
    await page.locator('#email').fill('cash-tech@example.com');
    await page.locator('#password').fill('password');
    await page.locator('[data-test="login-button"]').click();
    await expect(page).toHaveURL(/\/today$/);

    return page;
}

const card = (page: Page) =>
    page
        .locator('[data-test="technician-card"]')
        .filter({ hasText: 'Anton Reed' });
const result = (page: Page) =>
    page.locator('[data-test="settlement-result"]').filter({ visible: true });

test('every window with Cash asks what was received and who has it', async ({
    page,
}) => {
    // Take payment: less than the balance says what stays unpaid. Nothing is saved.
    await page.goto(`/invoices/${ids.second_invoice}/take-payment`);
    await page.locator('[data-test="charge-cash"]').click();
    const take = page.getByRole('dialog');
    await expect(take.getByLabel('Cash received')).toHaveValue('200.00');
    await expect(
        take.getByLabel('Who has the cash').locator('option:checked'),
    ).toHaveText('Anton Reed');
    await take.getByLabel('Cash received').fill('150');
    await expect(take).toContainText('$50.00 stays unpaid');
    await shoot(page, 'take-payment');
    await take.getByRole('button', { name: 'Cancel' }).click();

    // Mark as paid.
    await page.goto(`/invoices/${ids.second_invoice}?pay=1`);
    const mark = page.getByRole('dialog');
    await mark.getByRole('radio', { name: 'Cash' }).click();
    await expect(mark.getByLabel('Cash received')).toHaveValue('200.00');
    await expect(
        mark.getByLabel('Who has the cash').locator('option:checked'),
    ).toHaveText('Anton Reed');
    await shoot(page, 'mark-as-paid');

    // Close by voice, with the AI's answer given here.
    const money = {
        taxes: [],
        subtotal: 20000,
        total: 20000,
        currency: 'USD',
    };
    await page.route('**/voice-close/read', (route) =>
        route.fulfill({
            json: {
                draft: {
                    note: 'Replaced the pump.',
                    lines: [
                        {
                            description: 'Repair',
                            amount: 200,
                            kind: 'service',
                            tax_rate_ids: [],
                        },
                    ],
                    expenses: [],
                    amounts_include_tax: false,
                    payment: 'cash',
                    status: 'completed',
                    part_name: '',
                    appliance_type: null,
                    brand: null,
                },
                money,
                taxes: [],
            },
        }),
    );
    await page.goto(`/jobs/${ids.second_job}`);
    await page.locator('[data-test="voice-close"]').click();
    await page.locator('#voice-close-text').fill('Pump, 200 cash');
    await page.locator('[data-test="voice-close-read"]').click();
    const voice = page.locator('[data-test="voice-close-sheet"]');
    await expect(voice.getByLabel('Cash received')).toHaveValue('200.00');
    await expect(
        voice.getByLabel('Who has the cash').locator('option:checked'),
    ).toHaveText('Anton Reed');
    await shoot(
        page,
        'close-by-voice',
        voice.locator('[data-test="cash-holder"]'),
    );
});

test('the Owner closes the job for the technician and corrects the cash', async ({
    page,
}) => {
    await page.goto(`/jobs/${ids.cash_job}`);
    await page.locator('[data-test="action-sheet-button"]').click();
    await page.locator('[data-test="action-close"]').click();
    await page.locator('[data-test="close-cash"]').click();
    const sheet = page.locator('[data-test="close-job-sheet"]');
    await expect(sheet.getByLabel('Cash received')).toHaveValue('315.00');
    await expect(
        sheet.getByLabel('Who has the cash').locator('option'),
    ).toHaveText(['Anton Reed', /.+/]);
    await expect(
        sheet.getByLabel('Who has the cash').locator('option:checked'),
    ).toHaveText('Anton Reed');
    await shoot(page, 'close-job');
    await sheet.getByLabel('Cash received').fill('300');
    await expect(sheet).toContainText('$15.00 stays unpaid');
    for (const key of ['close-send-receipt', 'close-request-review'])
        await page.locator(`[data-test="${key}"]`).click();
    await page.locator('[data-test="close-done"]').click();
    await expect(sheet).toHaveCount(0);

    await page.goto(`/jobs/${ids.cash_job}`);
    const row = page.locator('[data-test="job-cash-row"]');
    await expect(row).toHaveText('Cash: $300.00 · Anton Reed');
    await shoot(page, 'job');
    await row.click();
    const edit = page.locator('[data-test="edit-cash-dialog"]');
    await edit.getByLabel('Cash received').fill('315');
    await shoot(page, 'job-edit-cash');
    await edit.locator('[data-test="edit-cash-save"]').click();
    await expect(row).toHaveText('Cash: $315.00 · Anton Reed');
});

test('both cabinets show the same result, and cash is handed over and undone', async ({
    page,
    browser,
}) => {
    await page.goto('/company/technicians');
    await expect(card(page)).toContainText('$315.00');
    await expect(
        card(page).locator('[data-test="technician-result"]'),
    ).toHaveText('You owe Anton Reed $55.00');
    await shoot(page, 'owner-technicians', card(page));
    await card(page).click();
    await expect(result(page)).toHaveText('You owe Anton Reed $55.00');
    await shoot(page, 'owner-overview');
    await page.locator('[data-test="cash-in-hand"]').first().click();
    const list = page.locator('[data-test="cash-list"]');
    await expect(list.locator('[data-test="cash-line"]')).toHaveCount(1);
    await expect(list).toContainText('Henry Lopez');
    await page.keyboard.press('Escape');

    await page.locator('[data-test="cash-handed-over"]').first().click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByLabel('Amount')).toHaveValue('315.00');
    await dialog.getByLabel('Amount').fill('100');
    await dialog.getByLabel('Note').fill('At the shop');
    await shoot(page, 'owner-cash-handed-over');
    await page.locator('[data-test="handed-over-save"]').dblclick();
    await expect(dialog).toHaveCount(0);
    await expect(result(page)).toHaveText('You owe Anton Reed $155.00');
    await page.locator('[data-test="cash-in-hand"]').first().click();
    await expect(list.locator('[data-test="handed-over-row"]')).toHaveCount(1);
    await shoot(page, 'owner-cash-list');
    await list.locator('[data-test="handed-over-undo"]').click();
    await page.locator('[data-test="confirm-dialog-confirm"]').click();
    await expect(list.locator('[data-test="handed-over-row"]')).toHaveCount(0);

    const theirs = await technician(browser, new URL(page.url()).origin);
    await expect(
        theirs.locator('[data-test="ready-to-be-paid-card"]'),
    ).toHaveText('You will receive $55.00');
    await shoot(theirs, 'technician-today');
    await theirs.goto('/my-cabinet');
    await expect(result(theirs)).toHaveText('You will receive $55.00');
    await expect(theirs.locator('[data-test="cash-handed-over"]')).toHaveCount(
        0,
    );
    await shoot(theirs, 'technician-cabinet');
    await theirs.locator('[data-test="cash-in-hand"]').click();
    await expect(theirs.locator('[data-test="cash-list"]')).toContainText(
        'Henry Lopez',
    );
    await shoot(theirs, 'technician-cash-list');
    await theirs.context().close();
});

test('Paid out takes the cash off the transfer once', async ({
    page,
    browser,
}) => {
    await page.goto('/company/technicians');
    await card(page).click();
    await page.getByRole('tab', { name: 'Payouts' }).click();
    await expect(result(page)).toHaveText('You owe Anton Reed $55.00');
    await shoot(page, 'owner-payouts');
    await page.locator('[data-test="payout-paid-out"]').click();
    const transfer = page.locator('[data-test="payout-transfer"]');
    await expect(transfer).toHaveText('$55.00');
    await page.locator('[data-test="deduct-cash"]').click();
    await expect(transfer).toHaveText('$370.00');
    await page.locator('[data-test="deduct-cash"]').click();
    await expect(transfer).toHaveText('$55.00');
    await shoot(page, 'owner-paid-out');
    await page.locator('[data-test="payout-confirm"]').dblclick();
    await expect(result(page)).toHaveText('All settled');
    const history = page
        .locator('[data-test="payout-history"]')
        .filter({ visible: true });
    await expect(history).toHaveCount(1);
    await history.locator('summary').click();
    await expect(
        history.locator('[data-test="payout-history-sums"]'),
    ).toContainText('$315.00');
    await shoot(page, 'owner-history', history);

    // $200.00 in cash with a share of $80.00: the technician owes the rest, in a calm colour.
    await page.goto(`/invoices/${ids.second_invoice}?pay=1`);
    const mark = page.getByRole('dialog');
    await mark.getByRole('radio', { name: 'Cash' }).click();
    await mark.getByRole('button', { name: /Mark as paid · / }).click();
    await expect(mark.getByRole('radio', { name: 'Cash' })).toHaveCount(0);
    const theirs = await technician(browser, new URL(page.url()).origin);
    await theirs.goto('/my-cabinet');
    await expect(result(theirs)).toHaveText('You owe the company $120.00');
    await expect(theirs.locator('[data-test="payout-history"]')).toHaveCount(1);
    await shoot(theirs, 'technician-owes');
    await theirs.context().close();
});
