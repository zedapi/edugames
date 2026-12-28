import { expect, test } from '@playwright/test';
import { script } from './support/online-script.mjs';
import { startStand } from './support/online-stand/stand.mjs';

let stand;

test.beforeAll(async () => {
    test.setTimeout(150_000);
    stand = await startStand();
});

test.afterAll(async () => {
    await stand?.stop();
});

const SIZES = [[320, 568], [390, 844], [768, 1024], [844, 390], [1024, 650], [1366, 641], [1440, 900]];
const LONG_NAME = 'Abdurahmonova Gulchehrabonu 2026';

const faults = (page) => page.evaluate(() => {
    const view = document.querySelector('#online-game [data-view]:not([hidden])');
    const visible = (node) => node.checkVisibility();
    const main = [...view.querySelectorAll('.og-button--solid')].find(visible);

    return {
        sideways: document.documentElement.scrollWidth - innerWidth,
        small: [...view.querySelectorAll('*')]
            .filter((node) => node.childElementCount === 0 && node.textContent.trim() && visible(node) && ! node.closest('.sr-only, .game-play-topbar, .og-arena') && parseFloat(getComputedStyle(node).fontSize) < 16)
            .map((node) => node.textContent.trim()),
        short: [...view.querySelectorAll('.og-button, input')]
            .filter((node) => visible(node) && node.getBoundingClientRect().height < 44)
            .map((node) => node.textContent.trim()),
        solid: [...view.querySelectorAll('.og-button--solid')].filter(visible).length,
        under: main ? main.getBoundingClientRect().bottom - innerHeight : 0,
    };
});

async function sound(page, errors, solid) {
    const found = await faults(page);
    expect(found.sideways).toBeLessThanOrEqual(0);
    expect(found.small).toEqual([]);
    expect(found.short).toEqual([]);
    expect(found.solid).toBe(solid);
    expect(found.under).toBeLessThanOrEqual(0);
    expect(errors).toEqual([]);
}

async function openRoom(browser, { size = [390, 844], theme = 'light', locale = 'uz', as = 'host' } = {}) {
    const host = await stand.open(browser, { as, path: '/games/online/new', size, theme, locale });
    await host.page.locator('[data-sets-state="ready"]').waitFor({ state: 'attached' });
    await host.page.locator('[data-setup-next]').click();
    await host.page.locator('[data-setup-next]').click();
    await Promise.all([host.page.waitForURL(/games\/online\/\d{6}$/), host.page.locator('[data-create-room]').click()]);
    await expect(host.page.locator('[data-view="lobby"]')).toBeVisible();
    const code = new URL(host.page.url()).pathname.split('/').pop();

    return { ...host, code };
}

async function sitDown(browser, code, { size = [390, 844], theme = 'light', locale = 'uz', as = 'guest', name = 'Malika' } = {}) {
    const guest = await stand.open(browser, { as, path: `/games/online/${code}`, size, theme, locale });
    await expect(guest.page.locator('[data-join-form]')).toBeVisible();
    await guest.page.locator('#onlineJoinName').fill(name);
    await guest.page.locator('#onlineJoinName').press('Enter');
    await expect(guest.page.locator('[data-view="lobby"]')).toBeVisible();

    return guest;
}

const main = (page) => page.locator('[data-lobby-main]');

for (const [width, height] of SIZES) {
    test(`@turn lays join and lobby out at ${width}x${height}`, async ({ browser }) => {
        const dark = width % 2 === 0 && height > 600;
        const look = { size: [width, height], theme: dark ? 'dark' : 'light', locale: dark ? 'uz' : 'de' };
        const host = await openRoom(browser, look);
        await sound(host.page, host.errors, 1);

        const guest = await stand.open(browser, { as: 'guest', path: `/games/online/${host.code}`, ...look });
        await expect(guest.page.locator('#onlineJoinName')).toBeFocused();
        await sound(guest.page, guest.errors, 1);
        await guest.page.locator('#onlineJoinName').fill(LONG_NAME);
        await guest.page.locator('#onlineJoinName').press('Enter');
        await expect(guest.page.locator('[data-view="lobby"]')).toBeVisible();
        await sound(guest.page, guest.errors, 0);

        await expect(host.page.locator('[data-seat="guest"] [data-seat-name]')).toHaveText(LONG_NAME);
        await expect(main(host.page)).toBeEnabled();
        await sound(host.page, host.errors, 1);
        await host.context.close();
        await guest.context.close();
    });
}

test('brings the opponent in: code, links, QR, then start at the same place', async ({ browser }) => {
    const host = await openRoom(browser);
    const { page, code } = host;

    await expect(page.locator('[data-lobby-code]')).toHaveText(`${code.slice(0, 3)} ${code.slice(3)}`);
    await expect(page.locator('[data-lobby-code-spoken]')).toHaveText([...code].join(' '));
    await expect(page.locator('[data-lobby-time]')).toContainText('Kod yana 1');
    const href = await page.locator('[data-share-telegram]').getAttribute('href');
    expect(href).toContain('https://t.me/share/url?url=');
    expect(decodeURIComponent(href)).toContain(`/uz/games/online/${code}?m=math`);
    await expect(page.locator('[data-share-telegram]')).toHaveAttribute('rel', 'noopener');

    await page.locator('[data-share-qr]').click();
    await expect(page.locator('[data-qr-dialog]')).toBeVisible();
    await expect.poll(() => page.locator('[data-qr-dialog] canvas').evaluate((canvas) => canvas.width)).toBeGreaterThan(200);
    await page.goBack();
    await expect(page.locator('[data-qr-dialog]')).toBeHidden();
    await expect(page.locator('[data-dialog]')).toBeHidden();
    await expect(page.locator('[data-view="lobby"]')).toBeVisible();

    const before = await main(page).boundingBox();
    const guest = await sitDown(browser, code);
    await expect(main(page)).toHaveText('Boshlash');
    expect((await main(page).boundingBox()).y).toBe(before.y);
    await expect(page.locator('[data-lobby-share]')).toBeHidden();
    await expect(page.locator('[data-lobby-kick]')).toHaveAttribute('aria-label', /Malika/);
    await expect(guest.page.locator('[data-lobby-title]')).toHaveText('Xona egasi boshlashini kutyapmiz');
    await expect(guest.page.locator('[data-lobby-rule]')).toBeVisible();
    await main(page).click();
    await expect(page.locator('#online-game')).not.toHaveAttribute('data-state', 'lobby');
    expect(host.errors).toEqual([]);
    await host.context.close();
    await guest.context.close();
});

test('draws the QR code in the lobby of a wide screen', async ({ browser }) => {
    const host = await openRoom(browser, { size: [1440, 900] });

    await expect(host.page.locator('[data-qr-inline]')).toBeVisible();
    await expect.poll(async () => (await host.page.locator('[data-qr-inline] canvas').boundingBox()).width).toBeGreaterThanOrEqual(220);
    await expect(host.page.locator('[data-share-qr]')).toBeHidden();
    await host.context.close();
});

test('blocks the start while the opponent is gone and says why', async ({ browser }) => {
    const host = await openRoom(browser);
    const guest = await sitDown(browser, host.code);

    await expect(main(host.page)).toBeEnabled();
    await guest.context.close();
    await expect(host.page.locator('[data-seat="guest"] [data-seat-away]')).toBeVisible();
    await expect(main(host.page)).toBeDisabled();
    await expect(host.page.locator('[data-lobby-reason]')).toBeVisible();
    await host.context.close();
});

test('keeps the seat over a reload and another page, and asks before leaving', async ({ browser }) => {
    const host = await openRoom(browser);
    const { page, code } = host;

    await page.reload();
    await expect(page.locator('[data-lobby-code]')).toBeVisible();
    await page.goBack();
    await expect(page.locator('[data-dialog]')).toBeVisible();
    await page.locator('[data-dialog-cancel]').click();
    await expect(page.locator('[data-view="lobby"]')).toBeVisible();

    await page.goto(new URL('/uz/games/online', page.url()).toString());
    await expect(page.locator('[data-open-room]')).toContainText(`${code.slice(0, 3)} ${code.slice(3)}`);
    const guest = await sitDown(browser, code);
    await page.locator('[data-open-return]').click();
    await expect(page.locator('[data-seat="guest"] [data-seat-name]')).toHaveText('Malika');

    await page.locator('[data-lobby-leave]').click();
    await page.locator('[data-dialog-confirm]').click();
    await expect(page.locator('[data-online-entry]')).toBeVisible();
    await expect(page.locator('[data-open-room]')).toBeHidden();
    await expect(guest.page.locator('[data-join-title]')).toContainText('Xona egasi');
    await host.context.close();
    await guest.context.close();
});

test('gives the seat to a second tab and takes it back', async ({ browser }) => {
    const host = await openRoom(browser);
    const second = await stand.open(host.context, { as: 'host', path: `/games/online/${host.code}` });

    await expect(second.page.locator('[data-join-primary], [data-view="lobby"]').filter({ visible: true })).toBeVisible();
    if (await second.page.locator('[data-join-primary]').isVisible()) {
        await second.page.locator('[data-join-primary]').click();
    }
    await expect(second.page.locator('[data-view="lobby"]')).toBeVisible();
    await expect(host.page.locator('[data-join-title]')).toHaveText("O'yin boshqa oynada ochildi.");
    await host.page.locator('[data-join-primary]').click();
    await expect(host.page.locator('[data-view="lobby"]')).toBeVisible();
    await host.context.close();
});

test('an invitation opens the form and takes no seat by itself', async ({ browser }) => {
    const host = await openRoom(browser, { size: [1440, 900] });
    const guest = await stand.open(browser, { as: 'guest', path: `/games/online/${host.code}` });

    await expect(guest.page.locator('[data-join-form]')).toBeVisible();
    await expect(host.page.locator('[data-seat="guest"]')).toHaveClass(/og-seat--empty/);
    await host.context.close();
    await guest.context.close();
});

const offer = { ok: true, code: '111111', status: 'waiting', hostName: 'Anvar', mode: 'math', operations: ['+'], difficulty: '1', timeLimitSec: 180, visibility: 'private', hostAway: false, ownSeat: '' };
const no = (error_code, params = {}) => ({ ok: false, error_code, params });
const ROWS = [
    ['not found', { resolve: no('room_not_found') }, "Bu o'yin yopilgan yoki kod noto'g'ri.", []],
    ['full', { resolve: no('room_full') }, "Bu o'yinda ikki o'yinchi bor.", ["Yangi o'yin ochish"]],
    ['same account', { resolve: { ...offer, ownSeat: 'host' } }, "Bu o'yinni o'zingiz ochgansiz.", ["O'yinga qaytish"]],
    ['finished', { resolve: no('room_finished') }, "Bu o'yin tugagan.", ["Yangi o'yin ochish"]],
    ['another open room', { resolve: offer, join: no('already_in_room', { status: 'open', code: '222222' }) }, "Ochiq o'yiningiz yopiladi. Davom etasizmi?", ["Ha, qo'shilish", "Ochiq o'yinimga qaytish"]],
    ['in a match elsewhere', { resolve: offer, join: no('already_in_room', { status: 'match', code: '222222' }) }, "Siz hozir boshqa o'yindasiz.", ["O'yinga qaytish"]],
    ['public, not signed in', { as: 'visitor', resolve: { ...offer, visibility: 'public' } }, "Ommaviy o'yinga faqat tizimga kirgan o'yinchi qo'shiladi.", ['Kirish']],
    ['server away', { resolve: no('server_error') }, "O'yin serveri javob bermayapti.", ['Qayta urinish']],
    ['closed', { resolve: offer, push: ['room:closed', { code: 'kicked' }] }, "Xona egasi sizni o'yindan chiqardi. Yangi o'yin ochishingiz mumkin.", ["Yangi o'yin ochish"]],
];

for (const [name, row, title, buttons] of ROWS) {
    test(`(scripted server) join: ${name}`, async ({ browser }) => {
        const { page, context } = await stand.open(browser, { as: row.as ?? 'guest', path: '/games/online' });
        const control = await script(page, { 'room:resolve': row.resolve, ...(row.join ? { 'room:join': row.join } : {}) });

        await page.goto(new URL('/uz/games/online/111111', page.url()).toString());

        if (row.join) {
            await expect(page.locator('[data-join-form]')).toBeVisible();
            await page.locator('#onlineJoinName').press('Enter');
        }

        if (row.push) {
            await expect(page.locator('[data-join-form]')).toBeVisible();
            control.emit(...row.push);
        }

        await expect(page.locator('[data-join-title]')).toHaveText(title);
        await expect(page.locator('[data-view="join"] button.og-button[data-run]:visible')).toHaveText(buttons);
        await expect(page.locator('[data-join-code]')).toBeVisible({ visible: name === 'not found' });
        await context.close();
    });
}

test('(scripted server) joining over an own open room sends the agreement', async ({ browser }) => {
    const { page, context } = await stand.open(browser, { as: 'guest', path: '/games/online' });
    const control = await script(page, {
        'room:resolve': offer,
        'room:join': (payload) => (payload.leaveOpenRoom ? no('server_error') : no('already_in_room', { status: 'open', code: '222222' })),
    });

    await page.goto(new URL('/uz/games/online/111111', page.url()).toString());
    await expect(page.locator('[data-join-form]')).toBeVisible();
    await page.locator('#onlineJoinName').press('Enter');
    await page.locator('[data-join-primary]').click();
    await expect.poll(() => control.sent.filter((entry) => entry.event === 'room:join').map((entry) => !! entry.payload.leaveOpenRoom)).toEqual([false, true]);
    await context.close();
});

test('(scripted server) removing the opponent asks nothing and names him', async ({ browser }) => {
    const host = await openRoom(browser);
    const second = await stand.open(browser, { as: 'host', path: '/games/online' });
    const guest = await sitDown(browser, host.code);
    const control = await script(second.page, { 'room:kick': { ok: true } });

    await second.page.goto(new URL(`/uz/games/online/${host.code}`, second.page.url()).toString());
    await second.page.locator('[data-join-primary]').click();
    await second.page.locator('[data-lobby-kick]').click();
    await expect.poll(() => control.sent.filter((entry) => entry.event === 'room:kick').length).toBe(1);
    await expect(second.page.locator('[data-dialog]')).toBeHidden();
    await host.context.close();
    await second.context.close();
    await guest.context.close();
});
