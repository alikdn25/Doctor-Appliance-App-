import { expect, test } from '@playwright/test';
import type { Page, TestInfo } from '@playwright/test';
import { readFileSync } from 'node:fs';

const fixture = JSON.parse(
    readFileSync('storage/framework/testing/browser-fixture.json', 'utf8'),
);
const notes = 'Please text instead of calling. Baby naps after 1pm.';
const png = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
    'base64',
);
let pageErrors: string[];

test.beforeEach(async ({ page }) => {
    pageErrors = [];
    page.on('pageerror', (error) => pageErrors.push(error.message));
});
test.afterEach(async ({ page }, info) => {
    if (info.status === 'passed') {
        const width = await page.evaluate(() => ({
            page: document.documentElement.scrollWidth,
            viewport: window.innerWidth,
        }));
        expect(width.page, 'Screen must fit the viewport').toBeLessThanOrEqual(
            width.viewport + 1,
        );
        expect(pageErrors, 'No uncaught JavaScript errors').toEqual([]);
    }
});

async function screenshot(page: Page, info: TestInfo, name: string) {
    await page.screenshot({
        path: info.outputPath(`${name}.png`),
        fullPage: true,
    });
}

test('customer context and a manual icon persist and follow a newly booked job', async ({
    page,
}, info) => {
    await page.goto(`/customers/${fixture.customer_id}/edit`);
    // The icon is chosen in a sheet opened by tapping the picture (UX-REDESIGN §8.3).
    const avatar = page.locator('[data-test="avatar-button"]');
    await avatar.click();
    await page.getByRole('radio', { name: 'Automatic' }).click();
    await page.locator('#first_name').fill('Zzyxunknown');
    await expect(
        page.getByRole('img', { name: 'Initials', exact: true }),
    ).toBeVisible();
    await page.locator('#first_name').fill('Jane');
    await page
        .locator('#notes')
        .fill(`${notes} Updated from ${info.project.name}.`);
    await avatar.click();
    await page.getByRole('radio', { name: 'Woman', exact: true }).click();
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page).toHaveURL(
        new RegExp(`/customers/${fixture.customer_id}$`),
    );
    // "About the customer" is on the Notes tab of the card.
    await page.getByRole('tab', { name: /Notes/ }).click();
    await expect(page.locator('#customer-notes')).toHaveValue(
        `${notes} Updated from ${info.project.name}.`,
    );
    await screenshot(page, info, 'customer-context');
    await page.goto(`/customers/${fixture.customer_id}/edit`);
    await page.locator('[data-test="avatar-button"]').click();
    await expect(
        page.getByRole('radio', { name: 'Woman', exact: true }),
    ).toHaveAttribute('aria-checked', 'true');
    await page.keyboard.press('Escape');
    await expect(page.locator('#notes')).toHaveValue(
        `${notes} Updated from ${info.project.name}.`,
    );
    await page.goto('/jobs/create');
    await page.locator('#customer-search').fill('Jane Browser');
    await page.getByRole('button', { name: /Jane Browser/ }).click();
    await expect(
        page.getByText(`${notes} Updated from ${info.project.name}.`, {
            exact: true,
        }),
    ).toBeVisible();
    await page.locator('#description').fill(`Booked from ${info.project.name}`);
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page).toHaveURL(/\/jobs\/\d+$/);
    await expect(
        page.getByText(`${notes} Updated from ${info.project.name}.`, {
            exact: true,
        }),
    ).toBeVisible();
});

test('an old unfinished repair remains in the backlog and map fallback keeps visit details', async ({
    page,
}, info) => {
    await page.goto('/dashboard');
    await expect(
        page.getByRole('link', { name: /Not completed jobs/ }),
    ).toBeVisible();
    await page.getByRole('link', { name: /Not completed jobs/ }).click();
    await expect(
        page
            .locator(`a[href="/jobs/${fixture.waiting_job_id}"]`)
            .filter({ visible: true })
            .first(),
    ).toBeVisible();
    await screenshot(page, info, 'unfinished-jobs');
    await page.goto(`/calendar?view=map&date=${fixture.today}`);
    await expect(
        page.getByText(
            'Map is unavailable right now. Jobs and directions are listed below.',
        ),
    ).toBeVisible();
    // Another browser test can book Jane Browser for the same window today (depends on the hour it runs).
    await expect(
        page
            .getByRole('button', {
                name: /1:00 p\.m\. – 3:00 p\.m\..*Jane Browser/,
            })
            .first(),
    ).toBeVisible();
    // Whose schedule: the row of buttons above the calendar works on the map too (December 23 task).
    await page
        .locator('[data-test="calendar-people"]')
        .getByRole('radio', { name: 'Browser Technician' })
        .click();
    await expect(
        page
            .getByRole('button', {
                name: /1:00 p\.m\. – 3:00 p\.m\..*Jane Browser/,
            })
            .first(),
    ).toBeVisible();
    await screenshot(page, info, 'calendar-map');
});

test('business expenses save custom categories, actual named taxes and a private receipt', async ({
    page,
}, info) => {
    await page.goto('/business-expenses/create');
    await page.locator('#new_category').fill(`Fuel ${info.project.name}`);
    await page
        .locator('#description')
        .fill(`Browser fuel ${info.project.name}`);
    await page.locator('#amount').fill('25.00');
    await page.locator(`#tax-${fixture.gst_id}`).fill('1.22');
    await expect(page.locator(`#tax-${fixture.pst_id}`)).toHaveValue('1.75');
    await page.locator('#receipt').setInputFiles({
        name: 'browser-receipt.png',
        mimeType: 'image/png',
        buffer: png,
    });
    await page.locator('[data-test="save-expense"]').click();
    await expect(page).toHaveURL(/\/business-expenses\?from=/);
    // Search is in the Filters sheet (UX-REDESIGN §11.2).
    await page.locator('[data-test="expense-filters"]').click();
    await page.locator('#search').fill(`Browser fuel ${info.project.name}`);
    await page.getByRole('button', { name: 'Show', exact: true }).click();
    await expect(page).toHaveURL(
        (url) =>
            url.searchParams.get('search') ===
            `Browser fuel ${info.project.name}`,
    );
    await expect(
        page
            .getByText(`Browser fuel ${info.project.name}`, { exact: true })
            .filter({ visible: true }),
    ).toBeVisible();
    const receipt = page
        .getByRole('link', { name: 'Open receipt' })
        .filter({ visible: true });
    await expect(receipt).toHaveCount(1);
    await expect(receipt).toBeVisible();
    const response = await page.request.get(
        (await receipt.getAttribute('href'))!,
    );
    expect(response.status()).toBe(200);
    expect(response.headers()['content-type']).toContain('image/png');
    await screenshot(page, info, 'business-expenses');
});

test('custom tax names and inactive state persist through the settings dialog', async ({
    page,
}, info) => {
    await page.goto('/company/taxes');
    await page.getByRole('button', { name: 'Add tax', exact: true }).click();
    await page
        .getByRole('dialog')
        .locator('#name')
        .fill(`Custom ${info.project.name}`);
    await page.getByRole('dialog').locator('#rate').fill('3.25');
    await page
        .getByRole('dialog')
        .getByRole('checkbox', { name: 'Active', exact: true })
        .uncheck();
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Save', exact: true })
        .click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    await expect(
        page.getByText(`Custom ${info.project.name}`, { exact: true }),
    ).toBeVisible();
    await page.reload();
    await expect(
        page.getByText(`Custom ${info.project.name}`, { exact: true }),
    ).toBeVisible();
    await screenshot(page, info, 'custom-taxes');
});

test('inbox opens, acknowledges the visible reply and sends to the actual contact number', async ({
    page,
}, info) => {
    const phone =
        info.project.name === 'desktop' ? '+16045550143' : '+16045550142';
    await page.goto(`/messages?phone=${encodeURIComponent(phone)}`);
    await expect(
        page
            .getByRole('region', { name: 'Selected conversation' })
            .getByText('Can you text before arriving?', { exact: true }),
    ).toBeVisible();
    await page.locator('#sms-reply').fill(`Browser reply ${info.project.name}`);
    await page.getByRole('button', { name: 'Send SMS', exact: true }).click();
    await expect(page.locator('#sms-reply')).toHaveValue('');
    await expect(
        page
            .getByRole('region', { name: 'Selected conversation' })
            .getByText(`Browser reply ${info.project.name}`, { exact: true }),
    ).toBeVisible();
    const sent = await (
        await page.request.get('http://127.0.0.1:9001/sent')
    ).json();
    expect(sent).toContainEqual(
        expect.objectContaining({
            To: phone,
            Body: `Browser reply ${info.project.name}`,
        }),
    );
    await screenshot(page, info, 'sms-inbox');
    if (info.project.name === 'mobile') {
        await page.getByRole('link', { name: 'Back', exact: true }).click();
        await expect(
            page.getByRole('region', { name: 'Conversations' }),
        ).toBeVisible();
    }
});

test('invoice totals agree with item tax choices and the public PDF downloads', async ({
    page,
    browser,
}, info) => {
    await page.goto(`/invoices/${fixture.invoice_id}`);
    await expect(
        page.getByText('Labour GST only', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByText('Part GST and PST', { exact: true }),
    ).toBeVisible();
    await expect(page.getByText(/161\.00/).first()).toBeVisible();
    await screenshot(page, info, 'invoice');
    const guest = await browser.newContext({ viewport: page.viewportSize()! });
    const customer = await guest.newPage();
    await customer.goto(`http://127.0.0.1:8000/d/${fixture.public_token}`);
    await expect(customer.getByText(/161\.00/).first()).toBeVisible();
    const pdf = await guest.request.get(
        `http://127.0.0.1:8000/d/${fixture.public_token}/pdf`,
    );
    expect(pdf.status()).toBe(200);
    expect(pdf.headers()['content-type']).toContain('application/pdf');
    expect((await pdf.body()).subarray(0, 4).toString()).toBe('%PDF');
    await guest.close();
});

test('technician sees assigned customer context and own expenses while foreign customer URLs fail', async ({
    page,
    browser,
}, info) => {
    const context = await browser.newContext({
        storageState: 'test-results/auth-tech.json',
        viewport: page.viewportSize()!,
    });
    const tech = await context.newPage();
    await tech.goto(`http://127.0.0.1:8000/jobs/${fixture.job_id}`);
    await expect(
        tech.getByText(
            new RegExp(notes.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')),
        ),
    ).toBeVisible();
    await tech.goto('http://127.0.0.1:8000/business-expenses');
    await expect(
        tech
            .getByText('Technician drill', { exact: true })
            .filter({ visible: true }),
    ).toBeVisible();
    await expect(tech.getByText(/Browser fuel/)).toHaveCount(0);
    const forbidden = await tech.request.get('http://127.0.0.1:8000/messages');
    expect(forbidden.status()).toBe(403);
    await screenshot(tech, info, 'technician-expenses');
    await context.close();
    const foreign = await page.goto(
        `/customers/${fixture.foreign_customer_id}`,
    );
    expect(foreign?.status()).toBe(404);
});

test('the phone in dark mode: customer and inbox screens stay light', async ({
    page,
}, info) => {
    await page.emulateMedia({ colorScheme: 'dark' });
    await page.goto(`/customers/${fixture.customer_id}`);
    await expect(page.locator('html')).not.toHaveClass(/dark/);
    await screenshot(page, info, 'customer-phone-dark');
    await page.goto('/messages');
    await expect(page.locator('html')).not.toHaveClass(/dark/);
    await screenshot(page, info, 'inbox-phone-dark');
});

test('technician uploads a job photo; the customer signs on the invoice through the field queue', async ({
    page,
    browser,
}, info) => {
    const context = await browser.newContext({
        storageState: 'test-results/auth-tech.json',
        viewport: page.viewportSize()!,
    });
    const tech = await context.newPage();
    tech.on('pageerror', (error) => pageErrors.push(error.message));
    await tech.goto(`http://127.0.0.1:8000/jobs/${fixture.job_id}`);
    // Photos are on the Files tab of the job page.
    await tech.getByRole('tab', { name: /^Files/ }).click();
    const [chooser] = await Promise.all([
        tech.waitForEvent('filechooser'),
        tech.getByRole('button', { name: 'Before photo', exact: true }).click(),
    ]);
    const uploaded = tech.waitForResponse(
        (response) =>
            response.request().method() === 'POST' &&
            /\/jobs\/\d+\/photos$/.test(response.url()),
    );
    await chooser.setFiles({
        name: 'before.png',
        mimeType: 'image/png',
        buffer: png,
    });
    expect((await uploaded).status()).toBeLessThan(400);
    await expect(
        tech.locator(`img[src*="/jobs/${fixture.job_id}/photos/"]`).first(),
    ).toBeVisible();
    // The job page no longer asks for a signature: it is taken with the invoice.
    await expect(
        tech.getByRole('button', { name: /Get signature|Sign again/ }),
    ).toHaveCount(0);
    const width = await tech.evaluate(() => ({
        page: document.documentElement.scrollWidth,
        viewport: window.innerWidth,
    }));
    expect(width.page).toBeLessThanOrEqual(width.viewport + 1);
    await screenshot(tech, info, 'field-photo');
    await context.close();

    await page.goto(`/invoices/${fixture.invoice_id}`);
    await page
        .getByRole('button', { name: /Get signature|Sign again/ })
        .click();
    const canvas = page.getByRole('dialog').locator('canvas');
    await expect(canvas).toBeVisible();
    const rect = (await canvas.boundingBox())!;
    await page.mouse.move(rect.x + 20, rect.y + 70);
    await page.mouse.down();
    await page.mouse.move(rect.x + 80, rect.y + 40, { steps: 5 });
    await page.mouse.move(rect.x + 150, rect.y + 90, { steps: 5 });
    await page.mouse.up();
    const signed = page.waitForResponse(
        (response) =>
            response.request().method() === 'POST' &&
            /\/jobs\/\d+\/signature$/.test(response.url()),
    );
    await page
        .getByRole('button', { name: 'Save signature', exact: true })
        .click();
    expect((await signed).status()).toBeLessThan(400);
    await expect(
        page.getByRole('img', { name: 'Customer signature', exact: true }),
    ).toBeVisible();
    await screenshot(page, info, 'invoice-signature');
    await page.goto('/dashboard');
});

test('office core screens load without runtime errors at both screen sizes', async ({
    page,
}, info) => {
    for (const path of [
        '/customers',
        '/jobs',
        '/invoices',
        '/statistics',
        '/company/services',
        '/company/settings',
    ]) {
        const response = await page.goto(path);
        expect(response?.status(), path).toBe(200);
        await expect(page.locator('h1').first()).toBeVisible();
        const width = await page.evaluate(() => ({
            page: document.documentElement.scrollWidth,
            viewport: window.innerWidth,
        }));
        expect(width.page, path).toBeLessThanOrEqual(width.viewport + 1);
    }
    await screenshot(page, info, 'company-settings');
});

test('customers: live search, Owes, the card actions with New job, and the rating plate photo in its empty block', async ({
    page,
}, info) => {
    await page.goto('/customers');
    await expect(page.locator('[data-test="add-customer"]')).toBeVisible();
    await page.locator('[data-slot="search-field"] input').fill('Jane Browser');
    await expect(page).toHaveURL(/search=Jane/);
    await page
        .locator('[data-test="customer-list"] a, [data-slot="data-table"] a', {
            hasText: 'Jane Browser',
        })
        .filter({ visible: true })
        .first()
        .click();
    const actions = page.locator('[data-test="customer-actions"]');
    await expect(actions.getByRole('link', { name: 'Call' })).toBeVisible();
    await expect(actions.getByText('Text', { exact: true })).toBeVisible();
    await expect(page.locator('[data-test="customer-balance"]')).toContainText(
        'Owes',
    );
    await screenshot(page, info, 'customer-card');
    await page.getByRole('tab', { name: /Work/ }).click();
    await expect(page.locator('[data-test="customer-summary"]')).toContainText(
        'Owes',
    );
    await page.locator('[data-test="customer-new-job"]').click();
    await expect(page).toHaveURL(/book=1.*customer_id=/);
    await expect(page.locator('[data-test="booking-customer"]')).toContainText(
        'Jane Browser',
    );

    await page.goto('/customers/create');
    await expect(page.locator('#first_name')).toBeVisible();
    await expect(page.locator('#property-line1')).toBeVisible();
    await expect(page.locator('#property-city')).toHaveCount(0);
    await page
        .locator('[data-test="customer-address"]')
        .getByRole('button', { name: 'Enter manually' })
        .click();
    await expect(page.locator('#property-city')).toBeVisible();
    await expect(page.locator('#property-country')).toHaveValue('CA');
    await screenshot(page, info, 'customer-new');
});
