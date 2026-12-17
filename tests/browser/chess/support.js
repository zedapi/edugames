import { execFileSync } from 'node:child_process';
import { expect } from '@playwright/test';
import { mkdirSync } from 'node:fs';

export const BASE = process.env.CHESS_BASE_URL || 'http://127.0.0.1:8377';
export const QA = process.env.CHESS_QA_DIR || '/root/projects/edugames.uz/qa/chess-20261216-env';
export const SHOTS = `${QA}/shots`;

mkdirSync(SHOTS, { recursive: true });

export const MATE_IN_TWELVE = [
    ['white', 'a2', 'a3'], ['black', 'a7', 'a6'],
    ['white', 'b2', 'b3'], ['black', 'b7', 'b6'],
    ['white', 'c2', 'c3'], ['black', 'c7', 'c6'],
    ['white', 'h2', 'h3'], ['black', 'h7', 'h6'],
    ['white', 'f2', 'f3'], ['black', 'e7', 'e5'],
    ['white', 'g2', 'g4'], ['black', 'd8', 'h4'],
];

export async function signedIn(browser, user, viewport = { width: 1280, height: 800 }, extra = {}) {
    const context = await browser.newContext({ storageState: `${QA}/state-${user}.json`, viewport, ...extra });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.chessErrors = errors;
    await clearActive(page);
    return { context, page };
}

export async function clearActive(page) {
    await page.goto(`${BASE}/uz/games/chess`);
    await dismissConsent(page);
    await page.waitForSelector('.chess-start');
    await page.waitForTimeout(1200);
    const resume = page.locator('.chess-resume a');
    if (await resume.count() > 0) {
        await resume.click();
        await page.waitForSelector('.chess-play[data-status]');
        if (await page.locator('.chess-play').getAttribute('data-status') === 'active') {
            await page.locator('.chess-play__actions .chess-btn--danger').click();
            await page.locator('dialog[open] [data-confirm]').click();
            await page.waitForSelector('.chess-play[data-status="over"]');
        }
    }
    const searching = page.locator('.chess-searching button');
    if (await searching.count() > 0) {
        await searching.click();
    }
}

export function watchEngine(page) {
    const hits = [];
    page.on('request', (request) => {
        if (request.url().includes('/assets/chess/engine/')) {
            hits.push(request.url());
        }
    });
    return hits;
}

export async function dismissConsent(page) {
    const accept = page.locator('#cookieConsentBanner button').first();
    if (await accept.isVisible().catch(() => false)) {
        await accept.click();
    }
}

export async function openHub(page, query = '') {
    await page.goto(`${BASE}/uz/games/chess${query}`);
    await dismissConsent(page);
}

export async function connected(page) {
    await page.waitForFunction(() => !document.querySelector('.chess-conn:not([hidden])'));
}

export async function clickSquare(page, square) {
    const box = await page.locator(`svg.cm-chessboard rect.square[data-square="${square}"]`).boundingBox();
    await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
}

export async function playMove(page, from, to) {
    await page.waitForTimeout(400);
    await clickSquare(page, from);
    await page.locator('svg.cm-chessboard .marker-selected').waitFor({ state: 'attached' });
    await clickSquare(page, to);
}

export async function startQuick(pageA, pageB, control = '5+3') {
    await Promise.all([openHub(pageA, `?control=${encodeURIComponent(control)}`), openHub(pageB, `?control=${encodeURIComponent(control)}`)]);
    const find = (page) => page.getByRole('button', { name: 'Raqib topish' });
    await expect_enabled(find(pageA));
    await expect_enabled(find(pageB));
    await find(pageA).click();
    await find(pageB).click();
    await Promise.all([pageA.waitForURL(/games\/chess\/game\//, { timeout: 30_000 }), pageB.waitForURL(/games\/chess\/game\//, { timeout: 30_000 })]);
    await Promise.all([pageA.waitForSelector('.chess-play[data-you]'), pageB.waitForSelector('.chess-play[data-you]')]);
}

async function expect_enabled(locator) {
    await expect(locator).toBeEnabled();
}

const keyboardPositions = new WeakMap();

export async function keyboardMove(page, color, from, to) {
    await page.locator('svg.cm-chessboard').focus();
    const position = keyboardPositions.get(page) || { file: 0, rank: 0 };
    keyboardPositions.set(page, position);
    const direction = color === 'white' ? 1 : -1;
    const goto = async (square) => {
        const file = square.charCodeAt(0) - 97;
        const rank = Number(square[1]) - 1;
        while (position.file !== file) {
            const step = Math.sign(file - position.file);
            await page.keyboard.press(step * direction > 0 ? 'ArrowRight' : 'ArrowLeft');
            position.file += step;
        }
        while (position.rank !== rank) {
            const step = Math.sign(rank - position.rank);
            await page.keyboard.press(step * direction > 0 ? 'ArrowUp' : 'ArrowDown');
            position.rank += step;
        }
    };
    await goto(from);
    await page.keyboard.press('Enter');
    await goto(to);
    await page.keyboard.press('Enter');
}

export async function colorOf(page) {
    return page.locator('.chess-play').getAttribute('data-you');
}

export async function playSequence(pages, sequence, startIndex = 0) {
    const colors = {};
    for (const page of pages) {
        colors[await colorOf(page)] = page;
    }
    for (let index = startIndex; index < sequence.length; index += 1) {
        const [color, from, to] = sequence[index];
        const page = colors[color];
        await page.waitForSelector(`.chess-play[data-ply="${index}"]`);
        await playMove(page, from, to);
        await Promise.all(pages.map((entry) => entry.waitForSelector(`.chess-play[data-ply="${index + 1}"]`)));
    }
    return colors;
}

export function createArena(minutes = 60) {
    return execFileSync('bash', ['-c', `. ${QA}/env.sh; cd ${QA}; php -d error_reporting=0 arena.php ${minutes} 2>/dev/null`], { encoding: 'utf8' }).trim().split('\n').pop();
}
