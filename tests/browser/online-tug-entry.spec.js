import { expect, test } from '@playwright/test';
import { script } from './support/online-script.mjs';
import { startStand } from './support/online-stand/stand.mjs';
import { answer, asked, openRoom, startMatch, view } from './support/online-tug-players.mjs';

let stand;

test.beforeAll(async () => {
    test.setTimeout(150_000);
    stand = await startStand();
});

test.afterAll(async () => {
    await stand?.stop();
});

const SIZES = [[320, 568], [390, 844], [768, 1024], [844, 390], [1024, 650], [1366, 641], [1440, 900]];

const open = (browser, options = {}) => stand.open(browser, { as: 'visitor', ...options });

const boxes = (page) => page.evaluate(() => {
    const box = (selector) => {
        const rect = document.querySelector(selector).getBoundingClientRect();

        return { top: rect.top, bottom: rect.bottom, left: rect.left, height: rect.height };
    };

    return {
        sideways: document.documentElement.scrollWidth - innerWidth,
        height: innerHeight,
        field: box('#onlineTypedCode'),
        join: box('[data-code-form] button'),
        create: box('[data-create]'),
        code: box('.og-panel--code'),
        fresh: box('.og-panel--new'),
        art: box('.og-panel__art'),
        small: [...document.querySelectorAll('.og-entry h2, .og-entry p:not(.dashboard-page-subtitle), .og-entry a, .og-entry button, .og-entry input')]
            .filter((node) => node.checkVisibility() && parseFloat(getComputedStyle(node).fontSize) < 16)
            .map((node) => node.textContent.trim()),
        short: [...document.querySelectorAll('.og-entry .og-button, #onlineTypedCode')]
            .filter((node) => node.checkVisibility() && node.getBoundingClientRect().height < 48)
            .map((node) => node.textContent.trim()),
    };
});

for (const [width, height] of SIZES) {
    test(`@turn lays the entry page out at ${width}x${height}`, async ({ browser }) => {
        for (const [theme, locale] of [['light', 'uz'], ['dark', 'de']]) {
            const { page, context, errors } = await open(browser, { size: [width, height], theme, locale });
            const at = await boxes(page);

            expect(at.sideways).toBeLessThanOrEqual(0);
            expect(at.small).toEqual([]);
            expect(at.short).toEqual([]);
            expect(await page.locator('.og-button--solid:visible').count()).toBe(1);
            expect(at.join.bottom).toBeLessThanOrEqual(at.height);

            if (width < 640) {
                expect(at.code.bottom).toBeLessThanOrEqual(at.fresh.top);
                expect(at.art.height).toBeLessThanOrEqual(120);
            } else {
                expect(at.fresh.left).toBeLessThan(at.code.left);
                expect(Math.abs(at.fresh.height - at.code.height)).toBeLessThanOrEqual(1);
                if (height >= 600) {
                    expect(at.create.bottom).toBeLessThanOrEqual(at.height);
                }
            }

            expect(errors).toEqual([]);
            await context.close();
        }
    });
}

test('@turn keeps the children, the code field and both main buttons above the cookie notice on a phone', async ({ browser }) => {
    for (const locale of ['uz', 'ru', 'en', 'de', 'es']) {
        const { page, context } = await open(browser, { size: [390, 844], locale });
        await page.evaluate(() => localStorage.removeItem('edugames:cookie-consent'));
        await page.reload();
        const notice = page.locator('#cookieConsentBanner');
        await expect(notice).toBeVisible();
        await expect.poll(async () => {
            const at = await boxes(page);
            const top = (await notice.boundingBox()).y;

            return Math.max(at.field.bottom, at.join.bottom, at.art.bottom, at.create.bottom) - top;
        }, locale).toBeLessThanOrEqual(0);

        const shown = await page.evaluate(() => {
            const box = (selector) => document.querySelector(selector).getBoundingClientRect();
            const subtitle = document.querySelector('.og-entry .dashboard-page-subtitle');
            const art = box('.og-panel__art');
            const children = box('.og-panel__art [data-frame="scene"]');
            const join = box('[data-code-form] [type="submit"]');
            const scan = box('[data-scan-open]');

            return {
                lines: Math.round(subtitle.getBoundingClientRect().height / parseFloat(getComputedStyle(subtitle).lineHeight)),
                band: art.height,
                whole: children.top >= art.top && children.bottom <= art.bottom && children.left >= art.left && children.right <= art.right,
                first: art.bottom <= box('#onlineNewTitle').top,
                oneRow: join.top === scan.top && join.height >= 48 && scan.height >= 48 && join.width > scan.width,
            };
        });

        expect(shown.lines, locale).toBeLessThanOrEqual(2);
        expect(shown.band, locale).toBeGreaterThanOrEqual(90);
        expect(shown.band, locale).toBeLessThanOrEqual(110);
        expect(shown, locale).toMatchObject({ whole: true, first: true, oneRow: true });
        await expect(page.locator('[data-scan-open]')).toHaveAccessibleName(await page.locator('#onlineScanTitle').textContent());
        await context.close();
    }
});

test('@turn turning the phone moves the panels beside each other and back', async ({ browser }) => {
    const { page, context } = await open(browser, { size: [390, 844] });
    await page.setViewportSize({ width: 844, height: 390 });
    let at = await boxes(page);
    expect(at.fresh.left).toBeLessThan(at.code.left);
    expect(at.sideways).toBeLessThanOrEqual(0);

    await page.setViewportSize({ width: 390, height: 844 });
    at = await boxes(page);
    expect(at.code.bottom).toBeLessThanOrEqual(at.fresh.top);
    await context.close();
});

test('asks for no film, music, QR or socket library on a cold visit', async ({ browser }) => {
    const context = await browser.newContext({ serviceWorkers: 'block' });
    const asked = [];
    let bytes = 0;
    context.on('request', (request) => asked.push(new URL(request.url()).pathname));
    context.on('response', async (response) => {
        bytes += (await response.body().catch(() => Buffer.alloc(0))).length;
    });
    const { page } = await open(context);
    await page.waitForLoadState('networkidle');

    expect(asked.filter((path) => /\.(mp4|mp3)$|qrcode|jsqr|vendor-qr|vendor-realtime|socket\.io|online-tug\/(blue|red)-/i.test(path))).toEqual([]);
    expect(asked.filter((path) => path.includes('/images/games/online-tug/scene')).length).toBe(1);
    expect(bytes).toBeLessThan(3 * 1024 * 1024);
    await context.close();
});

test('refuses a short code at the field and sends a whole one as typed_code', async ({ browser }) => {
    const { page, context } = await open(browser);
    const field = page.locator('#onlineTypedCode');

    await field.fill('627');
    await field.press('Enter');
    await expect(page.locator('[data-code-error]')).toHaveText('O\'yin kodi 6 ta raqamdan iborat.');
    await expect(field).toHaveAttribute('aria-invalid', 'true');
    await expect(field).toBeFocused();
    expect(new URL(page.url()).pathname).toBe('/uz/games/online');

    await field.fill('627 248');
    await expect(page.locator('[data-code-error]')).toBeHidden();
    await field.press('Enter');
    await page.waitForURL(/typed_code=627/);
    expect(new URL(page.url()).searchParams.get('typed_code')).toBe('627 248');
    await context.close();
});

test('remembers the press on the bot link for the setup and forgets it on the other button', async ({ browser }) => {
    const { page, context } = await open(browser);
    const choice = () => page.evaluate(() => sessionStorage.getItem('edugames:online-tug:opponent'));
    await page.evaluate(() => document.querySelector('.og-entry').addEventListener('click', (event) => event.preventDefault()));

    await page.locator('[data-create-bot]').click();
    expect(await choice()).toBe('bot');
    await page.locator('[data-create]').click();
    expect(await choice()).toBeNull();
    await context.close();
});

test('shows the line of an open room with its code and way back, and drops a spent one', async ({ browser }) => {
    const { page, context } = await open(browser);
    await expect(page.locator('[data-open-room]')).toBeHidden();

    await page.evaluate(() => localStorage.setItem('online_game_open_room', JSON.stringify({ code: '627248', endsAt: Date.now() + 600_000 })));
    await page.reload();
    await expect(page.locator('[data-open-room]')).toBeVisible();
    await expect(page.locator('[data-open-code]')).toHaveText('627 248');
    await expect(page.locator('[data-open-return]')).toHaveAttribute('href', /\/uz\/games\/online\/627248$/);

    await page.evaluate(() => localStorage.setItem('online_game_open_room', JSON.stringify({ code: '627248', endsAt: Date.now() - 1 })));
    await page.reload();
    await expect(page.locator('[data-open-room]')).toBeHidden();
    await context.close();
});

const fakeCamera = () => {
    window.__camera = { asked: 0, stopped: 0, grant: null };
    navigator.mediaDevices.getUserMedia = () => {
        window.__camera.asked += 1;

        return new Promise((resolve, reject) => {
            window.__camera.grant = () => {
                const canvas = document.createElement('canvas');
                canvas.width = canvas.height = 64;
                canvas.getContext('2d').fillRect(0, 0, 64, 64);
                const stream = canvas.captureStream(5);
                const track = stream.getTracks()[0];
                const stop = track.stop.bind(track);
                track.stop = () => {
                    window.__camera.stopped += 1;
                    stop();
                };
                resolve(stream);
            };
            window.__camera.deny = () => reject(new DOMException('no', 'NotAllowedError'));
        });
    };
};

const scanning = async (browser) => {
    const context = await browser.newContext({ serviceWorkers: 'block' });
    await context.addInitScript(fakeCamera);
    const opened = await open(context);
    const camera = () => opened.page.evaluate(() => ({ asked: window.__camera.asked, stopped: window.__camera.stopped }));

    return { ...opened, context, camera, button: opened.page.locator('[data-scan-open]'), dialog: opened.page.locator('[data-scan]') };
};

test('opens one camera stream on a double press and stops it when closed', async ({ browser }) => {
    const { page, context, camera, button, dialog } = await scanning(browser);

    await button.dblclick();
    await expect.poll(async () => (await camera()).asked).toBe(1);
    expect(await page.evaluate(() => [[195, 20], [195, innerHeight - 20]].map(([x, y]) => !!document.elementFromPoint(x, y).closest('[data-scan]')))).toEqual([true, true]);
    await page.evaluate(() => window.__camera.grant());
    await expect(page.locator('[data-scan-state="starting"]')).toBeHidden();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    expect(await camera()).toEqual({ asked: 1, stopped: 1 });
    await expect(button).toBeFocused();
    await context.close();
});

test('stops a stream that is granted after the scanner was closed, and says why a camera is refused', async ({ browser }) => {
    const { page, context, camera, button, dialog } = await scanning(browser);

    await button.click();
    await expect.poll(async () => (await camera()).asked).toBe(1);
    await page.locator('[data-scan-dismiss]').click();
    await expect(dialog).toBeHidden();
    await page.evaluate(() => window.__camera.grant());
    await expect.poll(async () => (await camera()).stopped).toBe(1);

    await button.click();
    await expect.poll(async () => (await camera()).asked).toBe(2);
    await page.evaluate(() => window.__camera.deny());
    await expect(page.locator('[data-scan-state="denied"]')).toBeVisible();
    await context.close();
});

const CUT = /WebSocket connection to|Failed to load resource: net::/;

test('CR-12: Close on the entry page never gives up a match that runs in another tab', async ({ browser }) => {
    test.setTimeout(90_000);
    await stand.restartRoomServer();
    const { host, guest } = await startMatch(stand, browser);

    await asked(guest.page);
    const entry = await stand.open(host.context, { as: 'host', path: '/games/online' });
    const line = entry.page.locator('[data-open-room]');

    await expect(line).toBeVisible();
    await line.locator('[data-open-close]').click();
    await expect(line.locator('[data-open-close]')).toBeHidden();
    await expect(line.locator('[data-open-return]')).toBeFocused();
    await expect(line.locator('[data-open-running]')).toHaveText("O'yin davom etmoqda.");
    await expect(line.locator('[data-open-running]')).toBeVisible();
    await entry.page.waitForTimeout(1500);
    await expect(guest.page.locator('#ogResult')).toBeHidden();
    await answer(host.page, true);
    expect([...host.errors, ...entry.errors].filter((text) => ! CUT.test(text))).toEqual([]);
    await Promise.all([host, guest].map(({ context }) => context.close()));
});

test('CR-12: Close on the entry page gives up a room that still waits in another tab', async ({ browser }) => {
    test.setTimeout(90_000);
    await stand.restartRoomServer();
    const host = await openRoom(stand, browser);
    const entry = await stand.open(host.context, { as: 'host', path: '/games/online' });
    const line = entry.page.locator('[data-open-room]');

    await expect(line).toBeVisible();
    await line.locator('[data-open-close]').click();
    await expect(line).toBeHidden();
    await expect(entry.page.locator('[data-online-entry] h1')).toBeFocused();
    const guest = await stand.open(browser, { as: 'guest', path: `/games/online/${host.code}` });
    await expect(guest.page.locator('[data-join-form]')).toBeHidden();
    await expect(guest.page.locator('[data-join-title]')).toBeVisible();
    await Promise.all([host, guest].map(({ context }) => context.close()));
});

test('CR-13: entry, setup and room draw and a match is played where the browser blocks site storage', async ({ browser }) => {
    test.setTimeout(90_000);
    await stand.restartRoomServer();
    const context = await browser.newContext({ serviceWorkers: 'block' });

    await context.addInitScript(() => {
        for (const name of ['localStorage', 'sessionStorage']) {
            const real = window[name];

            Object.defineProperty(window, name, {
                configurable: true,
                get() {
                    if (new Error().stack.includes('/build/')) {
                        throw new DOMException('denied', 'SecurityError');
                    }

                    return real;
                },
            });
        }
    });

    const entry = await stand.open(context, { as: 'host', path: '/games/online' });

    await entry.page.locator('[data-code-form] input').fill('12');
    await entry.page.locator('[data-code-form] button[type="submit"]').click();
    await expect(entry.page.locator('[data-code-error]')).toBeVisible();
    await expect(entry.page.locator('[data-scan-open]')).toBeVisible();

    const host = await stand.open(context, { as: 'host', path: '/games/online/new' });

    await expect(host.page.locator('[data-sets-state="ready"]')).toHaveJSProperty('hidden', false);
    await expect(host.page.locator('[x-show="loaded"]')).toBeHidden();
    await host.page.locator('input[name="og-opponent"][value="bot"]').check({ force: true });
    await host.page.locator('[data-setup-next]').click();
    await host.page.locator('[data-setup-next]').click();
    await host.page.locator('[data-create-room]').click();
    await host.page.waitForURL(/games\/online\/\d{6}$/);
    await expect(view(host.page, 'match')).toBeVisible();
    await answer(host.page, true);
    expect([...entry.errors, ...host.errors].filter((text) => ! CUT.test(text))).toEqual([]);
    await context.close();
});

const cut = async (page) => {
    const away = (route) => route.abort();

    await page.route('**/build/**', away);

    return () => page.unroute('**/build/**', away);
};

test('CR-11: a scanner that did not load says to type the code, and the next press loads it', async ({ browser }) => {
    const { page, context, camera, button, dialog, errors } = await scanning(browser);
    const notice = page.locator('#onlineCodeNotice');
    const restore = await cut(page);

    await button.click();
    await expect(notice).toHaveText('Kamera ochilmadi. Kodni yozib kiriting.');
    await expect(notice).toBeVisible();
    await expect(dialog).toBeHidden();
    await restore();
    await button.click();
    await expect(dialog).toBeVisible();
    await expect(notice).toBeHidden();
    await expect.poll(async () => (await camera()).asked).toBe(1);
    expect(errors.filter((line) => !line.startsWith('Failed to load resource'))).toEqual([]);
    await context.close();
});

test('CR-11: a reader of codes that did not load is asked for again when the scanner is opened anew', async ({ browser }) => {
    const { page, context, camera, button } = await scanning(browser);
    const failed = page.locator('[data-scan-state="failed"]');

    await button.click();
    await expect.poll(async () => (await camera()).asked).toBe(1);
    const restore = await cut(page);
    await page.evaluate(() => window.__camera.grant());
    await expect(failed).toBeVisible();
    await page.locator('[data-scan-dismiss]').click();
    await restore();

    await button.click();
    await expect.poll(async () => (await camera()).asked).toBe(2);
    await page.evaluate(() => window.__camera.grant());
    await expect(page.locator('[data-scan-state="starting"]')).toBeHidden();
    await expect(failed).toBeHidden();
    await context.close();
});

test('REG-04: a "Close" that did not work keeps the focus on the button', async ({ browser }) => {
    test.setTimeout(90_000);
    await stand.restartRoomServer();
    const host = await openRoom(stand, browser);
    const entry = await stand.open(host.context, { as: 'host', path: '/games/online' });
    const close = entry.page.locator('[data-open-close]');

    await expect(close).toBeVisible();
    entry.connection('off');
    await close.focus();
    await entry.page.keyboard.press('Enter');
    await expect(entry.page.locator('[data-open-error]')).toBeVisible({ timeout: 30_000 });
    await expect(close).toBeFocused();
    await host.context.close();
});

test('REG-04: a room that closes under the match gives the focus to the sentence that says so', async ({ browser }) => {
    test.setTimeout(90_000);
    await stand.restartRoomServer();
    const { host, guest } = await startMatch(stand, browser);
    const control = await script(host.page);

    await host.page.reload();
    await expect(view(host.page, 'match')).toBeVisible();
    await host.page.locator('[data-leave]').focus();
    control.emit('room:closed', { code: 'server_restart' });
    await expect(host.page.locator('[data-join-title]')).toBeFocused();
    await Promise.all([host, guest].map(({ context }) => context.close()));
});
