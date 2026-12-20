import { expect, test } from '@playwright/test';
import { BASE, SHOTS, dismissConsent, playMove, signedIn } from './support.js';

const SIZES = [[1024, 768], [1440, 900], [1920, 1080]];

async function openBot(page, keepConsent = false) {
    await page.goto(`${BASE}/uz/games/chess/bot?level=1&color=white&hint=1&warn=1&take=1&eval=1`);
    if (keepConsent) {
        await page.evaluate(() => window.edugamesCookieConsent?.reset?.());
        await page.reload();
        await expect(page.locator('#cookieConsentBanner')).toBeVisible();
    } else {
        await dismissConsent(page);
    }
    await page.waitForSelector('.chess-play');
    await page.waitForTimeout(600);
}

async function pageOverflow(page) {
    return page.evaluate(() => document.documentElement.scrollHeight - window.innerHeight);
}

async function fill(page, plies) {
    return page.evaluate((count) => {
        const moves = document.querySelector('.chess-play__moves');
        const empty = moves.querySelector('.chess-moves__empty');
        if (empty) {
            empty.remove();
        }
        const fragment = document.createDocumentFragment();
        for (let index = 0; index < count; index += 1) {
            if (index % 2 === 0) {
                const number = document.createElement('span');
                number.className = 'chess-moves__n';
                number.textContent = String(index / 2 + 1);
                fragment.append(number);
            }
            const san = document.createElement('span');
            san.className = 'chess-moves__m';
            san.textContent = 'Rxd4+';
            fragment.append(san);
        }
        moves.append(fragment);
        moves.scrollTop = moves.scrollHeight;
        return { scrollHeight: moves.scrollHeight, clientHeight: moves.clientHeight, clientWidth: moves.clientWidth };
    }, plies);
}

test('a long game scrolls inside the move rail and leaves the desktop page still', async ({ browser }) => {
    const { context, page } = await signedIn(browser, 'malika_sh', { width: 1440, height: 900 });
    for (const [width, height] of SIZES) {
        await page.setViewportSize({ width, height });
        await openBot(page, width === 1024);
        const before = {
            board: await page.locator('.chess-play__board').boundingBox(),
            actions: await page.locator('.chess-play__actions').boundingBox(),
        };
        const rail = await fill(page, 270);
        expect(rail.scrollHeight, `${width}x${height}`).toBeGreaterThan(rail.clientHeight);
        expect(rail.clientHeight, `${width}x${height}`).toBeGreaterThanOrEqual(128);
        if (width >= 1536) {
            expect(rail.clientWidth, `${width}x${height}`).toBeGreaterThanOrEqual(440);
        }
        expect(await pageOverflow(page), `${width}x${height}`).toBeLessThanOrEqual(1);
        const after = {
            board: await page.locator('.chess-play__board').boundingBox(),
            actions: await page.locator('.chess-play__actions').boundingBox(),
        };
        expect(after.board.y, `${width}x${height}`).toBeCloseTo(before.board.y, 0);
        expect(after.board.height, `${width}x${height}`).toBeCloseTo(before.board.height, 0);
        expect(after.actions.y, `${width}x${height}`).toBeCloseTo(before.actions.y, 0);
        expect(after.actions.y + after.actions.height).toBeLessThanOrEqual(height + 1);
        if (width === 1024) {
            const banner = await page.locator('#cookieConsentBanner').boundingBox();
            expect(after.actions.y + after.actions.height).toBeLessThanOrEqual(banner.y + 1);
        }
        await page.screenshot({ path: `${SHOTS}/desktop-rail-${width}x${height}.png` });
    }
    expect(page.chessErrors).toEqual([]);
    await context.close();
});

test('the hint card opens inside the rail without moving the board or the buttons', async ({ browser }) => {
    const { context, page } = await signedIn(browser, 'sardor_uz', { width: 1440, height: 900 });
    await openBot(page);
    await playMove(page, 'e2', 'e4');
    await page.waitForTimeout(2000);
    const hint = page.locator('.chess-play__actions .chess-btn--primary');
    await expect(hint).toBeEnabled({ timeout: 120_000 });
    const filled = await fill(page, 200);
    expect(filled.clientHeight).toBeGreaterThanOrEqual(128);
    const before = {
        board: await page.locator('.chess-play__board').boundingBox(),
        actions: await page.locator('.chess-play__actions').boundingBox(),
    };
    await hint.click();
    await expect(page.locator('.chess-coach')).toBeVisible();
    await hint.click();
    await expect(page.locator('svg.cm-chessboard .arrow')).toHaveCount(1);
    const after = {
        board: await page.locator('.chess-play__board').boundingBox(),
        actions: await page.locator('.chess-play__actions').boundingBox(),
    };
    expect(after.board.y).toBeCloseTo(before.board.y, 0);
    expect(after.board.height).toBeCloseTo(before.board.height, 0);
    expect(after.actions.y).toBeCloseTo(before.actions.y, 0);
    expect(await pageOverflow(page)).toBeLessThanOrEqual(1);
    const card = await page.locator('.chess-coach').boundingBox();
    const rail = await page.locator('.chess-play__moves').boundingBox();
    expect(card.x).toBeCloseTo(rail.x, 0);
    expect(card.y + card.height).toBeLessThanOrEqual(rail.y + 1);
    await page.screenshot({ path: `${SHOTS}/desktop-hint-1440x900.png` });
    expect(page.chessErrors).toEqual([]);
    await context.close();
});

test('the hint arrow head stays inside the square it points at', async ({ browser }) => {
    const { context, page } = await signedIn(browser, 'nilufar_k', { width: 1440, height: 900 });
    await openBot(page);
    const hint = page.locator('.chess-play__actions .chess-btn--primary');
    await expect(hint).toBeEnabled({ timeout: 120_000 });
    await hint.click();
    await hint.click();
    await expect(page.locator('svg.cm-chessboard .arrow')).toHaveCount(1);
    const geometry = await page.evaluate(() => {
        const svg = document.querySelector('svg.cm-chessboard');
        const square = svg.querySelector('rect.square').getBBox().width;
        const group = svg.querySelector('g.arrow');
        const target = group.getAttribute('data-arrow').slice(2, 4);
        const box = svg.querySelector(`rect.square[data-square="${target}"]`).getBBox();
        const line = svg.querySelector('line.arrow-line');
        const stroke = parseFloat(line.getAttribute('stroke-width'));
        const head = parseFloat(svg.querySelector('marker.arrow-head').getAttribute('markerWidth')) * stroke;
        const x1 = parseFloat(line.getAttribute('x1'));
        const y1 = parseFloat(line.getAttribute('y1'));
        const x2 = parseFloat(line.getAttribute('x2'));
        const y2 = parseFloat(line.getAttribute('y2'));
        const length = Math.hypot(x2 - x1, y2 - y1) || 1;
        return {
            square,
            head,
            tip: { x: x2 + ((x2 - x1) / length) * (head / 2), y: y2 + ((y2 - y1) / length) * (head / 2) },
            box: { x: box.x, y: box.y, width: box.width, height: box.height },
        };
    });
    expect(geometry.head / geometry.square).toBeGreaterThanOrEqual(0.3);
    expect(geometry.head / geometry.square).toBeLessThanOrEqual(0.6);
    expect(geometry.tip.x).toBeGreaterThanOrEqual(geometry.box.x - 1);
    expect(geometry.tip.x).toBeLessThanOrEqual(geometry.box.x + geometry.box.width + 1);
    expect(geometry.tip.y).toBeGreaterThanOrEqual(geometry.box.y - 1);
    expect(geometry.tip.y).toBeLessThanOrEqual(geometry.box.y + geometry.box.height + 1);
    await page.locator('.chess-board').screenshot({ path: `${SHOTS}/desktop-hint-arrow.png` });
    expect(page.chessErrors).toEqual([]);
    await context.close();
});
