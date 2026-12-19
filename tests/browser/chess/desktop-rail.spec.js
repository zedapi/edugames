import { expect, test } from '@playwright/test';
import { BASE, SHOTS, dismissConsent, playMove, signedIn } from './support.js';

const SIZES = [[1024, 768], [1440, 900], [1920, 1080]];

async function openBot(page) {
    await page.goto(`${BASE}/uz/games/chess/bot?level=1&color=white&hint=1&warn=1&take=1&eval=1`);
    await dismissConsent(page);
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
        return { scrollHeight: moves.scrollHeight, clientHeight: moves.clientHeight };
    }, plies);
}

test('a long game scrolls inside the move rail and leaves the desktop page still', async ({ browser }) => {
    const { context, page } = await signedIn(browser, 'malika_sh', { width: 1440, height: 900 });
    for (const [width, height] of SIZES) {
        await page.setViewportSize({ width, height });
        await openBot(page);
        const before = {
            board: await page.locator('.chess-play__board').boundingBox(),
            actions: await page.locator('.chess-play__actions').boundingBox(),
        };
        const rail = await fill(page, 270);
        expect(rail.scrollHeight, `${width}x${height}`).toBeGreaterThan(rail.clientHeight);
        expect(await pageOverflow(page), `${width}x${height}`).toBeLessThanOrEqual(1);
        const after = {
            board: await page.locator('.chess-play__board').boundingBox(),
            actions: await page.locator('.chess-play__actions').boundingBox(),
        };
        expect(after.board.y, `${width}x${height}`).toBeCloseTo(before.board.y, 0);
        expect(after.board.height, `${width}x${height}`).toBeCloseTo(before.board.height, 0);
        expect(after.actions.y, `${width}x${height}`).toBeCloseTo(before.actions.y, 0);
        expect(after.actions.y + after.actions.height).toBeLessThanOrEqual(height + 1);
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
    await fill(page, 200);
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
        const line = svg.querySelector('line.arrow-line');
        const marker = svg.querySelector('marker.arrow-head');
        const stroke = parseFloat(line.getAttribute('stroke-width'));
        return {
            square,
            headWidth: parseFloat(marker.getAttribute('markerWidth')) * stroke,
            headLength: parseFloat(marker.getAttribute('markerHeight')) * stroke,
        };
    });
    expect(geometry.headWidth).toBeLessThanOrEqual(geometry.square * 0.75);
    expect(geometry.headLength).toBeLessThanOrEqual(geometry.square * 0.75);
    await page.locator('.chess-board').screenshot({ path: `${SHOTS}/desktop-hint-arrow.png` });
    expect(page.chessErrors).toEqual([]);
    await context.close();
});
