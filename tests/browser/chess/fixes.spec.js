import { execFileSync } from 'node:child_process';
import { expect, test } from '@playwright/test';
import { BASE, QA, SHOTS, clearActive, dismissConsent, openHub, playSequence, signedIn, startQuick, MATE_IN_TWELVE } from './support.js';

function chessServer(stop) {
    const command = stop ? `kill $(cat ${QA}/chess.pid); rm -f ${QA}/chess.pid` : `cd ${QA}; bash ./up.sh`;
    execFileSync('bash', ['-c', command], { stdio: 'ignore' });
}

function ratio(foreground, background) {
    const luminance = (rgb) => {
        const channel = rgb.map((value) => {
            const unit = value / 255;
            return unit <= 0.03928 ? unit / 12.92 : ((unit + 0.055) / 1.055) ** 2.4;
        });
        return 0.2126 * channel[0] + 0.7152 * channel[1] + 0.0722 * channel[2];
    };
    const [a, b] = [luminance(foreground), luminance(background)].sort((x, y) => y - x);
    return (a + 0.05) / (b + 0.05);
}

const rgbOf = (text) => text.match(/\d+(\.\d+)?/g).slice(0, 3).map(Number);

test('a searching player is put back in the queue after the chess server restarts', async ({ browser }) => {
    const a = await signedIn(browser, 'nilufar_k');
    const b = await signedIn(browser, 'temur_a');
    await clearActive(a.page);
    await clearActive(b.page);
    await Promise.all([openHub(a.page), openHub(b.page)]);
    await a.page.getByRole('button', { name: 'Raqib topish' }).click();
    await expect(a.page.locator('.chess-searching')).toBeVisible();
    chessServer(true);
    await expect(a.page.locator('.chess-conn')).toBeVisible({ timeout: 60_000 });
    chessServer(false);
    await expect(a.page.locator('.chess-conn')).toBeHidden({ timeout: 60_000 });
    await expect(a.page.locator('.chess-searching')).toBeVisible();
    await b.page.reload();
    await dismissConsent(b.page);
    await b.page.getByRole('button', { name: 'Raqib topish' }).click();
    await Promise.all([a.page.waitForURL(/games\/chess\/game\//, { timeout: 60_000 }), b.page.waitForURL(/games\/chess\/game\//, { timeout: 60_000 })]);
    await a.page.locator('.chess-play[data-you]').waitFor();
    await a.page.getByRole('button', { name: 'Taslim bo\'lish' }).or(a.page.getByRole('button', { name: 'Bekor qilish' })).first().click();
    await a.page.locator('dialog[open] [data-confirm]').click();
    await a.context.close();
    await b.context.close();
});

test('the waiting side sees whose turn it is on the opponent strip, and the strip meta is not cut', async ({ browser }) => {
    const a = await signedIn(browser, 'sardor_uz', { width: 320, height: 568 });
    const b = await signedIn(browser, 'bekzod2013');
    await startQuick(a.page, b.page, '10+0');
    const colors = await playSequence([a.page, b.page], MATE_IN_TWELVE.slice(0, 1));
    const waiting = colors.black;
    const mover = colors.white;
    await expect(mover.locator('.chess-strip').first().locator('.chess-strip__meta')).toContainText('Raqibning navbati');
    await expect(waiting.locator('.chess-strip').first().locator('.chess-strip__meta')).not.toContainText('Raqibning navbati');
    await expect(waiting.locator('.chess-strip').last().locator('.chess-strip__meta')).toContainText('Sizning navbatingiz');
    for (const page of [a.page, b.page]) {
        const cut = await page.locator('.chess-strip__meta').evaluateAll((nodes) => nodes.filter((node) => node.textContent.trim() && node.scrollHeight > node.clientHeight + 1).length);
        expect(cut).toBe(0);
    }
    await a.page.screenshot({ path: `${SHOTS}/fix-strip-meta-320.png` });
    await mover.getByRole('button', { name: 'Bekor qilish' }).click();
    await mover.locator('dialog[open] [data-confirm]').click();
    await a.context.close();
    await b.context.close();
});

test('desktop move list is a numbered ordered list and phones keep the inline run', async ({ browser }) => {
    const a = await signedIn(browser, 'jasur_07');
    const b = await signedIn(browser, 'malika_sh');
    await startQuick(a.page, b.page, '10+0');
    const colors = await playSequence([a.page, b.page], MATE_IN_TWELVE.slice(0, 2));
    const page = colors.white;
    await expect(page.locator('.chess-online-rows ol > li')).toHaveCount(1);
    await expect(page.locator('.chess-online-rows ol > li')).toBeVisible();
    await expect(page.locator('.chess-online-moves')).toBeHidden();
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(page.locator('.chess-online-rows')).toBeHidden();
    await expect(page.locator('.chess-online-moves')).toBeVisible();
    await page.setViewportSize({ width: 1280, height: 800 });
    await page.screenshot({ path: `${SHOTS}/fix-move-rows-1280.png` });
    await page.getByRole('button', { name: 'Taslim bo\'lish' }).click();
    await page.locator('dialog[open] [data-confirm]').click();
    await a.context.close();
    await b.context.close();
});

test('dark fills reach AA with white text and empty states carry an icon tile', async ({ browser }) => {
    const { page, context } = await signedIn(browser, 'jasur_07');
    await context.addInitScript(() => localStorage.setItem('theme', 'dark'));
    await page.goto(`${BASE}/uz/games/chess/ratings`);
    await dismissConsent(page);
    await page.evaluate(() => document.documentElement.classList.add('dark'));
    await expect(page.locator('.chess-empty__tile').first()).toBeVisible();
    await page.goto(`${BASE}/uz/games/chess/`);
    await page.evaluate(() => document.documentElement.classList.add('dark'));
    const cta = page.locator('.chess-hub button.chess-btn--tall');
    await expect(cta).toBeVisible();
    const colors = await page.evaluate(() => {
        const node = document.querySelector('.chess-hub button.chess-btn--tall');
        return { bg: getComputedStyle(node).backgroundColor, fg: getComputedStyle(node).color };
    });
    expect(ratio(rgbOf(colors.fg), rgbOf(colors.bg))).toBeGreaterThanOrEqual(4.5);
    await page.screenshot({ path: `${SHOTS}/fix-hub-dark-1280.png` });
    await context.close();
});

test('history rows give the rating note room and show it in grey for a zero change', async ({ browser }) => {
    const { page, context } = await signedIn(browser, 'jasur_07');
    await page.goto(`${BASE}/uz/games/chess/history`);
    await dismissConsent(page);
    const first = page.locator('.chess-games__item').first();
    await expect(first).toBeVisible();
    const columns = await first.evaluate((node) => getComputedStyle(node).gridTemplateColumns.split(' ').map((value) => parseFloat(value)));
    expect(columns[2]).toBeGreaterThan(88);
    const flat = page.locator('.chess-delta--flat').first();
    if (await flat.count()) {
        const grey = await flat.evaluate((node) => getComputedStyle(node).color);
        expect(grey).not.toBe(await page.locator('.chess-delta--up').first().evaluate((node) => getComputedStyle(node).color).catch(() => ''));
    }
    await page.screenshot({ path: `${SHOTS}/fix-history-1280.png` });
    await context.close();
});
