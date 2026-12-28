import { expect, test } from '@playwright/test';
import { startStand } from './support/online-stand/stand.mjs';

const BUDGET = 3 * 1024 * 1024;
const MEDIA = /\.(mp4|mp3)$/i;
const ENTRY_FORBIDDEN = /\.(mp4|mp3)$|qrcode|jsqr|vendor-qr|vendor-realtime|socket\.io/i;

let stand;

test.beforeAll(async () => {
    test.setTimeout(150_000);
    stand = await startStand();
});

test.afterAll(async () => {
    await stand?.stop();
});

async function cold(browser) {
    const context = await browser.newContext({ serviceWorkers: 'block' });
    const asked = [];
    let sizes = [];
    context.on('request', (request) => asked.push(new URL(request.url()).pathname));
    context.on('requestfinished', (request) => sizes.push(request.sizes()));

    return {
        context,
        asked,
        async weigh(label) {
            const taken = sizes;
            sizes = [];
            const bytes = (await Promise.all(taken)).reduce((sum, size) => sum + size.responseHeadersSize + size.responseBodySize, 0);
            test.info().annotations.push({ type: 'bytes', description: `${label}: ${bytes}` });
            console.log(`${label}: ${bytes} B`);
            expect(bytes, label).toBeLessThan(BUDGET);

            return bytes;
        },
    };
}

test('the entry page asks for no film, music, QR or socket library', async ({ browser }) => {
    const visit = await cold(browser);
    const { page } = await stand.open(visit.context);
    await page.waitForLoadState('networkidle');

    expect(visit.asked.some((path) => path.startsWith('/build/'))).toBe(true);
    expect(visit.asked.filter((path) => ENTRY_FORBIDDEN.test(path))).toEqual([]);
    expect(await visit.weigh('entry')).toBeGreaterThan(0);
    await visit.context.close();
});

test('setting up, joining and the lobby stay inside the session budget', async ({ browser }) => {
    const first = await cold(browser);
    const host = await stand.open(first.context, { as: 'host', path: '/games/online/new' });
    await host.page.locator('[data-sets-state="ready"]').waitFor({ state: 'attached' });
    await host.page.waitForLoadState('networkidle');
    const setup = await first.weigh('setup');
    expect(setup).toBeGreaterThan(0);

    await host.page.locator('[data-setup-next]').click();
    await host.page.locator('[data-setup-next]').click();
    await Promise.all([host.page.waitForURL(/games\/online\/\d{6}$/), host.page.locator('[data-create-room]').click()]);
    await expect(host.page.locator('[data-view="lobby"]')).toBeVisible();
    await host.page.waitForLoadState('networkidle');
    expect(setup + await first.weigh('host lobby')).toBeLessThan(BUDGET);
    expect(first.asked.filter((path) => MEDIA.test(path))).toEqual([]);
    const code = new URL(host.page.url()).pathname.split('/').pop();

    const second = await cold(browser);
    const guest = await stand.open(second.context, { as: 'guest', path: `/games/online/${code}` });
    await expect(guest.page.locator('[data-join-form]')).toBeVisible();
    await guest.page.waitForLoadState('networkidle');
    const join = await second.weigh('join');
    expect(join).toBeGreaterThan(0);

    await guest.page.locator('#onlineJoinName').fill('Malika');
    await guest.page.locator('#onlineJoinName').press('Enter');
    await expect(guest.page.locator('[data-view="lobby"]')).toBeVisible();
    await guest.page.waitForLoadState('networkidle');
    await guest.page.waitForTimeout(500);
    expect(join + await second.weigh('guest lobby')).toBeLessThan(BUDGET);
    expect(second.asked.filter((path) => MEDIA.test(path))).toEqual([]);

    await first.context.close();
    await second.context.close();
});

test.fixme('a whole match stays inside the session budget and loads no film, to be written when the match page of WP-5 exists', () => {});
