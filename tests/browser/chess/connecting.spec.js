import { expect, test } from '@playwright/test';
import { BASE, SHOTS, clearActive, createArena, dismissConsent, signedIn } from './support.js';

async function holdSocket(page) {
    let release = () => {};
    const gate = new Promise((resolve) => {
        release = resolve;
    });
    await page.route('**/api/chess/token', async (route) => {
        await gate;
        await route.continue();
    });
    return async () => {
        release();
    };
}

test('arena join is disabled with a connecting label until the socket is up, then works', async ({ browser }) => {
    const arenaId = createArena(60);
    const { page } = await signedIn(browser, 'jasur_07');
    await clearActive(page);
    await page.waitForTimeout(16_000);
    const open = await holdSocket(page);
    await page.goto(`${BASE}/uz/games/chess/arena/${arenaId}`);
    await dismissConsent(page);
    const card = page.locator('.chess-arena__action');
    await expect(card.getByRole('button')).toBeDisabled();
    await expect(card.getByRole('button', { name: 'Qo\'shilish' })).toBeDisabled();
    await page.screenshot({ path: `${SHOTS}/connecting-arena-1280.png` });
    await open();
    await expect(card.getByRole('button', { name: 'Qo\'shilish' })).toBeEnabled({ timeout: 20_000 });
    await card.getByRole('button', { name: 'Qo\'shilish' }).click();
    await expect(page.locator('.chess-arena__action-title')).toHaveText(/Keyingi raqib topilmoqda|Boshlanishini kuting|Boshlanishdan oldin/, { timeout: 20_000 });
});

test('hub controls that need the socket are disabled with a connecting label, then work', async ({ browser }) => {
    const { page } = await signedIn(browser, 'malika_sh');
    await clearActive(page);
    const open = await holdSocket(page);
    await page.goto(`${BASE}/uz/games/chess/`);
    await dismissConsent(page);
    const find = page.locator('.chess-hub button.chess-btn--tall');
    await expect(find).toBeDisabled();
    await expect(find).toContainText('Raqib topish');
    await expect(page.locator('.chess-hub .chess-empty').first()).toContainText('ulanmoqda');
    await page.getByRole('button', { name: /O'yin sozlamalari/ }).click();
    await page.getByRole('tab', { name: "Do'st" }).click();
    await expect(page.locator('[data-chess-panel="friend"]').getByRole('button', { name: 'Kod yaratish' })).toBeDisabled();
    await page.locator('.modal').getByRole('button', { name: 'Yopish' }).click();
    await open();
    await expect(find).toContainText('Raqib topish', { timeout: 20_000 });
    await expect(find).toBeEnabled();
    await find.click();
    await expect(page.locator('.chess-searching')).toBeVisible();
    await page.getByRole('button', { name: 'Bekor qilish' }).click();
});

test('a brand-new arena the socket server does not know yet is retried and then shown', async ({ browser }) => {
    const arenaId = createArena(60);
    const { page } = await signedIn(browser, 'jasur_07');
    await page.goto(`${BASE}/uz/games/chess/arena/${arenaId}`);
    await dismissConsent(page);
    await expect(page.locator('.chess-notice--error')).toHaveCount(0);
    await expect(page.locator('.chess-arena__meta')).toContainText('ishtirokchi');
    await expect(page.locator('.chess-arena__action').getByRole('button', { name: 'Qo\'shilish' })).toBeEnabled({ timeout: 45_000 });
    await expect(page.locator('.chess-notice')).toHaveCount(0, { timeout: 45_000 });
});
