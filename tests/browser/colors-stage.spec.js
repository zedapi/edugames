import { expect, test } from '@playwright/test';
import { gamePages } from './support/game-pages.mjs';
import { awaitResult, openFreeGame, startRound, tapColor } from './support/free-game-round.mjs';
import { contrast, expectWholeBoard, freezeClock } from './support/board-stage.mjs';

const LARGEST_BOARD_LEVEL = 14;
const tiles = (page) => page.locator('#color-board .color-tile');
const banner = (page) => page.locator('#cookieConsentBanner');

const play = async (page, options = {}) => {
    const opened = await openFreeGame(page, { game: 'colors', ...options });
    await startRound(page);

    return opened;
};

const reach = async (page, level) => {
    for (let at = 1; at < level; at += 1) {
        await tapColor(page, true);
    }

    await expect(page.locator('#level-val')).toHaveText(String(level));
};

const oneViolationEndsTheRound = async (page) => {
    let patched = 0;
    await page.route('**/build/assets/entry-*.js', async (route) => {
        const answer = await fetchOwn(page, route);
        const strict = answer.replace(/\+=1\)>=4&&/g, () => {
            patched += 1;

            return '+=1)>=1&&';
        });
        await route.fulfill({ contentType: 'text/javascript', body: strict });
    });
    await page.reload();
    expect(patched, 'the count of violations is found in the build').toBe(1);
};

const fetchOwn = async (page, route) => {
    const { readFileSync } = await import('node:fs');
    const { BUILD_DIR } = await import('./support/play-page.mjs');

    return readFileSync(`${BUILD_DIR}/assets/${new URL(route.request().url()).pathname.split('/').at(-1)}`, 'utf8');
};

const lookOfTiles = (page) => page.evaluate(() => {
    const nodes = [...document.querySelectorAll('#color-board .color-tile')];
    const look = (node) => {
        const style = getComputedStyle(node);

        return [style.boxShadow, style.borderTopWidth, style.borderRadius, style.outlineStyle, style.transform, style.filter, style.opacity,
            style.transitionDuration, style.animationName, style.cursor, style.zIndex, node.className, node.attributes.length,
            Math.round(node.getBoundingClientRect().width)].join(' | ');
    };

    return { looks: [...new Set(nodes.map(look))], colours: new Set(nodes.map((node) => getComputedStyle(node).backgroundColor)).size };
});

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test.describe('colors played alone', () => {
    for (const locale of ['uz', 'ru', 'de']) {
        for (const consent of ['accepted', 'none']) {
            test(`the board of 81 is whole at every size, ${locale}, notice ${consent}`, async ({ page }) => {
                test.setTimeout(90_000);
                const { errors } = await play(page, { locale, consent });
                await expectWholeBoard(page, 'the first board');
                await reach(page, LARGEST_BOARD_LEVEL);
                await freezeClock(page);
                await expect(tiles(page)).toHaveCount(81);
                await expectWholeBoard(page, '81 tiles');

                await tapColor(page, false);
                await expect(page.locator('#restart-inline-btn')).toBeVisible();
                await expect(page.locator('#timer-display')).toBeHidden();
                await expectWholeBoard(page, 'before the result');
                expect(errors).toEqual([]);
            });
        }
    }

    test('25 levels count no violation, and the odd tile differs in nothing but its colour', async ({ page }) => {
        test.setTimeout(90_000);
        await openFreeGame(page, { game: 'colors' });
        await oneViolationEndsTheRound(page);
        await startRound(page);

        for (let level = 1; level <= 25; level += 1) {
            await expect(page.locator('#level-val')).toHaveText(String(level));
            const { looks, colours } = await lookOfTiles(page);
            expect(looks, `level ${level}`).toHaveLength(1);
            expect(colours).toBe(2);
            await page.mouse.move(5, 200);
            await page.clock.runFor(700);
            await tapColor(page, true);
        }

        await page.clock.runFor(700);
        await expect(page.locator('#level-val')).toHaveText('26');
        await expect(page.locator('#score-val')).toHaveText('250');
        await expect(page.locator('#restart-inline-btn')).toBeHidden();

        await tiles(page).first().evaluate((tile) => tile.classList.add('marked'));
        await page.clock.runFor(700);
        await expect(page.locator('#resultWindow')).toBeVisible();
    });

    test('a pointer over the odd tile changes nothing', async ({ page }) => {
        await play(page, { size: [1366, 641] });
        await page.clock.runFor(500);

        for (const tile of await tiles(page).all()) {
            await tile.hover();
            expect((await lookOfTiles(page)).looks).toHaveLength(1);
        }
    });

    for (const motion of ['no-preference', 'reduce']) {
        test(`the next board fades in as one piece, motion ${motion}`, async ({ page }) => {
            await page.addInitScript(() => {
                const { animate } = Element.prototype;
                window.__moves = [];
                Element.prototype.animate = function (frames, options) {
                    window.__moves.push({ on: this.className, frames, duration: options.duration });

                    return animate.call(this, frames, options);
                };
            });
            await openFreeGame(page, { game: 'colors' });
            await page.emulateMedia({ reducedMotion: motion });
            await startRound(page);
            await tapColor(page, true);
            const moves = (await page.evaluate(() => window.__moves)).filter(({ on }) => on.includes('color-board'));

            expect(await page.evaluate(() => [...document.querySelectorAll('#color-board .color-tile')].flatMap((tile) => tile.getAnimations()).length)).toBe(0);

            if (motion === 'reduce') {
                expect(moves).toEqual([]);

                return;
            }

            expect(moves).toHaveLength(2);
            moves.forEach(({ frames, duration }) => {
                expect(duration).toBeLessThanOrEqual(160);
                expect(new Set(frames.flatMap((frame) => Object.keys(frame)))).toEqual(new Set(['opacity']));
            });
        });
    }

    for (const theme of ['light', 'dark']) {
        test(`a wrong press rings the right tile, seen on every colour, ${theme}`, async ({ page }) => {
            await play(page, { theme });
            await reach(page, 5);
            await tapColor(page, false);
            const ring = await page.evaluate(() => {
                const nodes = [...document.querySelectorAll('#color-board .color-tile')];
                const colour = (node) => getComputedStyle(node).backgroundColor;
                const odd = nodes.find((node) => nodes.filter((other) => colour(other) === colour(node)).length === 1);
                const { outlineColor, outlineStyle, outlineWidth, boxShadow, zIndex } = getComputedStyle(odd);
                const box = odd.getBoundingClientRect();

                return {
                    inner: outlineColor, style: outlineStyle, width: parseFloat(outlineWidth), outer: boxShadow, above: Number(zIndex),
                    ringed: nodes.filter((node) => getComputedStyle(node).outlineStyle !== 'none').length,
                    stage: box.left - parseFloat(outlineWidth) * 2 >= 0,
                };
            });

            expect(ring).toMatchObject({ style: 'solid', ringed: 1, stage: true, above: 1 });
            expect(ring.width).toBeGreaterThanOrEqual(2.9);
            const outer = ring.outer.match(/rgba?\([^)]+\)/)[0];
            const spread = Number(ring.outer.match(/([\d.]+)px\s*$/)[1]);
            expect(spread - ring.width).toBeGreaterThanOrEqual(2.4);

            for (let red = 0; red <= 255; red += 51) {
                for (let green = 0; green <= 255; green += 51) {
                    for (let blue = 0; blue <= 255; blue += 51) {
                        const under = `rgb(${red}, ${green}, ${blue})`;
                        expect(Math.max(contrast(ring.inner, under), contrast(outer, under)), under).toBeGreaterThanOrEqual(3);
                    }
                }
            }
        });
    }

    test('time runs in the line, turns red for the last three seconds and gives its place to the restart', async ({ page }) => {
        await play(page);
        await freezeClock(page);
        const line = page.locator('#colors-line');
        const time = page.locator('#timer-display');
        const bar = () => page.locator('#timer-bar').evaluate((node) => parseFloat(node.style.width));

        while (Number(await time.textContent()) > 4) {
            const before = Number(await time.textContent());
            await expect(line).toHaveAttribute('data-tone', 'calm');
            expect(await bar()).toBeCloseTo(before * 5, 1);
            await page.clock.runFor(1000);
            await expect(time).toHaveText(String(before - 1));
        }

        await page.clock.runFor(1000);
        await expect(time).toHaveText('3');
        await expect(line).toHaveAttribute('data-tone', 'danger');
        const calm = await page.locator('#timer-bar').evaluate((node) => getComputedStyle(node).backgroundColor);
        expect(calm).toBe(await time.evaluate((node) => getComputedStyle(node).color));
        expect(await page.locator('#colors-stage').evaluate((stage) => stage.getAnimations({ subtree: true }).filter((move) => move.animationName).length), 'nothing blinks').toBe(0);

        await tapColor(page, true);
        await expect(time).toHaveText('4');
        await expect(line).toHaveAttribute('data-tone', 'calm');
        await page.clock.runFor(4000);
        await expect(time).toBeHidden();
        await expect(page.locator('#restart-inline-btn')).toBeVisible();

        await page.locator('#restart-inline-btn').click();
        await expect(time).toHaveText('20');
        await expect(line).toHaveAttribute('data-tone', 'calm');
        expect(await bar()).toBe(100);
        await expect(page.locator('#score-val')).toHaveText('0');
        await expect(tiles(page)).toHaveCount(4);
    });

    test('the cookie notice steps aside for the round and is released, unanswered, by the end window', async ({ page }) => {
        await openFreeGame(page, { game: 'colors', consent: 'none' });
        await expect(banner(page)).toBeVisible();
        await startRound(page);
        await expect(banner(page)).toBeHidden();
        await tapColor(page, false);
        await expect(banner(page)).toBeHidden();
        await expect(banner(page)).toHaveAttribute('data-place', 'away');
        await awaitResult(page);
        await expect(banner(page)).not.toHaveAttribute('data-place');
        expect(await page.evaluate(() => localStorage.getItem('edugames:cookie-consent'))).toBeNull();
        await page.locator('#result-restart-btn').click();
        await expect(page.locator('#resultWindow')).toBeHidden();
        await expect(banner(page)).toBeHidden();
    });

    test('a round that is refused brings the notice back with the setup', async ({ page }) => {
        let round = 0;
        await openFreeGame(page, { game: 'colors', consent: 'none', answer: { '/rounds': () => (round += 1) === 1 ? { ok: true, round_token: 'round' } : { status: 500, body: {} } } });
        await startRound(page);
        await tapColor(page, false);
        await page.locator('#restart-inline-btn').click();
        await expect.poll(async () => { await page.clock.runFor(2000); return page.locator('.free-game-app').getAttribute('data-screen'); }).toBe('settings');
        await expect(banner(page)).toBeVisible();
        await expect(page.locator('#start-notice')).toBeVisible();
    });

    test('a turned or resized screen goes on with the same round', async ({ page }) => {
        const { requests } = await play(page, { size: [390, 844] });
        await reach(page, 6);
        await freezeClock(page);
        const state = () => page.evaluate(() => [
            ...[...document.querySelectorAll('#color-board .color-tile')].map((tile) => getComputedStyle(tile).backgroundColor),
            ...['score-val', 'level-val', 'timer-display'].map((id) => document.getElementById(id).textContent),
        ].join());
        const before = await state();

        await expectWholeBoard(page, 'turned', [[844, 390], [390, 844], [1920, 953], [568, 320]]);
        expect(await state()).toBe(before);
        await tapColor(page, true);
        await expect(page.locator('#level-val')).toHaveText('7');
        expect(requests.filter(({ path }) => path.endsWith('/rounds'))).toHaveLength(1);
    });
});
