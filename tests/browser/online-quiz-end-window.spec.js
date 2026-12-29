import { expect, test } from '@playwright/test';
import { gamePages } from './support/game-pages.mjs';
import { openRoom } from './support/online-quiz-live.mjs';

const CARD = '#oqViewControlsPanel';
const GEAR = '[data-oq-view-settings]';
const REPLAY = '.oq-final-actions [data-replay-room]';
const CLOSE = '#oqFinalCloseBtn';
const SIZES = [[320, 568], [390, 844], [740, 360], [1366, 768]];

const rooms = [];
const open = async (page, { motion = 'reduce', ...options } = {}) => {
    await page.emulateMedia({ reducedMotion: motion });
    const room = await openRoom(page, options);
    rooms.push(room);

    return room;
};

const free = (locator) => locator.evaluate((element) => {
    const { left, right, top, bottom } = element.getBoundingClientRect();

    return left >= 0 && top >= 0 && right <= window.innerWidth && bottom <= window.innerHeight
        && element.scrollWidth <= element.clientWidth
        && [top + 2, (top + bottom) / 2, bottom - 2].every((y) => element.contains(document.elementFromPoint((left + right) / 2, y)));
});

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test.afterEach(() => rooms.splice(0).forEach((room) => room.close()));

test('the card opens, each row does its work and it closes', async ({ page }) => {
    const { errors } = await open(page, { role: 'host', enter: false });
    const sound = page.locator('#oqSoundBtn');
    await page.locator(GEAR).click();

    await expect(page.locator(`${CARD} .game-settings__label`)).toHaveText(['Ovoz', 'O\'yin sozlamalari', 'Fon', 'Fon harakati']);
    await expect(sound).toHaveRole('switch');
    await expect(sound).toHaveAttribute('aria-checked', 'true');
    await sound.click();
    await expect(sound).toHaveAttribute('aria-checked', 'false');
    await expect(page.locator('#oqMuteToggle')).toBeChecked();
    expect(await page.evaluate(() => JSON.parse(localStorage.getItem('edugames:online-quiz:prefs')).muted)).toBe(true);

    const ground = page.locator(`${CARD} [data-game-bg-value]`).nth(2);
    await page.locator(`${CARD} [data-settings-page]`).click();
    await ground.click();
    await expect(ground).toHaveAttribute('aria-pressed', 'true');
    await page.locator(`${CARD} [data-settings-back]`).click();

    await page.locator(`${CARD} .game-settings__head [data-settings-close]`).click();
    await expect(page.locator(CARD)).toBeHidden();
    await expect(page.locator(GEAR)).toBeFocused();
    expect(errors).toEqual([]);
});

test('the session settings open over the card and Escape closes one layer at a time', async ({ page }) => {
    await open(page, { enter: false });
    const row = page.locator(`${CARD} [data-oq-settings]`);
    await page.locator(GEAR).click();
    await row.click();
    await expect(page.locator('#oqSettingsModal .oq-modal-card')).toBeVisible();

    await page.keyboard.press('Escape');
    await expect(page.locator('#oqSettingsModal')).toBeHidden();
    expect(await page.locator(GEAR).getAttribute('aria-expanded')).toBe('true');
    await expect(row).toBeFocused();

    await row.click();
    await page.locator('#oqSettingsCloseBtn').click();
    await expect(page.locator('#oqSettingsModal')).toBeHidden();
    expect(await page.locator(GEAR).getAttribute('aria-expanded')).toBe('true');
    await expect(row).toBeFocused();

    await page.keyboard.press('Escape');
    await expect(page.locator(CARD)).toBeHidden();
});

test('an open card keeps its focus through a lost connection, and open settings through room states', async ({ page }) => {
    const { room, push } = await open(page, { enter: false });
    const sound = page.locator('#oqSoundBtn');
    await expect(page.locator('#oqConnState')).toHaveClass(/is-online/);
    await page.locator(GEAR).click();
    await sound.focus();
    await page.evaluate(() => window.__roomDrop());
    await expect(page.locator('#oqConnState')).toHaveClass(/is-online/);
    await expect(sound).toBeVisible();
    await expect(sound).toBeFocused();

    await push([room.player.lastState()]);
    await expect(page.locator('#oqRoom')).toBeVisible();
    expect(await page.locator('.view-controls').isHidden()).toBe(true);
    await page.locator('#oqSettingsBtn').click();
    await expect(page.locator('#oqSettingsModal')).toHaveClass(/is-open/);
    await page.locator('#oqVolumeRange').focus();
    await push([room.player.lastState(), { ...room.player.lastState(), hostAway: null }]);
    await expect(page.locator('#oqSettingsModal .oq-modal-card')).toBeVisible();
    await expect(page.locator('#oqVolumeRange')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(page.locator('#oqSettingsModal')).toBeHidden();
});

test('a pupil plays a round to the places and leaves from the one filled button', async ({ page }) => {
    const { room, join, start, next, answerAll, push, seat, errors } = await open(page, { classmates: 4, motion: 'no-preference' });
    await join();
    await start();

    for (let question = 1; question <= 5; question += 1) {
        const option = page.locator('#oqOptions .oq-option').first();
        await expect(option).toBeEnabled();
        const pressed = await option.evaluate((button) => {
            button.click();

            return button.getAnimations().some((animation) => animation.effect.getTiming().duration === 180);
        });
        expect(pressed).toBe(true);
        await expect.poll(() => seat.lastState().myAnswerIndex).toBe(0);
        await answerAll();
        await next();
        await next();
        await push();
    }

    const final = page.locator('#oqFinal');
    await expect(final).toBeVisible();
    await expect(final).toHaveClass(/is-revealing/);
    await expect(page.locator('#oqFinalSuspense')).toBeVisible();
    await page.locator(CLOSE).focus();
    await push([{ ...seat.lastState(), hostAway: null }]);
    await expect(final).toHaveClass(/is-revealing/);
    await expect(page.locator(CLOSE)).toBeFocused();

    expect(await page.locator(REPLAY).isHidden()).toBe(true);
    await expect(page.locator(CLOSE)).toHaveCSS('background-color', 'rgb(70, 95, 255)');
    await expect(page.locator('#oqPodium [data-rank="1"] .oq-podium-score')).toContainText(String(room.host.lastState().winnerScore));

    for (const [width, height] of SIZES) {
        await page.setViewportSize({ width, height });
        await expect.poll(() => free(page.locator(CLOSE)), { message: `${width}x${height}` }).toBe(true);
    }

    await page.keyboard.press('Enter');
    await expect(page.locator('#oqLobby')).toBeVisible();
    expect(await final.isHidden()).toBe(true);
    expect(errors).toEqual([]);
});

test('a host runs a round, and the end buttons keep their focus through later states', async ({ page }) => {
    const { room, seat, answerAll, push, errors } = await open(page, { role: 'host', classmates: 3 });
    await page.locator('#oqTopStartBtn').click();

    for (let question = 1; question <= 5; question += 1) {
        await expect.poll(() => seat.lastState().status).toBe('question');
        await answerAll();
        await push();
        await page.locator('#oqTopNextBtn').click();
        await page.locator('#oqTop5NextBtn').click();
    }

    const replay = page.locator(REPLAY);
    await expect(page.locator('#oqFinal')).toHaveClass(/is-reveal-done/);
    await expect(replay).toHaveCSS('background-color', 'rgb(70, 95, 255)');
    await expect(page.locator(CLOSE)).not.toHaveCSS('background-color', 'rgb(70, 95, 255)');
    await replay.focus();
    await replay.evaluate((button) => { window.__replay = button; });

    await room.player.call('quiz:room:leave', { pin: room.pin });
    await push([seat.lastState(), { ...seat.lastState(), statusReason: 'idle_timeout' }]);
    await expect(page.locator('#oqFinalReason')).toBeVisible();
    await expect(replay).toBeFocused();
    expect(await replay.evaluate((button) => button === window.__replay)).toBe(true);
    await expect(page.locator(CLOSE)).toBeVisible();
    expect(errors).toEqual([]);
});

test('the end stage shows its actions and three places on every screen, with the shared ground and type', async ({ page }) => {
    const { start, end, seat, push } = await open(page, { role: 'host', classmates: 4, locale: 'de' });
    await start();
    await end();
    await expect(page.locator('#oqFinal')).toHaveClass(/is-reveal-done/);

    for (const preset of ['yellow', 'ocean', 'midnight']) {
        await seat.call('quiz:host:settings', { theme: { preset } });
        await push();
        await expect(page.locator('#oqAppShell')).toHaveAttribute('data-room-theme', preset);
        await expect(page.locator('#oqFinal')).toHaveCSS('background-color', 'rgba(11, 18, 32, 0.94)');
        await expect(page.locator('.oq-final-copy h3')).toHaveCSS('color', 'rgb(255, 255, 255)');
        await expect(page.locator('.oq-final-copy h3')).toHaveCSS('font-weight', '800');
    }

    for (const [width, height] of SIZES) {
        await page.setViewportSize({ width, height });

        for (const action of [REPLAY, CLOSE]) {
            await expect.poll(() => free(page.locator(action)), { message: `${action} at ${width}x${height}` }).toBe(true);
        }

        const seen = await page.evaluate(() => {
            const title = document.querySelector('.oq-final-copy h3').getBoundingClientRect();

            return [...document.querySelectorAll('#oqPodium .oq-podium-slot')].map((slot) => {
                const box = slot.getBoundingClientRect();
                const apart = box.top >= title.bottom || box.left >= title.right;

                return { apart, inside: box.left >= 0 && box.right <= window.innerWidth };
            });
        });
        expect(seen, `${width}x${height}`).toEqual(Array(3).fill({ apart: true, inside: true }));
    }
});
