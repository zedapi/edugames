import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';

const WINDOW = '#finishModal';
const PANEL = '#viewControlsPanel';
const CELL = 'button.zk-value-cell:not(.used)';
const SIZES = [[320, 480], [320, 568], [375, 667], [390, 844], [740, 360], [1366, 641], [1366, 768]];
const SIX = [10000, 700, 400, 100, 0, -500].map((score, index) => ({ name: `${index + 1}-jamoa Buyuk ipak yo'lining bilimdonlari`.slice(0, 40), score }));

const open = (page, options = {}) => openGame(page, { game: 'jeopardy', answer: { '/plays': { ok: true } }, ...options });

const openBeforeLast = async (page, teams, options = {}) => {
    const opened = await open(page, options);

    await page.evaluate((stored) => {
        const { subjectSlug, questions } = window.ZAKOVAT_GAME;

        localStorage.setItem(`edugames:jeopardy:state:guest:${subjectSlug}`, JSON.stringify({ teams: stored, activeTeamIndex: 0, usedIds: questions.slice(1).map(({ id }) => id) }));
    }, teams);
    await page.reload();

    return opened;
};

const answer = async (page, right = true) => {
    await page.locator(CELL).first().click();
    await page.locator('#revealAnswerBtn').click();
    await page.locator(right ? '#markCorrectBtn' : '#markWrongBtn').click();
};

const finish = async (page, right = true) => {
    await answer(page, right);
    await expect(page.locator(WINDOW)).toBeVisible();
    await page.waitForTimeout(300);
};

const places = (page) => page.locator('.zk-place').evaluateAll((rows) => rows.map((row) => [...row.children].map((cell) => cell.textContent.replace(/[^\p{L}\d -]/gu, ''))));

const free = (locator) => locator.evaluate((element) => {
    const { left, right, top, bottom } = element.getBoundingClientRect();

    return left >= 0 && top >= 0 && right <= window.innerWidth && bottom <= window.innerHeight
        && [top + 2, (top + bottom) / 2, bottom - 2].every((y) => [left + 14, (left + right) / 2, right - 14].every((x) => element.contains(document.elementFromPoint(x, y))));
});

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test('jeopardy ends a whole round with its winner and places, and play again gives a clean one', async ({ page }) => {
    const { errors } = await open(page);

    for (let index = 0; index < 12; index += 1) {
        expect(await page.locator(WINDOW).isHidden()).toBe(true);
        await answer(page, index !== 1);
    }

    await expect(page.locator(WINDOW)).toBeVisible();
    await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'won');
    await expect(page.locator('#finishModalTitle')).toHaveText('Jamoa 1');
    await expect(page.locator(`${WINDOW} [data-result-score]`)).toHaveText(/^1\D?200$/);
    await expect(page.locator(`${WINDOW} .game-result__total-label`)).toHaveText('ball');
    expect(await places(page)).toEqual([['1', 'Jamoa 1', '1200'], ['2', 'Jamoa 2', '1100']]);
    await expect(page.locator('.zk-place--winner')).toHaveText(/Jamoa 1/);
    await expect(page.locator('.zk-place--winner')).toHaveCSS('border-color', 'rgb(252, 211, 77)');
    await expect(page.locator('.game-result__confetti span')).toHaveCount(36);
    await expect(page.locator('#playAgainBtn')).toBeFocused();

    await page.waitForTimeout(300);
    await page.locator('#playAgainBtn').click();
    expect(await page.locator(WINDOW).isHidden()).toBe(true);
    expect(await page.locator('#confirmModal').isHidden()).toBe(true);
    await expect(page.locator(CELL)).toHaveCount(12);
    await expect(page.locator('#chipAnswered')).toHaveText('0');
    await expect(page.locator('.zk-team-score')).toHaveText(['0', '0']);
    await answer(page);
    await expect(page.locator('.zk-team-score')).toHaveText(['100', '0']);
    expect(errors).toEqual([]);
});

test('jeopardy names no winner when teams share the first place', async ({ page }) => {
    await openBeforeLast(page, [{ name: 'Olmos', score: 200 }, { name: 'Yulduz', score: 300 }, { name: 'Chaqmoq', score: -500 }]);
    await finish(page);

    await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'finished');
    await expect(page.locator('#finishModalTitle')).toHaveText('O\'yin yakunlandi');
    await expect(page.locator(`${WINDOW} [data-result-score]`)).toHaveText('300');
    expect(await places(page)).toEqual([['1', 'Olmos', '300'], ['1', 'Yulduz', '300'], ['3', 'Chaqmoq', '-500']]);
    await expect(page.locator('.zk-place--winner')).toHaveCount(0);
    await expect(page.locator('.game-result__confetti')).toHaveCount(0);
});

test('jeopardy does not call a team that played alone the winner', async ({ page }) => {
    await openBeforeLast(page, [{ name: 'Olmos', score: -200 }]);
    await finish(page, false);

    await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'finished');
    await expect(page.locator('#finishModalTitle')).toHaveText('O\'yin yakunlandi');
    expect(await places(page)).toEqual([['1', 'Olmos', '-200']]);
    await expect(page.locator('.zk-place--winner')).toHaveCount(0);
});

test('jeopardy keeps every action in sight for six long names, and only the places scroll', async ({ page }) => {
    await openBeforeLast(page, SIX, { locale: 'ru', consent: 'none' });
    await finish(page);
    expect(await page.locator('#cookieConsentBanner').isHidden()).toBe(true);

    for (const [width, height] of SIZES) {
        await page.setViewportSize({ width, height });
        await page.waitForTimeout(100);

        for (const target of ['#playAgainBtn', '#toGamesBtn', '[data-result-copy]', '#homeBtn', '#viewSettingsBtn']) {
            expect(await free(page.locator(target)), `${target} at ${width}x${height}`).toBe(true);
        }

        expect(await page.locator(WINDOW).evaluate((root) => [root.scrollHeight - root.clientHeight, root.scrollWidth - root.clientWidth]), `${width}x${height}`).toEqual([0, 0]);
        expect(await page.locator('.zk-place').evaluateAll((rows) => rows.every((row) => row.scrollWidth <= row.clientWidth))).toBe(true);
        await page.locator('.zk-place').last().scrollIntoViewIfNeeded();
        expect(await page.locator('.zk-place').last().evaluate((row) => row.getBoundingClientRect().bottom - row.closest('[data-result-detail]').getBoundingClientRect().bottom)).toBeLessThanOrEqual(0);
    }
});

test('jeopardy opens its game settings over the result, keeps the keys there and shows a new name', async ({ page }) => {
    await openBeforeLast(page, [{ name: 'Olmos', score: 700 }, { name: 'Yulduz', score: 300 }]);
    await finish(page);
    await page.locator('#viewSettingsBtn').click();
    await page.locator('#settingsBtn').click();

    await expect(page.locator('#settingsModal')).toBeVisible();
    await expect(page.locator('#settingsCloseBtn')).toBeFocused();
    expect(await free(page.locator('#resetBtn'))).toBe(true);
    await page.keyboard.press('Shift+Tab');
    await expect(page.locator('#resetBtn')).toBeFocused();
    await page.locator('.zk-settings-team-name').first().fill('Burgut');
    await page.keyboard.press('Escape');

    expect(await page.locator('#settingsModal').isHidden()).toBe(true);
    await expect(page.locator(WINDOW)).toBeVisible();
    await expect(page.locator('#finishModalTitle')).toHaveText('Burgut');
    await expect(page.locator('#viewSettingsBtn')).toBeFocused();
    expect(await page.evaluate(() => document.body.style.overflow)).toBe('hidden');

    await page.locator('#viewSettingsBtn').click();
    await page.locator('#settingsBtn').click();
    await page.locator('#resetBtn').click();
    await page.locator('#confirmOkBtn').click();
    expect(await page.locator(WINDOW).isHidden()).toBe(true);
    expect(await page.evaluate(() => document.body.style.overflow)).toBe('hidden');
    await page.keyboard.press('Escape');
    expect(await page.evaluate(() => document.body.style.overflow)).toBe('');
});

test('jeopardy keeps the keyboard inside the result and leaves for the games', async ({ page }) => {
    await openBeforeLast(page, [{ name: 'Olmos', score: 700 }, { name: 'Yulduz', score: 300 }]);
    await finish(page);
    await page.keyboard.press('Escape');
    await expect(page.locator(WINDOW)).toBeVisible();

    const visited = [];

    for (let step = 0; step < 6; step += 1) {
        await page.keyboard.press('Tab');
        visited.push(await page.evaluate(() => document.activeElement.id || Object.keys(document.activeElement.dataset)[0]));
    }

    expect(visited).toEqual(['toGamesBtn', 'resultCopy', 'homeBtn', 'viewSettingsBtn', 'resultDetail', 'playAgainBtn']);
    await page.evaluate(() => {
        Object.defineProperty(document, 'referrer', { value: 'https://edugames.test/uz' });
        window.history.pushState({}, '');
    });
    const hub = page.waitForRequest((request) => request.isNavigationRequest() && request.url().endsWith('/uz/games/jeopardy'));
    await page.locator('#toGamesBtn').click();
    await hub;
});

test('jeopardy card is dark, switches the full screen and gives way to the game settings', async ({ page }) => {
    await open(page, { size: [1366, 768] });
    const toggle = page.locator('#viewSettingsBtn');

    await toggle.click();
    await expect(page.locator('#viewControls')).toHaveClass(/is-open/);
    await expect(page.locator(PANEL)).toHaveCSS('background-color', 'rgb(29, 41, 57)');
    await expect(page.locator(`${PANEL} .game-settings__row`)).toHaveText([/To'liq ekran/, /O'yin sozlamalari/]);

    const screen = page.locator('#fullscreenBtn');
    await screen.click();
    await expect(screen).toHaveAttribute('aria-checked', 'true');
    await screen.click();
    await expect(screen).toHaveAttribute('aria-checked', 'false');

    await page.keyboard.press('Escape');
    await expect(page.locator(PANEL)).toBeHidden();
    await toggle.click();
    await page.locator('#settingsBtn').click();
    await expect(page.locator('#settingsModal')).toBeVisible();
    await expect(page.locator(PANEL)).toBeHidden();
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await page.locator('#settingsCloseBtn').click();
    await expect(toggle).toBeFocused();
});

test('jeopardy moves the pressed tile and the pressed verdict', async ({ page }) => {
    await open(page);
    await page.evaluate(() => {
        window.pressed = [];
        const { animate } = Element.prototype;

        Element.prototype.animate = function record(...args) {
            window.pressed.push(this.id || this.className);

            return animate.apply(this, args);
        };
    });
    await answer(page);
    await answer(page, false);

    expect(await page.evaluate(() => window.pressed)).toEqual(['zk-value-cell', 'markCorrectBtn', 'zk-value-cell', 'markWrongBtn']);
});
