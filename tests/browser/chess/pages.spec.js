import { expect, test } from '@playwright/test';
import { BASE, QA, SHOTS, createArena, dismissConsent, playSequence, signedIn, startQuick, MATE_IN_TWELVE } from './support.js';

const WIDTHS = [[320, 568], [390, 844], [768, 1024], [1280, 800], [1920, 1080]];
const THEMES = ['light', 'dark'];

async function setTheme(page, theme) {
    await page.addInitScript((value) => window.localStorage.setItem('edugames:theme', value), theme);
}

async function noOverflow(page, label) {
    const overflow = await page.evaluate(() => {
        const root = document.documentElement;
        return root.scrollWidth - root.clientWidth;
    });
    expect(overflow, label).toBeLessThanOrEqual(1);
}

async function shoot(page, name, width, height, theme, fullPage = false) {
    await noOverflow(page, `${name} ${width} ${theme}`);
    await page.screenshot({ path: `${SHOTS}/${name}-${width}x${height}-${theme}.png`, fullPage });
}

test('hub, guest hub, ratings, arenas, history and arena at five sizes in both themes', async ({ browser }) => {
    const arenaId = createArena(90);
    for (const theme of THEMES) {
        for (const [width, height] of WIDTHS) {
            const member = await signedIn(browser, 'jasur_07', { width, height });
            await setTheme(member.page, theme);
            const other = await signedIn(browser, 'malika_sh', { width, height });
            for (const [name, path] of [['hub', ''], ['ratings', '/ratings'], ['arenas', '/arena'], ['history', '/history'], ['arena', `/arena/${arenaId}`]]) {
                await member.page.goto(`${BASE}/uz/games/chess${path}`);
                await dismissConsent(member.page);
                await member.page.waitForTimeout(name === 'hub' || name === 'arena' ? 1800 : 600);
                await shoot(member.page, name, width, height, theme, name === 'history' || name === 'ratings');
            }
            await member.page.goto(`${BASE}/uz/games/chess`);
            await member.page.waitForTimeout(1200);
            await member.page.getByRole('button', { name: 'Raqib topish' }).click();
            await member.page.waitForSelector('.chess-searching');
            await shoot(member.page, 'hub-searching', width, height, theme);
            await member.page.locator('.chess-searching button').click();
            await member.page.getByRole('button', { name: 'Do\'st bilan o\'ynash' }).click();
            await member.page.getByRole('button', { name: 'Kod yaratish' }).click();
            await member.page.waitForSelector('.chess-room__code');
            await member.page.waitForTimeout(500);
            await shoot(member.page, 'friend', width, height, theme, true);
            await member.page.getByRole('button', { name: 'Bekor qilish' }).click();

            const guestContext = await browser.newContext({ viewport: { width, height } });
            const guest = await guestContext.newPage();
            await setTheme(guest, theme);
            await guest.goto(`${BASE}/uz/games/chess`);
            await dismissConsent(guest);
            await guest.waitForSelector('.chess-hub');
            await shoot(guest, 'hub-guest', width, height, theme, true);
            await guestContext.close();
            await member.context.close();
            await other.context.close();
        }
    }
});

test('game and result dialog at five sizes in both themes', async ({ browser }) => {
    for (const theme of THEMES) {
        for (const [width, height] of WIDTHS) {
            const a = await signedIn(browser, 'sardor_uz', { width, height });
            const b = await signedIn(browser, 'nilufar_k', { width: 1280, height: 800 });
            await setTheme(a.page, theme);
            await startQuick(a.page, b.page, '10+0');
            await a.page.waitForTimeout(500);
            await shoot(a.page, 'game', width, height, theme);
            if (width === 320) {
                const box = await a.page.locator('svg.cm-chessboard').boundingBox();
                expect(box.y + box.height).toBeLessThanOrEqual(height + 1);
                expect(box.x).toBeGreaterThanOrEqual(0);
            }
            await a.page.locator('.chess-play__actions .chess-btn--danger').click();
            await a.page.locator('dialog[open] [data-confirm]').click();
            await a.page.waitForSelector('#chessResult:not([hidden])');
            await a.page.waitForTimeout(400);
            await shoot(a.page, 'result', width, height, theme);
            await a.context.close();
            await b.context.close();
        }
    }
});
