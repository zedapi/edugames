import { expect, test } from '@playwright/test';
import { startStand } from './support/online-stand/stand.mjs';
import { sitDown, view } from './support/online-tug-players.mjs';

let off;
let on;

test.beforeAll(async () => {
    test.setTimeout(240_000);
    off = await startStand();
    on = await startStand({ publicRooms: true });
});

test.afterAll(async () => {
    await off?.stop();
    await on?.stop();
});

test('public rooms are absent when the feature is off', async ({ browser }) => {
    const visitor = await off.open(browser);
    await expect(visitor.page.locator('[data-create]')).toBeVisible();
    await expect(visitor.page.locator('[data-public-rooms]')).toHaveCount(0);
    expect(visitor.errors).toEqual([]);
    await visitor.context.close();
});

test('a guest is asked to sign in and brought back here', async ({ browser }) => {
    const guest = await on.open(browser);
    const notice = guest.page.locator('[data-public-state="sign_in_required"]');
    await expect(notice).toBeVisible();
    await expect(notice.locator('p')).toHaveText("Ommaviy o'yinga faqat tizimga kirgan o'yinchi qo'shiladi.");
    await expect(guest.page.locator('[data-public-state="offline"]')).toBeHidden();
    const href = new URL(await notice.getByRole('link', { name: 'Kirish' }).getAttribute('href'), on.url);
    expect(href.searchParams.get('path')).toBe('/uz/games/online');
    expect(guest.errors).toEqual([]);
    await guest.context.close();
});

test('a signed in visitor sees a public room while its seat is free', async ({ browser }) => {
    const visitor = await on.open(browser, { as: 'third' });
    const state = visitor.page.locator('[data-public-state="empty"]');
    const cards = visitor.page.locator('.og-public__card');
    await expect(state).toBeVisible();

    const host = await on.open(browser, { as: 'host', path: '/games/online/new' });
    await host.page.locator('[data-sets-state="ready"]').waitFor({ state: 'attached' });
    await host.page.locator('input[name="og-visibility"][value="public"]').check();
    await host.page.locator('[data-setup-next]').click();
    await host.page.locator('[data-setup-next]').click();
    await Promise.all([host.page.waitForURL(/games\/online\/\d{6}$/), host.page.locator('[data-create-room]').click()]);
    const code = new URL(host.page.url()).pathname.split('/').pop();

    await expect(cards).toHaveCount(1);
    await expect(state).toBeHidden();
    await expect(cards.locator('[data-public-join]')).toHaveAttribute('href', new RegExp(`/uz/games/online/${code}$`));

    const guest = await on.open(browser, { as: 'guest', path: `/games/online/${code}` });
    await guest.page.locator('#onlineJoinName').fill('Malika');
    await guest.page.locator('#onlineJoinName').press('Enter');
    await expect(guest.page.locator('[data-view="lobby"]')).toBeVisible();
    await expect(cards).toHaveCount(0);
    await expect(state).toBeVisible();
    expect(visitor.errors).toEqual([]);

    await host.context.close();
    await guest.context.close();
    await visitor.context.close();
});

test('REG-03: Enter held on "Report" opens the window and sends nothing', async ({ browser }) => {
    test.setTimeout(90_000);
    await on.restartRoomServer();
    const host = await on.open(browser, { as: 'host', path: '/games/online/new' });
    await host.page.locator('[data-sets-state="ready"]').waitFor({ state: 'attached' });
    await host.page.locator('input[name="og-visibility"][value="public"]').check();
    await host.page.locator('[data-setup-next]').click();
    await host.page.locator('[data-setup-next]').click();
    await Promise.all([host.page.waitForURL(/games\/online\/\d{6}$/), host.page.locator('[data-create-room]').click()]);
    const guest = await sitDown(on, browser, new URL(host.page.url()).pathname.split('/').pop());

    await host.page.locator('[data-lobby-main]').click();
    await expect(view(guest.page, 'match')).toBeVisible();
    await guest.page.locator('[data-menu]').click();
    await guest.page.locator('[data-row="report"]').focus();
    await guest.page.keyboard.down('Enter');
    await expect(guest.page.locator('[data-report-dialog]')).toBeVisible();
    await guest.page.waitForTimeout(400);
    await guest.page.keyboard.down('Enter');
    await guest.page.keyboard.down('Enter');
    await guest.page.waitForTimeout(800);
    await expect(guest.page.locator('[data-report-dialog]')).toBeVisible();
    await guest.page.keyboard.up('Enter');
    await Promise.all([host, guest].map(({ context }) => context.close()));
});
