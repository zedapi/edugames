import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';

const WINDOW = '#mpWinModal';
const PANEL = '#mpViewControlsPanel';
const SIZES = [[320, 568], [375, 667], [390, 844], [740, 360], [1366, 641], [1366, 768]];

const open = async (page, { pairs = 1, still = true, ...options } = {}) => {
    await page.emulateMedia({ reducedMotion: still ? 'reduce' : 'no-preference' });
    await page.addInitScript((count) => {
        let boot;

        Object.defineProperty(window, '__MATCH_PAIRS__', {
            get: () => boot,
            set: (value) => { boot = { ...value, pairs: value.pairs.slice(0, count) }; },
        });
        window.__sounds = 0;
        HTMLMediaElement.prototype.play = () => {
            window.__sounds += 1;

            return Promise.resolve();
        };
    }, pairs);

    return openGame(page, { game: 'match-pairs', answer: { '/plays': { ok: true } }, ...options });
};

const card = (page, side, number) => page.locator('.mp-card', { hasText: `QA-${side}-0${number}` });

async function pair(page, number) {
    await card(page, 'LEFT', number).click();
    await card(page, 'RIGHT', number).click();
}

async function finish(page) {
    await pair(page, 1);
    await expect(page.locator(WINDOW)).toBeVisible();
    await page.waitForTimeout(300);
}

const settings = async (page) => {
    await page.locator('#mpViewSettingsBtn').click();
    await expect(page.locator('#mpViewControls')).toHaveClass(/is-open/);
    await page.waitForTimeout(300);
};

const layout = (page) => page.evaluate(() => {
    const root = document.querySelector('#mpWinModal');
    const reached = (node) => {
        const { left, right, top, bottom } = node.getBoundingClientRect();

        return left >= 0 && top >= 0 && right <= window.innerWidth && bottom <= window.innerHeight
            && [top + 2, (top + bottom) / 2, bottom - 2].every((y) => node.contains(document.elementFromPoint((left + right) / 2, y)));
    };
    const words = [...root.querySelectorAll('.game-result__facts span, .game-result__facts dd, .game-result__action span')].flatMap((node) => {
        const text = node.firstChild;

        return [...text.data.matchAll(/\S+/g)].filter((word) => {
            const range = document.createRange();
            range.setStart(text, word.index);
            range.setEnd(text, word.index + word[0].length);

            return new Set([...range.getClientRects()].map((box) => Math.round(box.top))).size > 1;
        }).map((word) => word[0]);
    });
    const controls = [...root.querySelectorAll('button, a'), ...document.querySelectorAll('#mpHomeBtn, #mpViewSettingsBtn')];

    return {
        covered: controls.filter((node) => ! reached(node)).map((node) => node.id || node.textContent.trim() || 'close'),
        low: controls.filter((node) => node.getBoundingClientRect().height < 40).length,
        broken: words,
        hidden: root.scrollHeight - root.clientHeight,
        wide: root.scrollWidth - root.clientWidth,
    };
});

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test('match pairs shows the numbers of the round, and play again deals a clean one', async ({ page }) => {
    const { errors } = await open(page, { pairs: 2, still: false });
    await card(page, 'LEFT', 1).click();
    await card(page, 'RIGHT', 2).click();
    await expect(page.locator('.mp-card.is-mismatch')).toHaveCount(2);
    await expect(page.locator('.mp-card.is-flipped')).toHaveCount(0);
    await pair(page, 2);
    await expect(page.locator('#mpMatchesValue')).toHaveText('1 / 2');
    await pair(page, 1);
    await card(page, 'RIGHT', 1).evaluate((node) => {
        node.click();
        document.querySelector('#mpPreviewBtn').click();
    });

    const root = page.locator(WINDOW);
    await expect(root).toBeVisible();
    await expect(root).toHaveAttribute('data-tone', 'won');
    expect(await page.locator('.mp-card.is-preview').count()).toBe(0);
    await expect(page.locator('#mpWinModalTitle')).toHaveText('Barcha juftlar topildi');
    await expect(page.locator('#mpWinModalMessage')).toHaveText(/^Siz barcha kartalarni topdingiz/);
    await expect(root.locator('[data-result-fact="moves"]')).toHaveText('3');
    await expect(root.locator('[data-result-fact="accuracy"]')).toHaveText('67%');
    const time = await page.locator('#mpTimerValue').textContent();
    const seconds = Number(time.slice(3));
    expect(seconds).toBeGreaterThan(0);
    await expect(root.locator('[data-result-fact="time"]')).toHaveText(time);
    await expect(root.locator('[data-result-score]')).toHaveText(String(2 * 120 - 12 - seconds * 2));
    await expect(root.locator('.game-result__confetti span')).toHaveCount(36);
    await expect(root.locator('.game-result__action')).toHaveText([/Qayta o'ynash/, /To'plamga qaytish/, /Havolani nusxalash/]);
    await expect(root.locator('a.game-result__action')).toHaveAttribute('href', /^\/uz\/games\//);
    await expect(page.locator('#mpReplayBtn')).toBeFocused();
    await page.waitForTimeout(1100);
    await expect(page.locator('#mpTimerValue')).toHaveText(time);

    await page.locator('#mpReplayBtn').click();
    expect(await root.isHidden()).toBe(true);
    expect(await page.locator('.game-result__confetti').count()).toBe(0);
    await expect(page.locator('#mpTimerValue')).toHaveText('00:00');
    await expect(page.locator('#mpMatchesValue')).toHaveText('0 / 2');
    await expect(page.locator('#mpAccuracyValue')).toHaveText('100%');
    await expect(page.locator('#mpPreviewBtn')).toBeEnabled();
    await expect(page.locator('.mp-card')).toHaveCount(4);
    await expect(page.locator('.mp-card.is-flipped')).toHaveCount(0);
    expect(errors).toEqual([]);
});

for (const locale of ['es', 'ru']) {
    test(`match pairs keeps every action in sight in ${locale}`, async ({ page }) => {
        await open(page, { locale, consent: 'none' });
        await finish(page);

        for (const [width, height] of SIZES) {
            await page.setViewportSize({ width, height });
            await page.waitForTimeout(100);
            const seen = await layout(page);
            expect(seen, `${width}x${height}`).toEqual({ covered: [], low: 0, broken: [], hidden: 0, wide: 0 });
        }
    });
}

test('match pairs leaves the board to look at after the close button and after Escape', async ({ page }) => {
    await open(page);

    for (const close of [
        () => page.locator(`${WINDOW} [data-result-close]`).click(),
        () => page.keyboard.press('Escape'),
    ]) {
        await finish(page);
        await close();
        expect(await page.locator(WINDOW).isHidden()).toBe(true);
        await expect(card(page, 'RIGHT', 1)).toBeFocused();
        await expect(page.locator('.mp-card.is-matched')).toHaveCount(2);
        await card(page, 'LEFT', 1).click();
        await expect(page.locator('#mpAccuracyValue')).toHaveText('100%');
        await expect(page.locator('#mpPreviewBtn')).toBeDisabled();

        await settings(page);
        await page.locator('#mpRestartBtn').click();
        await expect(page.locator(PANEL)).toBeHidden();
        await expect(page.locator('.mp-card.is-matched')).toHaveCount(0);
        await expect(page.locator('#mpMatchesValue')).toHaveText('0 / 1');
    }
});

test('match pairs puts the open card away when the round ends, and copies the page address', async ({ page, context }) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: 'https://edugames.test' });
    await open(page, { size: [1366, 768] });
    await settings(page);
    await finish(page);
    await expect(page.locator(PANEL)).toBeHidden();
    await expect(page.locator('#mpReplayBtn')).toBeFocused();

    await page.locator(`${WINDOW} [data-result-copy]`).click();

    await expect(page.locator(`${WINDOW} [data-result-copy]`)).toHaveText('Nusxalandi');
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe('https://edugames.test/uz/games/match-pairs');
});

test('match pairs offers no size where the board flows down a phone', async ({ page }) => {
    await open(page, { pairs: 3 });
    await settings(page);

    await expect(page.locator(`${PANEL} .game-settings__label:visible`)).toHaveText(['Ovoz', 'To\'liq ekran', 'Qayta boshlash', 'Fon']);
    await page.locator(`${PANEL} [data-settings-page]`).click();
    await expect(page.locator(`${PANEL} .game-settings__label:visible`)).toHaveText(['Fon harakati']);
    await page.locator(`${PANEL} [data-settings-back]`).click();

    await page.setViewportSize({ width: 1366, height: 768 });
    await expect(page.locator(`${PANEL} .game-settings__label:visible`)).toHaveCount(5);
});

test('match pairs changes the sound, the size, the full screen and the background from the card', async ({ page }) => {
    await open(page, { pairs: 3, size: [1366, 768] });
    await settings(page);

    await expect(page.locator(`${PANEL} .game-settings__label`)).toHaveText(['Ovoz', 'O\'lcham', 'To\'liq ekran', 'Qayta boshlash', 'Fon', 'Fon harakati']);

    const sound = page.locator('#mpSoundBtn');
    await expect(sound).toHaveAttribute('aria-checked', 'true');
    await sound.click();
    await expect(sound).toHaveAttribute('aria-checked', 'false');
    await expect(page.getByRole('switch', { name: 'Ovoz', exact: true })).toHaveCount(1);
    expect(await page.evaluate(() => localStorage.getItem('edugames:match-pairs:sound'))).toBe('0');

    await page.locator('#mpZoomInBtn').click();
    await expect(page.locator('#mpZoomLabel')).toHaveText('110%');
    await page.locator('#mpZoomOutBtn').click();
    await expect(page.locator('#mpZoomLabel')).toHaveText('100%');

    const screen = page.locator('#mpFullscreenBtn');
    await screen.click();
    await expect(screen).toHaveAttribute('aria-checked', 'true');
    await screen.click();
    await expect(screen).toHaveAttribute('aria-checked', 'false');

    await page.locator(`${PANEL} [data-settings-page]`).click();
    await page.locator(`${PANEL} [data-game-bg-value="ocean"]`).click();
    await expect(page.locator('html')).toHaveAttribute('data-game-bg', 'ocean');
    await page.locator(`${PANEL} [data-settings-back]`).click();

    const last = page.locator('.mp-card').nth(2);
    await last.click();
    await expect(last).toHaveClass(/is-flipped/);
    expect(await page.locator('#mpViewSettingsBtn').getAttribute('aria-expanded')).toBe('true');
    expect(await page.evaluate(() => window.__sounds)).toBe(0);
    await sound.click();
    await last.click();
    expect(await page.evaluate(() => window.__sounds)).toBeGreaterThan(0);

    await page.keyboard.press('Escape');
    await expect(page.locator(PANEL)).toBeHidden();
    await expect(page.locator('#mpViewSettingsBtn')).toHaveAttribute('aria-expanded', 'false');
});

test('match pairs moves a closed card under the press, and a held key opens nothing more', async ({ page }) => {
    await open(page, { pairs: 2, still: false });
    const pressed = () => card(page, 'LEFT', 1).evaluate((node) => {
        node.click();

        return node.getAnimations().filter((animation) => animation.constructor === Animation).length;
    });

    expect(await pressed()).toBe(1);
    await page.waitForTimeout(250);
    expect(await pressed()).toBe(0);

    await card(page, 'LEFT', 1).focus();
    await page.keyboard.down('Enter');
    await card(page, 'LEFT', 2).focus();
    await page.keyboard.down('Enter');
    expect(await card(page, 'LEFT', 2).getAttribute('aria-pressed')).toBe('false');
    await page.keyboard.up('Enter');
    await page.keyboard.press('Enter');
    await expect(card(page, 'LEFT', 2)).toHaveClass(/is-flipped/);
});
