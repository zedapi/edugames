import { expect, test } from '@playwright/test';
import { QUIZ, insideTheScreen, openRound } from './support/tug-round.mjs';

const WINDOW = '#winnerDisplay';
const ACTIONS = `${WINDOW} .game-result__action, ${WINDOW} .game-result__link`;

const winner = (page) => page.locator(WINDOW);
const isOver = (page) => page.evaluate(() => document.body.classList.contains('is-tug-game-over'));

async function winRound(page, locale = 'uz') {
    const right = page.locator('#leftQuizKeypad .quiz-btn', { hasText: QUIZ[locale][1][0] });

    await expect(async () => {
        if (! await isOver(page)) {
            await right.tap({ timeout: 500 });
        }

        expect(await isOver(page)).toBe(true);
    }).toPass({ timeout: 20_000 });
}

const brokenWords = (page) => page.evaluate((css) => [...document.querySelectorAll(css)].flatMap((node) => {
    const box = node.getBoundingClientRect();
    const range = document.createRange();
    const walker = document.createTreeWalker(node, NodeFilter.SHOW_TEXT);
    const bad = [];

    while (walker.nextNode()) {
        for (const word of walker.currentNode.data.matchAll(/\S+/g)) {
            range.setStart(walker.currentNode, word.index);
            range.setEnd(walker.currentNode, word.index + word[0].length);
            const rects = [...range.getClientRects()];

            if (new Set(rects.map((rect) => Math.round(rect.top))).size > 1 || rects.some((rect) => rect.left < box.left || rect.right > box.right)) {
                bad.push(word[0]);
            }
        }
    }

    return bad;
}), ACTIONS);

for (const [width, height] of [[320, 568], [390, 844], [568, 320], [740, 360], [844, 390], [820, 1180], [1366, 768], [1920, 1080]]) {
    test.describe(`${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: width < 1000 });

        for (const [locale, notice] of [['uz', false], ['ru', true], ['de', true]]) {
            test(`every action stands on the screen in ${locale}, notice ${notice ? 'open' : 'closed'}`, async ({ page }) => {
                await openRound(page, { locale, notice });
                await winRound(page, locale);
                await expect(winner(page)).toBeVisible();
                await page.waitForTimeout(400);

                const actions = await insideTheScreen(page, `${ACTIONS}, #homeBtn, #viewSettingsBtn, #langToggle`);
                expect(actions.length).toBeGreaterThanOrEqual(8);
                expect(actions.filter((action) => ! action.whole || ! action.reached)).toEqual([]);
                expect(await brokenWords(page)).toEqual([]);

                const texts = await insideTheScreen(page, `${WINDOW} [data-result-title], ${WINDOW} [data-result-message], ${WINDOW} .game-result__score`);
                expect(texts).toHaveLength(4);
                expect(texts.filter((text) => ! text.whole || ! text.reached)).toEqual([]);
            });
        }
    });
}

test.describe('the end of a round', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

    test('shows the film first, then the numbers of the round with the clock standing', async ({ page }) => {
        await openRound(page);
        await winRound(page);
        await expect(winner(page)).toBeHidden();
        await expect(page.locator('#leftPanel, .panel-left').first()).toContainText('Ko\'k jamoa');
        await expect(winner(page)).toBeVisible({ timeout: 3_000 });

        await expect(page.getByRole('dialog', { name: 'Ko\'k jamoa' })).toBeVisible();
        await expect(winner(page)).toHaveAttribute('data-tone', 'won');
        const shown = await winner(page).locator('.game-result__score').allTextContents();
        expect(shown).toEqual([await page.locator('#leftScore').textContent(), await page.locator('#rightScore').textContent()].map((text) => text.trim()));
        expect(Number(shown[0])).toBeGreaterThan(0);

        const clock = () => page.locator('.timer-display').textContent();
        const before = await clock();
        await page.waitForTimeout(1_300);
        expect(await clock()).toBe(before);
    });

    test('starts a clean round from its main action', async ({ page }) => {
        await openRound(page);
        await winRound(page);
        await expect(winner(page)).toBeVisible({ timeout: 3_000 });
        await page.waitForTimeout(300);
        await page.locator('#playAgainBtn').tap();

        await expect(winner(page)).toBeHidden();
        await expect(page.locator('#countdown')).toBeHidden({ timeout: 8_000 });
        await expect(page.locator('#leftScore')).toHaveText('0');
        await winRound(page);
        await expect(winner(page)).toBeVisible({ timeout: 3_000 });
    });

    test('leaves no window behind when the page goes back to the settings', async ({ page }) => {
        await openRound(page);
        await winRound(page);
        await expect(winner(page)).toBeVisible({ timeout: 3_000 });
        await page.waitForTimeout(300);
        await page.locator('#openSettingsBtn').tap();

        await expect(winner(page)).toBeHidden();
        await expect(page.locator('#startScreen')).toBeVisible();
        expect(await page.evaluate(() => document.body.className)).not.toContain('is-tug-result-open');
        expect(await page.evaluate(() => document.body.style.overflow)).toBe('');
    });

    test('keeps the keyboard inside, answers Escape with nothing, and lets the sign-up gate have it', async ({ page }) => {
        await openRound(page);
        await winRound(page);
        await expect(page.locator('#playAgainBtn')).toBeFocused({ timeout: 3_000 });

        const count = await page.locator(ACTIONS).count();
        const visited = new Set();

        for (let step = 0; step < count + 2; step += 1) {
            visited.add(await page.evaluate(() => document.activeElement.id));
            await page.keyboard.press('Tab');
        }

        expect(visited.size).toBe(count);
        await page.keyboard.press('Escape');
        await expect(winner(page)).toBeVisible();

        await page.evaluate(() => {
            document.body.insertAdjacentHTML('beforeend', '<div id="gate" style="position:fixed;inset:0;z-index:100121;background:#fff"><button id="gateOne">1</button><button id="gateTwo">2</button></div>');
            document.body.classList.add('guest-gate-open');
            document.querySelector('#gateOne').focus();
        });
        await page.keyboard.press('Tab');
        await expect(page.locator('#gateTwo')).toBeFocused();
    });

    test('ignores the press that was meant for the board', async ({ page }) => {
        await openRound(page);
        await page.evaluate(() => {
            new MutationObserver((list, observer) => {
                const root = document.querySelector('#winnerDisplay');

                if (! root.hidden) {
                    observer.disconnect();
                    document.querySelector('#playAgainBtn').click();
                    window.pressed = true;
                }
            }).observe(document.querySelector('#winnerDisplay'), { attributes: true });
        });
        await winRound(page);
        await page.waitForFunction(() => window.pressed, null, { timeout: 5_000 });
        await page.waitForTimeout(400);
        await expect(winner(page)).toBeVisible();
    });

    for (const locale of ['ru', 'de', 'es']) {
        test(`the word for a draw is whole on the lowest phone in ${locale}`, async ({ page }) => {
            await page.setViewportSize({ width: 568, height: 320 });
            await page.clock.install();
            await openRound(page, { locale, question: QUIZ.uz });
            await page.clock.fastForward(61_000);
            await expect(winner(page)).toBeVisible({ timeout: 2_000 });
            const title = winner(page).locator('[data-result-title]');
            expect(await title.evaluate((node) => {
                const range = document.createRange();
                range.selectNodeContents(node);

                return { lines: new Set([...range.getClientRects()].map((rect) => Math.round(rect.top))).size, words: node.textContent.trim().split(/\s+/).length, cut: node.scrollWidth > node.clientWidth + 1 };
            })).toEqual({ lines: 1, words: 1, cut: false });
        });
    }

    test('has no trophy, no film and no wait when nobody won', async ({ page }) => {
        await page.clock.install();
        await openRound(page);
        await page.clock.fastForward(61_000);

        await expect.poll(() => isOver(page)).toBe(true);
        await expect(winner(page)).toBeVisible({ timeout: 500 });
        await expect(winner(page)).toHaveAttribute('data-tone', 'finished');
        await expect(winner(page).locator('.game-result__trophy')).toBeHidden();
        await expect(winner(page).locator('[data-result-title]')).toHaveText('DURRANG');
    });

    test('opens at once and without confetti for a visitor who wants less motion', async ({ page }) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await openRound(page);
        await winRound(page);
        await expect(winner(page)).toBeVisible({ timeout: 400 });
        await page.waitForTimeout(300);
        expect(await page.locator('.confetti').count()).toBe(0);
    });
});
