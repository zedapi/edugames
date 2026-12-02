import { expect, test } from '@playwright/test';

const SUPPORT_URL = '/uz/support';
const CREATE_URL = '/uz/support/new';

const DELETE_FORM = 'form:has(input[name="_method"][value="DELETE"])';

async function createTicket(page, subject) {
    await page.goto(CREATE_URL, { waitUntil: 'domcontentloaded' });
    await page.fill('input[name="subject"]', subject);
    await page.fill('textarea[name="message"]', 'Browser QA uchun yaratilgan murojaat.');
    // Scoped to the create form: the app shell carries its own submit buttons, and an
    // unscoped selector resolves to the notification bell instead.
    await page.locator('form:has(input[name="subject"]) button[type="submit"]')
        .click({ timeout: 15_000 });
    await page.waitForURL((url) => url.pathname.includes('/support'), { timeout: 30_000 });
}

async function openDeleteModal(page, subject) {
    await page.goto(SUPPORT_URL, { waitUntil: 'domcontentloaded' });

    const row = page.locator('tr', { hasText: subject }).first();
    await expect(row, 'the ticket just created must be listed').toBeVisible({ timeout: 15_000 });

    await row.locator('button[aria-haspopup="menu"]').first().click({ timeout: 15_000 });

    const menuItem = page.locator('div[role="menu"] button[role="menuitem"]').first();
    await expect(menuItem, 'the row menu must offer delete to a support.reply holder').toBeVisible({ timeout: 15_000 });
    await menuItem.click({ timeout: 15_000 });

    const form = page.locator(DELETE_FORM);
    await expect(form).toBeVisible({ timeout: 15_000 });

    return form;
}

test('deletes a ticket on a live session', async ({ page }) => {
    const subject = `QA jonli sessiya ${Date.now()}`;
    await createTicket(page, subject);

    const form = await openDeleteModal(page, subject);
    await form.locator('button[type="submit"]').click({ timeout: 15_000 });
    await page.waitForLoadState('domcontentloaded');

    // An inert confirm button is the regression the refresh wiring can introduce, so
    // the live-session path is asserted alongside the recycled one.
    await expect(page.locator('tr', { hasText: subject })).toHaveCount(0, { timeout: 15_000 });
});

test('deletes a ticket posted from a page whose session was recycled', async ({ page, context }) => {
    const subject = `QA eskirgan sessiya ${Date.now()}`;
    await createTicket(page, subject);

    const form = await openDeleteModal(page, subject);

    // Drop only the session cookie and keep the recaller and its lifetime marker: that
    // is the state a page left open past SESSION_LIFETIME is in, and the token this form
    // still holds is now dead. The session cookie is named `<app>-session`, so the filter
    // matches on `session` rather than a prefix that would silently keep it.
    const cookies = await context.cookies();
    const survivors = cookies.filter((cookie) => !/session/i.test(cookie.name));
    expect(survivors.some((cookie) => cookie.name.startsWith('remember_web')))
        .toBe(true);
    expect(survivors.length, 'the session cookie must actually be dropped').toBeLessThan(cookies.length);

    await context.clearCookies();
    await context.addCookies(survivors);

    const order = [];
    page.on('request', (request) => {
        const path = new URL(request.url()).pathname;

        if (path.endsWith('/session-token')) {
            order.push('refresh');
        }

        if (request.method() === 'POST' && path.includes('/support/')) {
            order.push('delete');
        }
    });

    // The post is awaited explicitly: form.submit() runs after the refresh resolves, so
    // waiting on a load state alone returns before the request is ever made.
    const deletePosted = page.waitForRequest(
        (request) => request.method() === 'POST' && new URL(request.url()).pathname.includes('/support/'),
        { timeout: 30_000 },
    );

    await form.locator('button[type="submit"]').click({ timeout: 15_000 });
    await deletePosted;
    await page.waitForLoadState('domcontentloaded');

    expect(order, 'the token must be refreshed before the delete is posted').toEqual(['refresh', 'delete']);
    await expect(page.locator('tr', { hasText: subject })).toHaveCount(0, { timeout: 15_000 });
});
