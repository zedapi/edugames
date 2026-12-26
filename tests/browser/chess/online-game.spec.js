import { expect, test } from '@playwright/test';
import { BASE, MATE_IN_TWELVE, SHOTS, colorOf, connected, keyboardMove, openHub, playSequence, signedIn, startQuick, watchEngine } from './support.js';

async function closeAll(...contexts) {
    await Promise.all(contexts.map((context) => context.close()));
}

test('quick match to checkmate shows result and rating change in both browsers, no engine request', async ({ browser }) => {
    const a = await signedIn(browser, 'malika_sh');
    const b = await signedIn(browser, 'nilufar_k');
    const engineA = watchEngine(a.page);
    const engineB = watchEngine(b.page);
    await startQuick(a.page, b.page, '5+3');
    await expect(a.page.locator('.chess-play__title')).toContainText('5+3');
    await playSequence([a.page, b.page], MATE_IN_TWELVE);

    for (const page of [a.page, b.page]) {
        const dialog = page.locator('#chessResult:not([hidden])');
        await expect(dialog).toBeVisible();
        await expect(dialog.locator('[data-result-fact="rating"]')).toBeVisible({ timeout: 30_000 });
        await expect(dialog.locator('[data-result-fact="change"]')).toHaveText(/^[+-]\d+$/);
    }
    const colors = { [await colorOf(a.page)]: a.page, [await colorOf(b.page)]: b.page };
    await expect(colors.black.locator('#chessResult h2')).toHaveText('Siz yutdingiz');
    await expect(colors.white.locator('#chessResult h2')).toHaveText('Siz yutqazdingiz');
    await expect(colors.white.locator('#chessResult [data-result-fact="change"][data-direction="down"]')).toBeVisible();
    await a.page.screenshot({ path: `${SHOTS}/result-dialog-1280.png` });

    await expect(a.page.getByRole('button', { name: 'Shikoyat' })).toBeEnabled();
    expect(engineA).toEqual([]);
    expect(engineB).toEqual([]);
    expect(a.page.chessErrors).toEqual([]);
    await closeAll(a.context, b.context);
});

test('disconnect for a few seconds keeps the game and the position', async ({ browser }) => {
    const a = await signedIn(browser, 'malika_sh');
    const b = await signedIn(browser, 'temur_a');
    await startQuick(a.page, b.page, '10+0');
    const colors = await playSequence([a.page, b.page], MATE_IN_TWELVE.slice(0, 2));

    await colors.white.context().setOffline(true);
    await expect(colors.white.locator('.chess-conn:not([hidden])')).toBeVisible({ timeout: 40_000 });
    await expect(colors.black.locator('.chess-note [data-away]')).toBeVisible({ timeout: 20_000 });
    await expect(colors.white.locator('.chess-btn--danger')).toBeDisabled();
    await expect(colors.white.locator('.chess-btn--danger')).toContainText('Taslim bo\'lish');
    await colors.white.screenshot({ path: `${SHOTS}/state-reconnecting.png` });
    await colors.black.screenshot({ path: `${SHOTS}/state-opponent-away.png` });
    await colors.white.context().setOffline(false);
    await connected(colors.white);
    await expect(colors.black.locator('.chess-note [data-away]')).toHaveCount(0, { timeout: 20_000 });
    await playSequence([a.page, b.page], MATE_IN_TWELVE.slice(0, 4), 2);
    await expect(colors.white.locator('.chess-play')).toHaveAttribute('data-ply', '4');

    await colors.white.getByRole('button', { name: 'Taslim bo\'lish' }).click();
    await colors.white.locator('dialog[open] [data-confirm]').click();
    await expect(colors.black.locator('#chessResult:not([hidden]) h2')).toHaveText('Siz yutdingiz');
    await closeAll(a.context, b.context);
});

test('friend code and link start a casual game', async ({ browser }) => {
    const a = await signedIn(browser, 'nilufar_k');
    const b = await signedIn(browser, 'bekzod2013');
    await Promise.all([openHub(a.page), openHub(b.page)]);
    await a.page.getByRole('button', { name: 'O\'yin sozlamalari' }).click();
    await a.page.getByRole('tab', { name: 'Do\'st' }).click();
    await a.page.getByRole('button', { name: 'Kod yaratish' }).click();
    const code = await a.page.locator('.chess-room__code').textContent();
    expect(code).toMatch(/^\d{6}$/);
    await expect(a.page.locator('canvas.chess-friend__qr')).toBeVisible();
    await expect(a.page.locator('#chess-friend-link')).toHaveValue(new RegExp(`code=${code}`));
    await a.page.screenshot({ path: `${SHOTS}/friend-panel-1280.png` });

    await b.page.goto(`${BASE}/uz/games/chess/play?code=${code}`);
    await Promise.all([a.page.waitForURL(/games\/chess\/game\//, { timeout: 30_000 }), b.page.waitForURL(/games\/chess\/game\//, { timeout: 30_000 })]);
    await expect(a.page.locator('.chess-play__title')).not.toContainText('Reytingli');
    await a.page.locator('.chess-play[data-you]').waitFor();
    const colors = { [await colorOf(a.page)]: a.page, [await colorOf(b.page)]: b.page };
    await colors.white.getByRole('button', { name: 'Bekor qilish' }).click();
    await colors.white.locator('dialog[open] [data-confirm]').click();
    await expect(colors.white.locator('#chessResult:not([hidden]) h2')).toHaveText('O\'yin bekor qilindi');
    await closeAll(a.context, b.context);
});

test('challenge from the online list, decline then accept', async ({ browser }) => {
    const a = await signedIn(browser, 'sardor_uz');
    const b = await signedIn(browser, 'temur_a');
    await Promise.all([openHub(a.page), openHub(b.page)]);
    const row = a.page.locator('.chess-row', { hasText: 'temur_a' });
    await expect(row).toBeVisible({ timeout: 20_000 });
    await row.getByRole('button', { name: /chaqirish/i }).click();
    await expect(b.page.locator('.chess-incoming__card[role="alertdialog"]')).toBeVisible();
    await b.page.screenshot({ path: `${SHOTS}/state-incoming-challenge.png` });
    await b.page.getByRole('button', { name: 'Rad etish' }).click();
    await expect(a.page.locator('.chess-notice')).toContainText('rad etdi');

    await closeAll(b.context);
    const again = await signedIn(browser, 'temur_a');
    await openHub(again.page);
    await expect(a.page.locator('.chess-row', { hasText: 'temur_a' })).toBeVisible({ timeout: 20_000 });
    await a.page.waitForTimeout(61_000);
    await a.page.locator('.chess-row', { hasText: 'temur_a' }).getByRole('button', { name: /chaqirish/i }).click();
    await again.page.getByRole('button', { name: 'Qabul qilish' }).click();
    await Promise.all([a.page.waitForURL(/games\/chess\/game\//, { timeout: 30_000 }), again.page.waitForURL(/games\/chess\/game\//, { timeout: 30_000 })]);
    await expect(a.page.locator('.chess-play__title')).toContainText('5+3');
    await closeAll(a.context, again.context);
});

test('a game is playable by keyboard alone', async ({ browser }) => {
    const a = await signedIn(browser, 'jasur_07');
    const b = await signedIn(browser, 'bekzod2013');
    await startQuick(a.page, b.page, '10+0');
    const colors = { [await colorOf(a.page)]: a.page, [await colorOf(b.page)]: b.page };

    for (let index = 0; index < 4; index += 1) {
        const [color, from, to] = MATE_IN_TWELVE[index];
        await colors[color].waitForSelector(`.chess-play[data-ply="${index}"]`);
        await keyboardMove(colors[color], color, from, to);
        await Promise.all([a.page, b.page].map((page) => page.waitForSelector(`.chess-play[data-ply="${index + 1}"]`)));
    }
    await colors.white.getByRole('button', { name: 'Taslim bo\'lish' }).focus();
    await colors.white.keyboard.press('Enter');
    await colors.white.locator('dialog[open] [data-confirm]').focus();
    await colors.white.keyboard.press('Enter');
    await expect(colors.black.locator('#chessResult:not([hidden])')).toBeVisible();
    await closeAll(a.context, b.context);
});
