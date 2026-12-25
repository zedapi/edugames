import { execFileSync } from 'node:child_process';
import { expect, test } from '@playwright/test';
import { BASE, QA, SHOTS, colorOf, connected, dismissConsent, openHub, playSequence, signedIn, startQuick, MATE_IN_TWELVE } from './support.js';

function restartChessServer(stop) {
    const command = stop
        ? `kill $(cat ${QA}/chess.pid); rm -f ${QA}/chess.pid`
        : `cd ${QA}; bash ./up.sh`;
    execFileSync('bash', ['-c', command], { stdio: 'ignore' });
}

test('lobby states: empty list, no search result, bad code, bot offer after 45 seconds', async ({ browser }) => {
    const a = await signedIn(browser, 'bekzod2013');
    await openHub(a.page);
    await expect(a.page.locator('.chess-empty__title')).toBeVisible({ timeout: 20_000 });
    await a.page.screenshot({ path: `${SHOTS}/state-empty-list.png` });

    await a.page.locator('#chess-lobby-search').fill('zzzzzz');
    await expect(a.page.locator('.chess-lobby__list .chess-empty')).toContainText('zzzzzz');
    await a.page.screenshot({ path: `${SHOTS}/state-search-no-result.png` });
    await a.page.locator('#chess-lobby-search').fill('');

    await a.page.getByRole('button', { name: 'Do\'st bilan o\'ynash' }).click();
    await a.page.locator('#chess-code-input').fill('000000');
    await a.page.getByRole('button', { name: 'Qo\'shilish' }).click();
    await expect(a.page.locator('.chess-notice--error')).toBeVisible();
    await a.page.screenshot({ path: `${SHOTS}/state-refused-code.png` });
    await a.page.getByRole('button', { name: 'Do\'st bilan o\'ynash' }).click();

    await a.page.getByRole('button', { name: 'Raqib topish' }).click();
    await expect(a.page.locator('.chess-offer')).toBeVisible({ timeout: 55_000 });
    await a.page.screenshot({ path: `${SHOTS}/state-bot-offer.png` });
    await a.page.locator('.chess-searching button').click();
    await a.context.close();
});

test('expired challenge, then session expired and server unavailable banners', async ({ browser }) => {
    const a = await signedIn(browser, 'jasur_07');
    const b = await signedIn(browser, 'malika_sh');
    await Promise.all([openHub(a.page), openHub(b.page)]);
    const row = a.page.locator('.chess-row', { hasText: 'malika_sh' });
    await expect(row).toBeVisible({ timeout: 20_000 });
    await row.getByRole('button', { name: /chaqirish/i }).click();
    await expect(a.page.locator('.chess-incoming__card--sent')).toBeVisible();
    await expect(b.page.locator('.chess-incoming__card[role="alertdialog"]')).toBeVisible();
    await expect(a.page.locator('.chess-notice')).toContainText('vaqtida javob bermadi', { timeout: 45_000 });
    await a.page.screenshot({ path: `${SHOTS}/state-challenge-expired.png` });
    await expect(b.page.locator('.chess-notice')).toContainText('muddati tugadi');

    await b.context.clearCookies();
    await b.context.setOffline(true);
    await b.page.waitForTimeout(1500);
    await b.context.setOffline(false);
    await expect(b.page.locator('.chess-conn--error')).toContainText('Sessiyangiz tugadi', { timeout: 45_000 });
    await expect(b.page.getByRole('button', { name: 'Raqib topish' })).toBeDisabled();
    await expect(b.page.locator('body')).not.toContainText('Ulanmoqda');
    await b.page.screenshot({ path: `${SHOTS}/state-session-expired.png` });

    restartChessServer(true);
    await expect(a.page.locator('.chess-conn--error')).toContainText('ulanib bo\'lmayapti', { timeout: 60_000 });
    await expect(a.page.getByRole('button', { name: 'Raqib topish' })).toBeDisabled();
    await expect(a.page.locator('body')).not.toContainText('Ulanmoqda');
    await a.page.screenshot({ path: `${SHOTS}/state-server-unavailable.png` });
    await expect(a.page.locator('.chess-conn--error a[href*="bot"]')).toBeVisible();
    restartChessServer(false);
    await expect(a.page.locator('.chess-conn')).toBeHidden({ timeout: 60_000 });
    await a.context.close();
    await b.context.close();
});

test('draw offer, phrases, mute, rematch, report with retry, block, resume', async ({ browser }) => {
    const a = await signedIn(browser, 'sardor_uz');
    const b = await signedIn(browser, 'temur_a');
    await startQuick(a.page, b.page, '10+0');
    const colors = await playSequence([a.page, b.page], MATE_IN_TWELVE.slice(0, 4));
    const first = colors.white;
    const second = colors.black;

    await first.getByRole('button', { name: 'Durang taklifi' }).click();
    await expect(second.locator('.chess-note', { hasText: 'durang taklif' })).toBeVisible();
    await second.screenshot({ path: `${SHOTS}/state-draw-offer.png` });
    await second.getByRole('button', { name: 'Rad etish' }).click();
    await expect(first.locator('.chess-note', { hasText: 'rad etdi' })).toBeVisible();

    await first.getByRole('button', { name: 'Omad tilayman!' }).click();
    await expect(second.locator('.chess-strip__meta').first()).toContainText('Omad tilayman!');
    await first.locator('.chess-icon-btn[aria-haspopup="menu"]').click();
    await first.getByRole('menuitem', { name: 'Iboralarni o\'chirish' }).click();
    await second.getByRole('button', { name: 'Rahmat!' }).click();
    await expect(first.locator('.chess-strip__meta').first()).not.toContainText('Rahmat!');

    await first.getByRole('button', { name: 'Taslim bo\'lish' }).click();
    await first.locator('dialog[open] [data-confirm]').click();
    for (const page of [first, second]) {
        await expect(page.locator('#chessResult:not([hidden])')).toBeVisible();
    }
    await expect(second.locator('#chessResult')).toContainText('Siz yutdingiz');
    await second.screenshot({ path: `${SHOTS}/state-result-short.png` });

    await first.getByRole('button', { name: 'Revanj' }).click();
    await expect(second.getByRole('button', { name: 'Revanjni qabul qilish' })).toBeVisible();
    await second.screenshot({ path: `${SHOTS}/state-rematch-offer.png` });

    await expect(second.getByRole('button', { name: 'Shikoyat' })).toBeEnabled({ timeout: 30_000 });
    await second.getByRole('button', { name: 'Shikoyat' }).click();
    await second.getByRole('button', { name: 'Shikoyat yuborish' }).click();
    await expect(second.locator('[data-chess-note="report"][data-kind="ok"]')).toBeVisible({ timeout: 20_000 });
    await second.screenshot({ path: `${SHOTS}/state-report-sent.png` });
    await second.getByRole('button', { name: 'Orqaga' }).click();

    await second.getByRole('button', { name: 'Bloklash' }).click();
    await expect(second.locator('[data-chess-note="block"][data-kind="ok"]')).toContainText('boshqa uchrashmaysiz');
    await expect(second.getByRole('button', { name: 'Revanjni qabul qilish' })).toHaveCount(0);
    await second.screenshot({ path: `${SHOTS}/state-blocked.png` });

    await second.goto(`${BASE}/uz/games/chess/history`);
    await expect(second.locator('.chess-games__item').first()).toBeVisible();
    await second.screenshot({ path: `${SHOTS}/state-history-after-game.png` });
    await expect(second.locator('.chess-blocks .chess-row').first()).toBeVisible({ timeout: 15_000 });
    await second.locator('.chess-blocks .chess-row').first().getByRole('button', { name: /blokdan chiqarish/i }).click();
    await expect(second.locator('.chess-blocks .chess-row')).toHaveCount(0, { timeout: 15_000 });
    await a.context.close();
    await b.context.close();
});

test('resume replaces the search block while a game runs', async ({ browser }) => {
    const a = await signedIn(browser, 'nilufar_k');
    const b = await signedIn(browser, 'bekzod2013');
    await startQuick(a.page, b.page, '5+3');
    await openHub(a.page);
    await expect(a.page.locator('.chess-resume')).toBeVisible({ timeout: 20_000 });
    await a.page.screenshot({ path: `${SHOTS}/state-resume.png` });
    await a.page.locator('.chess-resume a').click();
    await a.page.waitForSelector('.chess-play[data-status="active"]');
    await a.page.locator('.chess-play__actions .chess-btn--danger').click();
    await a.page.locator('dialog[open] [data-confirm]').click();
    await expect(b.page.locator('#chessResult:not([hidden])')).toBeVisible();
    await a.context.close();
    await b.context.close();
});
