import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { gzipSync } from 'node:zlib';
import { expect, test } from '@playwright/test';
import { openGame } from './support/game-pages.mjs';
import { board, frames, middle, openBoard, playAll, press, rects, seenRects, sized, start, stubCheck, top, topId, trays } from './support/grouping-page.mjs';
import { BUILD_DIR } from './support/play-page.mjs';

const ROUND_SIZES = [[1440, 900], [1280, 640], [768, 1024], [390, 844], [320, 568], [740, 360]];
const EDGE_SIZES = [[768, 820], [780, 840], [820, 860], [861, 820], [860, 820], [1250, 800], [1251, 800], [1340, 800]];
const TEAM_SIZES = [[1024, 600], [1366, 641], [1920, 969]];
const TEAMS = { check: 'now', time: 0, hearts: 0, teams: 2 };

const watchShift = (page) => page.evaluate(() => {
    window.shift = 0;
    new PerformanceObserver((list) => list.getEntries().forEach((entry) => {
        if (document.querySelector('.game-result:not([hidden])')) return;

        window.shift += entry.value;
    })).observe({ type: 'layout-shift', buffered: false });
});

const shift = async (page) => {
    await frames(page, 4);

    return page.evaluate(() => window.shift);
};

const sameTiles = async (page, groups, drops, teams = [1]) => {
    const before = await rects(page);
    const seen = await seenRects(page);

    for (let index = 0; index < drops; index += 1) {
        for (const team of teams) await press(page, groups, { team, right: index % 4 !== 3 });
        await page.waitForTimeout(index % 3 === 0 ? 320 : 60);
        expect(await rects(page), `after drop ${index + 1}`).toEqual(before);
    }

    await page.waitForTimeout(900);
    expect(await seenRects(page)).toEqual(seen);
};

for (const [width, height] of ROUND_SIZES) {
    test(`trays and deck stay where they are and nothing shifts in a round at ${width}x${height}`, async ({ page }) => {
        test.setTimeout(120000);
        await page.setViewportSize({ width, height });

        for (const groups of [2, 3, 4, 6, 8]) {
            await openBoard(page, sized(groups, 14));
            await stubCheck(page, groups);
            await start(page);
            await watchShift(page);
            await sameTiles(page, groups, 12);
            await playAll(page, groups);
            await page.waitForTimeout(500);
            expect(await shift(page), `${groups} groups`).toBeLessThanOrEqual(0.02);
            await page.unrouteAll({ behavior: 'ignoreErrors' });
        }
    });
}

for (const [width, height] of TEAM_SIZES) {
    test(`two boards stay where they are and nothing shifts at ${width}x${height}`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        await openBoard(page, sized(4, 14), { rules: TEAMS });
        await stubCheck(page, 4);
        await start(page);
        await watchShift(page);
        await sameTiles(page, 4, 12, [1, 2]);
        expect(await shift(page)).toBeLessThanOrEqual(0.02);
    });
}

test('after the outer size has settled no size is written for 120 frames @engines', async ({ page }) => {
    test.setTimeout(180000);

    for (const [notice, check] of [[false, 'end'], [true, 'now']]) {
        await openBoard(page, sized(4, 14), { notice, rules: { check, time: 0, hearts: 0, teams: 1 } });

        for (const [width, height] of [...ROUND_SIZES, ...EDGE_SIZES]) {
            await page.setViewportSize({ width, height });
            await frames(page, 6);

            const writes = await page.evaluate(() => new Promise((resolve) => {
                const seen = [];
                const watcher = new MutationObserver((list) => seen.push(...list.map(({ target, attributeName }) => `${target.className} ${attributeName}`)));
                let left = 120;
                const step = () => {
                    left -= 1;
                    if (left > 0) return requestAnimationFrame(step);
                    watcher.disconnect();

                    return resolve(seen);
                };

                watcher.observe(document.getElementById('groupingGame'), { attributes: true, subtree: true, attributeFilter: ['style', 'class', 'data-dock', 'data-shape'] });
                step();
            }));

            expect(writes, `${width}x${height} ${check} notice ${notice}`).toEqual([]);
        }

        await page.unrouteAll({ behavior: 'ignoreErrors' });
    }
});

test('while a card is held only its own transform is written', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 640 });
    await openBoard(page, sized(8, 14));
    await start(page);

    const [x, y] = await middle(top(page));

    await page.mouse.move(x, y);
    await page.mouse.down();
    await page.mouse.move(x + 6, y + 2);
    await frames(page, 3);
    await page.evaluate(() => {
        window.writes = [];
        window.watcher = new MutationObserver((list) => window.writes.push(...list.map(({ target, type }) => `${target.className.split(' ')[0]} ${type}`)));
        window.watcher.observe(document.querySelector('.gg-stage'), { attributes: true, subtree: true, childList: true });
    });
    for (let index = 1; index <= 30; index += 1) await page.mouse.move(x + 6 + index, y + 2 + index % 5);
    await frames(page, 3);

    expect([...new Set(await page.evaluate(() => window.writes))]).toEqual(['gg-card attributes']);
    await page.mouse.up();
});

test('a held card follows smoothly over the moving ground on a processor six times slower', async ({ page }) => {
    test.setTimeout(150000);
    await openGame(page, { game: 'grouping', size: [1280, 640], answer: { '/plays': { ok: true } } });
    await expect(page.locator('canvas').first()).toBeAttached();
    await start(page);
    await page.waitForTimeout(600);

    const client = await page.context().newCDPSession(page);
    const [x, y] = await middle(top(page));

    await client.send('Emulation.setCPUThrottlingRate', { rate: 6 });
    await page.mouse.move(x, y);
    await page.mouse.down();
    await page.evaluate(() => {
        window.long = [];
        new PerformanceObserver((list) => window.long.push(...list.getEntries().map(({ duration }) => duration))).observe({ type: 'longtask' });
        window.beats = [];

        const beat = (at) => {
            window.beats.push(at);
            window.beating = requestAnimationFrame(beat);
        };

        window.beating = requestAnimationFrame(beat);
    });

    const until = Date.now() + 3000;

    for (let index = 0; Date.now() < until; index += 1) {
        await page.mouse.move(x + Math.sin(index / 12) * 320, y + Math.cos(index / 17) * 120);
    }

    const { gaps, long } = await page.evaluate(() => {
        cancelAnimationFrame(window.beating);

        return { gaps: window.beats.slice(1).map((at, index) => at - window.beats[index]).sort((a, b) => a - b), long: window.long };
    });
    const slow = gaps[Math.floor(gaps.length * 0.95)];

    test.info().annotations.push({ type: 'frames', description: `${gaps.length} frames, p95 ${slow.toFixed(1)} ms, longest ${gaps.at(-1).toFixed(1)} ms, long tasks ${long.length}` });
    expect(gaps.length).toBeGreaterThan(100);
    expect(slow).toBeLessThanOrEqual(20);
    expect(gaps.at(-1)).toBeLessThanOrEqual(50);
    await page.mouse.up();
});

test('the next card can be taken within 60 ms after the last one left', async ({ page }) => {
    await openBoard(page, sized(2, 14));
    await stubCheck(page, 2);
    await start(page);

    const waits = await page.evaluate(async () => {
        const found = [];

        for (let index = 0; index < 6; index += 1) {
            const first = document.querySelector('.gg-card[data-pos="0"]').dataset.id;
            const from = performance.now();

            document.querySelector('.gg-tray').click();

            await new Promise((resolve) => {
                const look = () => {
                    const card = document.querySelector('.gg-card[data-pos="0"]');

                    if (card && card.dataset.id !== first && ! card.inert) resolve();
                    else requestAnimationFrame(look);
                };

                look();
            });
            found.push(performance.now() - from);
            await new Promise((resolve) => setTimeout(resolve, 40));
        }

        return found;
    });

    test.info().annotations.push({ type: 'next card', description: waits.map((wait) => wait.toFixed(1)).join(', ') });
    expect(Math.max(...waits)).toBeLessThanOrEqual(60);
});

test('cards sent one every 60 ms all land and none is lost @engines', async ({ page }) => {
    await openBoard(page, sized(2, 15));

    const requests = await stubCheck(page, 2);

    await start(page);
    await page.evaluate(() => new Promise((resolve) => {
        const timer = setInterval(() => {
            const card = document.querySelector('.gg-card[data-pos="0"]');

            if (! card) {
                clearInterval(timer);
                resolve();

                return;
            }

            document.querySelectorAll('.gg-tray')[(Number(card.dataset.id) - 200) % 2].click();
        }, 60);
    }));
    await expect(page.locator('#resultWindow')).toBeVisible();
    expect(requests).toHaveLength(15);
    expect(new Set(requests.map(({ body }) => body.element_id)).size).toBe(15);
});

test('never more than four cards of the deck are in the page', async ({ page }) => {
    await openBoard(page, sized(2, 15));
    await stubCheck(page, 2);
    await start(page);
    await page.waitForTimeout(300);

    for (let index = 0; index < 6; index += 1) {
        expect(await page.locator('.gg-card:not([data-pos="flying"], [data-pos="out"])').count()).toBeLessThanOrEqual(4);
        await press(page, 2);
        await page.waitForTimeout(100);
    }
});

test('scripts and styles of the first load stay within the limit before packing', () => {
    const manifest = JSON.parse(readFileSync(path.join(BUILD_DIR, 'manifest.json'), 'utf8'));
    const entry = 'resources/js/grouping-game.js';
    const { css } = manifest[entry];
    const reach = (key, seen = new Set()) => {
        if (! seen.has(key)) {
            seen.add(key);
            manifest[key].imports?.forEach((next) => reach(next, seen));
        }

        return seen;
    };
    const others = new Set(Object.keys(manifest).filter((key) => manifest[key].isEntry && key !== entry).flatMap((key) => [...reach(key)]));
    const scripts = [...reach(entry)].filter((key) => ! others.has(key)).map((key) => manifest[key].file);
    const own = css.filter((name) => name.includes('grouping-game'));
    const files = [...scripts, ...own].map((name) => path.join(BUILD_DIR, name));

    expect(scripts).toContain(manifest[entry].file);

    expect(files.every((name) => existsSync(name))).toBe(true);

    const raw = files.reduce((sum, name) => sum + statSync(name).size, 0);
    const packed = files.reduce((sum, name) => sum + gzipSync(readFileSync(name)).length, 0);

    test.info().annotations.push({ type: 'bytes', description: `${raw} raw, ${packed} gzip` });
    expect(raw).toBeLessThanOrEqual(103089);
});
