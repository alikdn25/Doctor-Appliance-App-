import { expect, test } from '@playwright/test';
import type { Browser, Locator, Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';

/**
 * December 29 task on a 360 and a 412 px phone: a technician who books, a customer who is in the base already, earlier
 * jobs, and payment in parts by a tap on the phone (the Android app is played by a stub of its plugin). The screenshots
 * go to test-results/december-29.
 */
test.describe.configure({ mode: 'serial' });

const shots = 'test-results/december-29';
let ids: {
    job: number;
    number: number;
    invoice: number;
    parts_job: number;
    parts_invoice: number;
    member: number;
    date: string;
};

test.beforeAll(async ({ browserName }, info) => {
    if (info.project.name !== 'mobile' || !browserName) return;
    execFileSync(
        'php',
        [
            'artisan',
            'db:seed',
            '--class=BrowserDecember29Seeder',
            '--force',
            '--no-interaction',
        ],
        { stdio: 'pipe' },
    );
    ids = JSON.parse(
        readFileSync(
            'storage/framework/testing/browser-december-29.json',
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

async function shoot(page: Page, name: string, at?: Locator, fullPage = false) {
    for (const width of [360, 412]) {
        await page.setViewportSize({
            width,
            height: width === 360 ? 800 : 915,
        });
        if (at)
            await at.evaluate((el) =>
                el.scrollIntoView({ block: 'center', behavior: 'instant' }),
            );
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

/** The Android app: the plugin answers as a phone that is ready; every card is declined. */
const androidApp = (page: Page, nfc: 'on' | 'off' = 'on') =>
    page.addInitScript((nfcState) => {
        const answers: Record<string, unknown> = {
            authorize: { authorized: true, location: 'Main' },
            isAuthorized: { authorized: true, locationId: 'LBROWSER' },
            requestReaderPermissions: { granted: true },
            readers: { readers: [] },
            phoneReadiness: {
                configured: true,
                authorized: true,
                android_ok: true,
                android_min: '9',
                nfc: nfcState,
                capable: true,
                status: 'ready',
                paired: 0,
                detail: null,
            },
            diagnostics: { appVersion: '1.0' },
            forgetReaders: { forgotten: 0 },
            openNfcSettings: {},
            cancelPayment: { cancelled: true },
        };
        const methods = [...Object.keys(answers), 'charge'];
        const native = window as unknown as Record<string, unknown>;
        native.androidBridge = { postMessage: () => undefined };
        native.Capacitor = {
            PluginHeaders: [
                {
                    name: 'SquareReader',
                    methods: [
                        ...methods.map((name) => ({ name, rtype: 'promise' })),
                        { name: 'addListener', rtype: 'callback' },
                        { name: 'removeListener', rtype: 'callback' },
                    ],
                },
            ],
            nativePromise: (_plugin: string, method: string) =>
                method === 'charge'
                    ? Promise.reject(
                          Object.assign(new Error('Card declined'), {
                              code: 'CARD_DECLINED',
                          }),
                      )
                    : Promise.resolve(answers[method] ?? {}),
            nativeCallback: () => Promise.resolve('1'),
        };
    }, nfc);

/** The technician of this file on a phone of their own. */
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
    await page.locator('#email').fill('book-tech@example.com');
    await page.locator('#password').fill('password');
    await page.locator('[data-test="login-button"]').click();
    await expect(page).toHaveURL(/\/today$/);

    return page;
}

test('the owner lets a technician book; the buttons come with the right', async ({
    page,
    browser,
    baseURL,
}) => {
    const theirs = await technician(browser, baseURL!);
    await theirs.locator('[data-test="create-fab"]').click();
    await expect(theirs.locator('[data-test="create-menu"]')).not.toContainText(
        /booking|book customer/i,
    );

    await page.goto('/company/technicians');
    await page
        .locator('[data-test="technician-card"]')
        .filter({ hasText: 'Anton Field' })
        .click();
    const allowed = page
        .locator('[data-test="can-book-jobs"]')
        .filter({ visible: true });
    await expect(allowed).toHaveAttribute('aria-checked', 'false');
    await allowed.click();
    await expect(allowed).toHaveAttribute('aria-checked', 'true');
    await shoot(page, 'can-book-jobs', allowed);

    await theirs.reload();
    await theirs.locator('[data-test="create-fab"]').click();
    const menu = theirs.locator('[data-test="create-menu"]');
    await expect(menu).toContainText('Quick booking');
    await expect(menu).toContainText('Book customer');
    await expect(menu).not.toContainText(/assistant/i);
    await shoot(theirs, 'technician-plus-menu');
    await theirs.context().close();
});

test('a full phone number finds the customer; nothing typed is lost', async ({
    page,
}) => {
    await page.goto('/jobs/create?book=1');
    await page.locator('#booking-problem').fill('Makes a loud noise');
    await page.locator('#booking-phone').fill('604 555 0188');
    const card = page.locator('[data-test="already-customer"]');
    await expect(card).toContainText('Already a customer');
    await expect(card).toContainText('Shez Khan');
    await expect(card).toContainText('12 Main Street');
    await expect(card.locator('[data-test="different-person"]')).toBeVisible();
    await shoot(page, 'already-a-customer', card);

    await card.locator('[data-test^="use-customer-"]').click();
    const addresses = page.locator('[data-test="booking-properties"]');
    await expect(addresses).toContainText('450 Oak Avenue');
    await expect(page.locator('#booking-problem')).toHaveValue(
        'Makes a loud noise',
    );
    await shoot(page, 'customer-addresses', addresses);
    await page.locator('[data-test="booking-new-address"]').click();
    await shoot(
        page,
        'customer-add-address',
        page.locator('[data-test="booking-new-address"]'),
    );

    const previous = page.locator('[data-test="previous-jobs"]');
    await previous.locator('summary').first().click();
    await expect(previous).toContainText('Replaced the thermal fuse');
    await shoot(page, 'previous-jobs-owner', previous);
});

test('the technician books: asked about the number on saving, then on their own day', async ({
    browser,
    baseURL,
}) => {
    const page = await technician(browser, baseURL!);
    // A part of the number shows nothing.
    await page.goto('/jobs/create?book=1');
    await page.locator('#booking-phone').fill('604 555 01');
    await page.waitForTimeout(900);
    await expect(page.locator('[data-test="already-customer"]')).toHaveCount(0);
    await expect(page.locator('[data-test="customer-matches"]')).toHaveCount(0);

    await page.locator('#booking-phone').fill('604 555 0188');
    await expect(page.locator('[data-test="already-customer"]')).toBeVisible();
    await page.locator('#booking-name').fill('Sam');
    await page.locator('#booking-problem').fill('No power');
    await page
        .locator('[data-test="booking-form"] button[type="submit"]')
        .click();
    const ask = page.locator('[data-test="already-customer-window"]');
    await expect(ask).toContainText('Shez Khan');
    await shoot(page, 'asked-on-saving');
    await ask.locator('[data-test^="use-customer-"]').click();
    await expect(page).toHaveURL(/\/today/);
    await expect(page.locator('body')).toContainText('No power');

    // The same block on the job, without any money.
    await page.goto(`/jobs/${ids.job}`);
    const previous = page.locator('[data-test="previous-jobs"]');
    await previous.locator('summary').first().click();
    await expect(previous).toContainText('Replaced the thermal fuse');
    await expect(previous).not.toContainText('230');
    await shoot(page, 'previous-jobs-technician', previous);
    await page.context().close();
});

test('payment in parts in the Android app: phone or reader, a declined card, the rest', async ({
    page,
}) => {
    await androidApp(page);
    await page.route('**/payments/reader/session', (route) =>
        route.fulfill({
            json: { access_token: 'browser-only', location_id: 'LBROWSER' },
        }),
    );
    await page.goto(`/invoices/${ids.invoice}/take-payment`);
    await expect(page.locator('[data-test="payment-left"]')).toContainText(
        '500.00',
    );
    await expect(page.locator('[data-test="charge-phone"]')).toBeVisible();
    await expect(page.locator('[data-test="charge-reader"]')).toBeVisible();
    await shoot(page, 'phone-or-reader');

    await page.locator('[data-test="split-payment"]').click();
    const amount = page.locator('[data-test="split-amount"]');
    await amount.fill('600');
    await expect(page.locator('[data-test="split-too-much"]')).toBeVisible();
    await page.locator('[data-test="split-half"]').click();
    await expect(amount).toHaveValue('250.00');
    await page.locator('[data-test="split-200"]').click();
    await shoot(page, 'split-payment');

    await page.locator('[data-test="charge-phone"]').click();
    const declined = page.locator('[data-test="card-declined"]');
    await expect(declined).toContainText('The tap limit is often $250');
    for (const way of ['split', 'again', 'reader', 'link', 'transfer', 'cash'])
        await expect(
            page.locator(`[data-test="declined-${way}"]`),
        ).toBeVisible();
    await shoot(page, 'card-declined');

    await page.locator('[data-test="declined-cash"]').click();
    await page
        .getByRole('dialog')
        .getByRole('button', { name: /Cash/ })
        .last()
        .click();
    await expect(page.locator('[data-test="part-paid"]')).toContainText(
        '$200.00 paid · $300.00 left',
    );
    await expect(page.locator('[data-test="next-payment"]')).toContainText(
        'Next payment · $300.00',
    );
    await expect(page.locator('[data-test="finish-later"]')).toBeVisible();
    await shoot(page, 'next-payment');

    // It cannot be used: said in plain words, with the way out.
    const off = await page.context().newPage();
    await androidApp(off, 'off');
    await off.goto(`/invoices/${ids.invoice}/take-payment`);
    await off.locator('[data-test="charge-phone"]').click();
    await expect(off.locator('[data-test="open-nfc-settings"]')).toBeVisible();
    await shoot(off, 'nfc-off');
    await off.close();
});

test('the payments of a job and of its invoice', async ({ page }) => {
    for (const [name, url] of [
        ['payments-on-job', `/jobs/${ids.parts_job}`],
        ['payments-on-invoice', `/invoices/${ids.parts_invoice}`],
    ]) {
        await page.goto(url);
        const list = page
            .locator('[data-test="payments-list"]')
            .filter({ visible: true })
            .first();
        await expect(list).toContainText('4242');
        await expect(list).toContainText('Anton Field');
        await expect(list).toContainText('$350.00');
        await expect(list).toContainText('$150.00');
        await shoot(page, name, list);
    }
});

test('the Android app page: in the app and in a browser', async ({ page }) => {
    const app = await page.context().newPage();
    await androidApp(app);
    await app.route('**/payments/reader/session', (route) =>
        route.fulfill({
            json: { access_token: 'browser-only', location_id: 'LBROWSER' },
        }),
    );
    await app.goto('/android');
    await expect(app.locator('[data-test="android-checks"]')).toBeVisible();
    await expect(
        app.locator('[data-test="android-check-phone"]'),
    ).toHaveAttribute('data-ok', 'true');
    await shoot(app, 'android-page', undefined, true);
    await app.close();
});
