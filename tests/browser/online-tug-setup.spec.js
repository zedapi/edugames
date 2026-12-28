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
const KEY = 'edugames:online-tug:setup';

async function open(browser, options = {}) {
    const opened = await stand.open(browser, { as: 'host', path: '/games/online/new', ...options });
    await opened.page.locator('[data-sets-state="ready"]').waitFor({ state: 'attached' });

    return opened;
}

const faults = (page) => page.evaluate(() => {
    const visible = (node) => node.checkVisibility({ checkOpacity: false });

    return {
        sideways: document.documentElement.scrollWidth - innerWidth,
        small: [...document.querySelectorAll('.setup-steps *')]
            .filter((node) => node.childElementCount === 0 && node.textContent.trim() && visible(node) && ! node.closest('.sr-only') && parseFloat(getComputedStyle(node).fontSize) < 16)
            .map((node) => node.textContent.trim()),
        short: [...document.querySelectorAll('.setup-steps button, .setup-option, .og-name__field, .og-range input')]
            .filter((node) => visible(node) && node.getBoundingClientRect().height < 44)
            .map((node) => node.textContent.trim()),
        solid: [...document.querySelectorAll('.setup-steps__main')].filter(visible).length,
        foot: document.querySelector('.setup-steps__foot').getBoundingClientRect().bottom - innerHeight,
    };
});

const next = (page) => page.locator('[data-setup-next]').click();

for (const [width, height] of SIZES) {
    test(`@turn lays every step out at ${width}x${height}`, async ({ browser }) => {
        for (const [theme, locale] of [['light', 'uz'], ['dark', 'de']]) {
            const { page, context, errors } = await open(browser, { size: [width, height], theme, locale });

            for (const step of ['opponent', 'questions', 'time']) {
                await expect(page.locator(`[data-setup-step="${step}"]`)).toBeVisible();
                const found = await faults(page);
                expect(found.sideways, step).toBeLessThanOrEqual(0);
                expect(found.small, step).toEqual([]);
                expect(found.short, step).toEqual([]);
                expect(found.solid, step).toBe(1);
                expect(found.foot, step).toBeLessThanOrEqual(1);

                if (step !== 'time') {
                    await next(page);
                }
            }

            expect(errors).toEqual([]);
            await context.close();
        }
    });
}

test('@turn keeps the button above the cookie notice', async ({ browser }) => {
    const { page, context } = await open(browser, { size: [390, 844] });

    await page.evaluate(() => localStorage.removeItem('edugames:cookie-consent'));
    await page.reload();
    await expect(page.locator('#cookieConsentBanner')).toBeVisible();
    await expect.poll(async () => {
        const button = await page.locator('[data-setup-next]').boundingBox();
        const notice = await page.locator('#cookieConsentBanner').boundingBox();

        return button.y + button.height - notice.y;
    }).toBeLessThanOrEqual(0);
    await context.close();
});

test('starts at the opponent with three minutes and mathematics, and remembers the choice', async ({ browser }) => {
    const { page, context } = await open(browser);

    await expect(page.locator('[data-setup-step="opponent"]')).toBeVisible();
    await expect(page.locator('#onlineSetupName')).toHaveValue('Anvar');
    await next(page);
    await expect(page.locator('input[name="og-mode"][value="math"]')).toBeChecked();
    await next(page);
    await expect(page.locator('input[name="og-time"][value="180"]')).toBeChecked();
    await page.locator('input[name="og-time"][value="300"]').check();
    await expect(page.locator('[data-setup-summary]')).toContainText('5 daqiqa');
    await Promise.all([page.waitForURL(/games\/online\/\d{6}$/), page.locator('[data-create-room]').click()]);

    const stored = await page.evaluate((key) => JSON.parse(localStorage.getItem(key)), KEY);
    expect(stored).toMatchObject({ version: 1, time: 300, mode: 'math', name: '' });

    await page.evaluate(() => sessionStorage.clear());
    await page.goto(new URL('/uz/games/online/new', page.url()).toString());
    await expect(page.locator('[data-setup-step="time"]')).toBeVisible();
    await expect(page.locator('input[name="og-time"][value="300"]')).toBeChecked();
    await context.close();
});

test('takes the bot from the address over the stored choice and sends only changed numbers', async ({ browser }) => {
    const { page, context } = await stand.open(browser, { as: 'host', path: '/games/online' });
    const control = await script(page, { 'room:create': { ok: false, error_code: 'server_error' } });

    await page.evaluate((key) => localStorage.setItem(key, JSON.stringify({ version: 1, opponent: 'human' })), KEY);
    await page.goto(new URL('/uz/games/online/new?opponent=bot', page.url()).toString());
    await expect(page.locator('[data-setup-step="time"]')).toBeVisible();
    await expect(page.locator('[data-create-label]')).toHaveText('Boshlash');
    await page.locator('[data-create-room]').click();
    await expect.poll(() => control.sent.filter((entry) => entry.event === 'room:create').length).toBe(1);
    expect(Object.keys(control.sent.find((entry) => entry.event === 'room:create').payload.bot).sort()).toEqual(['difficulty', 'name']);

    await page.locator('[data-setup-item="opponent"] button').click();
    await page.locator('[data-advanced-toggle]').click();
    await page.locator('[data-accuracy]').fill('50');
    await next(page);
    await next(page);
    await page.locator('[data-create-room]').click();
    await expect.poll(() => control.sent.filter((entry) => entry.event === 'room:create').length).toBe(2);
    const [, second] = control.sent.filter((entry) => entry.event === 'room:create');
    expect(second.payload.bot.accuracy).toBe(0.5);
    expect(second.payload.bot.minDelayMs).toBeUndefined();
    await context.close();
});

test('shows the sets, holds back the small one and searches by name', async ({ browser }) => {
    const { page, context } = await open(browser);

    await next(page);
    await page.locator('input[name="og-mode"][value="subject"]').check();
    await expect(page.locator('[data-setup-next]')).toBeDisabled();
    await expect(page.locator('.og-set')).toHaveCount(6);
    await expect(page.locator('input[name="og-set"][value="5"]')).toBeDisabled();
    await expect(page.locator('.og-set').filter({ has: page.locator('input[value="5"]') })).toContainText('1 ta savol');
    await page.locator('[data-sets-search]').fill('rasm');
    await expect(page.locator('.og-set:visible')).toHaveCount(1);
    await page.locator('[data-sets-search]').fill('yoq narsa');
    await expect(page.locator('[data-sets-none]')).toBeVisible();
    await page.locator('[data-sets-search]').fill('');
    await page.locator('input[name="og-set"][value="1"]').check();
    await expect(page.locator('[data-setup-next]')).toBeEnabled();
    await context.close();
});

test('says when the list is empty or could not be loaded, and tries again', async ({ browser }) => {
    const { page, context } = await stand.open(browser, { as: 'host', path: '/games/online' });
    const control = await script(page, { 'host:subjects:list': { ok: false, error_code: 'server_error' } });

    await page.goto(new URL('/uz/games/online/new', page.url()).toString());
    await next(page);
    await page.locator('input[name="og-mode"][value="subject"]').check();
    await expect(page.locator('[data-sets-state="failed"]')).toBeVisible();
    control.answers['host:subjects:list'] = { ok: true, subjects: [], mathWidened: [{ operation: '+', difficulty: '1' }] };
    await page.locator('[data-sets-retry]').click();
    await expect(page.locator('[data-sets-state="empty"]')).toBeVisible();
    await page.locator('input[name="og-mode"][value="math"]').check();
    await expect(page.locator('[data-widened]')).toBeVisible();
    await page.locator('input[name="og-digits"][value="2"]').check();
    await expect(page.locator('[data-widened]')).toBeHidden();
    await context.close();
});

test('sends a refused name back to its field and a short one never leaves', async ({ browser }) => {
    const { page, context } = await stand.open(browser, { as: 'host', path: '/games/online' });
    const control = await script(page, { 'room:create': { ok: false, error_code: 'name_not_allowed' } });

    await page.goto(new URL('/uz/games/online/new', page.url()).toString());
    await page.locator('#onlineSetupName').fill('a');
    await next(page);
    await next(page);
    await page.locator('[data-create-room]').click();
    await expect(page.locator('#onlineSetupName')).toBeFocused();
    expect(control.sent.filter((entry) => entry.event === 'room:create')).toEqual([]);

    await page.locator('#onlineSetupName').fill('Malika');
    await next(page);
    await next(page);
    await page.locator('[data-create-room]').click();
    await expect(page.locator('[data-setup-step="opponent"]')).toBeVisible();
    await expect(page.locator('[data-setup-alert]')).toBeVisible();
    await context.close();
});

test('(scripted server) asks once before an open room with an opponent gives way', async ({ browser }) => {
    const { page, context } = await stand.open(browser, { as: 'host', path: '/games/online' });
    const control = await script(page, {
        'room:create': (payload) => (payload.leaveOpenRoom
            ? { ok: false, error_code: 'server_error' }
            : { ok: false, error_code: 'already_in_room', params: { status: 'open', code: '222222' } }),
    });

    await page.goto(new URL('/uz/games/online/new', page.url()).toString());
    await next(page);
    await next(page);
    await page.locator('[data-create-room]').click();
    await expect(page.locator('[data-dialog]')).toBeVisible();
    await page.locator('[data-dialog-cancel]').click();
    await expect(page.locator('[data-create-room]')).toBeEnabled();
    expect(control.sent.filter((entry) => entry.event === 'room:create')).toHaveLength(1);

    await page.locator('[data-create-room]').click();
    await page.locator('[data-dialog-confirm]').click();
    await expect.poll(() => control.sent.filter((entry) => entry.event === 'room:create').at(-1).payload.leaveOpenRoom).toBe(true);
    await context.close();
});
