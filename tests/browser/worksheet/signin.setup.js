import { existsSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { expect, test as setup } from '@playwright/test';

const STATE = fileURLToPath(new URL('./.artifacts/state.json', import.meta.url));
const CREATE_URL = '/uz/materials/worksheet/create';

setup('signs the worksheet QA account in once', async ({ browser, baseURL }) => {
    const username = process.env.WORKSHEET_QA_USERNAME;
    const password = process.env.WORKSHEET_QA_PASSWORD;

    if (existsSync(STATE)) {
        const reused = await browser.newContext({ storageState: STATE, baseURL });
        const page = await reused.newPage();
        await page.goto(CREATE_URL, { waitUntil: 'domcontentloaded' });

        if (page.url().includes('/materials/worksheet/create')) {
            await reused.storageState({ path: STATE });
            await reused.close();
            return;
        }

        await reused.close();
    }

    expect(
        Boolean(username && password),
        'set WORKSHEET_QA_USERNAME and WORKSHEET_QA_PASSWORD (the dev QA account) before running this config',
    ).toBe(true);

    const context = await browser.newContext({ baseURL });
    const page = await context.newPage();
    await page.goto('/uz/login', { waitUntil: 'domcontentloaded' });
    await page.fill('#username', username);
    await page.fill('#password', password);
    await page.click('button[type="submit"]');
    await page.waitForURL((url) => !url.pathname.endsWith('/login'), { timeout: 30_000 });

    await page.goto(CREATE_URL, { waitUntil: 'domcontentloaded' });
    expect(page.url(), 'the QA account must reach the worksheet builder').toContain('/materials/worksheet/create');

    await context.storageState({ path: STATE });
    await context.close();
});
