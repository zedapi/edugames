import { statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';
import { ROOT, read } from './support/play-page.mjs';

const KB = 1024;
const SCENES = ['meadow', 'ocean', 'space', 'forest', 'tulips', 'samarkand', 'courtyard', 'khiva', 'peacock', 'steppe', 'canyon', 'tea'];
const PARTS = Object.entries(JSON.parse(read('public/build/manifest.json')))
    .filter(([source]) => source.startsWith('resources/images/game-scenes/'))
    .map(([, entry]) => `/build/${entry.file}`);

const visit = async (page, ground, size) => {
    const asked = [];
    page.on('request', (request) => asked.push(new URL(request.url()).pathname));
    await page.addInitScript((id) => localStorage.setItem('edugames:game:background', id), ground);
    const { errors } = await openGame(page, { game: 'tickets', size });

    if (ground !== 'plain') {
        await expect(page.locator('.game-scene')).toHaveAttribute('data-scene-state', 'moving');
    }

    await page.waitForLoadState('networkidle');

    const paths = [...new Set(asked)];
    const weight = (list) => list.reduce((sum, name) => sum + statSync(path.join(ROOT, 'public', name)).size, 0);
    const plates = paths.filter((name) => /^\/assets\/game-backgrounds\/.+-(wide|tall)\./.test(name));
    const thumbs = paths.filter((name) => /^\/assets\/game-backgrounds\/.+-tile\./.test(name));
    const parts = paths.filter((name) => PARTS.includes(name));

    return { errors, plates, thumbs, parts, weight, player: paths.filter((name) => /^\/build\/assets\/player-/.test(name)) };
};

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

for (const [shape, size] of [['wide', [1366, 768]], ['tall', [390, 844]]]) {
    for (const ground of SCENES) {
        test(`${ground} loads one ${shape} picture and its own parts within 300 KB`, async ({ page }) => {
            const { errors, plates, thumbs, parts, weight } = await visit(page, ground, size);

            expect(errors).toEqual([]);
            expect(plates).toHaveLength(1);
            expect(plates[0]).toContain(`/${ground}-${shape}.`);
            expect(parts).not.toHaveLength(0);
            expect(weight(plates)).toBeLessThanOrEqual(120 * KB);
            expect(weight([...plates, ...parts])).toBeLessThanOrEqual(300 * KB);
            expect(thumbs.length).toBeLessThanOrEqual(1);
        });
    }
}

test('the plain ground loads no picture, no part and no player', async ({ page }) => {
    const { errors, plates, parts, player } = await visit(page, 'plain', [1366, 768]);

    expect(errors).toEqual([]);
    expect([...plates, ...parts, ...player]).toEqual([]);
});

for (const [shape, size] of [['wide', [1366, 768]], ['tall', [390, 844]]]) {
    test(`the closed card asks for one tile at most and the open page for all thirteen within 100 KB, ${shape}`, async ({ page }) => {
        const asked = new Set();
        page.on('request', (request) => {
            const { pathname } = new URL(request.url());

            if (/^\/assets\/game-backgrounds\/.+-tile\./.test(pathname)) {
                asked.add(pathname);
            }
        });
        await page.addInitScript(() => localStorage.setItem('edugames:game:background', 'ocean'));
        const { errors } = await openGame(page, { game: 'tickets', size });
        await page.waitForLoadState('networkidle');
        expect(asked.size).toBeLessThanOrEqual(1);

        await page.locator('#tkViewSettingsBtn').click();
        await expect(page.locator('[data-settings-page]')).toBeVisible();
        await page.waitForLoadState('networkidle');
        await page.waitForTimeout(300);
        expect(asked.size).toBeLessThanOrEqual(1);

        await page.locator('[data-settings-page]').click();
        await expect.poll(() => asked.size).toBe(13);
        expect([...asked].reduce((sum, name) => sum + statSync(path.join(ROOT, 'public', name)).size, 0)).toBeLessThanOrEqual(100 * KB);
        expect(errors).toEqual([]);
    });
}
