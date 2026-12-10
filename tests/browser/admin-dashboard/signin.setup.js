import { fileURLToPath } from 'node:url';
import { expect, test as setup } from '@playwright/test';

const STATE = fileURLToPath(new URL('./.artifacts/state.json', import.meta.url));

setup('signs the QA admin into the panel', async ({ browser, baseURL }) => {
    const login = process.env.ADMIN_QA_USERNAME;
    const password = process.env.ADMIN_QA_PASSWORD;

    expect(
        Boolean(login && password),
        'set ADMIN_QA_USERNAME and ADMIN_QA_PASSWORD (an account holding admin.access and users.view) before running this config',
    ).toBe(true);

    const context = await browser.newContext({ baseURL });
    const page = await context.newPage();

    await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });
    // Filament names the inputs after the schema, not the request field: the posted
    // field is `data.login`, the rendered id is `form.login`.
    await page.fill('input[id="form.login"]', login);
    await page.fill('input[id="form.password"]', password);
    await page.click('button[type="submit"]');
    await page.waitForURL((url) => !url.pathname.endsWith('/login'), { timeout: 45_000 });

    await expect(
        page.locator('.admin-dashboard-page, .fi-dashboard-page').first(),
        'the QA admin must land on the dashboard, not on a 403',
    ).toBeVisible({ timeout: 30_000 });

    await context.storageState({ path: STATE });
    await context.close();
});
