import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const BOARD_FIT_SCRIPT = path.resolve(HERE, '../../resources/js/lib/board-fit.js');
const MATCH_PAIRS_CSS = path.resolve(HERE, '../../resources/css/match-pairs.css');
const VIEW_CONTROLS_CSS = path.resolve(HERE, '../../resources/css/components/game-view-controls.css');
const PLAY_TOPBAR_CSS = path.resolve(HERE, '../../resources/css/components/game-play-topbar.css');

const ORIGIN = 'https://match-pairs-harness.test';
const TOPBAR_HEIGHT = 64;

// The board is the real markup under the real stylesheet; the bar above it is a spacer of
// the play topbar's own height, because what the fit reads from the page is the shell's
// top edge, not the bar itself.
const HARNESS_HTML = `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>match pairs board harness</title>
<link rel="stylesheet" href="/css/match-pairs.css">
<style>
  body { margin: 0; }
  /* The board animates its width by 180ms; a measurement taken mid-transition reads the
     width it is leaving, not the one it was fitted to. */
  *, *::before, *::after { transition: none !important; animation: none !important; }
  .harness-topbar { height: ${TOPBAR_HEIGHT}px; }
  .mp-card { background: #cfe3f5; border-radius: 1rem; }
</style>
</head>
<body>
<div class="harness-topbar"></div>
<main class="mp-shell"><section class="mp-stage"><div class="mp-board-shell">
  <div id="mpBoard" class="mp-board" role="group" aria-label="board"></div>
</div></section></main>
<script type="module" src="/boot.js"></script>
</body></html>`;

const BOOT_SCRIPT = `
import { isFlowRegime, measureBoardBox, resolveBoardFit } from '/lib/board-fit.js';

const board = document.getElementById('mpBoard');
const shell = document.querySelector('.mp-board-shell');

window.__harness = {
    cardFloor: undefined,
    measure() {
        return measureBoardBox(shell, window.getComputedStyle(board));
    },
    grow(height) {
        const filler = document.createElement('div');
        filler.style.height = height + 'px';
        document.body.appendChild(filler);
    },
    build(cardCount, cardFloor) {
        window.__harness.cardFloor = cardFloor;
        board.replaceChildren(...Array.from({ length: cardCount }, () => {
            const card = document.createElement('button');
            card.type = 'button';
            card.className = 'mp-card';
            return card;
        }));
        return window.__harness.fit(cardCount);
    },
    fit(cardCount) {
        const boardStyle = window.getComputedStyle(board);

        if (isFlowRegime(boardStyle)) {
            board.style.removeProperty('--mp-board-columns');
            board.style.removeProperty('--mp-board-max');
            shell.style.removeProperty('--mp-board-box-h');
            shell.toggleAttribute('data-mp-scrolls', false);
            window.__harness.state = { flow: true, maxZoomPercent: 100 };
            return window.__harness.state;
        }

        const box = measureBoardBox(shell, boardStyle);
        const fit = resolveBoardFit({ cardCount, minCardPx: window.__harness.cardFloor, ...box });
        board.style.setProperty('--mp-board-columns', String(fit.columns));
        board.style.setProperty('--mp-board-max', Math.round(fit.boardWidth) + 'px');
        shell.style.setProperty('--mp-board-box-h', Math.round(box.availHeight) + 'px');
        shell.toggleAttribute('data-mp-scrolls', !fit.fits);
        window.__harness.state = { flow: false, box, ...fit };
        return window.__harness.state;
    },
    zoom(percent) {
        document.documentElement.style.setProperty('--mp-card-scale', String(percent / 100));
    },
    geometry() {
        const boardBox = board.getBoundingClientRect();
        const card = board.firstElementChild?.getBoundingClientRect();
        return {
            boardWidth: boardBox.width,
            boardHeight: boardBox.height,
            boardBottom: boardBox.bottom,
            cardWidth: card ? card.width : 0,
            columns: window.getComputedStyle(board).gridTemplateColumns.split(' ').length,
            shellScrolls: shell.hasAttribute('data-mp-scrolls'),
            shellOverflow: shell.scrollHeight - shell.clientHeight,
            viewportHeight: window.innerHeight,
            documentOverflow: document.documentElement.scrollHeight - document.documentElement.clientHeight,
        };
    },
};
document.documentElement.dataset.harnessReady = '1';
`;

async function openHarness(page) {
    await page.route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/board') {
            return route.fulfill({ contentType: 'text/html', body: HARNESS_HTML });
        }

        if (pathname === '/css/match-pairs.css') {
            return route.fulfill({ contentType: 'text/css', path: MATCH_PAIRS_CSS });
        }

        if (pathname === '/css/components/game-view-controls.css') {
            return route.fulfill({ contentType: 'text/css', path: VIEW_CONTROLS_CSS });
        }

        if (pathname === '/css/components/game-play-topbar.css') {
            return route.fulfill({ contentType: 'text/css', path: PLAY_TOPBAR_CSS });
        }

        if (pathname === '/lib/board-fit.js') {
            return route.fulfill({ contentType: 'text/javascript', path: BOARD_FIT_SCRIPT });
        }

        if (pathname === '/boot.js') {
            return route.fulfill({ contentType: 'text/javascript', body: BOOT_SCRIPT });
        }

        return route.fulfill({ status: 404, body: '' });
    });

    await page.goto(`${ORIGIN}/board`);
    await page.waitForSelector('html[data-harness-ready="1"]');
}

const DESKTOP_SIZES = [
    { width: 1280, height: 800 },
    { width: 1440, height: 900 },
    { width: 1920, height: 1080 },
];

test.describe('match-pairs board fit', () => {
    for (const size of DESKTOP_SIZES) {
        test(`a twenty-pair board fits ${size.width}x${size.height} without scrolling the page`, async ({ page }) => {
            await page.setViewportSize(size);
            await openHarness(page);

            const fit = await page.evaluate(() => window.__harness.build(40));
            const geometry = await page.evaluate(() => window.__harness.geometry());

            expect(fit.fits).toBe(true);
            expect(geometry.columns * fit.rows).toBeGreaterThanOrEqual(40);
            expect(geometry.boardBottom).toBeLessThanOrEqual(geometry.viewportHeight);
            expect(geometry.documentOverflow).toBeLessThanOrEqual(1);
        });
    }

    test('zoom moves the cards wherever the fit left headroom', async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openHarness(page);

        const fit = await page.evaluate(() => window.__harness.build(12));

        expect(fit.maxZoomPercent).toBeGreaterThan(100);

        const widths = [];

        for (let percent = 80; percent <= fit.maxZoomPercent; percent += 10) {
            await page.evaluate((value) => window.__harness.zoom(value), percent);
            widths.push((await page.evaluate(() => window.__harness.geometry())).cardWidth);
        }

        for (let index = 1; index < widths.length; index += 1) {
            expect(widths[index]).toBeGreaterThan(widths[index - 1]);
        }
    });

    test('a board with no headroom reports a ceiling of 100 rather than a dead control', async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openHarness(page);

        const fit = await page.evaluate(() => window.__harness.build(40));

        expect(fit.maxZoomPercent).toBe(100);
    });

    test('a landscape phone leaves the page unscrolled, whatever the board holds', async ({ page }) => {
        await page.setViewportSize({ width: 844, height: 390 });
        await openHarness(page);

        for (const [cardCount, floor] of [[4, 64], [12, 64], [40, 64], [40, 132]]) {
            const fit = await page.evaluate(([count, cardFloor]) => window.__harness.build(count, cardFloor), [cardCount, floor]);
            const geometry = await page.evaluate(() => window.__harness.geometry());

            expect(geometry.documentOverflow, `${cardCount} cards at floor ${floor}`).toBeLessThanOrEqual(1);
            expect(geometry.shellScrolls).toBe(!fit.fits);
        }
    });

    test('a board the floor pushed past its box scrolls the shell, not the document', async ({ page }) => {
        await page.setViewportSize({ width: 1024, height: 500 });
        await openHarness(page);

        const fit = await page.evaluate(() => window.__harness.build(40, 132));
        const geometry = await page.evaluate(() => window.__harness.geometry());

        expect(fit.fits).toBe(false);
        expect(geometry.shellScrolls).toBe(true);
        expect(geometry.shellOverflow).toBeGreaterThan(0);
        expect(geometry.documentOverflow).toBeLessThanOrEqual(1);
    });

    test('the measured box does not grow with the scroll offset under a sticky bar', async ({ page }) => {
        await page.setViewportSize({ width: 844, height: 390 });
        await openHarness(page);

        await page.evaluate(() => window.__harness.build(40, 132));
        // The page has to be scrollable for the offset to exist at all, which is the
        // state a refit lands in when the reader has scrolled to the last row.
        await page.evaluate(() => window.__harness.grow(1200));

        const atTop = await page.evaluate(() => window.__harness.measure().availHeight);
        await page.evaluate(() => window.scrollTo(0, 400));
        const offset = await page.evaluate(() => window.scrollY);
        const scrolled = await page.evaluate(() => window.__harness.measure().availHeight);

        expect(offset).toBeGreaterThan(100);
        expect(Math.abs(scrolled - atTop)).toBeLessThanOrEqual(1);
    });

    test('a phone keeps the fluid two-column layout and is not fitted', async ({ page }) => {
        await page.setViewportSize({ width: 375, height: 740 });
        await openHarness(page);

        const state = await page.evaluate(() => window.__harness.build(40));
        const geometry = await page.evaluate(() => window.__harness.geometry());

        expect(state.flow).toBe(true);
        expect(geometry.columns).toBe(2);
        expect(await page.evaluate(() => document.getElementById('mpBoard').style.getPropertyValue('--mp-board-max'))).toBe('');
    });
});
