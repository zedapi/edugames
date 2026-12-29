import { expect, test } from '@playwright/test';
import { ask, openMatch, QUESTIONS } from './support/online-tug-match.mjs';
import { startStand } from './support/online-stand/stand.mjs';
import { answer, asked, pair, question, winByRope } from './support/online-tug-players.mjs';

const chosen = (page) => page.evaluate(() => window.game.pressed.filter(([name]) => name === 'answer').map(([, index]) => index));
const focused = (page) => page.evaluate(() => {
    const { activeElement: node } = document;

    return node === document.body ? 'body' : ['data-panel', 'data-answer', 'data-notice-action', 'data-menu', 'data-leave'].find((name) => node.hasAttribute(name)) ?? node.className;
});

test('X-01: digits, letters and the number pad answer, by the place of the key', async ({ page }) => {
    const keys = [['Digit1', 0], ['Digit2', 1], ['Digit3', 2], ['Digit4', 3], ['Numpad1', 0], ['Numpad4', 3], ['KeyA', 0], ['KeyB', 1], ['KeyC', 2], ['KeyD', 3]];

    await openMatch(page);

    for (const [key, index] of keys) {
        await ask(page, QUESTIONS.plain);
        await page.waitForTimeout(260);
        await page.keyboard.press(key);
        expect((await chosen(page)).at(-1), key).toBe(index);
    }

    expect(await chosen(page)).toHaveLength(keys.length);
    await page.keyboard.press('Digit5');
    await page.keyboard.press('KeyE');
    await page.keyboard.press('Control+KeyA');
    await page.keyboard.press('Alt+Digit1');
    expect(await chosen(page)).toHaveLength(keys.length);
});

test('X-01: three options take 1 to 3, a held key counts once, menu and dialog keep their keys', async ({ page }) => {
    await openMatch(page);
    await ask(page, QUESTIONS.compare);
    await page.waitForTimeout(260);
    await page.keyboard.press('Digit4');
    expect(await chosen(page)).toEqual([]);

    await page.keyboard.down('Digit3');
    await page.evaluate((next) => window.stage.ask(next), QUESTIONS.plain);
    await page.waitForTimeout(300);
    await page.keyboard.down('Digit3');
    await page.keyboard.down('Digit3');
    expect(await chosen(page)).toEqual([2]);
    await page.keyboard.up('Digit3');

    await page.locator('[data-menu]').click();
    await page.locator('[data-row="language"]').focus();
    await page.keyboard.press('Digit1');
    expect(await chosen(page)).toEqual([2]);
    await page.keyboard.press('Escape');
    await expect(page.locator('#ogMenu')).toBeHidden();
    expect(await focused(page)).toBe('data-menu');
    await page.keyboard.press('Digit1');
    expect(await chosen(page)).toEqual([2, 0]);
});

test('X-02: the focus stays on the answer, waits on the panel and never falls to the page', async ({ page }) => {
    await openMatch(page);
    await ask(page, QUESTIONS.plain);
    expect(await focused(page)).toBe('data-panel');
    await page.waitForTimeout(260);
    await page.locator('[data-answer="0"]').focus();
    await page.keyboard.press('Enter');
    expect(await chosen(page)).toEqual([0]);
    await page.evaluate(() => {
        window.stage.choose(0);
        window.stage.answer(0, 0);
    });
    expect(await focused(page)).toBe('data-answer');
    await page.evaluate((next) => window.stage.ask(next), QUESTIONS.sum);
    expect(await focused(page)).toBe('data-answer');

    await page.evaluate(() => window.stage.answer(1, 0));
    expect(await focused(page)).toBe('data-answer');
    await page.evaluate((next) => window.stage.ask(next), QUESTIONS.plain);
    expect(await focused(page)).toBe('data-panel');

    for (const change of ['pause', 'play', 'countdown', 'finished']) {
        await page.locator('[data-answer="0"]').evaluate((node) => node.focus());
        await page.evaluate((name) => window.stage[name](), change);
        expect(await focused(page), change).not.toBe('body');
    }

    await page.locator('[data-leave]').focus();
    await page.evaluate((next) => {
        window.stage.play();
        window.stage.ask(next);
    }, QUESTIONS.sum);
    expect(await focused(page)).toBe('data-leave');
});

test('UI-16: no ring stands round the panel that takes the focus by script, every control keeps its own', async ({ page }) => {
    const ring = (selector) => page.locator(selector).evaluate((node) => [node === document.activeElement, getComputedStyle(node).outlineStyle]);

    await openMatch(page);
    await ask(page, QUESTIONS.plain);
    await page.keyboard.press('Tab');
    await page.evaluate(() => window.stage.pause());
    await page.locator('[data-panel]').evaluate((node) => node.focus());
    expect(await page.locator('[data-panel]').evaluate((node) => node.matches(':focus-visible'))).toBe(true);
    expect(await ring('[data-panel]')).toEqual([true, 'none']);
    await ask(page, QUESTIONS.plain);

    for (const control of ['[data-answer="0"]', '[data-menu]', '[data-leave]']) {
        await page.keyboard.press('Tab');
        await page.locator(control).focus();
        expect(await ring(control), control).toEqual([true, 'solid']);
    }
});

test('X-04: every part has a role, a name and a state', async ({ page }) => {
    await openMatch(page);
    await ask(page, QUESTIONS.plain);
    await expect(page.getByRole('region', { name: 'Savol', exact: true })).toBeVisible();
    await expect(page.getByRole('group', { name: 'Javob variantlari' }).getByRole('button')).toHaveCount(4);
    expect(await page.locator('[data-answer]').evaluateAll((nodes) => nodes.map((node) => node.getAttribute('aria-keyshortcuts')))).toEqual(['1', '2', '3', '4']);
    await expect(page.getByRole('button', { name: "O'yindan chiqish" })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Ovoz', pressed: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Sozlamalar', expanded: false })).toBeVisible();
    await page.locator('[data-menu]').click();
    await expect(page.getByRole('group', { name: 'Sozlamalar' })).toBeVisible();
    await page.locator('[data-row="language"]').click();
    await expect(page.getByRole('radiogroup', { name: 'Til' }).getByRole('radio')).toHaveCount(5);
    await expect(page.getByRole('radio', { name: "O'zbekcha" })).toBeChecked();
    await page.waitForTimeout(400);
    const small = await page.locator('#ogMenu button:visible, .og-bar button:visible').evaluateAll((nodes) => nodes.filter((node) => node.getBoundingClientRect().height < 43.9 || node.getBoundingClientRect().width < 43.9).map((node) => node.outerHTML.slice(0, 80)));

    expect(small).toEqual([]);
});

test.describe('two players', () => {
    let stand;

    test.describe.configure({ timeout: 90_000 });
    test.beforeAll(async () => {
        test.setTimeout(150_000);
        stand = await startStand();
    });
    test.beforeEach(() => stand.restartRoomServer());
    test.afterAll(() => stand?.stop());

    test('X-03: what the page said over one match', async ({ browser }) => {
        await pair(browser, stand, async ({ host, guest }) => {
            await guest.evaluate(() => {
                window.said = [];

                for (const region of document.querySelectorAll('[data-announce]')) {
                    new MutationObserver(() => {
                        if (region.textContent.trim()) {
                            window.said.push([region.dataset.announce, region.textContent.trim()]);
                        }
                    }).observe(region, { childList: true, characterData: true, subtree: true });
                }
            });

            await answer(guest, false);
            const { options } = await asked(guest);

            await answer(guest, true);
            await winByRope(host, 7);
            await expect(guest.locator('#ogResult')).toBeVisible();
            await guest.waitForTimeout(500);

            const said = await guest.evaluate(() => window.said);
            const polite = said.filter(([kind]) => kind === 'polite').map(([, line]) => line);
            const wrong = polite.findIndex((line) => line.startsWith("Xato. To'g'ri javob: "));

            expect(wrong).toBeGreaterThanOrEqual(0);
            expect(polite[wrong + 1]).toContain(`A: ${options[0]}, B: ${options[1]}, C: ${options[2]}, D: ${options[3]}`);
            expect(polite.slice(wrong + 1).some((line) => line.startsWith("To'g'ri"))).toBe(true);
            expect(polite.at(-1)).toContain("O'yin tugadi");
            expect(said.filter(([kind]) => kind === 'assertive')).toEqual([]);
            expect(polite.length).toBeLessThanOrEqual(8);
        });
    });

    test('a whole question is answered without a mouse', async ({ browser }) => {
        await pair(browser, stand, async ({ host }) => {
            const { right, text } = await asked(host);

            await host.waitForTimeout(300);
            await host.keyboard.press(`Digit${right + 1}`);
            await expect(host.locator('[data-score]')).toHaveText(['1', '0']);
            await expect(question(host)).not.toHaveText(text);
            await host.keyboard.press('Tab');
            await expect(host.locator('[data-answer="0"]')).toBeFocused();
        });
    });
});
