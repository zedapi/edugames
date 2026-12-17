import { expect, test } from '@playwright/test';
import { BASE, SHOTS, colorOf, createArena, dismissConsent, playMove, signedIn } from './support.js';

test('four accounts play an arena and the standings equal the stored rows', async ({ browser }) => {
    const arenaId = createArena(60);
    expect(arenaId).toMatch(/^[0-9a-f-]{36}$/);
    await new Promise((resolve) => setTimeout(resolve, 16_000));
    const users = ['jasur_07', 'malika_sh', 'sardor_uz', 'nilufar_k'];
    const sessions = [];
    for (const user of users) {
        sessions.push(await signedIn(browser, user));
    }
    const pages = sessions.map((entry) => entry.page);
    for (const page of pages) {
        await page.goto(`${BASE}/uz/games/chess/arena/${arenaId}`);
        await dismissConsent(page);
        await expect(page.locator('.chess-arena__title')).toHaveText('Juma arenasi');
    }
    await pages[0].screenshot({ path: `${SHOTS}/arena-before-join-1280.png` });
    for (const page of pages) {
        await page.getByRole('button', { name: 'Qo\'shilish' }).click();
        await expect(page.locator('.chess-arena__action-title')).toHaveText('Keyingi raqib topilmoqda', { timeout: 20_000 });
    }
    await pages[0].screenshot({ path: `${SHOTS}/arena-searching-1280.png` });

    await Promise.all(pages.map((page) => page.waitForURL(/games\/chess\/game\//, { timeout: 60_000 })));
    await Promise.all(pages.map((page) => page.waitForSelector('.chess-play[data-you]')));
    const byColor = new Map();
    for (const page of pages) {
        byColor.set(page, await colorOf(page));
    }
    const whites = pages.filter((page) => byColor.get(page) === 'white');
    const blacks = pages.filter((page) => byColor.get(page) === 'black');
    expect(whites.length).toBe(2);
    expect(blacks.length).toBe(2);
    await expect(pages[0].locator('.chess-play__title')).toContainText('Arena');

    for (const white of whites) {
        await white.waitForSelector('.chess-play[data-ply="0"]');
        await playMove(white, 'e2', 'e4');
    }
    for (const black of blacks) {
        await black.waitForSelector('.chess-play[data-ply="1"]');
        await playMove(black, 'e7', 'e5');
    }
    for (const white of whites) {
        await white.waitForSelector('.chess-play[data-ply="2"]');
        await white.locator('.chess-play__actions .chess-btn--danger').click();
        await white.locator('dialog[open] [data-confirm]').click();
    }
    for (const page of pages) {
        await expect(page.locator('dialog.chess-result[open]')).toBeVisible({ timeout: 30_000 });
        await expect(page.locator('dialog.chess-result .chess-result__rating-new, dialog.chess-result .chess-result__rating-note').first()).toBeVisible({ timeout: 30_000 });
    }
    await expect(pages.find((page) => byColor.get(page) === 'black').locator('dialog.chess-result h2')).toHaveText('Siz yutdingiz');

    const viewer = pages[0];
    await viewer.goto(`${BASE}/uz/games/chess/arena/${arenaId}`);
    await viewer.waitForSelector('.chess-table');
    const stored = await viewer.evaluate(() => JSON.parse(document.getElementById('chess-boot').textContent).data.rows.map((row) => [row.handle, row.points, row.games]));
    await expect.poll(async () => viewer.evaluate(() => Array.from(document.querySelectorAll('.chess-table tbody tr:not(.chess-arena__gap)')).map((row) => [row.querySelector('.chess-arena__name').textContent.replace(/ \(siz\)$/, ''), Number(row.querySelector('.chess-arena__points strong').textContent), Number(row.querySelector('.chess-arena__games').textContent)]).sort((a, b) => a[0].localeCompare(b[0]))), { timeout: 20_000 }).toEqual([...stored].sort((a, b) => a[0].localeCompare(b[0])));
    expect(stored.filter((row) => row[1] === 2).length).toBeGreaterThanOrEqual(2);
    await expect(viewer.locator('.chess-badge').first()).toBeVisible();
    const chips = await viewer.locator('.chess-badge').evaluateAll((nodes) => nodes.map((node) => [node.textContent, node.getAttribute('aria-label'), node.getAttribute('title')]));
    expect(chips.length).toBeGreaterThan(0);
    for (const [text, label, title] of chips) {
        expect(['+', '=', '\u2212']).toContain(text);
        expect(['G\'alaba', 'Durang', 'Mag\'lubiyat']).toContain(label);
        expect(title).toBe(label);
    }
    await viewer.evaluate(() => window.scrollTo(0, 0));
    await expect(viewer.locator('.fixed.z-999999')).toBeHidden({ timeout: 15_000 });
    await viewer.screenshot({ path: `${SHOTS}/arena-standings-1280.png` });
    for (const entry of sessions) {
        await entry.context.close();
    }
});
