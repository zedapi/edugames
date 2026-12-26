import { expect, test } from '@playwright/test';
import { awaitMatchResult, openFreeGame } from './support/free-game-round.mjs';
import { gamePages } from './support/game-pages.mjs';

const GAMES = ['colors', 'memory'];
const SIZES = [
    [320, 568], [360, 640], [390, 664], [390, 844], [568, 320], [740, 360],
    [844, 390], [820, 1180], [1366, 641], [1504, 725], [1920, 953],
];
const WIDE = [[820, 1180], [1366, 641], [1504, 725], [1920, 953]];
const TURNED = [[568, 320], [740, 360], [844, 390]];
const TOO_SMALL = [480, 260];
const NAMES = {
    uz: ['Gulchehra Yo\'ldoshev', 'Muhammadyusuf Alijon', 'Shahzoda Mirzajonova', 'Abdulhamid Rahmatull'],
    ru: ['Маргарита Преображен', 'Владислав Христофоро', 'Александра Константи', 'Максимилиан Рождеств'],
    de: ['Wilhelmine Oberhause', 'Christopher Weißmüll', 'Maximilian Schwarzen', 'Annemarie Großkreutz'],
};

const app = (page) => page.locator('.free-game-app');
const panel = (page, seat) => page.locator('.match-panel').nth(seat);
const clock = (page) => page.locator('.match-strip__clock > span:last-child').textContent();
const seconds = async (page) => {
    const [minutes, rest] = (await clock(page)).split(':').map(Number);

    return minutes * 60 + rest;
};

const resize = async (page, [width, height]) => {
    await page.setViewportSize({ width, height });
    await page.waitForFunction(([wide]) => innerWidth === wide, [width]);
    await page.evaluate(() => new Promise((resolve) => { new ResizeObserver(resolve).observe(document.getElementById('mp-stage')); }));
    await page.clock.runFor(100);
};

const openMatch = async (page, { game, players = 2, minutes = 2, locale = 'uz', ...options }) => {
    await page.addInitScript(({ key, value }) => localStorage.setItem(key, value), {
        key: `edugames:free-games:${game}:multiplayer`,
        value: JSON.stringify({ count: players, minutes, names: NAMES[locale] }),
    });
    const opened = await openFreeGame(page, { game, locale, ...options });
    await page.locator('#ready-btn').click();
    await expect(page.locator('.match-panel')).toHaveCount(players);

    return opened;
};

const spot = (page, seat, right) => page.evaluate(({ at, wanted }) => {
    const board = document.querySelectorAll('.match-board')[at];
    const cells = [...board.children];
    const colour = (tile) => tile.style.getPropertyValue('--tile-color');
    const good = board.classList.contains('match-board--memory')
        ? cells.filter((card) => card.dataset.val !== '0' && card.dataset.look === '').sort((a, b) => a.dataset.val - b.dataset.val)[0]
        : cells.find((tile) => cells.filter((other) => colour(other) === colour(tile)).length === 1);
    const { left, top, width, height } = (wanted ? good : cells.find((cell) => cell !== good && (cell.dataset.val ?? '0') === '0')).getBoundingClientRect();

    return [left + width / 2, top + height / 2];
}, { at: seat, wanted: right });

const press = async (page, seat, right) => page.mouse.click(...await spot(page, seat, right));

const ready = (page, seat) => panel(page, seat).locator('.match-panel__ready').click();

const troubles = (page) => page.evaluate(() => {
    const found = [];
    const shown = (node) => node.getClientRects().length > 0;
    const box = (node) => node.getBoundingClientRect();
    const meet = (one, other) => one.left < other.right - 0.5 && other.left < one.right - 0.5 && one.top < other.bottom - 0.5 && other.top < one.bottom - 0.5;
    const all = (selector) => [...document.querySelectorAll(selector)].filter(shown);
    const uncovered = (node) => {
        const { left, top, width, height } = box(node);

        return node.contains(document.elementFromPoint(left + width / 2, top + height / 2));
    };
    const need = (selector, count, name) => {
        const nodes = all(selector);
        if (nodes.length !== count) found.push(`${nodes.length} of ${count} ${name} in sight`);
        nodes.forEach((node) => {
            const { left, top, right, bottom } = box(node);
            if (left < 0 || top < 0 || right > innerWidth || bottom > innerHeight) found.push(`${name} leaves the screen`);
            else if (! uncovered(node)) found.push(`${name} is covered`);
        });

        return nodes;
    };
    const players = document.querySelectorAll('.match-panel').length;
    const controls = need('.view-home-btn, .view-settings-btn', 2, 'home and gear');
    const panels = need('.match-panel', players, 'panel');
    const cells = need('.match-board > *', document.querySelectorAll('.match-board > *').length, 'cell');
    need('.match-strip__clock, #mp-countdown', 1, 'clock');
    need('.match-score__value', players, 'score');
    need('.match-panel__name', players, 'name');
    need('.match-panel__time', players, 'own time');
    const targets = [...need('#mp-stop', 1, 'stop'), ...all('.match-panel__ready')];

    cells.forEach((cell) => {
        const { width, height } = box(cell);
        if (width < 40 || height < 40) found.push(`a cell of ${width} by ${height}`);
    });
    targets.forEach((node) => {
        const { width, height } = box(node);
        if (width < 40 || height < 40) found.push(`${node.id || node.className} is small`);
        if (node.scrollWidth > node.clientWidth + 1) found.push(`${node.id || node.className} is cut`);
    });
    all('.match-panel__ready').filter((node) => box(node).height < 44 || box(node).width < 44).forEach(() => found.push('ready is under 44px'));
    panels.forEach((node, index) => {
        controls.filter((control) => meet(box(node), box(control))).forEach(() => found.push(`panel ${index + 1} lies under home and gear`));
        panels.slice(index + 1).filter((other) => meet(box(node), box(other))).forEach(() => found.push(`panel ${index + 1} meets another`));
        const parts = [...node.querySelectorAll('.match-panel__head > *')].filter(shown);
        parts.forEach((part, at) => {
            const { left, right } = box(part);
            if (left < box(node).left || right > box(node).right) found.push(`${part.className} leaves panel ${index + 1}`);
            parts.slice(at + 1).filter((other) => meet(box(part), box(other))).forEach((other) => found.push(`${part.className} meets ${other.className}`));
        });
    });
    const strip = all('.match-strip')[0];
    if (strip) {
        all('.match-strip .match-score__name').filter((node) => node.scrollWidth > node.clientWidth && node.clientWidth > 1).forEach((node) => found.push(`"${node.textContent}" is cut in the strip`));
        [...strip.children].filter(shown).filter((node) => box(node).right > box(strip).right || node.scrollWidth > node.clientWidth + 1).forEach((node) => found.push(`${node.className} leaves the strip`));
    }
    const logo = box(all('.game-play-topbar__brand')[0]);
    if (Math.abs(logo.left + logo.width / 2 - innerWidth / 2) > 20) found.push('the logo is off the middle');
    all('.game-play-topbar__action, .game-play-topbar .match-scores, #mp-countdown').filter((node) => meet(box(node), logo)).forEach((node) => found.push(`${node.id} meets the logo`));

    [...document.querySelectorAll('#mp-stage *, #mp-scores *')].filter((node) => shown(node) && ! node.closest('.sr-only')
        && [...node.childNodes].some((child) => child.nodeType === 3 && child.textContent.trim() !== ''))
        .filter((node) => parseFloat(getComputedStyle(node).fontSize) < 16).forEach((node) => found.push(`${node.className} is under 16px`));

    const shell = document.querySelector('.free-game-shell');
    if (document.documentElement.scrollHeight > innerHeight || document.documentElement.scrollWidth > innerWidth || shell.scrollHeight > shell.clientHeight) found.push('something scrolls');
    if (all('#cookieConsentBanner').length > 0) found.push('the cookie notice lies over the match');

    return [...new Set(found)];
});

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

for (const game of GAMES) {
    test.describe(`${game} match`, () => {
        for (const locale of ['uz', 'ru', 'de']) {
            for (const players of [2, 3, 4]) {
                test(`${players} players with long names are whole at every size, ${locale}`, async ({ page }) => {
                    const sizes = players === 2 ? SIZES.slice(1) : WIDE;
                    const { errors } = await openMatch(page, { game, players, locale, minutes: 5, size: [1366, 641], consent: locale === 'ru' ? 'none' : 'accepted' });

                    for (const size of sizes) {
                        await resize(page, size);
                        expect.soft(await troubles(page), size.join('x')).toEqual([]);
                    }

                    expect(errors).toEqual([]);
                });
            }
        }

        test('two players side by side in a nearly square window are whole', async ({ page }) => {
            await openMatch(page, { game, locale: 'ru', minutes: 5, size: [1366, 641] });

            for (const size of [[390, 508], [412, 560], [600, 640], [640, 700], [1024, 1000]]) {
                await resize(page, size);
                await expect(page.locator('#mp-stage')).not.toHaveAttribute('data-waiting', '');
                expect.soft(await troubles(page), size.join('x')).toEqual([]);
            }
        });

        test('three players on an upright tablet have boards no smaller than four', async ({ page }) => {
            const boards = {};

            for (const players of [3, 4]) {
                const visitor = await page.context().browser().newPage();
                await openMatch(visitor, { game, players, size: [820, 1180] });

                for (const size of [[820, 1180], [768, 1024]]) {
                    await resize(visitor, size);
                    expect(await troubles(visitor), size.join('x')).toEqual([]);
                    boards[`${players} at ${size}`] = await visitor.locator('.match-board').first().evaluate((node) => node.clientWidth);
                    if (players === 3) {
                        expect(await panel(visitor, 2).evaluate((node) => {
                            const { left, width } = node.getBoundingClientRect();

                            return Math.abs(left + width / 2 - innerWidth / 2);
                        })).toBeLessThan(2);
                    }
                }
                await visitor.close();
            }

            expect(boards['3 at 820,1180']).toBeGreaterThanOrEqual(boards['4 at 820,1180']);
            expect(boards['3 at 768,1024']).toBeGreaterThanOrEqual(boards['4 at 768,1024']);
        });

        test('the strip names whoever has room for it and numbers the rest', async ({ page }) => {
            await openMatch(page, { game, size: [390, 844] });
            const name = page.locator('.match-strip .match-score__name').first();

            await expect(page.locator('.match-strip')).toHaveAttribute('data-tight', '');
            await expect(name).toHaveText(NAMES.uz[0]);
            await expect(page.locator('.match-strip .match-seat').first()).toBeVisible();
            await expect(page.locator('.match-strip .match-score__value').first()).toBeVisible();
            await resize(page, [1366, 641]);
            await expect(page.locator('.match-strip')).not.toHaveAttribute('data-tight', '');
            expect((await name.boundingBox()).width).toBeGreaterThan(100);
        });

        test('every board is a group with the name of its player', async ({ page }) => {
            await openMatch(page, { game, players: 4, size: [1366, 641] });

            for (const name of NAMES.uz) {
                await expect(page.getByRole('group', { name, exact: true })).toHaveClass(/match-board/);
            }
        });

        for (const [width, height] of TURNED) {
            test(`turned to ${width}x${height} in mid-round it is played to its end`, async ({ page }) => {
                await openMatch(page, { game, minutes: 1, size: [height < 360 ? 360 : height, height < 360 ? 640 : width] });
                if (game === 'memory') await ready(page, 0);
                await press(page, 0, true);
                await page.clock.runFor(300);
                const numbers = await panel(page, 0).locator('[data-look="found"]').allTextContents();

                await resize(page, [width, height]);
                await expect(page.locator('#mp-stage')).not.toHaveAttribute('data-waiting', '');
                expect(await troubles(page)).toEqual([]);
                expect(await panel(page, 0).locator('[data-look="found"]').allTextContents()).toEqual(numbers);
                await press(page, 0, true);
                await page.clock.runFor(300);
                await expect(page.locator('#mp-scores .match-score__value')).toHaveText([game === 'memory' ? '10' : '20', '0']);

                await awaitMatchResult(page);
                await expect(page.locator('#mpResultWindow')).toHaveAttribute('data-tone', 'won');
                await expect(page.locator('#mp-ranking > li').first()).toContainText(NAMES.uz[0]);
            });
        }

        test('a stage too small covers the boards and stops every clock until it is turned back', async ({ page }) => {
            await openMatch(page, { game, size: [740, 360] });
            await page.clock.runFor(2000);
            const left = await seconds(page);
            const own = await panel(page, 0).locator('.match-panel__time').textContent();

            await resize(page, TOO_SMALL);
            await expect(page.locator('.match-wait')).toBeVisible();
            await expect(page.locator('.match-wait__text')).toContainText('telefonni avvalgi holatiga buring');
            await expect(page.locator('.match-board').first()).toBeHidden();
            expect(await page.locator('.match-grid').evaluate((node) => node.inert)).toBe(true);
            await page.clock.runFor(200_000);
            expect(await seconds(page)).toBe(left);
            await expect(page.locator('#mpResultWindow')).toBeHidden();

            await resize(page, [740, 360]);
            await expect(page.locator('.match-wait')).toBeHidden();
            await expect(page.locator('.match-board').first()).toBeVisible();
            expect(await panel(page, 0).locator('.match-panel__time').textContent()).toBe(own);
            await page.clock.runFor(2000);
            expect(left - await seconds(page)).toBeGreaterThanOrEqual(1);
        });

        test('the stop window opened and cancelled on a stage too small starts no clock', async ({ page }) => {
            await openMatch(page, { game, size: [740, 360] });
            await page.clock.runFor(2000);
            const left = await seconds(page);

            await resize(page, TOO_SMALL);
            await page.locator('#mp-stop').click();
            await page.locator('#mp-stop-modal [data-modal-close]').click();
            await expect(page.locator('#mp-stop-modal')).not.toHaveClass(/is-open/);
            await page.clock.runFor(30_000);
            expect(await seconds(page)).toBe(left);
            await expect(page.locator('.match-wait')).toBeVisible();

            await page.locator('#mp-stop').click();
            await resize(page, [740, 360]);
            await page.clock.runFor(30_000);
            expect(await seconds(page), 'the open window still holds the match').toBe(left);
            await page.locator('#mp-stop-modal [data-modal-close]').click();
            await page.clock.runFor(3000);
            expect(await seconds(page)).toBeLessThan(left);
        });

        test('a match is left from a stage too small, and the setup says what fits', async ({ page }) => {
            const { errors } = await openMatch(page, { game, size: [740, 360] });
            await resize(page, TOO_SMALL);
            await page.locator('#mp-stop').click();
            await page.locator('#mp-stop-confirm').click();

            await expect(app(page)).toHaveAttribute('data-screen', 'settings');
            await expect(page.locator('[data-setup-step="who"]')).toBeVisible();
            await expect(page.locator('input[name="mp-mode"][value="together"]')).toBeDisabled();
            await expect(page.locator('.match-panel')).toHaveCount(0);
            expect(errors).toEqual([]);
        });

        test('an unanswered cookie notice steps aside for the match and comes back with its end', async ({ page }) => {
            await openMatch(page, { game, minutes: 1, size: [390, 664], consent: 'none' });
            const notice = page.locator('#cookieConsentBanner');

            await expect(notice).toBeHidden();
            await expect(notice).toHaveAttribute('data-place', 'away');
            await awaitMatchResult(page);
            await expect(notice).not.toHaveAttribute('data-place', 'away');
            await page.locator('#mp-result-again').click();
            await expect(notice).toBeHidden();
            await expect(notice).toHaveAttribute('data-place', 'away');
            await page.locator('#mp-stop').click();
            await page.locator('#mp-stop-confirm').click();
            await expect(notice).toBeVisible();
        });

        test('a wrong press is told in words and holds only its own player', async ({ page }) => {
            await openMatch(page, { game, size: [1366, 641] });
            if (game === 'memory') {
                await ready(page, 0);
                await ready(page, 1);
            }
            await press(page, 0, false);

            await expect(panel(page, 0).locator('.match-panel__note')).toContainText('Xato');
            await expect(panel(page, 0).locator('.match-panel__note svg')).toBeVisible();
            await expect(panel(page, 1).locator('.match-panel__note')).toBeHidden();
            await press(page, 1, true);
            await page.clock.runFor(300);
            await expect(page.locator('.match-strip .match-score__value')).toHaveText(['0', game === 'memory' ? '5' : '10']);
            await page.clock.runFor(1500);
            await expect(panel(page, 0).locator('.match-panel__note')).toBeHidden();
        });

        test('a mouse press dragged off the boards and released outside does not cost the next one', async ({ page }) => {
            await openMatch(page, { game, size: [1366, 641] });
            if (game === 'memory') await ready(page, 1);
            const outside = [400, 10];
            expect(await page.evaluate((point) => document.elementFromPoint(...point).closest('#mp-stage'), outside)).toBeNull();

            await page.mouse.move(...await spot(page, 1, true));
            await page.mouse.down();
            await page.mouse.move(...outside);
            await page.mouse.up();
            await page.clock.runFor(300);
            await press(page, 1, true);
            await expect(page.locator('.match-strip .match-score__value')).toHaveText(['0', game === 'memory' ? '10' : '20']);
        });

        test.describe('on a touch screen', () => {
            test.use({ hasTouch: true });

            test('two players who press at the same moment both score', async ({ page }) => {
                await openMatch(page, { game, size: [1366, 641] });
                if (game === 'memory') {
                    await ready(page, 0);
                    await ready(page, 1);
                }
                const fingers = await page.context().newCDPSession(page);
                const touchPoints = [];

                for (const id of [0, 1]) {
                    const [x, y] = await spot(page, id, true);
                    touchPoints.push({ x, y, id });
                }

                await fingers.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints });
                await fingers.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
                const points = game === 'memory' ? '5' : '10';
                await expect(page.locator('.match-strip .match-score__value')).toHaveText([points, points]);
            });
        });
    });
}

test('the title in the strip stays whole when the scores gain a digit', async ({ page }) => {
    await openMatch(page, { game: 'memory', locale: 'de', minutes: 5, size: [800, 1180] });
    await page.evaluate(() => document.fonts.ready);
    const title = page.locator('.match-strip__title');
    const cut = () => title.evaluate((node) => node.scrollWidth > node.clientWidth);
    const scores = page.locator('.match-strip .match-score__value');
    expect(await cut()).toBe(false);

    for (const seat of [0, 1]) {
        await ready(page, seat);
        while (Number(await scores.nth(seat).textContent()) < 10) {
            await press(page, seat, true);
            await page.clock.runFor(300);
        }
    }
    await expect(scores).toHaveText(['10', '10']);
    expect(await cut()).toBe(false);
});

for (const [theme, ring, ground] of [['light', 'rgb(70, 95, 255)', [255, 255, 255]], ['dark', 'rgb(156, 185, 255)', [16, 24, 40]]]) {
    test(`the focus ring and the edge of a turned card stand out, ${theme}`, async ({ page }) => {
        await openMatch(page, { game: 'memory', size: [1366, 641], theme });
        await page.keyboard.press('Tab');
        await page.locator('.match-panel__ready').first().focus();
        await expect(page.locator('.match-panel__ready').first()).toHaveCSS('outline-color', ring);
        await expect(page.locator('.match-panel__ready').first()).toHaveCSS('outline-style', 'solid');

        expect(await page.locator('.match-card[data-val="0"]').first().evaluate((node, under) => {
            const light = (channels) => channels.slice(0, 3).map((value) => value / 255)
                .map((value) => (value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4))
                .reduce((sum, value, index) => sum + value * [0.2126, 0.7152, 0.0722][index], 0);
            const line = getComputedStyle(node).borderTopColor.match(/[\d.]+/g).map(Number);
            const [dark, bright] = [light(line), light(under)].sort((a, b) => a - b);

            return line.length === 3 ? (bright + 0.05) / (dark + 0.05) : 0;
        }, ground)).toBeGreaterThanOrEqual(3);
    });
}
