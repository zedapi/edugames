import { expect, test } from '@playwright/test';
import { startStand } from './support/online-stand/stand.mjs';

const RELEASE_MS = 20_000;
const SLOW_RELEASE_MS = 30_000;

let stand;

test.beforeAll(async () => {
    test.setTimeout(150_000);
    stand = await startStand({ publicRooms: true });
});

test.afterAll(async () => {
    await stand?.stop();
});

async function servers(context) {
    const world = { old: false, pages: [] };

    await context.route(/\/socket\.io\/.*transport=polling/, (route) => route.abort());
    await context.routeWebSocket(/\/socket\.io\//, (client) => {
        const server = client.connectToServer();

        world.pages.push(client);
        server.onMessage((message) => {
            const text = String(message);

            client.send(world.old && text.startsWith('42["session:ready"') ? text.replace('"proto":2', '"proto":1') : message);
        });
    });

    world.release = async (page) => {
        world.old = true;
        world.pages.splice(0).forEach((socket) => socket.close().catch(() => {}));
        await page.waitForTimeout(RELEASE_MS);
        world.old = false;
    };

    return world;
}

async function visit(browser, as, path, before = false) {
    const context = await browser.newContext();
    const world = await servers(context);
    world.old = before;
    const loads = [];
    context.on('page', (page) => page.on('load', () => loads.push(new URL(page.url()).pathname)));
    const opened = await stand.open(context, { as, path });

    return { ...opened, world, loads };
}

async function newServerAfterAWhile(opened, ms = RELEASE_MS) {
    await opened.page.waitForTimeout(ms);
    opened.world.old = false;
}

test('setting up gets through a release, twice in one tab, with one reload each time', async ({ browser }) => {
    test.setTimeout(120_000);
    const host = await visit(browser, 'host', '/games/online/new', true);
    const ready = host.page.locator('[data-sets-state="ready"]');

    await newServerAfterAWhile(host, SLOW_RELEASE_MS);
    await expect(ready).toHaveJSProperty('hidden', false, { timeout: 20_000 });
    expect(host.loads.length).toBe(2);

    await host.world.release(host.page);
    await expect.poll(() => host.loads.length).toBe(3);
    await expect(ready).toHaveJSProperty('hidden', false, { timeout: 20_000 });
    await host.page.locator('[data-setup-next]').click();
    await host.page.locator('[data-setup-next]').click();
    await Promise.all([host.page.waitForURL(/games\/online\/\d{6}$/), host.page.locator('[data-create-room]').click()]);
    await expect(host.page.locator('[data-view="lobby"]')).toBeVisible();
    await host.context.close();
});

test('REG-10: after a rollback setting up ends on the entry page, not on an address that is gone', async ({ browser }) => {
    test.setTimeout(90_000);
    const host = await visit(browser, 'host', '/games/online/new');
    await host.page.locator('[data-sets-state="ready"]').waitFor({ state: 'attached' });
    await host.context.route(/\/games\/online\/new$/, (route) => route.fulfill({ status: 404, body: 'gone' }));

    await host.world.release(host.page);
    expect(new URL(host.page.url()).pathname).toBe('/uz/games/online');
    await expect(host.page.locator('[data-online-entry]')).toBeVisible();
    await host.context.close();
});

test('REG-10: setting up reloads in place when its own address never answers', async ({ browser }) => {
    test.setTimeout(90_000);
    const host = await visit(browser, 'host', '/games/online/new');
    const ready = host.page.locator('[data-sets-state="ready"]');
    const asked = [];
    await ready.waitFor({ state: 'attached' });
    await host.context.route(/\/games\/online\/new$/, (route) => {
        if (route.request().method() === 'GET') {
            return route.fallback();
        }
        asked.push(route.request().method());
    });

    await host.world.release(host.page);
    await expect.poll(() => host.loads, { timeout: 10_000 }).toEqual(['/uz/games/online/new', '/uz/games/online/new']);
    await expect(ready).toHaveJSProperty('hidden', false, { timeout: 20_000 });
    expect(asked).toEqual(['HEAD']);
    await host.context.close();
});

test('the list of public games comes back after a release', async ({ browser }) => {
    test.setTimeout(90_000);
    const guest = await visit(browser, 'third', '/games/online', true);

    await newServerAfterAWhile(guest);
    await expect(guest.page.locator('[data-public-state="empty"]')).toBeVisible({ timeout: 20_000 });
    expect(guest.loads.length).toBe(2);
    await guest.context.close();
});

test('a room page leaves for the entry page once in each release', async ({ browser }) => {
    test.setTimeout(150_000);
    const host = await visit(browser, 'host', '/games/online/new');
    await host.page.locator('[data-sets-state="ready"]').waitFor({ state: 'attached' });
    await host.page.locator('[data-setup-next]').click();
    await host.page.locator('[data-setup-next]').click();
    await Promise.all([host.page.waitForURL(/games\/online\/\d{6}$/), host.page.locator('[data-create-room]').click()]);
    const room = host.page.url();
    await expect(host.page.locator('[data-view="lobby"]')).toBeVisible();

    for (let round = 0; round < 2; round += 1) {
        await host.world.release(host.page);
        expect(new URL(host.page.url()).pathname).toBe('/uz/games/online');
        await host.page.goto(room);
        await expect(host.page.locator('[data-view="lobby"]')).toBeVisible({ timeout: 20_000 });
    }
    await host.context.close();
});
