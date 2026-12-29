import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';

const GAMES = {
    tickets: { cluster: '#tkViewControls', toggle: '#tkViewSettingsBtn', panel: '#tkViewPanel', label: '#tkZoomLabel', screen: '#tkFullscreenBtn' },
    baraban: { cluster: '#viewControls', toggle: '#viewSettingsBtn', panel: '#viewControlsPanel', label: '#zoomLabel', screen: '#fullscreenBtn' },
};
const QUESTIONS = {
    success: true,
    answer_salt: 'harness',
    questions: [{ id: 'q1', type: 'single_choice', question: 'QA-PROMPT-01', options: ['QA-A', 'QA-B', 'QA-C', 'QA-D'], grade_token: 'harness' }],
    total: 1,
    title: 'Harness',
};
const SIZES = [[320, 568], [390, 844], [740, 360], [1366, 768]];

const open = (page, game, options = {}) => openGame(page, {
    game,
    size: [1366, 768],
    answer: { '/plays': { ok: true }, '/questions': QUESTIONS, '/answer': { success: true, correct: true, correct_option_ids: [] } },
    ...options,
});

const openCard = async (page, { cluster, toggle }) => {
    await page.locator(toggle).click();
    await expect(page.locator(cluster)).toHaveClass(/is-open/);
    await expect(page.locator(`${cluster} .view-controls-panel`)).toHaveCSS('opacity', '1');
};

const free = (locator) => locator.evaluate((element) => {
    const { left, right, top, bottom } = element.getBoundingClientRect();

    return left >= 0 && top >= 0 && right <= window.innerWidth && bottom <= window.innerHeight
        && element.contains(document.elementFromPoint((left + right) / 2, (top + bottom) / 2));
});

const pressed = (locator) => locator.evaluate(async (element) => {
    const { left, top, width, height } = element.getBoundingClientRect();

    element.click();

    const [move] = element.getAnimations().filter((animation) => animation.effect.getKeyframes().some((frame) => frame.scale === '0.93'));

    move?.pause();

    if (move) {
        move.currentTime = 72;
    }

    await new Promise((resolve) => {
        const { port1, port2 } = new MessageChannel();
        port1.onmessage = resolve;
        port2.postMessage(null);
    });

    const now = element.getBoundingClientRect();
    const result = {
        moves: Boolean(move) && now.width < width,
        shown: element.isConnected && getComputedStyle(element).visibility === 'visible',
        drift: Math.max(Math.abs(now.left + now.width / 2 - left - width / 2), Math.abs(now.top + now.height / 2 - top - height / 2)),
    };

    move?.play();

    return result;
});

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

for (const [game, parts] of Object.entries(GAMES)) {
    test.describe(`${game}: the settings card`, () => {
        test('changes the size, the full screen and the background', async ({ page }) => {
            const { errors } = await open(page, game);
            await openCard(page, parts);
            const panel = page.locator(parts.panel);
            const [down, up] = [panel.locator('.view-group--zoom .view-btn').first(), panel.locator('.view-group--zoom .view-btn').last()];
            const drawn = () => page.evaluate(() => getComputedStyle(document.querySelector('#barabanStage') ?? document.querySelector('.tk-play'))
                .getPropertyValue(document.querySelector('#barabanStage') ? '--game-scale' : '--tk-card-scale'));
            const before = Number(await drawn());

            await down.click();
            await expect(page.locator(parts.label)).toHaveText('90%');
            expect(Number(await drawn())).toBeLessThan(before);
            await up.click();
            await expect(page.locator(parts.label)).toHaveText('100%');

            for (let step = 0; step < 5 && await down.isEnabled(); step += 1) {
                await down.click();
            }

            await expect(down).toBeDisabled();

            await expect(page.locator(parts.label)).toHaveText(game === 'tickets' ? '70%' : '60%');
            await page.locator(parts.screen).click();
            await expect(page.locator(parts.screen)).toHaveAttribute('aria-checked', 'true');
            await page.locator(parts.screen).click();
            await expect(page.locator(parts.screen)).toHaveAttribute('aria-checked', 'false');

            await panel.locator('[data-settings-page]').click();
            await panel.locator('[data-game-bg-value="ocean"]').click();
            await expect(page.locator('html')).toHaveAttribute('data-game-bg', 'ocean');
            await expect(panel).toBeVisible();
            expect(errors).toEqual([]);
        });

        test('closes by its button, a press outside and Escape', async ({ page }) => {
            await open(page, game);

            for (const close of [
                () => page.locator(`${parts.panel} .game-settings__head [data-settings-close]`).click(),
                () => page.mouse.click(1300, 400),
                () => page.keyboard.press('Escape'),
            ]) {
                await openCard(page, parts);
                await close();
                await expect(page.locator(parts.panel)).toBeHidden();
                await expect(page.locator(parts.toggle)).toHaveAttribute('aria-expanded', 'false');
            }
        });

        test('shows every row, scrolling at the narrowest size only', async ({ page }) => {
            await open(page, game, { locale: 'es' });
            await openCard(page, parts);

            for (const [width, height] of SIZES) {
                await page.setViewportSize({ width, height });
                const controls = page.locator(`${parts.panel} button:visible`);
                await expect(controls).toHaveCount(game === 'baraban' && width <= 620 ? 3 : 5);
                expect(await page.locator(`${parts.panel} .game-settings__label:visible`)
                    .evaluateAll((labels) => labels.filter((label) => label.scrollWidth > label.clientWidth).length)).toBe(0);

                for (const control of await controls.all()) {
                    if (width === 320) {
                        await control.evaluate((element) => element.scrollIntoView({ block: 'nearest' }));
                    }

                    expect(await free(control), `${width}x${height} ${await control.getAttribute('title') ?? await control.textContent()}`).toBe(true);
                }

                await page.locator(`${parts.panel} [data-settings-page]`).click();
                await expect(page.locator('[data-settings-shield]')).toHaveCount(0);

                for (const [group, count] of [['general', 13], ['national', 12]]) {
                    await page.locator(`${parts.panel} [data-game-bg-group="${group}"]`).click();
                    await expect(controls).toHaveCount(count);
                    expect(await page.locator(`${parts.panel} .game-settings__label:visible`)
                        .evaluateAll((labels) => labels.filter((label) => label.scrollWidth > label.clientWidth).length)).toBe(0);

                    for (const control of await controls.all()) {
                        if (width === 320) {
                            await control.evaluate((element) => element.scrollIntoView({ block: 'nearest' }));
                        }

                        expect(await free(control), `${width}x${height} ${await control.getAttribute('title') ?? await control.textContent()}`).toBe(true);
                    }
                }

                await page.locator(`${parts.panel} [data-settings-back]`).click();
                await expect(page.locator('[data-settings-shield]')).toHaveCount(0);
            }
        });
    });
}

test('tickets: a pressed ticket moves, and its window opens over a closed card', async ({ page }) => {
    await open(page, 'tickets', { size: [390, 844] });
    await openCard(page, GAMES.tickets);
    const ticket = page.locator('.tk-card').first();

    const press = await pressed(ticket);
    expect(press).toMatchObject({ moves: true, shown: true });
    expect(press.drift).toBeLessThan(0.5);
    await expect(page.locator('.tk-reveal-dialog')).toBeVisible();
    await expect(page.locator(GAMES.tickets.panel)).toBeHidden();
    await expect(ticket).toBeHidden();
    expect(await free(page.locator(GAMES.tickets.toggle))).toBe(false);

    await page.keyboard.press('Escape');
    await expect(page.locator('.tk-reveal')).toBeHidden();
    await expect(page.locator(GAMES.tickets.panel)).toBeHidden();
    expect(await free(page.locator(GAMES.tickets.toggle))).toBe(true);
});

test('baraban: the language menu and the card close each other', async ({ page }) => {
    await open(page, 'baraban', { size: [390, 844] });
    const menu = page.locator('#languageMenu');

    await openCard(page, GAMES.baraban);
    await page.locator('#languageMenuBtn').click();
    await expect(menu).toBeVisible();
    await expect(page.locator(GAMES.baraban.panel)).toBeHidden();

    await openCard(page, GAMES.baraban);
    await expect(menu).toBeHidden();
    await expect(page.locator('#languageMenuBtn')).toHaveAttribute('aria-expanded', 'false');
});

test('baraban: spin and answers move, and the question window closes the card', async ({ page }) => {
    await open(page, 'baraban');
    const spin = page.locator('#spinButton');
    await expect(spin).toBeEnabled();

    const spun = await pressed(spin);
    expect(spun.moves).toBe(true);
    expect(spun.drift).toBeLessThan(0.5);

    await openCard(page, GAMES.baraban);
    await page.locator('#wheelCanvas').evaluate((canvas) => canvas.getAnimations().forEach((animation) => animation.finish()));
    await expect(page.locator('#winnerModal')).toBeVisible();
    await expect(page.locator(GAMES.baraban.toggle)).toHaveAttribute('aria-expanded', 'false');
    await expect(page.locator(GAMES.baraban.cluster)).toBeHidden();
    await page.locator('#openQuestionBtn').click();

    const option = page.locator('.baraban-option').first();
    await expect(option).toBeVisible();
    expect(await pressed(option)).toMatchObject({ moves: true, shown: true });
    await expect(page.locator('.baraban-option.is-correct')).toHaveCount(1);
    await expect(page.locator('.baraban-option__mark')).toHaveCount(1);
    await expect(page.locator('[data-correct-count]').first()).toHaveText('1');

    await page.locator('#continueQuestionBtn').click();
    await expect(page.locator(GAMES.baraban.cluster)).toBeVisible();
    await expect(page.locator(GAMES.baraban.panel)).toBeHidden();
});
