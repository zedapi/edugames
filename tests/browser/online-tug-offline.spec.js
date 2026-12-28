import { expect, test } from '@playwright/test';
import { script } from './support/online-script.mjs';
import { startStand } from './support/online-stand/stand.mjs';
import { answer, asked, pair, question, view } from './support/online-tug-players.mjs';

let stand;

test.describe.configure({ timeout: 90_000 });
test.beforeAll(async () => {
    test.setTimeout(150_000);
    stand = await startStand();
});
test.beforeEach(() => stand.restartRoomServer());
test.afterAll(() => stand?.stop());

const reachable = (locator) => locator.evaluate((node) => {
    const { left, top, width, height } = node.getBoundingClientRect();

    return node.contains(document.elementFromPoint(left + width / 2, top + height / 2));
});

test('S-11, U-26: ten seconds without a connection, in full screen', async ({ browser }) => {
    await pair(browser, stand, async ({ host, guest, sides }) => {
        await answer(host, true);
        await host.locator('[data-menu]').click();
        await host.locator('[data-row="full_screen"]').click();
        await expect(host.locator('[data-row="full_screen"]')).toHaveAttribute('aria-checked', 'true');
        await host.keyboard.press('Escape');

        const { text: before } = await asked(host);

        sides.host.connection('off');
        await expect(host.locator('[data-notice-title]')).toHaveText('Ulanish uzildi, qayta ulanmoqda');
        expect(await host.evaluate(() => document.fullscreenElement?.contains(document.querySelector('[data-notice-title]')))).toBe(true);
        expect(await reachable(host.locator('[data-notice-title]'))).toBe(true);
        await expect(host.locator('[data-announce="assertive"]')).toHaveText('Ulanish uzildi, qayta ulanmoqda');
        await expect(host.locator('[data-answer]:visible')).toHaveCount(0);
        await expect(guest.locator('[data-notice-title]')).toHaveText('Anvar qaytishini kutyapmiz');
        await expect(guest.locator('[data-notice-time]')).toHaveText(/^0:[0-5]\d$/);
        await expect(guest.locator('[data-answer]:visible')).toHaveCount(0);
        await host.keyboard.press('Digit1');
        await host.waitForTimeout(10_000);
        await expect(host.locator('[data-score]')).toHaveText(['1', '0']);

        sides.host.connection('on');
        await expect(question(host)).toBeVisible({ timeout: 20_000 });
        expect((await asked(host)).text).not.toBe(before);
        await expect(question(guest)).toBeVisible();
        await expect(host.locator('[data-announce="assertive"]')).toHaveText('Ulanish tiklandi');
        await expect(host.locator('[data-score]')).toHaveText(['1', '0']);
        expect(await host.evaluate(() => document.activeElement === document.body)).toBe(false);
        const [mine, theirs] = await Promise.all([host, guest].map((page) => page.locator('[data-clock-value]').textContent()));

        expect(Math.abs(Number(mine.split(':')[1]) - Number(theirs.split(':')[1]))).toBeLessThanOrEqual(1);
        await answer(host, true);
        await expect(guest.locator('[data-score]')).toHaveText(['2', '0']);
    }, { cuts: true, host: { size: [1366, 641] } });
});

test('S-11: a silent connection leaves the chosen answer marked and ends in a visible state', async ({ browser }) => {
    await pair(browser, stand, async ({ host, sides }) => {
        const { right } = await asked(host);

        await host.waitForTimeout(300);
        sides.host.connection('silent');
        await host.locator('[data-part="answers"] [data-answer]').nth(right).click();
        await expect(host.locator('[data-answer][data-mark="chosen"]')).toHaveCount(1);
        await expect(host.locator('[data-announce="note"]')).toBeVisible({ timeout: 12_000 });
        expect(await reachable(host.locator('[data-announce="note"]'))).toBe(true);
        sides.host.connection('on');
        await expect(host.locator('[data-score]').first()).toHaveText('1', { timeout: 15_000 });
    }, { cuts: true });
});

test('N-06, S-04: a reload keeps the seat, a second tab takes it and can be sent back', async ({ browser }) => {
    await pair(browser, stand, async ({ host, sides, code }) => {
        await answer(host, true);
        await host.reload();
        await expect(question(host)).toBeVisible();
        await expect(host.locator('[data-score]')).toHaveText(['1', '0']);

        const second = await stand.open(sides.host.context, { as: 'host', path: `/games/online/${code}` });

        await expect(view(second.page, 'match')).toBeVisible();
        await expect(host.locator('[data-notice-title]')).toHaveText("O'yin boshqa oynada ochildi");
        await expect(host.locator('[data-answer]:visible')).toHaveCount(0);
        await expect(host.locator('[data-notice-action]')).toHaveText('Shu yerda davom etish');
        await host.locator('[data-notice-action]').click();
        await expect(question(host)).toBeVisible();
        await expect(second.page.locator('[data-notice-title]')).toHaveText("O'yin boshqa oynada ochildi");
        await answer(host, true);
        await expect(host.locator('[data-score]')).toHaveText(['2', '0']);
        expect(second.errors).toEqual([]);
    });
});

test('S-11: an ended session says so in a match, and a reload goes on at the same place', async ({ browser }) => {
    await pair(browser, stand, async ({ host }) => {
        const token = /\/api\/game-online\/token/;
        const control = await script(host);

        await answer(host, true);
        await host.reload();
        await expect(question(host)).toBeVisible();
        await host.route(token, (route) => route.fulfill({ status: 419, json: { ok: false } }));
        control.drop();
        await expect(host.locator('[data-notice-title]')).toHaveText('Sahifa eskirib qoldi');
        await expect(host.locator('[data-notice-text]')).toHaveText("Yangilang, o'yin shu joydan davom etadi");
        await expect(host.locator('[data-announce="assertive"]')).toHaveText('Sahifa eskirib qoldi');
        await expect(host.locator('[data-answer]:visible')).toHaveCount(0);
        await host.unroute(token);
        await host.locator('[data-notice-action]').click();
        await expect(question(host)).toBeVisible();
        await expect(host.locator('[data-score]')).toHaveText(['1', '0']);
    }, { cuts: true, expected: /status of 419 .*\/api\/game-online\/token/ });
});
