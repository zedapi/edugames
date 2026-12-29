import { readFileSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';

const SCENES = ['meadow', 'ocean', 'space', 'forest', 'tulips', 'samarkand', 'courtyard', 'khiva', 'peacock', 'steppe', 'canyon', 'tea'];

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

const storedAs = (page, key = 'edugames:game:background') => page.evaluate((name) => localStorage.getItem(name), key);
const standing = (page) => page.locator('html').getAttribute('data-game-bg');
const openBackgrounds = async (page) => {
    await page.locator('#tkViewSettingsBtn').click();
    await page.locator('[data-settings-page]').click();
    await expect(page.locator('#gameBgPage')).toBeVisible();
};

async function openMixed(page, value = 'mix') {
    await page.addInitScript((id) => {
        Math.random = () => 0;

        if (!sessionStorage.getItem('seeded')) {
            sessionStorage.setItem('seeded', '1');
            localStorage.setItem('edugames:game:background', id);
        }
    }, value);

    return openGame(page, { game: 'tickets', size: [1366, 768] });
}

test('"new every time" is kept and shows another moving ground at each load', async ({ page }) => {
    const { errors } = await openMixed(page);
    const seen = [];

    for (let load = 0; load < 6; load += 1) {
        if (load > 0) {
            await page.reload();
        }

        await expect(page.locator('html')).toHaveAttribute('data-game-bg-mix', '');
        const id = await standing(page);
        expect(SCENES).toContain(id);
        expect(id).not.toBe(seen.at(-1));
        expect(await storedAs(page)).toBe('mix');
        expect(await storedAs(page, 'edugames:game:background-last')).toBe(id);
        seen.push(id);
    }

    await state(page)('moving');
    await expect(page.locator('.game-scene')).toHaveAttribute('data-scene', seen.at(-1));
    expect(errors).toEqual([]);
});

test('a press on "new every time" shows another ground at once, and any other tile ends it', async ({ page }) => {
    const { errors } = await openMixed(page, 'meadow');
    await openBackgrounds(page);
    const mix = page.locator('[data-game-bg-value="mix"]');
    await expect(page.locator('html')).not.toHaveAttribute('data-game-bg-mix');

    let before = await standing(page);
    expect(before).toBe('meadow');

    for (let press = 0; press < 3; press += 1) {
        await mix.click();
        await expect(page.locator('html')).toHaveAttribute('data-game-bg-mix', '');
        await expect(mix).toHaveAttribute('aria-pressed', 'true');
        const now = await standing(page);
        expect(now).not.toBe(before);
        before = now;
    }

    await page.locator('[data-game-bg-value="ocean"]').click();
    await expect(page.locator('html')).not.toHaveAttribute('data-game-bg-mix');
    await expect(mix).toHaveAttribute('aria-pressed', 'false');
    expect(await storedAs(page)).toBe('ocean');
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-game-bg', 'ocean');
    await expect(page.locator('html')).not.toHaveAttribute('data-game-bg-mix');
    expect(errors).toEqual([]);
});

test('a ground named in the address wins over "new every time"', async ({ page }) => {
    await openMixed(page);
    const html = readFileSync(path.join(gamePages(), 'tickets.uz.html'), 'utf8');
    await page.route((url) => url.search === '?bg=ocean', (route) => route.fulfill({ contentType: 'text/html', body: html }));

    await page.goto(`${page.url()}?bg=ocean`);

    await expect(page.locator('html')).toHaveAttribute('data-game-bg', 'ocean');
    await expect(page.locator('html')).not.toHaveAttribute('data-game-bg-mix');
    expect(await storedAs(page)).toBe('mix');
});

test('blocked storage does not stop "new every time"', async ({ page }) => {
    await page.addInitScript(() => {
        for (const method of ['getItem', 'setItem', 'removeItem']) {
            const original = Storage.prototype[method];
            Storage.prototype[method] = function (key, ...rest) {
                if (String(key).startsWith('edugames:game:background')) {
                    throw new DOMException('blocked', 'SecurityError');
                }

                return original.call(this, key, ...rest);
            };
        }
    });
    const { errors } = await openGame(page, { game: 'tickets', size: [1366, 768] });
    await openBackgrounds(page);

    await page.locator('[data-game-bg-value="mix"]').click();

    await expect(page.locator('html')).toHaveAttribute('data-game-bg-mix', '');
    expect(SCENES).toContain(await standing(page));
    expect(await standing(page)).not.toBe('meadow');
    await state(page)('moving');
    expect(errors).toEqual([]);
});
