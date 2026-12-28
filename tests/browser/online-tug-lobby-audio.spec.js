import { expect, test } from '@playwright/test';
import { startStand } from './support/online-stand/stand.mjs';

const SETTINGS_KEY = 'edugames:game-online:view-settings';
const MEDIA = /\.(mp3|wav|mp4|ogg)$/i;

let stand;

test.beforeAll(async () => {
    test.setTimeout(150_000);
    stand = await startStand();
});

test.afterAll(async () => {
    await stand?.stop();
});

function listen(context) {
    const asked = [];
    context.on('request', (request) => {
        const path = new URL(request.url()).pathname;

        if (MEDIA.test(path)) {
            asked.push(path);
        }
    });

    return asked;
}

async function person(browser, as, path) {
    const context = await browser.newContext();
    const asked = listen(context);
    await context.addInitScript((key) => localStorage.setItem(key, JSON.stringify({ selectedMusicTrackId: 'dynamic' })), SETTINGS_KEY);
    const opened = await stand.open(context, { as, path });

    return { ...opened, asked };
}

test('setting up, joining and waiting ask for no sound, and an arriving opponent for one', async ({ browser }) => {
    const host = await person(browser, 'host', '/games/online/new');
    await host.page.locator('[data-sets-state="ready"]').waitFor({ state: 'attached' });
    await host.page.locator('[data-setup-next]').click();
    await host.page.locator('[data-setup-next]').click();
    await Promise.all([host.page.waitForURL(/games\/online\/\d{6}$/), host.page.locator('[data-create-room]').click()]);
    await expect(host.page.locator('[data-view="lobby"]')).toBeVisible();
    const code = new URL(host.page.url()).pathname.split('/').pop();

    const guest = await person(browser, 'guest', `/games/online/${code}`);
    await expect(guest.page.locator('[data-join-form]')).toBeVisible();
    await guest.page.waitForLoadState('networkidle');
    expect(host.asked).toEqual([]);
    expect(guest.asked).toEqual([]);

    await guest.page.locator('#onlineJoinName').fill('Malika');
    await guest.page.locator('#onlineJoinName').press('Enter');
    await expect(guest.page.locator('[data-view="lobby"]')).toBeVisible();
    await expect.poll(() => host.asked).toEqual(['/assets/game-online/sound/join.mp3']);
    await guest.page.waitForLoadState('networkidle');
    expect(guest.asked).toEqual([]);

    await host.context.close();
    await guest.context.close();
});
