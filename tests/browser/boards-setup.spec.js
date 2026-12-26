import { expect, test } from '@playwright/test';
import { chooseMatch, openFreeGame } from './support/free-game-round.mjs';
import { gamePages } from './support/game-pages.mjs';

const GAMES = ['colors', 'memory'];
const LOCALES = ['uz', 'ru', 'de'];
const SIZES = [
    [320, 568], [360, 640], [390, 664], [390, 844], [568, 320], [740, 360],
    [844, 390], [820, 1180], [1366, 641], [1504, 725], [1920, 953],
];
const NAMES = ['Wilhelmine Oberhause', 'Christopher Weißmüll', 'Маргарита Преображен', 'Gulchehra Yo\'ldoshev'];
const MATCH = { count: 4, minutes: 2, names: NAMES };
const PLUS_ONLY = { FREE_GAMES_MULTIPLAYER_PLUS_ONLY: 'true' };

const at = (page, name) => expect(page.locator('[data-setup-step]:not([hidden])')).toHaveAttribute('data-setup-step', name);
const input = (page, name, value) => page.locator(`input[name="${name}"][value="${value}"]`);
const option = (page, name, value) => page.locator('.setup-option', { has: input(page, name, value) });
const start = (page) => page.locator('#ready-btn');
const stored = (page, game) => page.evaluate((key) => JSON.parse(localStorage.getItem(`edugames:free-games:${key}:multiplayer`)), game);

const MATCH_OF_TWO = { count: 2, minutes: 2, names: ['', '', '', ''] };

const pressAndWait = async (page, game) => {
    let answer = null;
    const words = () => new Promise((resolve) => { answer = () => resolve([]); });
    const { requests } = await openStored(page, { game, choice: MATCH_OF_TWO, size: [390, 844], answer: { '/bad-words': words } });
    await start(page).click();
    await expect.poll(() => answer !== null).toBe(true);

    return {
        requests,
        async answerWords() {
            const answered = page.waitForResponse((response) => response.url().endsWith('/bad-words'));
            answer();
            await (await answered).finished();
            await page.clock.runFor(500);
        },
    };
};

const openStored = async (page, { game, choice = null, ...options }) => {
    if (choice) {
        await page.addInitScript(({ key, value }) => {
            localStorage.getItem(key) ?? localStorage.setItem(key, value);
        }, { key: `edugames:free-games:${game}:multiplayer`, value: JSON.stringify(choice) });
    }

    const opened = await openFreeGame(page, { game, ...options });
    await page.waitForFunction(() => document.querySelector('.boards-setup').contains(document.elementFromPoint(innerWidth / 2, innerHeight / 2)));

    return opened;
};

const resize = async (page, [width, height]) => {
    await page.setViewportSize({ width, height });
    await page.clock.runFor(200);
};

const troubles = (page) => page.evaluate(() => {
    const found = [];
    const shown = (node) => node.getClientRects().length > 0;
    const setup = document.querySelector('.boards-setup');
    const scroller = setup.querySelector('[data-setup-scroll]');
    const banner = document.getElementById('cookieConsentBanner');
    const floor = banner && shown(banner) ? banner.getBoundingClientRect().top : innerHeight;
    const named = (node) => node.id || node.textContent.trim().replace(/\s+/g, ' ') || node.className;
    const inside = (node) => {
        const { left, top, right, bottom } = node.getBoundingClientRect();

        return left >= -0.5 && right <= innerWidth + 0.5 && top >= -0.5 && bottom <= floor + 0.5;
    };
    const uncovered = (node) => {
        const { left, top, width, height } = node.getBoundingClientRect();

        return (node.closest('.setup-option') ?? node).contains(document.elementFromPoint(left + width / 2, top + height / 2));
    };
    const fixed = [...setup.querySelectorAll('.setup-steps__foot button'), ...document.querySelectorAll('.view-controls button')].filter(shown);

    fixed.forEach((node) => {
        const { width, height } = node.getBoundingClientRect();
        if (! inside(node)) found.push(`${named(node)} is out of sight`);
        if (! uncovered(node)) found.push(`${named(node)} is covered`);
        if (width < 44 || height < 44) found.push(`${named(node)} is small`);
        if (node.scrollWidth > node.clientWidth + 1) found.push(`${named(node)} is cut`);
    });

    const body = [...scroller.querySelectorAll('.setup-option, .boards-name input, .boards-note, .boards-mode__line, .setup-step__ask, .setup-group__label')].filter(shown);

    body.forEach((node) => {
        const seen = scroller.getBoundingClientRect();
        scroller.scrollTop += node.getBoundingClientRect().top - seen.top - (seen.height - node.getBoundingClientRect().height) / 2;
        const { width, height } = node.getBoundingClientRect();
        if (! inside(node) || ! uncovered(node)) found.push(`${named(node)} cannot be reached`);
        if (node.matches('.setup-option, input') && (width < 44 || height < 44)) found.push(`${named(node)} is small`);
        if (node.scrollWidth > node.clientWidth + 1 && ! node.matches('input')) found.push(`${named(node)} is cut`);
    });
    scroller.scrollTop = 0;

    [...setup.querySelectorAll('*')].filter((node) => shown(node) && ! node.closest('.boards-art, .sr-only')
        && [...node.childNodes].some((child) => child.nodeType === 3 && child.textContent.trim() !== ''))
        .filter((node) => parseFloat(getComputedStyle(node).fontSize) < 16).forEach((node) => found.push(`"${named(node)}" is under 16px`));

    if (scrollX || scrollY || document.documentElement.scrollWidth > innerWidth) found.push('the page moved');

    return found;
});

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

for (const game of GAMES) {
    test.describe(`${game} setup`, () => {
        for (const locale of LOCALES) {
            for (const [visit, choice] of [['a first', null], ['a returning', MATCH]]) {
                test(`${visit} visitor reads and reaches everything at every size, ${locale}`, async ({ page }) => {
                    test.setTimeout(90_000);

                    for (const consent of ['none', 'accepted']) {
                        const visitor = await page.context().browser().newPage();
                        const { errors } = await openStored(visitor, { game, locale, choice, consent, size: SIZES[0] });

                        for (const size of SIZES) {
                            await resize(visitor, size);
                            await expect.soft.poll(() => troubles(visitor), { message: `${size.join('x')}, notice ${consent}`, timeout: 3000 }).toEqual([]);
                        }

                        expect(errors).toEqual([]);
                        await visitor.close();
                    }
                });
            }
        }

        test('a first visitor sees one step, no path, and starts alone with one press', async ({ page }) => {
            await openStored(page, { game });

            await at(page, 'who');
            await expect(input(page, 'mp-mode', 'solo')).toBeChecked();
            await expect(page.locator('.setup-steps__path')).toBeHidden();
            await expect(page.locator('[data-setup-next]')).toBeHidden();
            await expect(page.locator('[data-boards-art]')).toHaveCount(2);
            await start(page).click();
            await expect(page.locator('.free-game-app')).toHaveAttribute('data-screen', 'play');
        });

        test('the card of several opens the second step and the way back', async ({ page }) => {
            await openStored(page, { game, size: [1366, 641] });
            await option(page, 'mp-mode', 'together').click();
            await expect(page.locator('.setup-steps__path')).toBeVisible();
            await expect(start(page)).toBeHidden();
            await page.locator('[data-setup-next]').click();
            await at(page, 'match');
            await expect(start(page)).toBeVisible();
            await page.locator('[data-setup-back]').click();
            await at(page, 'who');
            await option(page, 'mp-mode', 'solo').click();
            await expect(start(page)).toBeVisible();
            expect((await stored(page, game)).count).toBe(1);
        });

        test('a returning match starts with one press from what was stored', async ({ page }) => {
            await openStored(page, { game, choice: MATCH, size: [1366, 641] });

            await at(page, 'match');
            await expect(input(page, 'mp-count', 4)).toBeChecked();
            await expect(input(page, 'mp-minutes', 2)).toBeChecked();
            await start(page).click();
            await expect(page.locator('.match-panel__name')).toHaveText(NAMES);
        });

        test('a choice is stored in the shape it always had', async ({ page }) => {
            await openStored(page, { game, size: [1366, 641] });
            await chooseMatch(page, { players: 3, minutes: 5 });
            await page.locator('#mp-name-3').fill('Vali');

            expect(await stored(page, game)).toEqual({ count: 3, minutes: 5, names: ['', '', 'Vali', ''] });
            await expect(page.locator('[data-mp-name-row]:not([hidden])')).toHaveCount(3);
        });

        test('a match the screen refuses opens the first step alone, says why and can start', async ({ page }) => {
            await openStored(page, { game, choice: MATCH, size: [320, 568] });

            await at(page, 'who');
            await expect(input(page, 'mp-mode', 'solo')).toBeChecked();
            await expect(input(page, 'mp-mode', 'together')).toBeDisabled();
            await expect(page.locator('[data-mp-too-small]')).toBeVisible();
            await expect(start(page)).toBeEnabled();
            expect((await stored(page, game)).count).toBe(4);
        });

        test('the reason of a closed card is read on the card without scrolling', async ({ page }) => {
            test.setTimeout(150_000);

            for (const [reason, settings] of [['[data-mp-too-small]', {}], ['.boards-mode__line a', PLUS_ONLY]]) {
                for (const locale of LOCALES) {
                    const visitor = await page.context().browser().newPage();
                    await openStored(visitor, { game, locale, size: [320, 568], settings });
                    const line = visitor.locator('.boards-mode', { has: input(visitor, 'mp-mode', 'together') }).locator(reason);

                    await expect(line).toBeVisible();
                    expect(await line.evaluate((node) => {
                        const { left, bottom, width, height } = node.getBoundingClientRect();
                        const view = document.querySelector('[data-setup-scroll]').getBoundingClientRect();

                        return bottom <= view.bottom && (! node.matches('a') || node.contains(document.elementFromPoint(left + width / 2, bottom - height / 2)));
                    }), `${reason}, ${locale}`).toBe(true);
                    await expect(visitor.locator('[data-mp-together-line]:visible')).toHaveCount(0);
                    await visitor.close();
                }
            }
        });

        for (const [size, shrunk, players] of [[[390, 844], 508, 2], [[360, 640], 380, 2], [[412, 915], 575, 2], [[1280, 800], 440, 4], [[1024, 768], 420, 4]]) {
            test(`the keyboard of a phone takes no player away, ${size.join('x')}`, async ({ page }) => {
                const words = async () => {
                    await new Promise((resolve) => { setTimeout(resolve, 200); });

                    return [];
                };
                const keyboard = (shown) => resize(page, [size[0], shown ? shrunk : size[1]]);
                const whole = async () => {
                    await at(page, 'match');
                    await expect(input(page, 'mp-count', players)).toBeChecked();
                };
                await openStored(page, { game, choice: { count: players, minutes: 2, names: ['', '', '', ''] }, size, answer: { '/bad-words': words } });
                await page.locator('#mp-name-1').click();
                await keyboard(true);
                await whole();
                await keyboard(false);
                await whole();
                await keyboard(true);
                await page.locator('#mp-name-1').blur();
                await page.clock.runFor(400);
                await whole();
                await keyboard(false);
                await whole();

                await page.locator('#mp-name-1').click();
                await keyboard(true);
                await page.locator('#mp-name-1').fill('Ali');
                await start(page).click();
                await expect(page.locator('.match-panel')).toHaveCount(players);
                await keyboard(false);
                await expect(page.locator('#mp-stage')).not.toHaveAttribute('data-waiting', '');
                await expect(page.locator('.match-panel__name').first()).toHaveText('Ali');
                await expect(page.locator('.match-board').first()).toBeVisible();
            });
        }

        test('a start that waits for the words keeps its players when the room is lost, and says so', async ({ page }) => {
            let answer = null;
            const words = () => new Promise((resolve) => { answer = () => resolve([]); });
            await openStored(page, { game, choice: { count: 2, minutes: 2, names: ['', '', '', ''] }, size: [390, 844], answer: { '/bad-words': words } });
            await start(page).click();
            await expect.poll(() => answer !== null).toBe(true);
            await resize(page, [320, 480]);
            await at(page, 'who');
            answer();
            await expect(page.locator('.match-panel')).toHaveCount(2);
            await expect(page.locator('.match-wait')).toBeVisible();
            await resize(page, [390, 844]);
            await expect(page.locator('.match-wait')).toBeHidden();
        });

        test('a start that waits for the words is busy, and a second press does nothing', async ({ page }) => {
            const { requests, answerWords } = await pressAndWait(page, game);
            await expect(start(page)).toHaveAttribute('aria-busy', 'true');
            await expect(start(page).locator('svg')).toHaveCSS('animation-name', 'game-restart-busy');
            await start(page).click();
            await expect(page.locator('.match-panel')).toHaveCount(0);
            await answerWords();
            await expect(page.locator('.match-panel')).toHaveCount(2);
            await expect(start(page)).not.toHaveAttribute('aria-busy');
            expect(requests.filter(({ path }) => path.endsWith('/analytics'))).toHaveLength(1);
        });

        test('going back drops the match that waits, and it can be started again', async ({ page }) => {
            const { answerWords } = await pressAndWait(page, game);
            await page.locator('[data-setup-back]').click();
            await page.locator('[data-setup-next]').click();
            await expect(start(page)).not.toHaveAttribute('aria-busy');
            await answerWords();
            await expect(page.locator('.match-panel')).toHaveCount(0);
            await expect(page.locator('.free-game-app')).toHaveAttribute('data-screen', 'settings');
            await start(page).click();
            await expect(page.locator('.match-panel')).toHaveCount(2);
        });

        for (const [way, leave] of [
            ['chosen after going back', async (page) => {
                await page.locator('[data-setup-back]').click();
                await option(page, 'mp-mode', 'solo').click();
            }],
            ['left alone by a lost room', async (page) => resize(page, [320, 480])],
        ]) {
            test(`no match opens over a round of one player ${way}`, async ({ page }) => {
                const { answerWords } = await pressAndWait(page, game);
                await leave(page);
                await at(page, 'who');
                await start(page).click();
                await expect(page.locator('.free-game-app')).toHaveAttribute('data-screen', 'play');
                await answerWords();
                await expect(page.locator('.match-panel')).toHaveCount(0);
                await expect(page.locator('.free-game-app')).toHaveAttribute('data-screen', 'play');
            });
        }

        test('a choice changed while the match waits drops it, and the next start uses the new one', async ({ page }) => {
            const { answerWords } = await pressAndWait(page, game);
            await option(page, 'mp-minutes', 1).click();
            await expect(start(page)).not.toHaveAttribute('aria-busy');
            await answerWords();
            await expect(page.locator('.match-panel')).toHaveCount(0);
            await start(page).click();
            await expect(page.locator('.match-panel')).toHaveCount(2);
            expect(await stored(page, game)).toMatchObject({ count: 2, minutes: 1 });
        });

        test('a round of one player that fails late leaves the name being typed alone', async ({ page }) => {
            const waiting = [];
            const rounds = () => new Promise((resolve) => { waiting.push(() => resolve({ status: 503, body: { ok: false } })); });
            await openStored(page, { game, size: [1366, 641], answer: { '/rounds': rounds } });
            await start(page).click();
            await expect.poll(() => waiting.length).toBe(1);
            await chooseMatch(page);
            await page.locator('#mp-name-1').click();
            await page.keyboard.type('Ada');
            waiting[0]();
            await expect.poll(async () => {
                await page.clock.runFor(1000);

                return waiting.length;
            }).toBe(2);
            waiting[1]();
            await expect(start(page)).not.toHaveAttribute('aria-busy');
            await page.keyboard.type(' Bek');
            await expect(page.locator('#mp-name-1')).toHaveValue('Ada Bek');
            await expect(page.locator('.match-panel')).toHaveCount(0);
        });

        test('a second start with new choices is the one match that opens', async ({ page }) => {
            const { requests, answerWords } = await pressAndWait(page, game);
            await option(page, 'mp-minutes', 1).click();
            await start(page).click();
            await answerWords();
            await expect(page.locator('.match-panel')).toHaveCount(2);
            await expect(page.locator('.match-strip__clock > span:last-child')).toHaveText(/^(1:00|0:5\d)$/);
            expect(requests.filter(({ path }) => path.endsWith('/analytics'))).toHaveLength(1);
        });

        test('a match does not wait for words that never come', async ({ page }) => {
            const { requests } = await openStored(page, { game, choice: MATCH_OF_TWO, size: [390, 844], answer: { '/bad-words': () => new Promise(() => {}) } });
            await start(page).click();
            await expect.poll(() => requests.some(({ path }) => path.endsWith('/bad-words'))).toBe(true);
            await page.clock.runFor(7000);
            await expect(page.locator('.match-panel')).toHaveCount(0);
            await page.clock.runFor(1500);
            await expect(page.locator('.match-panel')).toHaveCount(2);
        });

        const soloOnItsWay = async (page) => {
            const waiting = [];
            const rounds = () => new Promise((resolve) => { waiting.push(resolve); });
            await openStored(page, { game, size: [1366, 641], answer: { '/rounds': rounds } });
            await start(page).click();
            await expect.poll(() => waiting.length).toBe(1);
            await expect(start(page)).toHaveAttribute('aria-busy', 'true');
            await chooseMatch(page);
            await expect(start(page)).not.toHaveAttribute('aria-busy');
            await expect(start(page)).toBeEnabled();

            return waiting;
        };
        const answerRound = async (page, resolve, reply) => {
            const answered = page.waitForResponse((response) => response.url().endsWith('/rounds'));
            resolve(reply);
            await (await answered).finished();
            await page.clock.runFor(500);
        };

        test('a chosen match drops the round of one player that is on its way', async ({ page }) => {
            const [resolve] = await soloOnItsWay(page);
            await start(page).click();
            await expect(page.locator('.match-panel')).toHaveCount(2);
            await answerRound(page, resolve, { ok: true, round_token: 'round' });
            await expect(page.locator('.free-game-app')).toHaveAttribute('data-screen', 'multiplayer');
            await expect(page.locator('.match-panel')).toHaveCount(2);
        });

        test('a match started after the room came back drops the round of one player that is on its way', async ({ page }) => {
            const waiting = [];
            const rounds = () => new Promise((resolve) => { waiting.push(resolve); });
            await openStored(page, { game, choice: MATCH_OF_TWO, size: [320, 480], answer: { '/rounds': rounds } });
            await at(page, 'who');
            await start(page).click();
            await expect.poll(() => waiting.length).toBe(1);
            await resize(page, [390, 844]);
            await page.locator('[data-setup-next]').click();
            await start(page).click();
            await expect(page.locator('.match-panel')).toHaveCount(2);
            await answerRound(page, waiting[0], { ok: true, round_token: 'round' });
            await expect(page.locator('.free-game-app')).toHaveAttribute('data-screen', 'multiplayer');
            await expect(page.locator('.match-panel')).toHaveCount(2);
        });

        test('a name refused for a dropped round opens no window over the names of the match', async ({ page }) => {
            const [resolve] = await soloOnItsWay(page);
            await page.locator('#mp-name-1').click();
            await page.keyboard.type('Ada');
            await answerRound(page, resolve, { status: 422, body: { ok: false, error: 'Username contains forbidden words' } });
            await page.keyboard.type(' Bek');
            await expect(page.locator('#mp-name-1')).toHaveValue('Ada Bek');
            await expect(page.locator('#mp-name-1')).toBeFocused();
        });

        test('a round of one player started again after a dropped one opens with its own answer', async ({ page }) => {
            const waiting = await soloOnItsWay(page);
            await page.locator('[data-setup-back]').click();
            await option(page, 'mp-mode', 'solo').click();
            await start(page).click();
            await expect.poll(() => waiting.length).toBe(2);
            await answerRound(page, waiting[0], { ok: true, round_token: 'first' });
            await expect(start(page)).toHaveAttribute('aria-busy', 'true');
            await expect(page.locator('.free-game-app')).toHaveAttribute('data-screen', 'settings');
            await answerRound(page, waiting[1], { ok: true, round_token: 'second' });
            await expect(page.locator('.free-game-app')).toHaveAttribute('data-screen', 'play');
        });

        test('a room lost for good and found again gives back the step and the count', async ({ page }) => {
            await openStored(page, { game, choice: MATCH, size: [1366, 641] });
            await page.locator('#mp-name-1').click();
            await resize(page, [1366, 240]);
            await page.locator('#mp-name-1').blur();
            await page.clock.runFor(1100);
            await at(page, 'who');
            await resize(page, [1366, 641]);
            await at(page, 'match');
            await expect(input(page, 'mp-count', 4)).toBeChecked();
        });

        test('the sentence about a refused name is in sight at every size', async ({ page }) => {
            await openStored(page, { game, answer: { '/bad-words': ['yomon'] }, choice: { count: 2, minutes: 2, names: ['Ada', 'yomon', '', ''] }, size: [360, 640] });

            for (const size of SIZES.slice(1)) {
                await resize(page, size);
                await page.locator('[data-setup-scroll]').evaluate((node) => { node.scrollTop = 0; });
                await start(page).click();
                await expect(page.locator('#mp-name-error-2')).toBeVisible();
                await expect.poll(() => page.locator('#mp-name-error-2').evaluate((node) => {
                    const { top, bottom } = node.getBoundingClientRect();
                    const view = document.querySelector('[data-setup-scroll]').getBoundingClientRect();

                    return top >= view.top && bottom <= view.bottom && scrollY === 0;
                }), { message: size.join('x'), timeout: 3000 }).toBe(true);
                await page.locator('#mp-name-2').blur();
            }
        });

        test('three and four are refused on a phone and come back on a large screen', async ({ page }) => {
            await openStored(page, { game, choice: MATCH, size: [390, 844] });

            await expect(input(page, 'mp-count', 2)).toBeChecked();
            await expect(input(page, 'mp-count', 3)).toBeDisabled();
            await expect(input(page, 'mp-count', 4)).toBeDisabled();
            await expect(page.locator('[data-mp-small]')).toBeVisible();
            await resize(page, [1366, 641]);
            await expect(input(page, 'mp-count', 4)).toBeChecked();
            await expect(page.locator('[data-mp-small]')).toBeHidden();
        });

        test('where three fit and four do not, no sentence speaks of two', async ({ page }) => {
            await openStored(page, { game, choice: { ...MATCH, count: 3 }, size: [700, 560] });

            await expect(input(page, 'mp-count', 3)).toBeChecked();
            await expect(input(page, 'mp-count', 4)).toBeDisabled();
            await expect(page.locator('[data-mp-small]')).toBeHidden();
        });

        test('a match kept for a plan is closed with its sentence and its link', async ({ page }) => {
            test.setTimeout(150_000);

            for (const size of [[320, 568], [568, 320], [1366, 641]]) {
                const visitor = await page.context().browser().newPage();
                await openStored(visitor, { game, choice: MATCH, size, settings: PLUS_ONLY });

                await at(visitor, 'who');
                await expect(input(visitor, 'mp-mode', 'solo')).toBeChecked();
                await expect(input(visitor, 'mp-mode', 'together')).toBeDisabled();
                await expect(visitor.locator('.boards-mode__line a')).toHaveAttribute('href', '/uz/pricing');
                await expect(visitor.locator('.setup-steps__path')).toBeHidden();
                await expect(visitor.locator('#mp-stage, #mp-stop, #mp-scores, [data-setup-step="match"]')).toHaveCount(0);
                expect(await troubles(visitor), size.join('x')).toEqual([]);
                await start(visitor).click();
                await expect(visitor.locator('.free-game-app')).toHaveAttribute('data-screen', 'play');
                await visitor.close();
            }
        });

        test('refused names are marked at their fields and the first one gets the focus', async ({ page }) => {
            await openStored(page, { game, size: [1366, 641], answer: { '/bad-words': ['yomon'] } });
            await chooseMatch(page);
            await page.locator('#mp-name-1').fill('Ada');
            await page.locator('#mp-name-2').fill('yomon');
            await start(page).click();

            await expect(page.locator('#mp-name-2')).toHaveAttribute('aria-invalid', 'true');
            await expect(page.locator('#mp-name-2')).toBeFocused();
            await expect(page.locator('#mp-name-error-2')).toBeVisible();
            await expect(page.locator('#mp-name-error-1')).toBeHidden();
            await expect(page.locator('.match-panel')).toHaveCount(0);
            await page.locator('#mp-name-2').fill('Bek');
            await expect(page.locator('#mp-name-error-2')).toBeHidden();
            await start(page).click();
            await expect(page.locator('.match-panel')).toHaveCount(2);
        });

        test('a visitor without a name is asked for it and not stopped by a dead button', async ({ page }) => {
            await openStored(page, {
                game,
                edit: (html) => html.replace('<head>', '<head><script>localStorage.removeItem("edugames:free-games:player-name")</script>'),
            });
            await expect(start(page)).toBeEnabled();
            await start(page).click();
            await expect(page.locator('#name-modal')).toHaveClass(/is-open/);
        });
    });
}
