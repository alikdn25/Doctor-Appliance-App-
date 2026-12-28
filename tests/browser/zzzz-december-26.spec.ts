import { expect, test } from '@playwright/test';
import type { Browser, Locator, Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';

/**
 * December 26 task on a 360 and a 412 px phone: the cash of a job and who has it, the settlement of December 28 in two
 * amounts for the Owner and the technician, "Cash handed over" and the Paid out window. The screenshots go to test-results/december-26.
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
/** The two amounts of a card, on the tab in view. */
const electronic = (at: Page | Locator) =>
    at.locator('[data-test="settlement-electronic"]').filter({ visible: true });
const owes = (at: Page | Locator) =>
    at.locator('[data-test="settlement-owes"]').filter({ visible: true });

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
    // A part only: no receipt or review yet, the rest is offered next.
    await expect(page.locator('[data-test="close-send-receipt"]')).toBeHidden();
    await page.locator('[data-test="close-done"]').click();
    await expect(page).toHaveURL(/\/take-payment/);
    await expect(page.locator('[data-test="next-payment"]')).toContainText(
        '$15.00',
    );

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

test('both cabinets show the same two amounts, and cash is handed over and undone', async ({
    page,
    browser,
}) => {
    // 40% of $610.00 by transfer; of $315.00 in cash $126.00 stays with the technician.
    await page.goto('/company/technicians');
    await expect(electronic(card(page))).toContainText(
        'Send to Anton Reed by e-transfer:$244.00',
    );
    await expect(owes(card(page))).toContainText(
        'Anton Reed owes you in cash:$189.00',
    );
    await shoot(page, 'owner-technicians', card(page));
    await card(page).click();
    await expect(page).toHaveURL(/technicians\/\d+/);
    await expect(electronic(page)).toContainText('$244.00');
    await expect(owes(page)).toContainText('$189.00');
    await expect(page.locator('body')).not.toContainText('You owe Anton');
    await shoot(page, 'owner-overview');
    await owes(page).click();
    const list = page.locator('[data-test="settlement-list"]');
    await expect(list.locator('[data-test="settlement-line"]')).toHaveCount(2);
    await expect(
        list.locator('[data-test="settlement-line"]').filter({
            hasText: 'Henry Lopez',
        }),
    ).toContainText('$189.00');
    await expect(list.locator('[data-test="settlement-total"]')).toContainText(
        '$244.00',
    );
    await shoot(page, 'owner-jobs-list');
    await page.keyboard.press('Escape');

    await page.locator('[data-test="cash-handed-over"]').first().click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByLabel('Amount')).toHaveValue('189.00');
    await shoot(page, 'owner-cash-handed-over');
    await dialog.getByLabel('Amount').fill('100');
    await dialog.getByLabel('Note').fill('At the shop');
    await page.locator('[data-test="handed-over-save"]').dblclick();
    await expect(dialog).toHaveCount(0);
    await expect(owes(page)).toContainText('$89.00');
    await expect(electronic(page)).toContainText('$244.00');
    await owes(page).click();
    await expect(list.locator('[data-test="handed-over-row"]')).toHaveCount(1);
    await list.locator('[data-test="handed-over-undo"]').click();
    await page.locator('[data-test="confirm-dialog-confirm"]').click();
    await expect(list.locator('[data-test="handed-over-row"]')).toHaveCount(0);

    const theirs = await technician(browser, new URL(page.url()).origin);
    const today = theirs.locator('[data-test="ready-to-be-paid-card"]');
    await expect(electronic(today)).toContainText(
        'You will receive by e-transfer:$244.00',
    );
    await expect(owes(today)).toContainText(
        'You owe the company in cash:$189.00',
    );
    await shoot(theirs, 'technician-today');
    await theirs.goto('/my-cabinet');
    await expect(electronic(theirs)).toContainText('$244.00');
    await expect(owes(theirs)).toContainText('$189.00');
    await expect(theirs.locator('[data-test="cash-handed-over"]')).toHaveCount(
        0,
    );
    await shoot(theirs, 'technician-cabinet');
    await owes(theirs).click();
    await expect(theirs.locator('[data-test="settlement-list"]')).toContainText(
        'Henry Lopez',
    );
    await shoot(theirs, 'technician-jobs-list');
    await theirs.context().close();
});

test('Paid out sends the transfer once; the cash owed is taken off only when asked', async ({
    page,
    browser,
}) => {
    await page.goto('/company/technicians');
    await card(page).click();
    await expect(page).toHaveURL(/technicians\/\d+/);
    await page.getByRole('tab', { name: 'Payouts' }).click();
    await expect(electronic(page)).toContainText('$244.00');
    await shoot(page, 'owner-payouts');
    await page.locator('[data-test="payout-paid-out"]').click();
    const transfer = page.locator('[data-test="payout-transfer"]');
    await expect(transfer).toHaveText('$244.00');
    await expect(page.locator('[data-test="payout-still-owes"]')).toContainText(
        'Anton Reed still owes you in cash: $189.00',
    );
    await page.locator('[data-test="deduct-cash"]').click();
    await expect(transfer).toHaveText('$55.00');
    await shoot(page, 'owner-paid-out-deducted');
    await page.locator('[data-test="deduct-cash"]').click();
    await expect(transfer).toHaveText('$244.00');
    await shoot(page, 'owner-paid-out');
    await page.locator('[data-test="payout-confirm"]').dblclick();
    await expect(electronic(page)).toContainText('$0.00');
    await expect(owes(page)).toContainText('$189.00');
    const history = page
        .locator('[data-test="payout-history"]')
        .filter({ visible: true });
    await expect(history).toHaveCount(1);
    await history.locator('summary').click();
    const sums = history.locator('[data-test="payout-history-sums"]');
    for (const amount of ['$370.00', '$126.00', '$244.00'])
        await expect(sums).toContainText(amount);
    await shoot(page, 'owner-history', history);

    // $200.00 in cash on a job that is not closed yet: all of it is owed until the job is closed.
    await page.goto(`/invoices/${ids.second_invoice}?pay=1`);
    const mark = page.getByRole('dialog');
    await mark.getByRole('radio', { name: 'Cash' }).click();
    await mark.getByRole('button', { name: /Mark as paid · / }).click();
    await expect(mark.getByRole('radio', { name: 'Cash' })).toHaveCount(0);
    const theirs = await technician(browser, new URL(page.url()).origin);
    await theirs.goto('/my-cabinet');
    await expect(owes(theirs)).toContainText('$389.00');
    await expect(electronic(theirs)).toContainText('$0.00');
    await expect(theirs.locator('[data-test="payout-history"]')).toHaveCount(1);
    await shoot(theirs, 'technician-owes');
    await theirs.context().close();
});
