import { expect, test } from '@playwright/test';
import { script } from './support/online-script.mjs';
import { startStand } from './support/online-stand/stand.mjs';

let stand;

test.beforeAll(async () => {
    test.setTimeout(150_000);
    stand = await startStand();
});

test.beforeEach(async () => {
    await stand.restartRoomServer();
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
    expect((await main(page).boundingBox()).y).toBeCloseTo(before.y, 0);
    await expect(page.locator('[data-lobby-share]')).toBeHidden();
    await expect(page.locator('[data-lobby-kick]')).toHaveAttribute('aria-label', /Malika/);
    await expect(guest.page.locator('[data-lobby-title]')).toHaveText('Xona egasi boshlashini kutyapmiz');
    await expect(guest.page.locator('[data-lobby-rule]')).toBeVisible();
    await guest.page.evaluate(() => {
        Object.defineProperty(document, 'visibilityState', { get: () => 'hidden' });
        Object.defineProperty(document, 'hidden', { get: () => true });
        document.dispatchEvent(new Event('visibilitychange'));
    });
    await page.waitForTimeout(300);
    await main(page).click();
    await expect(page.locator('#online-game')).not.toHaveAttribute('data-state', 'lobby');
    await expect(guest.page.locator('#online-game')).not.toHaveAttribute('data-state', 'lobby');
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

test('CR-11: a QR picture that did not load says so, and the next opening draws it', async ({ browser }) => {
    const { page, context, errors } = await openRoom(browser);
    const away = (route) => route.abort();
    const box = (name) => page.locator(`[data-qr-${name}]`);
    const failed = "QR kod ochilmadi. Raqibingizga o'yin kodini ayting.";
    const drawn = (name) => box(name).locator('canvas').evaluate((canvas) => canvas.width > 200 && canvas.checkVisibility() && canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height).data.some((value, index) => index % 4 === 0 && value === 0));

    await page.route('**/build/**', away);
    await page.locator('[data-share-qr]').click();
    await expect(box('dialog').locator('[data-qr-line]')).toHaveText(failed);
    await expect(box('dialog').locator('canvas')).toBeHidden();
    await expect(page.locator('[data-announce="polite"]')).toHaveText(failed);
    await page.keyboard.press('Escape');
    await page.setViewportSize({ width: 1440, height: 900 });
    await expect(box('inline').locator('[data-qr-line]')).toHaveText(failed);
    await page.setViewportSize({ width: 390, height: 844 });

    await page.unroute('**/build/**', away);
    await page.locator('[data-share-qr]').click();
    await expect.poll(() => drawn('dialog')).toBe(true);
    await expect(box('dialog').locator('[data-qr-line]')).toHaveText('Raqibingiz uni telefon kamerasi bilan skanerlasin.');
    await page.keyboard.press('Escape');
    await page.setViewportSize({ width: 1440, height: 900 });
    await expect.poll(() => drawn('inline')).toBe(true);
    expect(errors.filter((line) => !line.startsWith('Failed to load resource'))).toEqual([]);
    await context.close();
});

test('blocks the start while the opponent is gone and the title says why', async ({ browser }) => {
    const host = await openRoom(browser);
    const guest = await sitDown(browser, host.code);

    await expect(main(host.page)).toBeEnabled();
    await guest.context.close();
    await expect(host.page.locator('[data-seat="guest"] [data-seat-away]')).toBeVisible();
    await expect(main(host.page)).toBeDisabled();
    await expect(host.page.locator('[data-lobby-title]')).toHaveText('Raqibingiz qayta ulanyapti');
    await expect(main(host.page)).toHaveAttribute('aria-describedby', 'ogLobbyTitle');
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

    await expect(second.page.locator('[data-view="lobby"]')).toBeVisible();
    await expect(host.page.locator('[data-join-title]')).toHaveText("O'yin boshqa oynada ochildi.");
    await host.page.locator('[data-join-primary]').click();
    await expect(host.page.locator('[data-view="lobby"]')).toBeVisible();
    await host.context.close();
});

async function scriptedLobby(browser) {
    const host = await openRoom(browser);
    const control = await script(host.page);

    await host.page.reload();
    await expect(host.page.locator('[data-view="lobby"]')).toBeVisible();

    return { ...host, control };
}

test('(scripted server) CR-06: a seat that is not given back says why, and a room that is gone takes its card away', async ({ browser }) => {
    const { page, context, control } = await scriptedLobby(browser);
    const action = page.locator('[data-join-primary]');
    const note = page.locator('[data-announce="note"]');

    control.answers['room:return'] = { ok: false, error_code: 'rate_limited' };
    control.emit('seat:replaced', {});
    await refused(page, "O'yin boshqa oynada ochildi.", ['Shu yerda davom etish']);
    await action.click();
    await expect(note).toBeVisible();
    await expect(note).toHaveText("Juda tez bosyapsiz. Biroz kutib, qayta urinib ko'ring.");
    await expect(action).toBeEnabled();
    await refused(page, "O'yin boshqa oynada ochildi.", ['Shu yerda davom etish']);

    control.answers['room:return'] = { ok: false, error_code: 'room_not_found' };
    await action.focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('[data-join-title]')).toHaveText("Bu o'yin yopilgan yoki kod noto'g'ri.");
    await expect(action).toBeHidden();
    await expect(page.locator('#onlineJoinCode')).toBeVisible();
    await expect(page.locator('[data-join-title]')).toBeFocused();
    await context.close();
});

test('(scripted server) an ended session takes the place of the lobby, and its button brings the lobby back', async ({ browser }) => {
    const { page, context, control } = await scriptedLobby(browser);
    const token = /\/api\/game-online\/token/;

    await page.route(token, (route) => route.fulfill({ status: 419, json: { ok: false } }));
    control.drop();
    await refused(page, 'Sahifa eskirib qoldi', ['Yangilash']);
    await expect(page.locator('[data-join-note]')).toHaveText("Yangilang, o'yin shu joydan davom etadi");
    await expect(page.locator('[data-view="lobby"]')).toBeHidden();
    await page.unroute(token);
    await page.locator('[data-join-primary]').click();
    await expect(page.locator('[data-view="lobby"]')).toBeVisible();
    await context.close();
});

test('(scripted server) an older server takes the place of the lobby until the new one answers', async ({ browser }) => {
    const { page, context, control } = await scriptedLobby(browser);

    control.emit('session:ready', { proto: 1 });
    await refused(page, "O'yin yangilanmoqda", []);
    await expect(page.locator('[data-view="join"] [data-join-title]')).toBeVisible();
    await expect(page.locator('[data-view="lobby"]')).toBeHidden();
    await expect(page.locator('[data-view="lobby"]')).toBeVisible({ timeout: 15_000 });
    await context.close();
});

async function answered(context, change) {
    await context.route(/\/socket\.io\/.*transport=polling/, (route) => route.abort());
    await context.routeWebSocket(/\/socket\.io\//, (client) => {
        const server = client.connectToServer();

        client.onMessage((message) => server.send(message));
        server.onMessage((message) => {
            const packet = /^43(\d*)(\[.*\])$/s.exec(String(message));

            client.send(packet ? `43${packet[1]}${JSON.stringify([change(JSON.parse(packet[2])[0])])}` : message);
        });
    });
}

test('an invitation opens the form and takes no seat by itself', async ({ browser }) => {
    const context = await browser.newContext({ serviceWorkers: 'block' });
    let token = '';

    await answered(context, (answer) => {
        token = answer?.token ?? token;

        return answer;
    });
    const host = await openRoom(context, { size: [1440, 900] });
    await expect.poll(() => token).not.toBe('');
    const guest = await stand.open(browser, { as: 'guest', path: `/games/online/invite/${token}` });

    await expect(guest.page.locator('[data-join-form]')).toBeVisible();
    await expect(host.page.locator('[data-seat="guest"]')).toHaveClass(/og-seat--empty/);
    await guest.page.locator('#onlineJoinName').fill('Malika');
    await guest.page.locator('#onlineJoinName').press('Enter');
    await expect(host.page.locator('[data-seat="guest"] [data-seat-name]')).toHaveText('Malika');
    await context.close();
    await guest.context.close();
});

test('QA-06: a host whose room is not listed because the list is full reads that in the lobby', async ({ browser }) => {
    const context = await browser.newContext({ serviceWorkers: 'block' });

    await answered(context, (answer) => (answer?.youSide === 'host' && answer.code && answer.requestId === undefined ? { ...answer, visibilityChanged: true } : answer));
    const host = await openRoom(context);
    const notice = host.page.locator('[data-lobby-unlisted]');

    await expect(notice).toBeVisible();
    await expect(notice).toHaveText("Ochiq o'yinlar ro'yxati to'lgan, shuning uchun o'yiningiz ro'yxatda ko'rinmaydi. Do'stlaringiz havola yoki kod orqali kira oladi.");
    await host.page.reload();
    await expect(host.page.locator('[data-view="lobby"]')).toBeVisible();
    await expect(notice).toBeHidden();
    await context.close();
});

for (const [width, height] of [[1024, 650], [1366, 641], [1440, 900]]) {
    test(`@turn keeps the wide lobby in one panel of two equal columns at ${width}x${height}`, async ({ browser }) => {
        const host = await openRoom(browser, { size: [width, height] });
        await expect(host.page.locator('[data-qr-inline]')).toBeVisible();
        await expect(host.page.locator('[data-lobby-time]')).toBeVisible();
        await expect(host.page.locator('[data-lobby-offline]')).toBeHidden();
        const measure = () => host.page.evaluate(() => {
            const box = (selector) => document.querySelector(selector).getBoundingClientRect();
            const stage = document.querySelector('.og-lobby__stage');

            return {
                surface: getComputedStyle(stage).backgroundColor,
                width: stage.getBoundingClientRect().width,
                under: stage.getBoundingClientRect().bottom - innerHeight,
                tops: box('.og-lobby__card').top - box('.og-lobby__media').top,
                bottoms: box('.og-seats').bottom - box('.og-lobby__media').bottom - box('.og-seats').height,
                right: box('.og-seats').left - box('.og-lobby__media').left,
                code: parseFloat(getComputedStyle(document.querySelector('[data-lobby-code]')).fontSize),
                start: box('[data-lobby-main]').top,
            };
        });
        const alone = await measure();

        expect(alone.surface).toBe('rgb(255, 255, 255)');
        expect(alone.width).toBeLessThanOrEqual(1024);
        expect(alone.under).toBeLessThanOrEqual(0);
        expect(Math.abs(alone.tops)).toBeLessThanOrEqual(1);
        expect(Math.abs(alone.right)).toBeLessThanOrEqual(1);
        expect(alone.code).toBeGreaterThanOrEqual(width >= 1366 ? 80 : 64);

        const guest = await sitDown(browser, host.code);
        await expect(main(host.page)).toBeEnabled();
        const seated = await measure();

        await expect(host.page.locator('[data-qr-inline]')).toBeHidden();
        await expect(host.page.locator('.og-lobby__art')).toBeVisible();
        expect(Math.abs(seated.start - alone.start)).toBeLessThanOrEqual(1);
        await host.context.close();
        await guest.context.close();
    });
}

test('gives each seat the colour of its team', async ({ browser }) => {
    const host = await openRoom(browser);
    const guest = await sitDown(browser, host.code);
    const colours = (side) => host.page.locator(`[data-seat="${side}"]`).evaluate((seat) => [
        getComputedStyle(seat).borderInlineStartColor,
        getComputedStyle(seat.querySelector('.og-seat__mark')).backgroundColor,
        getComputedStyle(seat).backgroundColor,
    ]);

    await expect.poll(() => colours('host')).toEqual(['rgb(31, 86, 224)', 'rgb(31, 86, 224)', 'rgb(255, 255, 255)']);
    await expect.poll(() => colours('guest')).toEqual(['rgb(208, 37, 31)', 'rgb(208, 37, 31)', 'rgb(255, 255, 255)']);
    await host.context.close();
    await guest.context.close();
});

test('(scripted server) draws the room address when the invitation is refused', async ({ browser }) => {
    const host = await openRoom(browser);
    const second = await stand.open(browser, { as: 'host', path: '/games/online', size: [1440, 900] });
    const control = await script(second.page, { 'room:invite:create': { ok: false, error_code: 'rate_limited' } });

    await second.page.goto(new URL(`/uz/games/online/${host.code}`, second.page.url()).toString());
    await second.page.locator('[data-join-primary]').click();
    await expect.poll(() => control.sent.filter((entry) => entry.event === 'room:invite:create').length).toBeGreaterThan(0);
    await expect.poll(() => second.page.locator('[data-qr-inline] canvas').evaluate((canvas) => canvas.height)).toBeGreaterThan(200);
    await expect(second.page.locator('.og-note')).toBeHidden();
    await host.context.close();
    await second.context.close();
});

const BOT_TIME = { timeout: 20_000 };

async function playBot(browser, as) {
    const player = await stand.open(browser, { as, path: '/games/online/new?opponent=bot' });
    await player.page.locator('[data-sets-state="ready"]').waitFor({ state: 'attached' });
    await player.page.locator('[data-setup-next]').click();
    await player.page.locator('[data-setup-next]').click();
    await Promise.all([player.page.waitForURL(/games\/online\/\d{6}$/), player.page.locator('[data-create-room]').click()]);
    await expect(player.page.locator('#online-game')).toHaveAttribute('data-state', /countdown|question|match|active/, BOT_TIME);

    return player;
}

async function refused(page, title, buttons) {
    await expect(page.locator('[data-join-title]')).toHaveText(title);
    await expect(page.locator('[data-view="join"] button.og-button[data-run]:visible')).toHaveText(buttons);
}

const visit = (browser, as, code) => stand.open(browser, { as, path: `/games/online/${code}` });

async function pressJoin(page) {
    await expect(page.locator('[data-join-form]')).toBeVisible();
    await page.locator('#onlineJoinName').fill('Sardor');
    await page.locator('#onlineJoinName').press('Enter');
}

test('join: a code nobody has asks for another one', async ({ browser }) => {
    const guest = await visit(browser, 'guest', '111111');

    await refused(guest.page, "Bu o'yin yopilgan yoki kod noto'g'ri.", []);
    await expect(guest.page.locator('[data-join-code]')).toBeVisible();
    await guest.context.close();
});

test('join: two players already, the same account, and a match that is over', async ({ browser }) => {
    const host = await openRoom(browser);
    const same = await visit(browser, 'host', host.code);
    await refused(same.page, "Bu o'yinni o'zingiz ochgansiz.", ["O'yinga qaytish"]);
    await expect(same.page.locator('[data-join-code]')).toBeHidden();
    await same.context.close();

    const guest = await sitDown(browser, host.code);
    const third = await visit(browser, 'third', host.code);
    await refused(third.page, "Bu o'yinda ikki o'yinchi bor.", ["Yangi o'yin ochish"]);

    await host.page.waitForTimeout(300);
    await main(host.page).click();
    await expect(guest.page.locator('#online-game')).not.toHaveAttribute('data-state', 'lobby', BOT_TIME);
    await guest.page.goBack();
    await guest.page.locator('[data-dialog-confirm]').click();
    await expect(guest.page.locator('[data-online-entry]')).toBeVisible();
    await third.page.reload();
    await refused(third.page, "Bu o'yin tugagan.", ["Yangi o'yin ochish"]);
    await host.context.close();
    await guest.context.close();
    await third.context.close();
});

test('join: an own open room gives way only after a yes', async ({ browser }) => {
    const own = await openRoom(browser, { as: 'third' });
    const host = await openRoom(browser);
    const second = await stand.open(own.context, { as: 'third', path: `/games/online/${host.code}` });

    await pressJoin(second.page);
    await refused(second.page, "Ochiq o'yiningiz yopiladi. Davom etasizmi?", ["Ha, qo'shilish", "Ochiq o'yinimga qaytish"]);
    await expect(host.page.locator('[data-seat="guest"]')).toHaveClass(/og-seat--empty/);
    await second.page.locator('[data-join-primary]').click();
    await expect(second.page.locator('[data-view="lobby"]')).toBeVisible();
    await expect(host.page.locator('[data-seat="guest"]')).not.toHaveClass(/og-seat--empty/);

    const look = await visit(browser, 'guest', own.code);
    await refused(look.page, "Bu o'yin yopilgan yoki kod noto'g'ri.", []);
    await own.context.close();
    await host.context.close();
    await look.context.close();
});

test('join: a match in another room is offered back', async ({ browser }) => {
    const busy = await playBot(browser, 'third');
    const host = await openRoom(browser);
    const second = await stand.open(busy.context, { as: 'third', path: `/games/online/${host.code}` });

    await pressJoin(second.page);
    await refused(second.page, "Siz hozir boshqa o'yindasiz.", ["O'yinga qaytish"]);
    await busy.context.close();
    await host.context.close();
});

test('join: a server that cannot be reached', async ({ browser }) => {
    test.setTimeout(90_000);
    const guest = await stand.open(browser, { as: 'guest', path: '/games/online' });

    guest.connection('off');
    await guest.page.goto(new URL('/uz/games/online/111111', guest.page.url()).toString());
    await expect(guest.page.locator('[data-join-title]')).toHaveText("O'yin serveri javob bermayapti.", { timeout: 15_000 });
    await refused(guest.page, "O'yin serveri javob bermayapti.", ['Qayta urinish']);
    guest.connection('on');
    await guest.page.locator('[data-join-primary]').click();
    await expect(guest.page.locator('[data-join-title]')).toHaveText("Bu o'yin yopilgan yoki kod noto'g'ri.", { timeout: 5_000 });
    await guest.context.close();
});

test('join: a public room asks a visitor to sign in', async ({ browser }) => {
    test.setTimeout(150_000);
    const open = await startStand({ publicRooms: true });
    const host = await open.open(browser, { as: 'host', path: '/games/online/new' });
    await host.page.locator('[data-sets-state="ready"]').waitFor({ state: 'attached' });
    await host.page.locator('input[name="og-visibility"][value="public"]').check();
    await host.page.locator('[data-setup-next]').click();
    await host.page.locator('[data-setup-next]').click();
    await Promise.all([host.page.waitForURL(/games\/online\/\d{6}$/), host.page.locator('[data-create-room]').click()]);
    const code = new URL(host.page.url()).pathname.split('/').pop();
    const visitor = await open.open(browser, { as: 'visitor', path: `/games/online/${code}` });

    await refused(visitor.page, "Ommaviy o'yinga faqat tizimga kirgan o'yinchi qo'shiladi.", ['Kirish']);
    await open.stop();
});

test('removing the opponent asks nothing, frees the seat and tells him', async ({ browser }) => {
    const host = await openRoom(browser);
    const guest = await sitDown(browser, host.code);

    await host.page.locator('[data-lobby-kick]').click();
    await expect(host.page.locator('[data-dialog]')).toBeHidden();
    await expect(host.page.locator('[data-seat="guest"]')).toHaveClass(/og-seat--empty/);
    await refused(guest.page, "Xona egasi sizni o'yindan chiqardi. Yangi o'yin ochishingiz mumkin.", ["Yangi o'yin ochish"]);
    await host.context.close();
    await guest.context.close();
});

test('REG-02: Enter held on "Send" does not start the match when the friend sits down', async ({ browser }) => {
    const host = await openRoom(browser);
    const main = host.page.locator('[data-lobby-main]');

    await host.page.evaluate(() => {
        navigator.share = undefined;
        navigator.clipboard.writeText = async () => {};
    });
    await main.focus();
    await host.page.keyboard.down('Enter');
    const guest = await sitDown(browser, host.code);

    await expect(main).toHaveAttribute('data-kind', 'start');
    await expect(main).not.toHaveAttribute('aria-disabled', 'true');
    await expect(main).toBeFocused();
    await host.page.keyboard.down('Enter');
    await host.page.keyboard.down('Enter');
    await host.page.waitForTimeout(1500);
    await expect(host.page.locator('[data-view="lobby"]')).toBeVisible();
    await expect(guest.page.locator('[data-view="match"]')).toBeHidden();
    await host.page.keyboard.up('Enter');
    await host.context.close();
    await guest.context.close();
});
