import { expect, test } from '@playwright/test';
import { BASE, MATE_IN_TWELVE, SHOTS, colorOf, dismissConsent, playMove, playSequence, signedIn, startQuick } from './support.js';

const SIZES = [[1024, 768], [1440, 900], [1920, 1080], [2048, 1152]];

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

async function topAt(page, selector) {
    return page.evaluate((sel) => {
        const node = document.querySelector(sel);
        const box = node.getBoundingClientRect();
        const top = document.elementFromPoint(Math.round(box.x + box.width / 2), Math.round(box.y + box.height / 2));
        if (!top) {
            return 'none';
        }
        return node.contains(top) || top.contains(node) ? 'self' : String(top.className || top.tagName);
    }, selector);
}

async function measureOnline(page) {
    return page.evaluate(() => {
        const host = document.querySelector('.chess-online-rows');
        const band = document.querySelector('.chess-play__moves');
        const box = host.getBoundingClientRect();
        return {
            scrollHeight: host.scrollHeight,
            clientHeight: host.clientHeight,
            bottom: box.bottom,
            band: band.clientHeight,
            visible: Math.max(0, Math.min(box.bottom, band.getBoundingClientRect().bottom) - box.top),
        };
    });
}

async function fillOnline(page, rows) {
    return page.evaluate((count) => {
        const host = document.querySelector('.chess-online-rows');
        host.querySelector('.chess-moves__empty')?.remove();
        let list = host.querySelector('.chess-rows-list');
        if (!list) {
            list = document.createElement('ol');
            list.className = 'chess-rows-list';
            host.append(list);
        }
        for (let index = 0; index < count; index += 1) {
            const row = document.createElement('li');
            row.className = 'chess-rows-list__row';
            row.value = String(index + 1);
            const number = document.createElement('span');
            number.className = 'chess-moves__n';
            number.textContent = String(index + 1);
            const white = document.createElement('span');
            white.className = 'chess-moves__m';
            white.textContent = 'Rxd4+';
            const black = document.createElement('span');
            black.className = 'chess-moves__m';
            black.textContent = 'Qxf7#';
            row.append(number, white, black);
            list.append(row);
        }
        host.scrollTop = host.scrollHeight;
        const box = host.getBoundingClientRect();
        return { scrollHeight: host.scrollHeight, clientHeight: host.clientHeight, bottom: box.bottom };
    }, rows);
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
        await openBot(page, true);
        const before = {
            board: await page.locator('.chess-play__board').boundingBox(),
            actions: await page.locator('.chess-play__actions').boundingBox(),
        };
        const rail = await fill(page, 270);
        expect(rail.scrollHeight, `${width}x${height}`).toBeGreaterThan(rail.clientHeight);
        expect(rail.clientHeight, `${width}x${height}`).toBeGreaterThanOrEqual(128);
        if (width >= 2000) {
            expect(rail.clientWidth, `${width}x${height}`).toBeGreaterThanOrEqual(500);
        } else if (width >= 1536) {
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
        const banner = await page.locator('#cookieConsentBanner').boundingBox();
        expect(after.actions.y + after.actions.height, `${width}x${height}`).toBeLessThanOrEqual(banner.y + 1);
        await page.screenshot({ path: `${SHOTS}/desktop-rail-${width}x${height}.png` });
    }
    expect(page.chessErrors).toEqual([]);
    await context.close();
});

test('a live game keeps its move rail off the player clock and its buttons on screen', async ({ browser }) => {
    test.setTimeout(300_000);
    const a = await signedIn(browser, 'malika_sh', { width: 1440, height: 900 });
    const b = await signedIn(browser, 'nilufar_k', { width: 1440, height: 900 });
    await startQuick(a.page, b.page, '10+0');
    const colors = await playSequence([a.page, b.page], MATE_IN_TWELVE.slice(0, 2));
    const mine = (await colorOf(a.page)) === 'white' ? colors.white : colors.black;
    const theirs = mine === a.page ? b.page : a.page;
    await mine.evaluate(() => window.edugamesCookieConsent?.reset?.());
    await expect(mine.locator('#cookieConsentBanner')).toBeVisible();
    await theirs.getByRole('button', { name: 'Durang taklifi', exact: true }).click();
    await expect(mine.locator('.chess-note')).toBeVisible();

    await fillOnline(mine, 135);
    for (const [width, height] of [[1440, 900], [1024, 620]]) {
        await mine.setViewportSize({ width, height });
        await mine.waitForTimeout(400);
        const label = `${width}x${height}`;
        const rail = await measureOnline(mine);
        expect(rail.scrollHeight, label).toBeGreaterThan(rail.clientHeight);
        expect(await pageOverflow(mine), label).toBeLessThanOrEqual(1);
        expect(rail.clientHeight, label).toBeGreaterThanOrEqual(36);
        expect(rail.visible, label).toBeGreaterThanOrEqual(36);
        expect(rail.band, label).toBeGreaterThanOrEqual(48);

        const clock = await mine.locator('.chess-play__bottom .chess-clock--you').boundingBox();
        const actions = await mine.locator('.chess-play__actions').boundingBox();
        const banner = await mine.locator('#cookieConsentBanner').boundingBox();
        expect(clock.y + clock.height, label).toBeLessThanOrEqual(height + 1);
        expect(actions.y + actions.height, label).toBeLessThanOrEqual(height + 1);
        expect(actions.y + actions.height, label).toBeLessThanOrEqual(banner.y + 1);
        expect(await topAt(mine, '.chess-play__bottom .chess-clock--you'), label).toBe('self');
        expect(await topAt(mine, '.chess-play__actions .chess-btn'), label).toBe('self');
        await mine.screenshot({ path: `${SHOTS}/desktop-rail-online-${label}.png` });
    }

    await mine.locator('.chess-note__buttons .chess-btn').last().click();
    await expect(mine.locator('.chess-note')).toHaveCount(0);
    await mine.setViewportSize({ width: 1024, height: 620 });
    await mine.waitForTimeout(400);
    const answered = await measureOnline(mine);
    expect(answered.band, 'note answered at 1024x620').toBeGreaterThanOrEqual(128);
    expect(answered.scrollHeight, 'note answered at 1024x620').toBeGreaterThan(answered.clientHeight);

    expect(a.page.chessErrors).toEqual([]);
    expect(b.page.chessErrors).toEqual([]);
    await a.context.close();
    await b.context.close();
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
