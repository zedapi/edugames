import { expect, test } from '@playwright/test';

/**
 * Three session-start facts live only at runtime: the first press of the only
 * CTA starts the game through the name dialog, a class session never asks for a
 * leaderboard nickname, and the pinned counter stays out of the tree until it
 * has a value.
 *
 * O-79: this config never runs in CI, so every result here is manual-only.
 */

const LOCALE = 'ru';
const PATH = `/${LOCALE}/games/mental-arithmetic`;
const SETTINGS_KEY = 'edugames:free-games:mental-arithmetic:settings';
const PLAYER_NAME_KEY = 'edugames:free-games:player-name';

const SETTINGS = {
    method: 'group',
    operation: 'addsub',
    law: 'simple',
    digits: 1,
    numbers: 2,
    examples: 5,
    pause_ms: 4000,
    soundEnabled: false,
    volumePercent: 0,
    zoomPercent: 100,
};

/** Every write that reaches the leaderboard surface, whichever session produced it. */
const LEADERBOARD_WRITE = /\/api\/free-games\/mental-arithmetic\/(rounds|rankings|progress)$/;

const isLeaderboardWrite = (request) => request.method() === 'POST' && LEADERBOARD_WRITE.test(new URL(request.url()).pathname);

async function dismissConsent(page) {
    const banner = page.locator('#cookieConsentBanner');
    if (await banner.count() && await banner.isVisible()) {
        const accept = banner.locator('button', { hasText: /.+/ }).first();
        if (await accept.count()) await accept.click({ force: true }).catch(() => {});
    }
}

/** `playerName: null` seeds a visitor the leaderboard has never met. */
async function seed(page, { settings = SETTINGS, playerName = 'QA Browser' } = {}) {
    await page.addInitScript(({ settingsKey, settings: seeded, nameKey, name }) => {
        window.localStorage.setItem(settingsKey, JSON.stringify(seeded));
        if (name) window.localStorage.setItem(nameKey, name);
        else window.localStorage.removeItem(nameKey);
        window.localStorage.setItem('edugames:theme', 'light');
    }, { settingsKey: SETTINGS_KEY, settings, nameKey: PLAYER_NAME_KEY, name: playerName });
}

async function visit(page) {
    await page.goto(PATH, { waitUntil: 'domcontentloaded' });
    await page.locator('.free-game-app').waitFor();
    await dismissConsent(page);
}

async function openPage(page, options = {}) {
    await seed(page, options);
    await visit(page);
}

/** A class session waits for the presenter: ask, reveal, next, as the real buttons do. */
async function presentUntilResult(page) {
    const deadline = Date.now() + 60_000;
    const modal = page.locator('#resultWindow');
    const buttons = [page.locator('#ma-ask-btn'), page.locator('#ma-reveal-next')];

    while (Date.now() < deadline && !(await modal.isVisible())) {
        for (const button of buttons) {
            if (await button.isVisible()) await button.click({ timeout: 2000 }).catch(() => {});
        }
        await page.waitForTimeout(350);
    }
}

const CANCEL_PATHS = [
    ['escape', (page) => page.keyboard.press('Escape')],
    ['backdrop', (page) => page.locator('#name-modal').click({ position: { x: 4, y: 4 } })],
    ['close button', (page) => page.locator('#name-modal .modal-close').click()],
    ['cancel button', (page) => page.locator('#name-modal .modal-buttons .home-btn').click()],
];

test.describe('mental arithmetic session start', () => {
    test('starts the session on the first press of the start button', async ({ page }) => {
        await openPage(page, { settings: { ...SETTINGS, method: 'individual' }, playerName: null });

        const dialog = page.locator('#name-modal');
        await expect(dialog).toBeHidden();

        await page.locator('#ma-start-btn').click();
        await expect(dialog).toBeVisible();

        await page.locator('#player-name').fill('QA Browser');
        await page.locator('#name-modal-save-btn').click();

        // No second press: saving the name is the same click that has to start
        // the run, which is what keeps the fullscreen request a user gesture.
        await expect(dialog).toBeHidden();
        await expect(page.locator('#ma-stage')).toBeVisible();
        await expect(page.locator('.free-game-app')).toHaveAttribute('data-screen', 'play');
        await expect(page.locator('#ma-countdown')).toBeVisible();
    });

    test('titles the name dialog for the entry it opens on', async ({ page }) => {
        await openPage(page, { settings: { ...SETTINGS, method: 'individual' }, playerName: null });

        // Both strings come from the page's own payload, so the case survives a
        // copy change and still fails when the wrong one is chosen.
        const copy = await page.evaluate(() => window.__FREE_GAME_CONFIG__.i18n);
        expect(copy.setName, 'the two dialog titles are the same string').not.toBe(copy.editName);

        const dialog = page.locator('#name-modal');
        const title = page.locator('#name-modal-title');

        await page.locator('#ma-start-btn').click();
        await expect(dialog).toBeVisible();
        await expect(title, 'a first entry was titled as an edit').toHaveText(copy.setName);

        await page.locator('#player-name').fill('QA Browser');
        await page.locator('#name-modal-save-btn').click();
        await expect(page.locator('#ma-stage')).toBeVisible();

        await page.locator('#ma-back-abort').click();
        await expect(page.locator('.free-game-app')).toHaveAttribute('data-screen', 'settings');

        await page.locator('#edit-name-btn').click();
        await expect(dialog).toBeVisible();
        await expect(title, 'an edit was titled as a first entry').toHaveText(copy.editName);
    });

    test('abandons the pending start on every cancel path', async ({ page }) => {
        await seed(page, { settings: { ...SETTINGS, method: 'individual' }, playerName: null });

        // A resumed start mints its round before it paints anything, so this
        // keeps watching after each path's own window has closed.
        const writes = [];
        page.on('request', (request) => {
            if (isLeaderboardWrite(request)) writes.push(new URL(request.url()).pathname);
        });

        const dialog = page.locator('#name-modal');
        const app = page.locator('.free-game-app');
        const stage = page.locator('#ma-stage');

        for (const [path, cancel] of CANCEL_PATHS) {
            await visit(page);
            await page.locator('#ma-start-btn').click();
            await expect(dialog).toBeVisible();

            await cancel(page);
            await expect(dialog, `${path} left the dialog open`).toBeHidden();
            await expect(app, `${path} started a session`).toHaveAttribute('data-screen', 'settings');

            // The identity control edits a nickname; it must not inherit the
            // start the player just abandoned (design §7 edge case 13).
            await page.locator('#edit-name-btn').click();
            await expect(dialog).toBeVisible();
            await page.locator('#player-name').fill('QA Browser');
            await page.locator('#name-modal-save-btn').click();
            await expect(dialog).toBeHidden();

            // Bounded, but it closes on the first signal a resumed start can
            // give rather than sleeping through a fixed window.
            await Promise.race([
                page.waitForRequest(isLeaderboardWrite, { timeout: 3000 }).catch(() => {}),
                stage.waitFor({ state: 'visible', timeout: 3000 }).catch(() => {}),
            ]);

            // Soft, so one leaking path does not hide the state of the other
            // three: the enumeration is the case (retro-13).
            await expect.soft(app, `saving a name after ${path} resumed the abandoned start`).toHaveAttribute('data-screen', 'settings', { timeout: 3000 });
            await expect.soft(stage, `saving a name after ${path} opened the board`).toBeHidden({ timeout: 3000 });
            expect.soft(writes, `saving a name after ${path} minted a leaderboard round`).toEqual([]);
        }
    });

    test('runs a class session for a nameless visitor and writes no score', async ({ page }) => {
        const writes = [];
        page.on('request', (request) => {
            if (isLeaderboardWrite(request)) writes.push(new URL(request.url()).pathname);
        });

        await openPage(page, { settings: { ...SETTINGS, examples: 3, pause_ms: 500 }, playerName: null });

        // The case proves nothing unless the name really is absent.
        expect(await page.evaluate((key) => window.localStorage.getItem(key), PLAYER_NAME_KEY)).toBeNull();
        await expect(page.locator('#player-display-name')).toHaveClass(/is-placeholder/);

        await page.locator('#ma-start-btn').click();

        // Read before any assertion a relaxed gate would also fail: minting is
        // the first thing a class session must not do, and a check behind the
        // countdown is one no failing run can reach to report it. startGame()
        // awaits the round before it starts the run, so either signal means the
        // decision has been taken — and a fixed sleep here would instead eat the
        // countdown window the next assertion needs.
        const countdown = page.locator('#ma-countdown');
        await Promise.race([
            page.waitForRequest(isLeaderboardWrite, { timeout: 10_000 }).catch(() => {}),
            countdown.waitFor({ state: 'visible', timeout: 10_000 }).catch(() => {}),
        ]);
        expect(writes, 'a class session minted a leaderboard round').toEqual([]);

        // The countdown is transient and the race above already consumed it, so the
        // durable screen state is what proves a class session actually started.
        await expect(page.locator('.free-game-app')).toHaveAttribute('data-screen', 'play');
        await expect(page.locator('#name-modal')).toBeHidden();

        await presentUntilResult(page);
        await expect(page.locator('#resultWindow')).toBeVisible({ timeout: 60_000 });
        await expect(page.locator('#name-modal')).toBeHidden();

        await expect(page.locator('#resultWindow')).toHaveAttribute('data-tone', 'finished');
        await expect(page.locator('#resultWindow [data-result-total]'), 'a class session was graded').toBeHidden();

        // The gate above is the boundary a class session can actually cross.
        // submitScore()'s own nameless refusal cannot run here at all:
        // finishSession() calls it only for `individual && score > 0`, and it
        // returns on the absent round token before it ever reads the name.
        expect(writes, 'a nameless class session reached the leaderboard').toEqual([]);
    });

    test('never reveals the pinned counter before it has a value', async ({ page }) => {
        // The badge is cleared and restored between screens, so polling is what
        // catches an empty reveal; a single read after the countdown cannot.
        await page.addInitScript(() => {
            window.__progress = [];
            window.setInterval(() => {
                const badge = document.getElementById('ma-progress');
                if (!badge) return;
                window.__progress.push({
                    painted: badge.getClientRects().length > 0,
                    value: (document.getElementById('ma-progress-value')?.textContent ?? '').trim(),
                    countdown: document.getElementById('ma-countdown')?.hidden === false,
                });
            }, 50);
        });

        await openPage(page, { settings: { ...SETTINGS, examples: 5, pause_ms: 500 }, playerName: null });

        await page.locator('#ma-start-btn').click();
        await expect(page.locator('#ma-countdown')).toBeVisible();

        const badge = page.locator('#ma-progress');
        // Soft, so the sampled evidence below is reported in the same run.
        await expect.soft(badge, 'the empty badge was revealed during the countdown').toBeHidden({ timeout: 3000 });

        await expect(page.locator('#ma-flash')).toBeVisible({ timeout: 30_000 });
        await expect(badge).toBeVisible();
        await expect(page.locator('#ma-progress-value')).toHaveText(/^\d+\/\d+$/);
        await expect(page.locator('#ma-progress-label'), 'the counter announces nothing').not.toBeEmpty();
        await expect(badge).toHaveAttribute('title', /\S/);

        const samples = await page.evaluate(() => window.__progress);
        expect(samples.some((sample) => sample.countdown), 'the countdown was never sampled').toBe(true);
        expect(samples.filter((sample) => sample.painted && sample.value === ''), 'the badge was painted with nothing in it').toEqual([]);
    });
});
