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

const LONG_NAME = 'Abdurahmonova Gulchehrabonu 2026';
const EDGE = 'rgb(102, 112, 133)';

async function openRoom(browser, { server = stand, size = [390, 844], locale = 'uz', init } = {}) {
    const context = await browser.newContext({ serviceWorkers: 'block' });
    if (init) {
        await context.addInitScript(init);
    }
    const host = await server.open(context, { as: 'host', path: '/games/online/new', size, locale });
    await host.page.locator('[data-sets-state="ready"]').waitFor({ state: 'attached' });
    await host.page.locator('[data-setup-next]').click();
    await host.page.locator('[data-setup-next]').click();
    await Promise.all([host.page.waitForURL(/games\/online\/\d{6}$/), host.page.locator('[data-create-room]').click()]);
    await expect(host.page.locator('[data-view="lobby"]')).toBeVisible();

    return { ...host, code: new URL(host.page.url()).pathname.split('/').pop() };
}

async function sitDown(browser, code, { server = stand, size = [390, 844], locale = 'uz', as = 'guest', name = 'Malika' } = {}) {
    const guest = await server.open(browser, { as, path: `/games/online/${code}`, size, locale });
    await expect(guest.page.locator('[data-join-form]')).toBeVisible();
    await guest.page.locator('#onlineJoinName').fill(name);
    await guest.page.locator('#onlineJoinName').press('Enter');
    await expect(guest.page.locator('[data-view="lobby"]')).toBeVisible();

    return guest;
}

const close = (...people) => Promise.all(people.map((person) => person.context.close()));
const said = (page) => page.locator('[data-announce="polite"]');

test('UI-01: the lobby says who came and went and keeps the focus', async ({ browser }) => {
    const host = await openRoom(browser);
    const guest = await sitDown(browser, host.code);

    await expect(guest.page.locator('[data-lobby-codes]')).toBeHidden();
    expect(await guest.page.locator('[data-lobby-head]').evaluate((head) => head.style.minHeight)).toBe('');
    await expect(said(guest.page)).toContainText("Siz o'yinga qo'shildingiz.");
    await expect(guest.page.locator('[data-lobby-title]')).toBeFocused();
    await expect(said(host.page)).toContainText("Malika qo'shildi. Raqib tayyor");

    await host.page.locator('[data-lobby-kick]').click();
    await expect(said(host.page)).toContainText("Malika endi o'yinda emas.");
    await expect(host.page.locator('[data-lobby-title]')).toBeFocused();
    await expect(said(guest.page)).toContainText("sizni o'yindan chiqardi");
    await expect(guest.page.locator('[data-join-title]')).toBeFocused();
    await close(host, guest);
});

test('UI-01: a control that goes with the friend leaves the focus on the title', async ({ browser }) => {
    const host = await openRoom(browser);
    const guest = await sitDown(browser, host.code);

    await host.page.locator('[data-lobby-kick]').focus();
    await guest.page.locator('[data-lobby-leave]').click();
    await guest.page.locator('[data-dialog-confirm]').click();
    await expect(host.page.locator('[data-lobby-kick]')).toBeHidden();
    await expect(host.page.locator('[data-lobby-title]')).toBeFocused();
    await close(host, guest);
});

test('UI-01: the guest hears that the room owner is gone and back', async ({ browser }) => {
    const host = await openRoom(browser);
    const guest = await sitDown(browser, host.code);

    host.connection('off');
    await expect(said(guest.page)).toContainText('Xona egasi hozir ulanmagan');
    host.connection('on');
    await expect(said(guest.page)).toContainText('Xona egasi qaytdi', { timeout: 30_000 });
    await close(host, guest);
});

const outside = (page) => page.evaluate(() => {
    const view = document.querySelector('#online-game [data-view]:not([hidden])');
    const card = view.querySelector('.og-join__card')?.getBoundingClientRect();
    const [left, right] = card ? [card.left, card.right] : [0, innerWidth];

    return [...view.querySelectorAll('.og-lobby__stage *, .og-join__body *')]
        .filter((node) => node.checkVisibility() && ! node.closest('.sr-only, .og-arena, svg') && node.getBoundingClientRect().width > 1)
        .filter((node) => {
            const box = node.getBoundingClientRect();
            const spills = node.matches('.og-lobby__code, .og-button') && node.scrollWidth > node.clientWidth + 1;

            return box.left < left - 1 || box.right > right + 1 || spills;
        })
        .map((node) => `${node.className || node.tagName} ${Math.round(node.getBoundingClientRect().right)}`)
        .concat([...view.querySelectorAll('.og-button span')]
            .filter((node) => node.checkVisibility() && ! node.textContent.trim().includes(' ') && node.getClientRects().length && node.getBoundingClientRect().height > 1.5 * parseFloat(getComputedStyle(node).lineHeight))
            .map((node) => `broken word ${node.textContent.trim()}`));
});

for (const [width, height] of [[320, 640], [360, 740], [390, 844]]) {
    test(`@turn UI-02: enlarged text stays on the screen at ${width}x${height}`, async ({ browser }) => {
        const host = await openRoom(browser, { size: [width, height] });
        const guest = await stand.open(browser, { as: 'guest', path: `/games/online/${host.code}`, size: [width, height] });
        await expect(guest.page.locator('[data-join-form]')).toBeVisible();
        const enlarged = async (page, scale) => {
            await page.evaluate((value) => { document.documentElement.style.fontSize = `${value}%`; }, scale);
            expect(await outside(page), `${scale}%`).toEqual([]);
        };

        for (const scale of [125, 150, 200]) {
            await enlarged(host.page, scale);
            await enlarged(guest.page, scale);
        }

        await guest.page.locator('#onlineJoinName').fill(LONG_NAME);
        await guest.page.locator('#onlineJoinName').press('Enter');
        await expect(guest.page.locator('[data-view="lobby"]')).toBeVisible();
        await expect(host.page.locator('[data-seat="guest"] [data-seat-name]')).toHaveText(LONG_NAME);
        for (const scale of [125, 150, 200]) {
            await enlarged(host.page, scale);
            await enlarged(guest.page, scale);
        }
        await close(host, guest);
    });
}

test('UI-04: a lost connection is told above the start button', async ({ browser }) => {
    const host = await openRoom(browser);
    const guest = await sitDown(browser, host.code);
    const main = host.page.locator('[data-lobby-main]');

    await expect(host.page.locator('[data-lobby-offline]')).toBeHidden();
    await expect(main).toBeEnabled();
    host.connection('off');
    await expect(host.page.locator('[data-lobby-offline]')).toHaveText('Ulanish uzildi, qayta ulanmoqda');
    await expect(main).toBeDisabled();
    await expect(main).toHaveAttribute('aria-describedby', /ogLobbyOffline/);
    const line = await host.page.locator('[data-lobby-offline]').boundingBox();
    expect(line.y + line.height).toBeLessThanOrEqual((await main.boundingBox()).y);
    await close(host, guest);
});

test('UI-06, UI-07: the guest reads the last two minutes, a seated friend replaces the code', async ({ browser }) => {
    test.setTimeout(150_000);
    const short = await startStand({ env: { GAME_ONLINE_ROOM_WAIT_TIMEOUT_SECONDS: '140' } });
    const host = await openRoom(browser, { server: short });
    await expect(host.page.locator('[data-lobby-codes]')).toBeVisible();
    await expect(host.page.locator('[data-lobby-time]')).toContainText('Kod yana 2:');
    const guest = await sitDown(browser, host.code, { server: short });
    const left = guest.page.locator('[data-lobby-time]');

    await expect(left).toBeHidden();
    await expect(left).toHaveText(/^O'yin yana (2:00|1:59) /, { timeout: 30_000 });
    await expect(left).toHaveText(/^O'yin yana 1:5/);
    await expect(host.page.locator('[data-lobby-codes]')).toBeHidden();
    await expect(host.page.locator('[data-lobby-title]')).toHaveText('Raqib tayyor');
    await expect(host.page.locator('[data-lobby-time]')).toContainText("O'yin yana 1:");
    await host.page.locator('[data-lobby-kick]').click();
    await expect(host.page.locator('[data-lobby-codes]')).toBeVisible();
    await expect(host.page.locator('[data-lobby-time]')).toContainText('Kod yana 1:');
    await short.stop();
});

for (const [width, height] of [[360, 740], [390, 664]]) {
    test(`@turn UI-08: both sides read how to win and the main button stays on the first screen at ${width}x${height}`, async ({ browser }) => {
        const host = await openRoom(browser, { size: [width, height] });
        const fits = async () => {
            const box = await host.page.locator('[data-lobby-main]').boundingBox();
            expect(box.y + box.height).toBeLessThanOrEqual(height);
        };
        await expect(host.page.locator('[data-lobby-goal]')).toHaveText("Kim 6 qadam oldinga o'tsa, yutadi");
        await fits();
        const guest = await sitDown(browser, host.code, { size: [width, height] });
        await expect(guest.page.locator('[data-lobby-goal]')).toHaveText("Kim 6 qadam oldinga o'tsa, yutadi");
        await expect(host.page.locator('[data-lobby-title]')).toHaveText('Raqib tayyor');
        await fits();
        await close(host, guest);
    });
}

test('UI-09: a visitor is told before the wall', async ({ browser }) => {
    const entry = await stand.open(browser, { as: 'visitor', path: '/games/online' });
    await expect(entry.page.locator('.og-panel__gate')).toHaveText("O'yin ochish uchun kiring. Kod bilan qo'shilishga hisob shart emas.");
    const signed = await stand.open(browser, { as: 'host', path: '/games/online' });
    await expect(signed.page.locator('[data-create]')).toBeVisible();
    await expect(signed.page.locator('.og-panel__gate')).toHaveCount(0);

    const host = await openRoom(browser);
    const guest = await sitDown(browser, host.code);
    const late = await stand.open(browser, { as: 'visitor', path: `/games/online/${host.code}` });
    await expect(late.page.locator('[data-join-visitor]')).toBeVisible();
    await expect(late.page.locator('[data-join-code] button')).toHaveClass(/og-button--solid/);
    await expect(late.page.locator('[data-join-primary]')).toBeHidden();
    const field = await late.page.locator('#onlineJoinCode').boundingBox();
    expect(field.y).toBeLessThan((await late.page.locator('[data-join-secondary]').boundingBox()).y);
    await close(entry, signed, host, guest, late);
});

test('UI-10: setup gives the reason beside the grey button', async ({ browser }) => {
    const { page, context } = await stand.open(browser, { as: 'host', path: '/games/online/new' });
    await page.locator('[data-sets-state="ready"]').waitFor({ state: 'attached' });
    const next = page.locator('[data-setup-next]');
    const alert = page.locator('[data-setup-alert]');

    await page.locator('#onlineSetupName').fill('');
    await expect(next).toBeDisabled();
    await expect(alert).toContainText('Ismingizni yozing');
    await page.locator('#onlineSetupName').fill('Anvar');
    await expect(next).toBeEnabled();
    await expect(alert).toBeHidden();
    await next.click();
    await page.locator('input[name="og-mode"][value="subject"]').check();
    await expect(next).toBeDisabled();
    await expect(alert).toBeVisible();
    await page.locator('input[name="og-set"][value="1"]').check();
    await expect(next).toBeEnabled();
    await expect(alert).toBeHidden();
    await context.close();
});

test('UI-13: a press right after the friend sits down starts nothing', async ({ browser }) => {
    const host = await openRoom(browser);
    await host.page.evaluate(() => {
        const main = document.querySelector('[data-lobby-main]');
        new MutationObserver((_, watcher) => {
            if (main.dataset.kind === 'start') {
                watcher.disconnect();
                setTimeout(() => {
                    window.pressedEnabled = ! main.disabled;
                    main.click();
                }, 30);
            }
        }).observe(main, { attributes: true });
    });
    const guest = await sitDown(browser, host.code);

    await expect.poll(() => host.page.evaluate(() => window.pressedEnabled)).toBe(true);
    await host.page.waitForTimeout(1_000);
    await expect(host.page.locator('#online-game')).toHaveAttribute('data-state', 'lobby');
    await host.page.locator('[data-lobby-main]').click();
    await expect(host.page.locator('#online-game')).not.toHaveAttribute('data-state', 'lobby');
    await close(host, guest);
});

test('UI-14: without a share sheet the main button copies the link and says so', async ({ browser }) => {
    const host = await openRoom(browser, {
        init: () => {
            delete Navigator.prototype.share;
            window.copied = [];
            Object.defineProperty(navigator, 'clipboard', {
                value: {
                    writeText: async (text) => {
                        if (window.refuseCopy) {
                            throw new Error('refused');
                        }
                        window.copied.push(text);
                    },
                },
            });
            document.execCommand = () => false;
        },
    });
    const label = host.page.locator('[data-lobby-main-label]');

    await host.page.locator('[data-lobby-main]').click();
    await expect(label).toHaveText('Havola nusxalandi');
    await expect(said(host.page)).toHaveText('Havola nusxalandi');
    expect(await host.page.evaluate(() => window.copied)).toEqual([expect.stringContaining(`/games/online/${host.code}`)]);
    await expect(host.page.locator('[data-share-menu]')).toHaveCount(0);
    await expect(label).toHaveText('Taklif yuborish', { timeout: 5_000 });
    await host.page.evaluate(() => { window.refuseCopy = true; });
    await host.page.locator('[data-lobby-main]').click();
    await expect(host.page.locator('.og-note')).toContainText('Havola nusxalanmadi');
    await expect(label).toHaveText('Taklif yuborish');
    await close(host);
});

test('UI-17: name and code fields have an edge that can be seen', async ({ browser }) => {
    const setup = await stand.open(browser, { as: 'host', path: '/games/online/new' });
    await expect(setup.page.locator('#onlineSetupName')).toHaveCSS('border-top-color', EDGE);
    await expect(setup.page.locator('#onlineSetupSearch')).toHaveCSS('border-top-color', EDGE);
    const host = await openRoom(browser);
    const guest = await stand.open(browser, { as: 'guest', path: `/games/online/${host.code}`, theme: 'dark' });
    await expect(guest.page.locator('[data-join-form]')).toBeVisible();
    await expect(guest.page.locator('#onlineJoinCode')).toHaveCSS('border-top-color', EDGE);
    await guest.page.locator('#onlineJoinName').blur();
    await expect(guest.page.locator('#onlineJoinName')).toHaveCSS('border-top-color', EDGE);
    await close(setup, host, guest);
});

for (const [width, height] of [[320, 640], [360, 740]]) {
    test(`@turn UI-18: the kick button stands under a long name at ${width}x${height}`, async ({ browser }) => {
        const host = await openRoom(browser, { size: [width, height] });
        const guest = await sitDown(browser, host.code, { name: LONG_NAME });
        const name = host.page.locator('[data-seat="guest"] [data-seat-name]');

        await expect(name).toHaveText(LONG_NAME);
        const box = await name.boundingBox();
        expect(box.height / 24).toBeLessThanOrEqual(3);
        expect((await host.page.locator('[data-lobby-kick]').boundingBox()).y).toBeGreaterThanOrEqual(box.y + box.height);
        await close(host, guest);
    });
}

test('UI-19: the number of questions takes its plural form', async ({ browser }) => {
    const { page, context } = await stand.open(browser, { as: 'host', path: '/games/online/new', locale: 'de' });
    await page.locator('[data-sets-state="ready"]').waitFor({ state: 'attached' });
    const count = (id) => page.locator('.og-set').filter({ has: page.locator(`input[value="${id}"]`) }).locator('.og-set__count');

    await expect(count(5)).toHaveText('1 Frage, mindestens 2 nötig');
    await expect(count(4)).toHaveText('2 Fragen');
    await context.close();
});

test('UI-20: the leave dialog names the seated friend and gives the focus back', async ({ browser }) => {
    const host = await openRoom(browser);
    const leave = host.page.locator('[data-lobby-leave]');
    const text = host.page.locator('[data-dialog-text]');

    await leave.click();
    await expect(text).toHaveText('Kod va taklif havolasi ishlamay qoladi.');
    await host.page.locator('[data-dialog-cancel]').click();
    const guest = await sitDown(browser, host.code);
    await leave.click();
    await expect(text).toHaveText("Malika o'yindan chiqariladi, kod va taklif havolasi ishlamay qoladi.");
    await host.page.locator('[data-dialog-cancel]').click();
    await expect(leave).toBeFocused();
    await close(host, guest);
});
