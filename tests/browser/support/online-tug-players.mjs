import { expect } from '@playwright/test';

const SIGNS = { '+': (a, b) => a + b, '-': (a, b) => a - b, '−': (a, b) => a - b, '×': (a, b) => a * b, '*': (a, b) => a * b, ':': (a, b) => a / b, '÷': (a, b) => a / b, '/': (a, b) => a / b };

export const question = (page) => page.locator('[data-question-text]');
export const answers = (page) => page.locator('[data-part="answers"] [data-answer]:visible');
export const view = (page, name) => page.locator(`#online-game > [data-view="${name}"]`);

export async function openRoom(stand, browser, { as = 'host', size = [390, 844], theme = 'light', locale = 'uz', opponent = 'human', visibility = '', time = '' } = {}) {
    const host = await stand.open(browser, { as, path: '/games/online/new', size, theme, locale });
    const pick = (name, value) => host.page.locator(`input[name="${name}"][value="${value}"]`).check({ force: true });

    await host.page.locator('[data-sets-state="ready"]').waitFor({ state: 'attached' });

    if (opponent === 'bot') {
        await pick('og-opponent', 'bot');
    }

    if (visibility) {
        await pick('og-visibility', visibility);
    }

    await host.page.locator('[data-setup-next]').click();
    await host.page.locator('[data-setup-next]').click();

    if (time) {
        await pick('og-time', time);
    }

    await Promise.all([host.page.waitForURL(/games\/online\/\d{6}$/), host.page.locator('[data-create-room]').click()]);

    return { ...host, code: new URL(host.page.url()).pathname.split('/').pop() };
}

export async function sitDown(stand, browser, code, { as = 'guest', size = [390, 844], theme = 'light', locale = 'uz', name = 'Malika' } = {}) {
    const guest = await stand.open(browser, { as, path: `/games/online/${code}`, size, theme, locale });

    await expect(guest.page.locator('[data-join-form]')).toBeVisible();
    await guest.page.locator('#onlineJoinName').fill(name);
    await guest.page.locator('#onlineJoinName').press('Enter');
    await expect(view(guest.page, 'lobby')).toBeVisible();

    return guest;
}

export async function startMatch(stand, browser, { host = {}, guest = {} } = {}) {
    const blue = await openRoom(stand, browser, host);
    const red = await sitDown(stand, browser, blue.code, guest);

    await blue.page.locator('[data-lobby-main]').click();
    await Promise.all([blue, red].map(({ page }) => expect(view(page, 'match')).toBeVisible()));

    return { host: blue, guest: red, code: blue.code };
}

export async function asked(page) {
    await expect(question(page)).toBeVisible();
    await expect(answers(page).first()).toHaveAttribute('aria-disabled', 'false');

    const text = await question(page).textContent();
    const [, a, sign, b] = /(\d+)\s*([^\d\s])\s*(\d+)/.exec(text);
    const right = String(SIGNS[sign](Number(a), Number(b)));
    const options = await answers(page).locator('[data-answer-text]').allTextContents();

    return { text, options, right: options.indexOf(right), wrong: options.findIndex((option) => option !== right) };
}

export async function answer(page, correct) {
    const given = await asked(page);

    await page.waitForTimeout(280);
    await answers(page).nth(correct ? given.right : given.wrong).click();
    await page.waitForFunction(({ mark, text }) => document.querySelector(`[data-answer][data-mark="${mark}"]`) || document.querySelector('[data-question-text]').textContent !== text, { mark: correct ? 'right' : 'wrong', text: given.text });

    return given.text;
}

export async function winByRope(page, count = 6) {
    for (let step = 0; step < count; step += 1) {
        await answer(page, true);
    }
}

const CUT = /WebSocket connection to|Failed to load resource: net::/;

export async function pair(browser, stand, run, { cuts = false, expected = null, ...options } = {}) {
    const { host, guest, code } = await startMatch(stand, browser, options);

    try {
        await run({ host: host.page, guest: guest.page, code, sides: { host, guest } });
    } finally {
        await Promise.all([host, guest].map(({ context }) => context.close()));
    }

    expect([...host.errors, ...guest.errors].filter((line) => ! (cuts && CUT.test(line)) && ! expected?.test(line))).toEqual([]);
}
