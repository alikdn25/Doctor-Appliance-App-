import { expect, test } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';
import { mkdirSync, readFileSync } from 'node:fs';

/**
 * December 23 task on a 360 and a 412 px phone set to dark: booking with the job site, "Bill to" and the billing
 * address; the week grid, one schedule per person; jobs done together; every phone in sight with a WhatsApp button.
 * The screenshots go to test-results/december-23.
 */
test.use({ colorScheme: 'dark' });
test.describe.configure({ mode: 'serial' });

const fixture = JSON.parse(
    readFileSync('storage/framework/testing/browser-fixture.json', 'utf8'),
);
const shots = 'test-results/december-23';
const widths = [360, 412];

/** The job and the invoice of this file: the ones of the fixture are finished by the scenarios before it. */
const own = { job: '', invoice: '' };

/** Posts a form as the page's user; returns the address it leads to. */
async function post(page: Page, url: string, data: object) {
    const xsrf = (await page.context().cookies()).find(
        (c) => c.name === 'XSRF-TOKEN',
    );
    const response = await page.request.post(url, {
        headers: { 'X-XSRF-TOKEN': decodeURIComponent(xsrf?.value ?? '') },
        data,
        maxRedirects: 0,
    });
    expect(response.status(), await response.text()).toBeLessThan(400);

    return new URL(response.headers()['location'], page.url()).pathname;
}

const lines = {
    issued_on: fixture.today,
    tax_rate_ids: [],
    items: [
        {
            description: 'Labour',
            quantity: '1',
            unit_price: '80.00',
            taxable: false,
        },
    ],
};

test.beforeEach(async ({ page }, info) => {
    test.skip(info.project.name !== 'mobile', 'phone layout');
    mkdirSync(shots, { recursive: true });
    await page.addInitScript(() =>
        window.sessionStorage.setItem('install-prompt-dismissed', '1'),
    );
});

async function noSideScroll(page: Page) {
    const width = await page.evaluate(() => ({
        page: document.documentElement.scrollWidth,
        view: innerWidth,
    }));
    expect(width.page).toBeLessThanOrEqual(width.view + 1);
}

/** Text on the screen against what is really behind it: at least 4.5:1 (3:1 for large text). */
async function readable(page: Page, where: string) {
    const bad = await page.evaluate(() => {
        const canvas = document.createElement('canvas');
        canvas.width = canvas.height = 1;
        const pen = canvas.getContext('2d', { willReadFrequently: true })!;
        const rgba = (color: string) => {
            pen.clearRect(0, 0, 1, 1);
            pen.fillStyle = color;
            pen.fillRect(0, 0, 1, 1);
            const [r, g, b, a] = pen.getImageData(0, 0, 1, 1).data;
            return [r, g, b, a / 255];
        };
        const light = ([r, g, b]: number[]) => {
            const f = (v: number) => {
                v /= 255;
                return v <= 0.03928
                    ? v / 12.92
                    : Math.pow((v + 0.055) / 1.055, 2.4);
            };
            return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
        };
        const found: string[] = [];
        const walker = document.createTreeWalker(
            document.body,
            NodeFilter.SHOW_TEXT,
        );
        while (walker.nextNode()) {
            const text = walker.currentNode.textContent?.trim();
            const el = walker.currentNode.parentElement;
            if (!text || !el || el.closest('script,style,noscript,.sr-only'))
                continue;
            if (el.closest('[disabled],[aria-disabled="true"]')) continue;
            const box = el.getBoundingClientRect();
            if (box.width < 2 || box.height < 2) continue;
            const style = getComputedStyle(el);
            if (style.visibility === 'hidden' || style.opacity === '0')
                continue;
            // The nearest painted background; a gradient by its middle colour, where the text is.
            let backs: number[][] = [];
            for (let at: Element | null = el; at; at = at.parentElement) {
                const s = getComputedStyle(at);
                const stops = s.backgroundImage.includes('gradient')
                    ? (s.backgroundImage.match(
                          /(?:rgba?|oklch|oklab|color)\([^)]*\)/g,
                      ) ?? [])
                    : [];
                // Opaque gradient stops cover the background colour; see-through ones only shade it.
                const opaque = (colors: string[]) =>
                    colors.map(rgba).filter((c) => c[3] > 0.6);
                const painted = opaque(stops);
                const solid =
                    painted.length > 0 ? painted : opaque([s.backgroundColor]);
                if (solid.length > 0) {
                    const middle = [0, 1, 2].map(
                        (i) =>
                            solid.reduce((sum, c) => sum + c[i], 0) /
                            solid.length,
                    );
                    backs = painted.length > 0 ? [middle] : solid;
                    break;
                }
            }
            if (backs.length === 0) backs = [[255, 255, 255, 1]];
            const front = light(rgba(style.color));
            const ratio = Math.max(
                ...backs.map((back) => {
                    const b = light(back);
                    return (
                        (Math.max(front, b) + 0.05) /
                        (Math.min(front, b) + 0.05)
                    );
                }),
            );
            const size = parseFloat(style.fontSize);
            const large =
                size >= 24 ||
                (size >= 18.66 && Number(style.fontWeight) >= 700);
            if (ratio < (large ? 3 : 4.5))
                found.push(
                    `${text.slice(0, 40)} ${ratio.toFixed(2)} ${style.color}`,
                );
        }
        return found;
    });
    expect(bad, `contrast on ${where}`).toEqual([]);
}

async function shoot(page: Page, name: string, at?: Locator) {
    for (const width of widths) {
        await page.setViewportSize({
            width,
            height: width === 360 ? 800 : 915,
        });
        if (at) await at.scrollIntoViewIfNeeded();
        await page.waitForTimeout(150);
        await noSideScroll(page);
        await page.screenshot({ path: `${shots}/${name}-${width}.png` });
    }
}

test('a tenant books, a new company pays: the job and a new invoice name the payer and both addresses', async ({
    page,
}) => {
    await page.goto('/jobs/create?book=1');
    await page.locator('#booking-phone').fill('+16045550611');
    await page.locator('#booking-name').fill('Tina Tenant');
    const role = page.locator('[data-test="customer-role"]').first();
    await expect(
        role.getByRole('radio', { name: 'Owner / Landlord' }),
    ).toHaveAttribute('aria-checked', 'true');
    await expect(page.locator('[data-test="payer-customer"]')).toHaveAttribute(
        'aria-checked',
        'true',
    );
    await expect(page.locator('[data-test="billing-same"]')).toBeChecked();
    await role.getByRole('radio', { name: 'Tenant' }).click();
    await expect(page.locator('[data-test="payer-none"]')).toHaveAttribute(
        'aria-checked',
        'true',
    );
    await expect(page.locator('[data-test="payer-tenant"]')).toBeVisible();

    await page.locator('#booking-address').fill('12 Site Street');
    await page.getByRole('button', { name: 'Enter manually' }).first().click();
    await page.locator('#booking-address-city').fill('Vancouver');

    await page.locator('[data-test="payer-company"]').click();
    await expect(page.locator('[data-test="billing-same"]')).not.toBeChecked();
    const fields = page.locator('[data-test="bill-to-fields"]');
    await fields.getByLabel('Company name').fill('Harbour Strata');
    await fields.getByLabel('Manager').fill('Linda Park');
    await fields.getByLabel('Phone').fill('+16045550622');
    await fields.getByLabel('Email').fill('linda@harbour.example.com');
    await page.locator('#booking-billing').fill('700 Billing Avenue');

    // Job site address, Bill to and Billing address: in this order, all in sight.
    const top = async (l: Locator) => (await l.boundingBox())!.y;
    const site = await top(page.locator('#booking-address'));
    const bill = await top(page.locator('[data-test="payer-kinds"]'));
    const billing = await top(
        page.locator('[data-test="booking-billing-address"]'),
    );
    expect(site).toBeLessThan(bill);
    expect(bill).toBeLessThan(billing);
    await readable(page, 'the booking form');
    await shoot(
        page,
        'booking-company',
        page.locator('[data-test="payer-kinds"]'),
    );
    await shoot(
        page,
        'booking-billing-address',
        page.locator('[data-test="booking-billing-address"]'),
    );

    await page.locator('[data-test="booking-finish"]').click();
    await expect(page.locator('[data-test="booked-contacts"]')).toContainText(
        '+1 (604) 555-0611',
    );
    await shoot(page, 'booked');
    await page.locator('[data-test="confirmation-open-job"]').click();
    await expect(page).toHaveURL(/\/jobs\/\d+$/);

    await expect(page.getByText(/Job site:/).first()).toBeVisible();
    await expect(page.locator('[data-test="job-bill-to"]')).toContainText(
        'Harbour Strata · 700 Billing Avenue',
    );
    const lines = page.locator('[data-test="contact-lines"]').first();
    await expect(lines).toContainText(
        'Tenant: Tina Tenant · +1 (604) 555-0611',
    );
    await expect(lines).toContainText(
        'Company: Harbour Strata, Linda Park · +1 (604) 555-0622',
    );
    await expect(
        lines.getByRole('link', { name: 'WhatsApp Tina Tenant' }),
    ).toHaveAttribute('href', 'https://wa.me/16045550611');
    await readable(page, 'the job page');
    await shoot(page, 'job-payer');

    const job = page.url().match(/\/jobs\/(\d+)/)![1];
    await page.goto(`/jobs/${job}/invoices/create`);
    await expect(page.locator('[data-test="bill-to"]')).toContainText(
        'Harbour Strata',
    );
});

test('the saved company is offered in the next booking; without a payer the job asks for one', async ({
    page,
}) => {
    await page.goto('/jobs/create?book=1');
    await page.locator('#booking-phone').fill('+16045550633');
    await page.locator('#booking-name').fill('Uma Unknown');
    await page
        .locator('[data-test="customer-role"]')
        .first()
        .getByRole('radio', { name: 'Tenant' })
        .click();
    await page.locator('[data-test="payer-company"]').click();
    await page.locator('[data-test="bill-to-change"]').click();
    await expect(
        page
            .locator('[data-test="bill-to-option"]')
            .filter({ hasText: 'Harbour Strata' }),
    ).toBeVisible();
    await shoot(page, 'choose-company');
    await page.keyboard.press('Escape');
    await page.locator('[data-test="payer-none"]').click();
    await page.locator('[data-test="booking-finish"]').click();
    await page.locator('[data-test="confirmation-open-job"]').click();
    await expect(
        page.getByText('Landlord not added', { exact: true }).first(),
    ).toBeVisible();
    await shoot(page, 'landlord-not-added');
    await page.locator('[data-test="job-add-payer"]').click();
    const sheet = page.locator('[data-test="payer-sheet"]');
    await sheet.locator('[data-test="payer-tenant"]').click();
    await sheet.locator('[data-test="payer-save"]').click();
    await expect(sheet).toHaveCount(0);
    await expect(page.locator('[data-test="job-bill-to"]')).toContainText(
        'Uma Unknown',
    );
});

test('New job and Edit job have the same role, Bill to and Billing address in sight', async ({
    page,
}) => {
    const blocks = async (scope: Locator) => {
        await expect(
            scope.locator('[data-test="customer-role"]').first(),
        ).toBeVisible();
        await expect(
            scope.getByText(/^Job site address/).first(),
        ).toBeVisible();
        // The sheet may still be sliding in: compare the places once they are still.
        await expect(async () => {
            const top = async (l: Locator) =>
                (await l.first().boundingBox())!.y;
            const order = [
                await top(scope.locator('[data-test="customer-role"]')),
                await top(scope.getByText(/^Job site address/)),
                await top(scope.locator('[data-test="payer-kinds"]')),
                await top(scope.locator('[data-test$="-billing-address"]')),
            ];
            expect([...order].sort((a, b) => a - b)).toEqual(order);
        }).toPass({ timeout: 5000 });
    };

    await page.goto('/jobs/create?draft=1');
    await blocks(page.locator('main'));
    // An address typed before the customer starts a new customer with it.
    await page.locator('#job-site').fill('5 First Street');
    await page.locator('#job-site').blur();
    await expect(page.locator('#nc-line1')).toHaveValue('5 First Street');
    await blocks(page.locator('main'));
    await readable(page, 'New job');
    await shoot(
        page,
        'new-job-bill-to',
        page.locator('[data-test="payer-kinds"]'),
    );

    await page.goto(`/jobs/${fixture.edit_job_id}`);
    await page.locator('[data-test="job-edit"]').click();
    const sheet = page.getByRole('dialog').first();
    await blocks(sheet);
    await readable(page, 'Edit job');
    await shoot(
        page,
        'edit-job-bill-to',
        sheet.locator('[data-test="payer-kinds"]'),
    );
});

test('two people on one job: each has a grid with it, "Me" and a name show one schedule', async ({
    page,
    browser,
}) => {
    await page.goto('/today');
    await post(page, '/jobs', {
        quick_booking: true,
        brand_id: fixture.brand_id,
        job_type: 'repair',
        new_customer_mode: true,
        new_customer: {
            first_name: 'Toby',
            last_name: 'Together',
            phone: '604 555 0177',
            email: 'toby@example.com',
            property: {
                line1: '18 Team Street',
                city: 'Vancouver',
                region: 'BC',
                postal_code: 'V6B 1A1',
                country: 'CA',
            },
        },
        add_visit: true,
        visit: {
            date: fixture.today,
            start_time: '13:00',
            end_time: '15:00',
            assignee_ids: [],
        },
    });
    await page.goto('/jobs?search=Toby');
    own.job = (await page
        .locator('[data-test="job-card"] a[href*="/jobs/"], a[href*="/jobs/"]')
        .filter({ hasText: 'Toby Together' })
        .first()
        .getAttribute('href'))!;
    own.invoice = await post(page, `${own.job}/invoices`, lines);

    await page.goto(own.job);
    await page.locator('[data-test="job-technician-button"]').click();
    const picker = page.locator('[data-test="technician-picker"]');
    // Whoever the earlier scenarios left on the job: both go now.
    for (const name of [/Browser Owner/, /Browser Technician/]) {
        const person = picker.getByRole('checkbox', { name });
        if ((await person.getAttribute('aria-checked')) !== 'true') {
            await person.click();
        }
        await expect(person).toHaveAttribute('aria-checked', 'true');
    }
    await picker.locator('[data-test="technician-save"]').click();
    await expect(page.locator('[data-test="together"]').first()).toContainText(
        'Browser Owner, Browser Technician',
    );
    await shoot(page, 'together-job');

    await page.goto('/calendar');
    await expect(page.locator('[data-test="week-grid"]').first()).toBeVisible();
    const people = page.locator('[data-test="person-schedule"]');
    await expect(people.first()).toContainText('Browser Owner');
    for (const at of [0, 1]) {
        await expect(
            people.nth(at).locator('[data-test="week-visit"]').first(),
        ).toBeVisible();
        await expect(
            people.nth(at).locator('[data-test="week-day"]'),
        ).toHaveCount(7);
    }
    await readable(page, 'the week');
    await shoot(page, 'week-all');
    // The line of the current time, while it is within the shown hours (the company's time zone is UTC).
    const hour = new Date().getUTCHours();
    if (hour >= 8 && hour < 17) {
        await expect(
            page.locator('[data-test="now-line"]').first(),
        ).toBeVisible();
    }

    await page.locator('[data-test="person-me"]').click();
    await expect(people).toHaveCount(1);
    await page
        .locator('[data-test="calendar-people"]')
        .getByRole('radio', { name: 'Browser Technician' })
        .click();
    await expect(people).toHaveCount(1);
    await expect(people).toContainText('Browser Technician');
    await shoot(page, 'week-one-person');
    // The choice stays on the device.
    await page.reload();
    await expect(people).toHaveCount(1);
    await expect(people).toContainText('Browser Technician');
    // A tap on a day opens Day.
    await people.locator('[data-test="week-day"]').first().click();
    await expect(page).toHaveURL(/view=day/);
    await page.locator('[data-test="person-all"]').click();

    for (const who of ['owner', 'tech']) {
        const context = await browser.newContext({
            storageState: `test-results/auth-${who}.json`,
            colorScheme: 'dark',
            viewport: { width: 360, height: 800 },
            baseURL: new URL(page.url()).origin,
            deviceScaleFactor: 2,
        });
        const theirs = await context.newPage();
        await theirs.goto('/today');
        const card = theirs
            .locator('[data-test="job-card"]')
            .filter({ hasText: 'Toby Together' })
            .filter({ has: theirs.locator('[data-test="together"]') })
            .first();
        await expect(card.locator('[data-test="together"]')).toContainText(
            'Browser Owner, Browser Technician',
        );
        await expect(
            card.locator('[data-test="contact-phone"]').first(),
        ).toHaveText('+1 (604) 555-0177');
        const button = (await card
            .locator('[data-test="whatsapp"]')
            .first()
            .boundingBox())!;
        expect(button.width).toBeGreaterThanOrEqual(44);
        expect(button.height).toBeGreaterThanOrEqual(44);
        await readable(theirs, `My Jobs of ${who}`);
        await shoot(theirs, `together-my-jobs-${who}`, card);
        await theirs.goto('/today/summary');
        await expect(theirs.getByText('Toby Together').first()).toBeVisible();
        await readable(theirs, `Today of ${who}`);
        await shoot(theirs, `today-${who}`);
        await context.close();
    }
});

test('the week grid fits a 360 px phone and overlapping jobs stand side by side', async ({
    page,
}) => {
    await page.setViewportSize({ width: 360, height: 800 });
    await page.goto('/calendar');
    const days = page
        .locator('[data-test="person-schedule"]')
        .first()
        .locator('[data-test="week-day"]');
    await expect(days).toHaveCount(7);
    for (const box of await days.evaluateAll((els) =>
        els.map((el) => {
            const r = el.getBoundingClientRect();
            return [r.left, r.right];
        }),
    )) {
        expect(box[0]).toBeGreaterThanOrEqual(0);
        expect(box[1]).toBeLessThanOrEqual(361);
    }
    const overlaps = await page.evaluate(() =>
        [...document.querySelectorAll('[data-test="week-column"]')].some(
            (column) => {
                const boxes = [
                    ...column.querySelectorAll('[data-test="week-visit"]'),
                ].map((el) => el.getBoundingClientRect());
                return boxes.some((a, i) =>
                    boxes.some(
                        (b, j) =>
                            i < j &&
                            a.left < b.right - 1 &&
                            b.left < a.right - 1 &&
                            a.top < b.bottom - 1 &&
                            b.top < a.bottom - 1,
                    ),
                );
            },
        ),
    );
    expect(overlaps).toBe(false);
});

test('Close job, sending an invoice, Take payment and "+" stay light and readable on a dark phone', async ({
    page,
}) => {
    await page.goto(own.job);
    await page.locator('[data-test="action-sheet-button"]').click();
    await page.locator('[data-test="action-close"]').click();
    await expect(page.locator('[data-test="close-job-sheet"]')).toBeVisible();
    await page.waitForTimeout(400);
    await readable(page, 'Close job');
    await shoot(page, 'close-job-dark-phone');

    await page.goto(own.invoice);
    await page.locator('[data-test="send-menu"]').click();
    await page.getByRole('button', { name: 'Send by email' }).click();
    await expect(page.locator('[data-test="send-targets"]')).toBeVisible();
    await page.waitForTimeout(400);
    await readable(page, 'Send invoice');
    await shoot(page, 'send-invoice-dark-phone');
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await page.getByRole('button', { name: 'Take payment' }).first().click();
    await expect(page.locator('[data-test="charge-cash"]')).toBeVisible();
    await readable(page, 'Take payment');
    // Paid in cash: the paid screen offers the receipt.
    await page.locator('[data-test="charge-cash"]').click();
    await page.getByRole('button', { name: 'Cash' }).last().click();
    await expect(page.locator('[data-test="paid-amount"]')).toBeVisible();
    await readable(page, 'Send receipt');
    await shoot(page, 'send-receipt-dark-phone');

    await page.goto(
        await post(page, `/jobs/${fixture.edit_job_id}/estimates`, lines),
    );
    await page.locator('[data-test="send-menu"]').click();
    await page.getByRole('button', { name: 'Send by email' }).click();
    await expect(page.locator('[data-test="send-targets"]')).toBeVisible();
    await page.waitForTimeout(400);
    await readable(page, 'Send estimate');

    await page.goto('/today');
    await page.locator('[data-test="create-fab"]').click();
    await expect(page.locator('[data-test="create-job"]')).toBeVisible();
    await readable(page, '"+"');
});
