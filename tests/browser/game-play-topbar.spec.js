import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, fixturePage, fixturePageNames, playPage } from './support/play-page.mjs';

const ORIGIN = 'https://play-topbar-harness.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2', '.woff': 'font/woff' };

const HARNESS_VIEWS = ['true-false', 'match-pairs', 'jeopardy-play', 'tug-of-war', 'baraban'];
const VARIANT_VIEWS = {
    'baraban-guest': ['baraban', /@auth[\s\S]*?@endauth/g],
    'jeopardy-native': ['jeopardy-play', /@if \(! empty\(\$newBoardUrl\)\)[\s\S]*?@endif/g],
};
const VIEWS = [...HARNESS_VIEWS, ...Object.keys(VARIANT_VIEWS), ...fixturePageNames];

const LONG_COUNTERS = {
    'true-false': { '#timerValue': '12:45', '#currentRound': '118', '#totalRounds': '120', '#scoreValueMini': '12500' },
    'match-pairs': { '#mpTimerValue': '12:45', '#mpMatchesValue': '128 / 129', '#mpAccuracyValue': '100%' },
    'jeopardy-play': { '#chipAnswered': '120' },
    'tug-of-war': { '#leftScore': '128', '#rightScore': '96' },
    baraban: { '[data-correct-count]': '128', '[data-wrong-count]': '112', '[data-used-count]': '140', '[data-total-count]': '140' },
    'baraban-guest': { '[data-correct-count]': '128', '[data-wrong-count]': '112', '[data-used-count]': '140', '[data-total-count]': '140' },
    'jeopardy-native': { '#chipAnswered': '120' },
    grouping: { '[data-progress]': '100%', '[data-correct]': '128', '[data-mistakes]': '145', '[data-remaining]': '120' },
    'odd-one-out': { '#timerValue': '12:45', '#currentRound': '118', '#totalRounds': '120', '#scoreValueMini': '12500' },
    tickets: { '.game-play-topbar strong': '120' },
    'mental-arithmetic': { '#score-val': '12500', '#high-score-val': '98000' },
    colors: { '#level-val': '10', '#score-val': '12500', '#high-score-val': '98000' },
    memory: { '#level-val': '10', '#score-val': '12500', '#high-score-val': '98000' },
    flags: { '#correct-val': '200', '#total-val': '200', '#high-score-val': '200/200' },
    'online-quiz': {},
    'speed-reading': { '[x-text="remainingLabel"]': '12:45', '[x-text="markedCount"]': '128', '[x-text="errorCount"]': '112' },
};

const serve = (route) => {
    const url = new URL(route.request().url());

    if (url.origin !== ORIGIN) {
        return route.abort();
    }

    const view = url.pathname.slice(1);

    if (HARNESS_VIEWS.includes(view)) {
        return route.fulfill({ status: 200, contentType: 'text/html', body: playPage(view, '') });
    }

    if (VARIANT_VIEWS[view]) {
        const [source, drop] = VARIANT_VIEWS[view];

        return route.fulfill({ status: 200, contentType: 'text/html', body: playPage(source, '', { drop }) });
    }

    if (fixturePageNames.includes(view)) {
        return route.fulfill({ status: 200, contentType: 'text/html', body: fixturePage(view) });
    }

    const file = url.pathname.startsWith('/build/')
        ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
        : path.join(ROOT, 'public', url.pathname);

    if (existsSync(file) && statSync(file).isFile()) {
        return route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) });
    }

    return route.fulfill({ status: 404, body: '' });
};

async function open(page, view) {
    await page.context().route('**/*', serve);
    await page.goto(`${ORIGIN}/${view}`);
    await expect(page.locator('.game-play-topbar')).toBeVisible();
    await page.evaluate(() => document.fonts.ready);
}

const stage = (page, values) => page.evaluate((entries) => {
    for (const [selector, value] of Object.entries(entries)) {
        document.querySelectorAll(selector).forEach((node) => {
            node.textContent = value;
        });
    }
}, values);

const contract = () => {
    const bar = document.querySelector('.game-play-topbar');
    const box = bar.getBoundingClientRect();
    const brand = bar.querySelector('.game-play-topbar__brand').getBoundingClientRect();
    const shown = (node) => node.getClientRects().length > 0 && getComputedStyle(node).visibility !== 'hidden';
    const cells = [...bar.querySelectorAll('.game-play-topbar__start > *, .game-play-topbar__end > *, .game-play-topbar__group > *')].filter(shown);
    const controls = [...bar.querySelectorAll('button, a[href]')].filter(shown);
    const extent = (selector) => {
        const rects = [...bar.querySelectorAll(`${selector} *`)].filter(shown).map((node) => node.getBoundingClientRect()).filter((rect) => rect.width > 1);

        return rects.length ? { left: Math.min(...rects.map((rect) => rect.left)), right: Math.max(...rects.map((rect) => rect.right)) } : null;
    };
    const start = extent('.game-play-topbar__start');
    const end = extent('.game-play-topbar__end');

    return {
        height: box.height,
        headings: document.querySelectorAll('h1').length,
        offRow: cells.filter((node) => {
            const rect = node.getBoundingClientRect();

            return rect.top < box.top - 0.5 || rect.bottom > box.bottom + 0.5;
        }).map((node) => node.className || node.tagName),
        unnamed: controls.filter((node) => !(node.getAttribute('aria-label') || node.getAttribute('title') || node.textContent.trim())).map((node) => node.id || node.className),
        small: controls.filter((node) => {
            const rect = node.getBoundingClientRect();

            return rect.width < 40 || rect.height < 40;
        }).map((node) => node.id || node.className),
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        brandOffset: Math.abs(brand.left + brand.width / 2 - innerWidth / 2),
        startClearance: start ? brand.left - start.right : Infinity,
        endClearance: end ? end.left - brand.right : Infinity,
    };
};

const expectContract = (result, { centred = true } = {}) => {
    expect(result.height, 'one bar no taller than 64px below 1280px').toBeLessThanOrEqual(64);
    expect(result.offRow, 'every cell stays on the bar row').toEqual([]);
    expect(result.headings, 'one h1 per play screen').toBe(1);
    expect(result.unnamed, 'every bar control has a name').toEqual([]);
    expect(result.small, 'bar controls keep the 40px floor').toEqual([]);
    expect(result.overflow, 'no horizontal page scroll').toBeLessThanOrEqual(0);
    expect(result.startClearance, 'start cell clears the brand').toBeGreaterThanOrEqual(0);
    expect(result.endClearance, 'end cell clears the brand').toBeGreaterThanOrEqual(0);

    if (centred) {
        expect(result.brandOffset, 'brand within 20px of centre').toBeLessThanOrEqual(20);
    }
};

for (const width of [320, 360, 390, 768, 1024]) {
    test.describe(`play top bar at ${width}px`, () => {
        test.use({ viewport: { width, height: 800 }, hasTouch: width < 1024, isMobile: width < 1024 });

        for (const view of VIEWS) {
            test(`${view} keeps the shared bar contract with initial and long counters`, async ({ page }) => {
                await open(page, view);
                expectContract(await page.evaluate(contract));

                await stage(page, LONG_COUNTERS[view]);
                expectContract(await page.evaluate(contract), { centred: view.startsWith('baraban') && width <= 390 });
            });
        }
    });
}

for (const width of [320, 360, 390, 768]) {
    test.describe(`mental arithmetic play-screen bar at ${width}px`, () => {
        test.use({ viewport: { width, height: 800 }, hasTouch: true, isMobile: true });

        test('keeps the shared bar contract with the example counter and the score showing', async ({ page }) => {
            await open(page, 'mental-arithmetic');
            await page.evaluate(() => {
                document.querySelector('.free-game-app').dataset.screen = 'play';
                const counter = document.getElementById('ma-progress');
                counter.hidden = false;
                document.getElementById('ma-progress-value').textContent = '20/20';
                document.getElementById('score-val').textContent = '12500';
            });

            await expect(page.locator('#ma-progress')).toBeVisible();
            await expect(page.locator('#score-val')).toBeVisible();
            await expect(page.locator('#ma-record')).toBeHidden();
            expectContract(await page.evaluate(contract));
        });
    });
}

test.describe('signed-in and guarded bar actions', () => {
    test.use({ viewport: { width: 320, height: 800 }, hasTouch: true, isMobile: true });

    test('shows Rosters only to a signed-in teacher and New board only on a projected board', async ({ page }) => {
        await open(page, 'baraban');
        await expect(page.locator('.game-play-topbar #rosterManageBtn')).toHaveCount(1);
        await open(page, 'baraban-guest');
        await expect(page.locator('#rosterManageBtn, #tabGroupsBtn')).toHaveCount(0);
        await open(page, 'jeopardy-play');
        await expect(page.locator('.game-play-topbar [data-jeopardy-new-board]')).toHaveCount(1);
        await open(page, 'jeopardy-native');
        await expect(page.locator('[data-jeopardy-new-board]')).toHaveCount(0);
    });
});

for (const width of [320, 768]) {
    test.describe(`tug-of-war result state at ${width}px`, () => {
        test.use({ viewport: { width, height: 800 }, hasTouch: true, isMobile: true });

        test('20-character team names and the winner chips stay clear of the brand', async ({ page }) => {
            await open(page, 'tug-of-war');
            await page.evaluate(() => {
                document.querySelector('#leftTeamHeader').textContent = 'Bilimdonlar jamoasi1';
                document.querySelector('#rightTeamHeader').textContent = 'Superchempionlar2026';
                document.querySelector('#leftScore').textContent = '128';
                document.querySelector('#rightScore').textContent = '96';

                for (const side of ['left', 'right']) {
                    document.getElementById(`${side}ResultChip`).hidden = false;
                    document.getElementById(`${side}ResultText`).textContent = 'Winner';
                }
            });

            expectContract(await page.evaluate(contract), { centred: false });

            const names = await page.evaluate(() => ['leftTeamHeader', 'rightTeamHeader'].map((id) => document.getElementById(id).getBoundingClientRect().width));
            expect(Math.min(...names), 'both team names keep a visible width').toBeGreaterThanOrEqual(24);
            await expect(page.getByRole('img', { name: 'Winner', exact: true }), 'each winner chip is a named image').toHaveCount(2);
        });
    });
}

for (const [width, iconOnly] of [[641, true], [1024, true], [1280, false]]) {
    test.describe(`tug-of-war winner chip at ${width}px`, () => {
        test.use({ viewport: { width, height: 900 } });

        test(iconOnly ? 'shows the trophy alone' : 'shows the whole ru label', async ({ page }) => {
            await open(page, 'tug-of-war');
            const label = await page.evaluate(() => {
                const chip = document.getElementById('leftResultChip');
                chip.hidden = false;
                const text = document.getElementById('leftResultText');
                text.textContent = 'ПОБЕДИТЕЛЬ';

                return { display: getComputedStyle(text).display, clipped: text.scrollWidth > text.clientWidth + 1 };
            });

            if (iconOnly) {
                expect(label.display, 'the label is hidden, the chip is the named trophy').toBe('none');
            } else {
                expect(label.display).not.toBe('none');
                expect(label.clipped, 'the ru label is not cut').toBe(false);
            }
        });
    });
}

test.describe('tickets at 768px with Reset shown', () => {
    test.use({ viewport: { width: 768, height: 1024 }, hasTouch: true, isMobile: true });

    test('keeps the brand centred once a ticket is opened', async ({ page }) => {
        await open(page, 'tickets');
        await page.evaluate(() => document.querySelectorAll('.game-play-topbar [x-cloak]').forEach((node) => node.removeAttribute('x-cloak')));
        await stage(page, LONG_COUNTERS.tickets);
        expectContract(await page.evaluate(contract));
    });
});
