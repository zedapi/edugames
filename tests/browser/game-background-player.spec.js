import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';

const open = async (page, { ground = 'meadow', motion = true, game = 'tickets', size = [1366, 768], ...options } = {}) => {
    await page.addInitScript(({ id, moves }) => {
        localStorage.setItem('edugames:game:background', id);

        if (!moves) {
            localStorage.setItem('edugames:game:background-motion', 'off');
        }

        window.__draws = 0;
        const clear = CanvasRenderingContext2D.prototype.clearRect;
        CanvasRenderingContext2D.prototype.clearRect = function (...area) {
            if (this.canvas.closest?.('.game-scene')) {
                window.__draws += 1;
            }

            return clear.apply(this, area);
        };

        window.__drawn = [];
        const put = CanvasRenderingContext2D.prototype.drawImage;
        CanvasRenderingContext2D.prototype.drawImage = function (source, ...rest) {
            if (source instanceof HTMLImageElement) {
                window.__drawn.push(source.src);
            }

            return put.call(this, source, ...rest);
        };
    }, { id: ground, moves: motion });

    return openGame(page, { game, size, ...options });
};

const state = (page) => (name) => expect(page.locator('.game-scene')).toHaveAttribute('data-scene-state', name);
const drawsIn = async (page, ms) => {
    const before = await page.evaluate(() => window.__draws);
    await page.waitForTimeout(ms);

    return await page.evaluate(() => window.__draws) - before;
};
const choose = (page, id) => page.evaluate((chosen) => document.querySelector(`[data-game-bg-value="${chosen}"]`).click(), id);

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test('the scene moves, and stands still by its own switch', async ({ page }) => {
    const { errors } = await open(page);
    await state(page)('moving');
    expect(await drawsIn(page, 600)).toBeGreaterThan(5);

    await page.evaluate(() => document.querySelector('[data-game-bg-motion-switch]').click());
    await state(page)('still');
    expect(await drawsIn(page, 600)).toBe(0);

    await page.evaluate(() => document.querySelector('[data-game-bg-motion-switch]').click());
    await state(page)('moving');
    expect(errors).toEqual([]);
});

test('a stored switch and less motion asked by the device both leave one full frame', async ({ page }) => {
    await open(page, { motion: false });
    await state(page)('still');
    expect(await drawsIn(page, 400)).toBe(0);
    expect(await page.evaluate(() => window.__draws)).toBeGreaterThan(0);

    await page.evaluate(() => document.querySelector('[data-game-bg-motion-switch]').click());
    await state(page)('moving');
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await state(page)('still');
    expect(await drawsIn(page, 400)).toBe(0);
});

test('a hidden tab draws nothing and goes on when it is seen again', async ({ page }) => {
    await open(page);
    await state(page)('moving');
    const show = (hidden) => page.evaluate((value) => {
        Object.defineProperty(document, 'hidden', { configurable: true, get: () => value });
        document.dispatchEvent(new Event('visibilitychange'));
    }, hidden);

    await show(true);
    expect(await drawsIn(page, 500)).toBe(0);
    await show(false);
    expect(await drawsIn(page, 500)).toBeGreaterThan(5);
});

test('a picture that fails leaves the flat ground, and is asked for again at the next choice', async ({ page }) => {
    let refuse = true;
    const { errors } = await open(page, { ground: 'plain' });
    await page.route('**/ocean-wide.*', (route) => (refuse ? route.fulfill({ status: 404, body: '' }) : route.fallback()));

    await choose(page, 'ocean');
    await state(page)('failed');
    expect(await drawsIn(page, 300)).toBe(0);

    refuse = false;
    await choose(page, 'meadow');
    await state(page)('moving');
    await choose(page, 'ocean');
    await expect(page.locator('.game-scene')).toHaveAttribute('data-scene', 'ocean');
    await state(page)('moving');
    expect(errors).toEqual([]);
});

test('a phone turned on its side takes the wide picture and fills the screen', async ({ page }) => {
    const drawn = (name) => page.evaluate((part) => window.__drawn.some((source) => source.includes(part)), name);
    await open(page, { size: [390, 844], motion: false });
    await state(page)('still');
    expect([await drawn('meadow-tall'), await drawn('meadow-wide')]).toEqual([true, false]);

    await page.setViewportSize({ width: 844, height: 390 });
    await expect.poll(() => drawn('meadow-wide')).toBe(true);
    await state(page)('still');
    expect(await page.locator('.game-scene canvas').evaluate((canvas) => [canvas.width / canvas.clientWidth, canvas.clientWidth, canvas.clientHeight])).toEqual([1, 844, 390]);
});

test('the scene follows a board into full screen, under one wash in the dark theme', async ({ page }) => {
    await open(page, { game: 'colors', theme: 'dark', motion: false });
    await state(page)('still');
    const board = page.locator('.free-game-app');

    await board.evaluate((node) => node.requestFullscreen());
    await expect.poll(() => page.evaluate(() => document.fullscreenElement?.querySelectorAll(':scope > .game-scene').length)).toBe(1);
    const painted = await board.evaluate((node) => ({
        ground: getComputedStyle(node).backgroundImage,
        wash: getComputedStyle(node.querySelector('.game-scene'), '::after').backgroundColor,
    }));
    expect(painted.ground).toContain('meadow-wide');
    expect(painted.ground).not.toContain('gradient');
    expect(painted.wash).toBe('rgba(15, 23, 42, 0.52)');

    await page.evaluate(() => document.exitFullscreen());
    await expect.poll(() => page.evaluate(() => document.querySelector('.game-scene').parentNode === document.documentElement)).toBe(true);
});
