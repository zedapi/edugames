import { expect, test } from '@playwright/test';
import { gamePages } from './support/game-pages.mjs';
import { openFreeGame, startMatch, startRound } from './support/free-game-round.mjs';

const SIZES = [[390, 844], [844, 390], [1366, 768], [1920, 1080]];
const CARD = { light: 'rgb(255, 255, 255)', dark: 'rgb(18, 28, 51)' };
const BOARDS = [
    { game: 'colors', stage: '#colors-stage', start: startRound },
    { game: 'memory', stage: '#memory-stage', start: startRound },
    { game: 'flags', stage: '#game-screen', start: startRound },
    { game: 'colors', stage: '#mp-stage', start: (page) => startMatch(page, { players: 2 }) },
    { game: 'memory', stage: '#mp-stage', start: (page) => startMatch(page, { players: 2 }) },
];

const ground = (page, id, dark = false) => page.evaluate(({ chosen, night }) => {
    const root = document.documentElement;
    root.classList.toggle('dark', night);
    root.dataset.gameBg = chosen;
    root.toggleAttribute('data-game-bg-active', chosen !== 'plain');
}, { chosen: id, night: dark });

const seen = (page, stage) => page.evaluate((selector) => {
    const node = document.querySelector(selector);
    const match = node.classList.contains('match-stage');
    const { left, right } = node.getBoundingClientRect();
    const style = getComputedStyle(node, match ? '::before' : null);
    const inset = match && style.content !== 'none' ? parseFloat(style.left) : 0;

    return {
        veil: getComputedStyle(node.closest('.free-game-shell')).backgroundImage,
        card: style.backgroundColor,
        radius: style.borderTopLeftRadius,
        shadow: style.boxShadow !== 'none',
        sides: [left + inset, document.documentElement.clientWidth - right + inset].map(Math.round),
    };
}, stage);

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

for (const { game, stage, start } of BOARDS) {
    test(`${game} ${stage}: no veil, one card on a picture ground, nothing on a plain one`, async ({ page }) => {
        const { errors } = await openFreeGame(page, { game, size: [1366, 768] });
        await start(page);

        for (const [width, height] of SIZES) {
            await page.setViewportSize({ width, height });
            const size = `${width}x${height}`;

            for (const theme of ['light', 'dark']) {
                await ground(page, 'meadow', theme === 'dark');
                const picture = await seen(page, stage);
                expect(picture, `${size} ${theme}`).toMatchObject({ veil: 'none', card: CARD[theme], radius: '24px', shadow: true });
                expect(Math.min(...picture.sides), `${size} ${theme}`).toBeGreaterThanOrEqual(width >= 1024 ? Math.floor(width * 0.05) : 8);
            }

            await ground(page, 'plain');
            expect(await seen(page, stage), `${size} plain`).toEqual({ veil: 'none', card: 'rgba(0, 0, 0, 0)', radius: '0px', shadow: false, sides: [0, 0] });
        }

        expect(errors).toEqual([]);
    });
}
