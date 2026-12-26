import { expect, test } from '@playwright/test';
import { STATE } from './support/guest-gate-markup.mjs';
import { QUIZ, insideTheScreen, openPage, openRound } from './support/tug-round.mjs';

const WINDOW = '#winnerDisplay';
const PLAY_AGAIN = { uz: 'Qayta o\'ynash', ru: 'Играть снова', de: 'Nochmal spielen', es: 'Jugar de nuevo', en: 'Play again' };
const ACTIONS = `${WINDOW} .game-result__action, ${WINDOW} .game-result__link, ${WINDOW} .game-result__create`;
const OFFER = `${WINDOW} [data-result-offer]`;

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

const boxes = (page, selector) => page.locator(selector).evaluateAll((nodes) => nodes
    .filter((node) => node.getClientRects().length > 0)
    .map((node) => {
        const range = document.createRange();
        range.selectNodeContents(node);
        const { left, right, top, bottom } = range.getBoundingClientRect();

        return { left, right, top, bottom };
    }));

const overflow = (page) => winner(page).evaluate((root) => {
    const style = getComputedStyle(root);
    const room = root.clientHeight - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom);

    return root.querySelector('.game-result__window').offsetHeight - room;
});

const farIcons = (page) => page.locator(`${WINDOW} .game-result__action`).evaluateAll((nodes) => nodes.map((node) => {
    const icon = node.querySelector('svg').getBoundingClientRect();
    const range = document.createRange();
    range.selectNodeContents(node.querySelector('span'));
    const text = range.getBoundingClientRect();
    const gap = Math.max(text.left - icon.right, text.top - icon.bottom);

    return { id: node.id, width: icon.width, gap };
}).filter(({ width, gap }) => width < 16 || gap > 12));

const brokenWords = (page) => page.evaluate((css) => [...document.querySelectorAll(css)].flatMap((node) => {
    const box = node.getBoundingClientRect();
    const range = document.createRange();
    const walker = document.createTreeWalker(node, NodeFilter.SHOW_TEXT);
    const bad = [];

    while (walker.nextNode()) {
        if (getComputedStyle(walker.currentNode.parentElement).clipPath === 'inset(50%)') {
            continue;
        }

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

const recordMedia = (page) => page.addInitScript(() => {
    window.__media = {};
    Object.defineProperty(HTMLMediaElement.prototype, 'readyState', { configurable: true, get: () => 4 });

    for (const call of ['play', 'pause']) {
        HTMLMediaElement.prototype[call] = function () {
            (window.__media[this.id] ||= []).push(call);

            return Promise.resolve();
        };
    }
});

const media = (page, id) => page.evaluate((key) => window.__media[key] ?? [], id);

async function setLanguage(page, locale) {
    await page.evaluate((name) => window.i18n.selectLanguage(name), locale);
    await expect(page.locator('#playAgainText')).toHaveText(PLAY_AGAIN[locale]);
}

for (const [width, height] of [[320, 568], [390, 844], [568, 320], [740, 360], [844, 390], [820, 1180], [1366, 768], [1920, 1080]]) {
    test.describe(`${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: width < 1000 });

        test('every action stands on the screen in five languages', async ({ page }) => {
            await openRound(page, { notice: true });
            await winRound(page);
            await expect(winner(page)).toBeVisible();
            await expect(page.locator('#homeBtn')).toBeVisible();
            await expect(page.locator('#cookieConsentBanner')).toBeHidden();
            await page.waitForTimeout(400);

            for (const locale of Object.keys(PLAY_AGAIN)) {
                await setLanguage(page, locale);

                const actions = await insideTheScreen(page, `${ACTIONS}, #homeBtn, #viewSettingsBtn, #langToggle`);
                expect(actions.length, locale).toBeGreaterThanOrEqual(9);
                expect(actions.filter((action) => ! action.whole || ! action.reached), locale).toEqual([]);
                expect(await brokenWords(page), locale).toEqual([]);
                expect(await farIcons(page), locale).toEqual([]);

                if (height <= 340) {
                    await expect(page.locator(OFFER), locale).toBeHidden();
                } else if (height >= 390 && width >= 390) {
                    await expect(page.locator(OFFER), locale).toBeVisible();
                }

                if (await page.locator(OFFER).isVisible()) {
                    expect(await overflow(page), locale).toBeLessThanOrEqual(0);
                }

                const texts = await insideTheScreen(page, `${WINDOW} [data-result-title], ${WINDOW} [data-result-message], ${WINDOW} .game-result__score`);
                expect(texts, locale).toHaveLength(4);
                expect(texts.filter((text) => ! text.whole || ! text.reached), locale).toEqual([]);
            }

            if (width > height && height < 500) {
                await page.waitForTimeout(700);
                await page.locator('#viewSettingsBtn').click();
                await expect(page.locator('#viewControlsPanel')).toBeVisible();

                await expect(page.locator('#viewControls')).toHaveClass(/is-open/);
                await page.waitForTimeout(400);

                const card = await page.locator('#viewControlsPanel').evaluate((node) => ({
                    ...node.getBoundingClientRect().toJSON(),
                    scrolls: node.scrollHeight > node.clientHeight + 1,
                }));
                expect(card.top).toBeGreaterThanOrEqual(0);
                expect(card.left).toBeGreaterThanOrEqual(0);
                expect(card.right).toBeLessThanOrEqual(width);
                expect(card.bottom).toBeLessThanOrEqual(height);

                if (height >= 340) {
                    expect(card.scrolls).toBe(false);
                }

                const controls = await page.locator('#viewControlsPanel button:visible').evaluateAll((nodes) => nodes.map((node) => {
                    node.scrollIntoView({ block: 'nearest' });
                    const box = node.getBoundingClientRect();
                    const hit = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);

                    return { id: node.id, reached: node.contains(hit), whole: box.top >= 0 && box.left >= 0 && box.bottom <= window.innerHeight && box.right <= window.innerWidth };
                }));
                expect(controls.length).toBeGreaterThanOrEqual(7);
                expect(controls.filter((control) => ! control.reached || ! control.whole)).toEqual([]);
            }
        });
    });
}

test.describe('the end of a round', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

    test('opens at once over the winner\'s film, with the numbers of the round and the clock standing', async ({ page }) => {
        await recordMedia(page);
        await openRound(page);
        await winRound(page);
        await expect(winner(page)).toBeVisible({ timeout: 500 });

        await expect(page.getByRole('dialog', { name: 'Ko\'k jamoa' })).toBeVisible();
        await expect(winner(page)).toHaveAttribute('data-tone', 'won');
        const shown = await winner(page).locator('.game-result__score').allTextContents();
        expect(shown).toEqual([await page.locator('#leftScore').textContent(), await page.locator('#rightScore').textContent()].map((text) => text.trim()));
        expect(Number(shown[0])).toBeGreaterThan(0);

        await expect(page.locator('#blueWinVideo')).toBeVisible();
        expect((await media(page, 'blueWinVideo')).at(-1)).toBe('play');
        expect(await media(page, 'redWinVideo')).not.toContain('play');

        const clock = () => page.locator('.timer-display').textContent();
        const before = await clock();
        await page.waitForTimeout(1_300);
        expect(await clock()).toBe(before);
    });

    test('starts a clean round from its main action', async ({ page }) => {
        await openRound(page);
        await winRound(page);
        await expect(winner(page)).toBeVisible({ timeout: 3_000 });
        await page.waitForTimeout(700);
        await page.locator('#playAgainBtn').tap();

        await expect(winner(page)).toBeHidden();
        await expect(page.locator('#countdown')).toBeHidden({ timeout: 8_000 });
        await expect(page.locator('#leftScore')).toHaveText('0');
        expect(await page.evaluate(() => document.activeElement.id)).toBe('gameBoard');
        await winRound(page);
        await expect(winner(page)).toBeVisible({ timeout: 3_000 });
    });

    test('leaves no window behind when the page goes back to the settings', async ({ page }) => {
        await openRound(page);
        await winRound(page);
        await expect(winner(page)).toBeVisible({ timeout: 3_000 });
        await page.waitForTimeout(700);
        await page.locator('#openSettingsBtn').tap();

        await expect(winner(page)).toBeHidden();
        await expect(page.locator('#startScreen')).toBeVisible();
        expect(await page.evaluate(() => document.body.className)).not.toContain('is-tug-result-open');
        expect(await page.evaluate(() => document.body.style.overflow)).toBe('');
    });

    test('offers the builder below the links, after them in the tab order and never first', async ({ page }) => {
        await openRound(page);
        await winRound(page);
        await expect(page.locator('#playAgainBtn')).toBeFocused({ timeout: 3_000 });
        await expect(page.locator(OFFER)).toBeVisible();
        await expect(page.locator(`${OFFER} [data-result-main], ${OFFER}[data-result-main]`)).toHaveCount(0);

        const order = await page.locator(ACTIONS).evaluateAll((nodes) => nodes.map((node) => node.id));
        expect(order.at(0)).toBe('playAgainBtn');
        expect(order.at(-1)).toBe('resultCreateBtn');
        const top = await page.locator(OFFER).evaluate((node) => node.getBoundingClientRect().top);

        for (const link of await page.locator(`${WINDOW} .game-result__link`).all()) {
            expect((await link.boundingBox()).y + (await link.boundingBox()).height).toBeLessThanOrEqual(top + 8);
        }

        await page.locator('#instagramActionBtn, #telegramActionBtn').last().focus();
        await page.keyboard.press('Tab');
        await expect(page.locator('#resultCreateBtn')).toBeFocused();
    });

    test('gives the offer back once the save notice has gone', async ({ page }) => {
        let answerStart;
        const start = new Promise((resolve) => { answerStart = resolve; });
        await openRound(page, { server: { start: () => start, results: () => ({ body: { ok: true, counted: true } }) } });
        await winRound(page);
        await expect(winner(page)).toBeVisible({ timeout: 3_000 });
        await expect(page.locator(OFFER)).toBeHidden();
        answerStart({ body: { round_token: 'r'.repeat(40) } });
        await expect(page.locator('#winnerSaveNotice')).toBeHidden({ timeout: 8_000 });
        await expect(page.locator(OFFER)).toBeVisible();
    });

    test('points the offer, not the way home, at the language the board was switched to', async ({ page }) => {
        await openRound(page);
        await expect(page.locator('#resultCreateBtn')).toHaveAttribute('href', '/uz/games/create?game=tug_of_war');
        await page.evaluate(() => { window.__GAME_CONFIG__.homeUrl = '/uz'; });
        await setLanguage(page, 'ru');
        await expect(page.locator('#resultCreateBtn')).toHaveAttribute('href', '/ru/games/create?game=tug_of_war');
        expect(await page.evaluate(() => window.__GAME_CONFIG__.homeUrl)).toBe('/uz');
    });

    test('keeps Tab going round both ways where the offer is left out by height', async ({ page }) => {
        await page.setViewportSize({ width: 1366, height: 340 });
        await openRound(page);
        await winRound(page);
        await expect(page.locator('#playAgainBtn')).toBeFocused({ timeout: 3_000 });
        await expect(page.locator(OFFER)).toBeHidden();
        const stops = await page.locator(`${ACTIONS}, #homeBtn, #viewSettingsBtn, #langToggle`).filter({ visible: true }).count();

        for (const key of ['Tab', 'Shift+Tab']) {
            const visited = [];

            for (let step = 0; step < stops; step += 1) {
                await page.keyboard.press(key);
                visited.push(await page.evaluate(() => document.activeElement.id));
            }

            expect(new Set(visited).size, key).toBe(stops);
            expect(visited.at(-1), key).toBe('playAgainBtn');
        }
    });

    for (const [width, height] of [[550, 390], [480, 360], [629, 390]]) {
        test(`never lets the offer run past two lines of text in a ${width}x${height} window`, async ({ page }) => {
            await page.setViewportSize({ width, height });
            await openRound(page, { locale: 'ru' });
            await winRound(page, 'ru');
            await expect(winner(page)).toBeVisible({ timeout: 3_000 });
            await page.waitForTimeout(800);
            const offer = page.locator(OFFER);
            await expect(offer.locator('.game-result__offer-copy span')).toBeHidden();

            if (width === 629) {
                await expect(offer).toBeVisible();
            }

            if (await offer.isVisible()) {
                expect(await offer.locator('strong').evaluate((title) => title.offsetHeight / parseFloat(getComputedStyle(title).lineHeight))).toBeLessThan(2.5);
                expect((await offer.boundingBox()).height).toBeLessThan(120);
            }
        });
    }

    test('leaves the offer out on a screen 340 pixels tall, however wide', async ({ page }) => {
        await page.setViewportSize({ width: 1366, height: 340 });
        await openRound(page);
        await winRound(page);
        await expect(winner(page)).toBeVisible({ timeout: 3_000 });
        await expect(page.locator(OFFER)).toBeHidden();
    });

    test('keeps the keyboard inside and answers Escape with nothing', async ({ page }) => {
        await openRound(page);
        await winRound(page);
        await expect(page.locator('#playAgainBtn')).toBeFocused({ timeout: 3_000 });

        const count = await page.locator(ACTIONS).count();
        const visited = new Set();

        for (let step = 0; step < count + 3; step += 1) {
            visited.add(await page.evaluate(() => document.activeElement.id));
            await page.keyboard.press('Tab');
        }

        expect(visited.size).toBe(count + 3);
        expect([...visited]).toEqual(expect.arrayContaining(['homeBtn', 'viewSettingsBtn', 'langToggle']));
        await page.keyboard.press('Escape');
        await expect(winner(page)).toBeVisible();
    });

    test('lets the sign-up gate of a guest stand over it and takes the keyboard back after', async ({ page }) => {
        await openRound(page, { server: {
            start: () => ({ body: { round_token: 'r'.repeat(40), guest_gate: { ...STATE, variant: 'soft', blocked: false } } }),
            results: () => ({ body: { ok: true, counted: true } }),
        } });
        await winRound(page);
        await expect(winner(page)).toBeVisible({ timeout: 3_000 });

        const gate = page.locator('[data-guest-gate-dialog]');
        await expect(gate).toBeVisible();
        await expect.poll(() => gate.evaluate((node) => node.contains(document.activeElement))).toBe(true);

        for (let step = 0; step < 6; step += 1) {
            await page.keyboard.press('Tab');
            expect(await gate.evaluate((node) => node.contains(document.activeElement))).toBe(true);
        }

        await page.waitForTimeout(700);
        await page.locator('[data-guest-gate-dismiss]').click();
        await expect(gate).toBeHidden();
        await expect(winner(page)).toBeVisible();
        await expect(page.locator('#playAgainBtn')).toBeFocused();
    });

    test('says that a result is being saved, and that it was not', async ({ page }) => {
        let answerStart;
        const start = new Promise((resolve) => { answerStart = resolve; });
        await openRound(page, { server: { start: () => start, results: () => ({ status: 422, body: { message: 'no' } }) } });
        await winRound(page);
        await expect(winner(page)).toBeVisible({ timeout: 3_000 });

        const notice = page.getByRole('dialog', { name: 'Ko\'k jamoa' }).locator('#winnerSaveNotice');
        await expect(notice).toBeVisible();
        await expect(notice).toHaveAttribute('data-state', 'pending');
        await expect(page.locator(OFFER)).toBeHidden();
        await expect(page.locator(OFFER)).toHaveAttribute('aria-hidden', 'true');
        answerStart({ body: { round_token: 'r'.repeat(40) } });
        await expect(notice).toHaveAttribute('data-state', 'failed', { timeout: 8_000 });
        expect((await insideTheScreen(page, '#winnerSaveNotice')).filter((part) => ! part.whole)).toEqual([]);
    });

    for (const [outcome, status, state] of [['fails', 422, 'failed'], ['succeeds', 200, 'hidden']]) {
        test(`keeps the buttons where they are when a slow save ${outcome}`, async ({ page }) => {
            let answerStart;
            const start = new Promise((resolve) => { answerStart = resolve; });
            await page.setViewportSize({ width: 320, height: 568 });
            await openRound(page, { server: { start: () => start, results: () => ({ status, body: {} }) } });
            await winRound(page);
            await expect(winner(page)).toBeVisible({ timeout: 3_000 });
            const notice = page.locator('#winnerSaveNotice');
            await expect(notice).toHaveAttribute('data-state', 'pending');
            await page.waitForTimeout(800);
            const before = await page.locator('#playAgainBtn').boundingBox();
            answerStart({ body: { round_token: 'r'.repeat(40) } });

            if (state === 'hidden') {
                await expect(notice).toBeHidden({ timeout: 8_000 });
            } else {
                await expect(notice).toHaveAttribute('data-state', state, { timeout: 8_000 });
            }

            await page.waitForTimeout(400);
            expect((await page.locator('#playAgainBtn').boundingBox()).y).toBeCloseTo(before.y, 0);
        });
    }

    test('keeps a three-line save notice clear of the trophy', async ({ page }) => {
        await page.setViewportSize({ width: 360, height: 640 });
        await openRound(page, { locale: 'de', server: { start: () => ({ status: 422, body: { message: 'no' } }), results: () => ({ body: {} }) } });
        await winRound(page, 'de');
        await expect(winner(page)).toBeVisible({ timeout: 3_000 });
        await expect(page.locator('#winnerSaveNotice')).toHaveAttribute('data-state', 'failed', { timeout: 8_000 });
        await page.waitForTimeout(400);
        const notice = await page.locator('#winnerSaveNotice').boundingBox();
        const trophy = await page.locator(`${WINDOW} .game-result__trophy`).boundingBox();
        expect(trophy.y).toBeGreaterThanOrEqual(notice.y + notice.height);
    });

    test('leaves the settings and the gate, and no result window, when the refusal arrives after it opened', async ({ page }) => {
        let answerStart;
        const start = new Promise((resolve) => { answerStart = resolve; });
        await openRound(page, { server: { start: () => start, results: () => ({ body: {} }) } });
        await winRound(page);
        await expect(winner(page)).toBeVisible({ timeout: 500 });
        answerStart({ status: 403, body: { code: 'guest_round_quota', guest_gate: STATE } });
        await expect(page.locator('#startScreen')).toBeVisible();
        await expect(page.locator('[data-guest-gate-dialog]')).toBeVisible();
        await expect(winner(page)).toBeHidden();
        const film = page.locator('#blueWinVideo');
        await film.evaluate((video) => { video.dispatchEvent(new Event('canplay')); });
        expect(await film.evaluate((video) => video.style.display)).not.toBe('block');
    });

    test('takes the confetti of a round away with it', async ({ page }) => {
        await openRound(page);
        await winRound(page);
        await expect(page.locator('.confetti').first()).toBeAttached();
        const left = await page.evaluate(async () => {
            const wait = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });
            const pieces = () => document.querySelectorAll('.confetti').length;
            const button = document.querySelector('#playAgainBtn');
            while (! document.querySelector('#winnerDisplay').hidden) {
                button.click();
                await wait(20);
            }
            const before = pieces();
            await wait(400);

            return [before, pieces()];
        });
        expect(left).toEqual([0, 0]);
    });

    test('leaves Escape and Tab to a panel opened beside it', async ({ page }) => {
        await openRound(page);
        await winRound(page);
        await expect(winner(page)).toBeVisible({ timeout: 3_000 });
        await page.waitForTimeout(700);

        for (const toggle of ['#langToggle', '#viewSettingsBtn']) {
            await page.locator(toggle).click();
            await expect(page.locator(toggle)).toHaveAttribute('aria-expanded', 'true');

            await page.keyboard.press('Tab');
            expect(await page.locator('#viewControls').evaluate((node) => node.contains(document.activeElement))).toBe(true);
            await page.keyboard.press('Escape');
            await expect(page.locator(toggle)).toHaveAttribute('aria-expanded', 'false');
            await expect(winner(page)).toBeVisible();

            await page.keyboard.press('Tab');
            await page.keyboard.press('Tab');
            expect(await winner(page).evaluate((node) => node.contains(document.activeElement))).toBe(true);
        }
    });

    for (const toggle of ['#langToggle', '#viewSettingsBtn']) {
        test(`closes ${toggle}, open when the clock runs out, and takes the keyboard`, async ({ page }) => {
            await page.clock.install();
            await openRound(page);
            await page.locator(toggle).click();
            await expect(page.locator(toggle)).toHaveAttribute('aria-expanded', 'true');
            await expect(winner(page)).toBeHidden();

            await page.clock.fastForward(61_000);
            await expect(winner(page)).toBeVisible({ timeout: 2_000 });
            await expect(page.locator(toggle)).toHaveAttribute('aria-expanded', 'false');
            await expect(page.locator('#playAgainBtn')).toBeFocused();
        });
    }

    const heldStarts = () => {
        const starts = [];
        const restarts = [];
        const results = [];
        const token = (letter) => ({ body: { round_token: letter.repeat(40) } });

        return {
            starts,
            restarts,
            results,
            token,
            server: {
                start: () => new Promise((resolve) => { starts.push(resolve); }),
                rounds: () => {
                    restarts.push(true);

                    return token('c');
                },
                results: () => {
                    results.push(true);

                    return { body: { ok: true, counted: true } };
                },
            },
        };
    };

    const pressTwice = (page, selector) => page.locator(selector).evaluate((button) => {
        button.click();
        button.click();
    });

    test('starts one round with one request from a double press', async ({ page }) => {
        const { starts, server } = heldStarts();
        await openPage(page, { server });

        for (let step = 0; step < 6 && await page.locator('#setupNextBtn').isVisible(); step += 1) {
            await page.locator('#setupNextBtn').tap();
            await page.waitForTimeout(120);
        }

        await pressTwice(page, '#startGameBtn');
        await expect(page.locator('#countdown')).toBeHidden({ timeout: 8_000 });
        expect(starts).toHaveLength(1);

        await winRound(page);
        await expect(page.locator('#playAgainBtn')).toBeFocused({ timeout: 3_000 });
        await page.waitForTimeout(700);
        await pressTwice(page, '#playAgainBtn');
        await expect(page.locator('#countdown')).toBeHidden({ timeout: 8_000 });
        expect(starts).toHaveLength(2);
    });

    const lateAnswers = {
        refusal: { status: 403, body: { code: 'guest_round_quota', guest_gate: STATE } },
        success: { body: { round_token: 'a'.repeat(40), guest_gate: STATE } },
        failure: { status: 422, body: { message: 'no' } },
    };

    for (const [kind, answer] of Object.entries(lateAnswers)) {
        test(`plays again while the start is unanswered and ignores its late ${kind}`, async ({ page }) => {
            test.slow();
            const { starts, restarts, results, token, server } = heldStarts();
            await openRound(page, { server });
            await winRound(page);
            await expect(page.locator('#playAgainBtn')).toBeFocused({ timeout: 3_000 });
            await expect(page.locator('#playAgainBtn')).toBeEnabled();
            await page.waitForTimeout(700);
            await page.keyboard.press('Enter');
            await expect(winner(page)).toBeHidden();
            await expect.poll(() => starts.length).toBe(2);
            starts[1](token('b'));
            await expect(page.locator('#countdown')).toBeHidden({ timeout: 8_000 });

            starts[0](answer);
            await page.waitForTimeout(800);
            await expect(page.locator('#startScreen')).toBeHidden();
            await expect(page.locator('[data-guest-gate-dialog]')).toBeHidden();
            expect(await isOver(page)).toBe(false);

            await winRound(page);
            await expect(page.locator('#playAgainBtn')).toBeFocused({ timeout: 3_000 });
            await expect(page.locator('[data-guest-gate-dialog]')).toBeHidden();

            await expect.poll(() => results.length, { timeout: 15_000 }).toBe(2);
            expect(restarts).toHaveLength(kind === 'success' ? 0 : 1);
            expect(starts).toHaveLength(2);
            await expect(page.locator('#winnerSaveNotice')).toBeHidden();
        });
    }

    test('keeps one press to one round when the earlier start answers during the next countdown', async ({ page }) => {
        const { starts, token, server } = heldStarts();
        await openRound(page, { server });
        await winRound(page);
        await expect(page.locator('#playAgainBtn')).toBeFocused({ timeout: 3_000 });
        await page.waitForTimeout(700);
        await page.locator('#playAgainBtn').tap();
        await expect.poll(() => starts.length).toBe(2);
        starts[0](token('a'));
        await page.waitForTimeout(500);

        await expect(page.locator('#playAgainBtn')).toBeDisabled();
        await page.locator('#playAgainBtn').evaluate((button) => button.click());
        await page.waitForTimeout(300);
        expect(starts).toHaveLength(2);
    });

    test('ignores the press that was meant for the board', async ({ page }) => {
        await openRound(page);
        await page.evaluate(() => {
            new MutationObserver((list, observer) => {
                const root = document.querySelector('#winnerDisplay');

                if (! root.hidden) {
                    observer.disconnect();
                    document.querySelector('#playAgainBtn').click();
                    setTimeout(() => {
                        document.querySelector('#playAgainBtn').click();
                        window.pressed = true;
                    }, 400);
                }
            }).observe(document.querySelector('#winnerDisplay'), { attributes: true });
        });
        await winRound(page);
        await page.waitForFunction(() => window.pressed, null, { timeout: 5_000 });
        await page.waitForTimeout(200);
        await expect(winner(page)).toBeVisible();
    });

    const soon = (page) => page.evaluate(() => {
        new MutationObserver((list, observer) => {
            if (! document.querySelector('#winnerDisplay').hidden) {
                observer.disconnect();
                setTimeout(() => {
                    window.gateAtOnce = document.body.classList.contains('guest-gate-open');
                    document.querySelector('#homeBtn').click();
                    window.pressed = true;
                }, 100);
            }
        }).observe(document.querySelector('#winnerDisplay'), { attributes: true });
    });

    test('takes no press on Home that arrives with the window', async ({ page }) => {
        await openRound(page);
        let left = 0;
        page.on('framenavigated', (frame) => { left += frame === page.mainFrame() ? 1 : 0; });
        await soon(page);
        await winRound(page);
        await page.waitForTimeout(400);
        expect(left).toBe(0);
        expect(await page.evaluate(() => window.pressed)).toBe(true);
        await expect(winner(page)).toBeVisible();

        await page.waitForTimeout(500);
        await page.locator('#homeBtn').click();
        await expect.poll(() => left).toBeGreaterThan(0);
    });

    test('lets the gate of a guest wait for the presses meant for the board', async ({ page }) => {
        await openRound(page, { server: {
            start: () => ({ body: { round_token: 'r'.repeat(40), guest_gate: { ...STATE, variant: 'soft', blocked: false } } }),
            results: () => ({ body: { ok: true, counted: true } }),
        } });
        await soon(page);
        await winRound(page);
        await page.waitForFunction(() => window.pressed, null, { timeout: 5_000 });

        expect(await page.evaluate(() => window.gateAtOnce)).toBe(false);
        await expect(page.locator('[data-guest-gate-dialog]')).toBeVisible();
    });

    test('takes no press meant for the window on the gate that covers it', async ({ page }) => {
        await openRound(page, { server: {
            start: () => ({ body: { round_token: 'r'.repeat(40), guest_gate: { ...STATE, variant: 'soft', blocked: false } } }),
            results: () => ({ body: { ok: true, counted: true } }),
        } });
        await page.evaluate(() => {
            const gate = document.querySelector('[data-guest-gate]');
            new MutationObserver((list, observer) => {
                if (gate.hidden) return;
                observer.disconnect();
                setTimeout(() => {
                    gate.click();
                    window.pressed = true;
                }, 100);
            }).observe(gate, { attributes: true });
        });
        await winRound(page);
        await page.waitForFunction(() => window.pressed, null, { timeout: 5_000 });
        await expect(page.locator('[data-guest-gate-dialog]')).toBeVisible();

        await page.waitForTimeout(700);
        await page.evaluate(() => document.querySelector('[data-guest-gate]').click());
        await expect(page.locator('[data-guest-gate-dialog]')).toBeHidden();
    });

    test('the word for a draw is whole on the lowest phone in five languages', async ({ page }) => {
        await page.setViewportSize({ width: 568, height: 320 });
        await page.clock.install();
        await openRound(page);
        await page.clock.fastForward(61_000);
        await expect(winner(page)).toBeVisible({ timeout: 2_000 });

        for (const locale of Object.keys(PLAY_AGAIN)) {
            await setLanguage(page, locale);
            expect(await winner(page).locator('[data-result-title]').evaluate((node) => {
                const range = document.createRange();
                range.selectNodeContents(node);

                return { lines: new Set([...range.getClientRects()].map((rect) => Math.round(rect.top))).size, words: node.textContent.trim().split(/\s+/).length, cut: node.scrollWidth > node.clientWidth + 1 };
            }), locale).toEqual({ lines: 1, words: 1, cut: false });
        }
    });

    test('has no trophy, no film and no wait when nobody won', async ({ page }) => {
        await recordMedia(page);
        await page.clock.install();
        await openRound(page);
        await page.clock.fastForward(61_000);

        await expect.poll(() => isOver(page)).toBe(true);
        await expect(winner(page)).toBeVisible({ timeout: 500 });
        await expect(winner(page)).toHaveAttribute('data-tone', 'finished');
        await expect(winner(page).locator('.game-result__trophy')).toBeHidden();
        await expect(winner(page).locator('[data-result-title]')).toHaveText('DURRANG');
        expect((await media(page, 'ropeVideo')).at(-1)).toBe('pause');
        expect(await media(page, 'blueWinVideo')).not.toContain('play');
    });

    test('opens at once and without confetti for a visitor who wants less motion', async ({ page }) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await recordMedia(page);
        await openRound(page);
        await winRound(page);
        await expect(winner(page)).toBeVisible({ timeout: 400 });
        await page.waitForTimeout(300);
        expect(await media(page, 'blueWinVideo')).not.toContain('play');
        expect(await page.locator('.confetti').count()).toBe(0);
        expect(await page.locator(OFFER).evaluate((node) => getComputedStyle(node).animationName)).toBe('none');
    });
});

test.describe('a window whose height changes', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

    test('leaves the offer out rather than let the window scroll', async ({ page }) => {
        await openRound(page);
        await winRound(page);
        await expect(winner(page)).toBeVisible({ timeout: 3_000 });
        await expect(page.locator(OFFER)).toBeVisible();
        await page.evaluate(() => document.fullscreenElement && document.exitFullscreen());

        for (const height of [620, 580, 540, 500, 560, 844]) {
            await page.setViewportSize({ width: 390, height });
            await page.waitForTimeout(200);

            if (await page.locator(OFFER).isVisible()) {
                expect(await overflow(page), `at ${height}`).toBeLessThanOrEqual(0);
            }
        }

        await page.setViewportSize({ width: 390, height: 500 });
        await expect(page.locator(OFFER)).toBeHidden();
        await page.setViewportSize({ width: 390, height: 844 });
        await expect(page.locator(OFFER)).toBeVisible();
    });

    for (const [cause, hide] of [
        ['a shorter window', (page) => page.setViewportSize({ width: 390, height: 500 })],
        ['the save notice', (page) => page.evaluate(() => { document.querySelector('#winnerSaveNotice').hidden = false; })],
    ]) {
        test(`hands the focus to the window when ${cause} takes the focused offer away`, async ({ page }) => {
            await openRound(page);
            await winRound(page);
            await expect(winner(page)).toBeVisible({ timeout: 3_000 });
            await page.evaluate(() => document.fullscreenElement && document.exitFullscreen());
            await page.waitForTimeout(200);
            await page.locator('#resultCreateBtn').focus();
            await expect(page.locator('#resultCreateBtn')).toBeFocused();
            await hide(page);
            await expect(page.locator(OFFER)).toBeHidden();
            await expect(winner(page)).toBeFocused();
        });
    }
});
