import { expect, test } from '@playwright/test';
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

test('@turn keeps the code field and both main buttons above the cookie notice on a phone', async ({ browser }) => {
    for (const locale of ['uz', 'de']) {
        const { page, context } = await open(browser, { size: [390, 844], locale });
        await page.evaluate(() => localStorage.removeItem('edugames:cookie-consent'));
        await page.reload();
        const notice = page.locator('#cookieConsentBanner');
        await expect(notice).toBeVisible();
        await expect.poll(async () => {
            const at = await boxes(page);
            const top = (await notice.boundingBox()).y;

            return Math.max(at.field.bottom, at.join.bottom, at.create.bottom) - top;
        }).toBeLessThanOrEqual(0);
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
