import { expect, test } from '@playwright/test';

/**
 * December 8 task on a 390×844 phone: a search on My Jobs (today chosen) finds jobs on any date — here an old one
 * with no date — with "N jobs found — all dates" over the results; the day controls step
 * aside while searching and come back when the field is cleared.
 */
test.use({ viewport: { width: 390, height: 844 } });

test('My Jobs: a search looks at every date, clearing it brings the day back', async ({
    page,
}) => {
    await page.goto('/today');
    await expect(page.locator('[data-test="mine-top-row"]')).toBeVisible();

    await page.getByRole('button', { name: 'Search' }).first().click();
    const field = page.getByRole('searchbox');
    await field.fill('Old repair still waiting');

    const found = page.locator('[data-test="job-search-found"]');
    await expect(found).toHaveText(/found — all dates/);
    const results = page.locator('[data-test="job-search-result"]');
    await expect(results.first()).toContainText('No date');
    await expect(page.locator('[data-test="mine-top-row"]')).toHaveCount(0);

    await field.fill('');
    await expect(page.locator('[data-test="mine-top-row"]')).toBeVisible();
    await expect(found).toHaveCount(0);
});
