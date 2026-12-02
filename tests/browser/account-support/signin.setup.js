import { fileURLToPath } from 'node:url';
import { expect, test as setup } from '@playwright/test';

const STATE = fileURLToPath(new URL('./.artifacts/state.json', import.meta.url));
const SUPPORT_URL = '/uz/support';

// The state is never reused here: the delete case needs a live `remember_web_*`
// cookie, and a reused state may carry one that has already been cycled by an
// earlier run's sign-out.
setup('signs the support QA account in with a remember cookie', async ({ browser, baseURL }) => {
    const username = process.env.SUPPORT_QA_USERNAME;
    const password = process.env.SUPPORT_QA_PASSWORD;

    expect(
        Boolean(username && password),
        'set SUPPORT_QA_USERNAME and SUPPORT_QA_PASSWORD (a dev account holding support.reply) before running this config',
    ).toBe(true);

    const context = await browser.newContext({ baseURL });
    const page = await context.newPage();

    await page.goto('/uz/login', { waitUntil: 'domcontentloaded' });
    await page.fill('#username', username);
    await page.fill('#password', password);
    // The input is `sr-only` behind an Alpine-drawn toggle, so a click lands on the
    // label and bounces; setting the value and notifying Alpine is what posts remember=1.
    await page.evaluate(() => {
        const box = document.querySelector('#remember');
        box.checked = true;
        box.dispatchEvent(new Event('change', { bubbles: true }));
    });
    await page.click('button[type="submit"]', { timeout: 15_000 });
    await page.waitForURL((url) => !url.pathname.endsWith('/login'), { timeout: 30_000 });

    await page.goto(SUPPORT_URL, { waitUntil: 'domcontentloaded' });
    expect(page.url(), 'the QA account must reach the account support page').toContain('/support');

    const cookies = await context.cookies();
    expect(
        cookies.some((cookie) => cookie.name.startsWith('remember_web')),
        'sign-in must issue a remember cookie, or the recycled-session case cannot be reproduced',
    ).toBe(true);

    await context.storageState({ path: STATE });
    await context.close();
});
