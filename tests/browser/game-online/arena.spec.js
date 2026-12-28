import { chromium, expect, test, webkit } from '@playwright/test';
import { existsSync } from 'node:fs';
import { NAMES, openArena, resize, showPlates } from '../support/online-tug-arena.mjs';

const SIZES = {
    '320x568': [173, 64, 64],
    '360x640': [194, 64, 64],
    '390x664': [211, 64, 64],
    '390x844': [211, 211, 211],
    '768x1024': [300, 300, 300],
    '844x390': [324, 56, 56],
    '667x375': [309, 56, 56],
    '1024x650': [412, 333, 327],
    '1280x720': [482, 430, 400],
    '1366x641': [403, 351, 321],
    '1440x900': [565, 475, 475],
    '1908x898': [563, 473, 473],
};
const KINDS = ['short', 'picture', 'long'];
const SHOTS = process.env.ARENA_SHOTS;

const arenaWidth = (width, height) => {
    if (width < 640) {
        return width - 24;
    }

    if (height <= 500) {
        return Math.round((width - 32) * 0.42);
    }

    return Math.min(width, 1380) - 48;
};

const figures = (page) => page.evaluate((names) => names.map((name) => {
    const image = document.querySelector(`[data-frame="${name}"]`);
    const canvas = document.createElement('canvas');

    canvas.width = image.naturalWidth;
    canvas.height = image.naturalHeight;
    const context = canvas.getContext('2d');

    context.drawImage(image, 0, 0);
    const { data } = context.getImageData(0, 0, canvas.width, canvas.height);
    let [left, top, right, bottom] = [canvas.width, canvas.height, 0, 0];

    for (let y = 0; y < canvas.height; y += 1) {
        for (let x = 0; x < canvas.width; x += 1) {
            if (data[(y * canvas.width + x) * 4 + 3] > 128) {
                left = Math.min(left, x);
                right = Math.max(right, x + 1);
                top = Math.min(top, y);
                bottom = Math.max(bottom, y + 1);
            }
        }
    }

    return { name, left: left / canvas.width, right: right / canvas.width, top: top / canvas.height, bottom: bottom / canvas.height };
}), NAMES);

const geometry = (page, boxes) => page.evaluate((list) => {
    const root = document.querySelector('[data-part="arena"]');
    const outer = root.getBoundingClientRect();
    const results = [];

    for (let lead = -6; lead <= 6; lead += 1) {
        window.arena.setLead(lead);

        for (const box of list) {
            const image = root.querySelector(`[data-frame="${box.name}"]`);
            const rect = image.getBoundingClientRect();

            results.push({
                lead,
                name: box.name,
                shown: getComputedStyle(image).visibility === 'visible',
                left: rect.left + box.left * rect.width - outer.left,
                right: outer.right - (rect.left + box.right * rect.width),
                top: rect.top + box.top * rect.height - outer.top,
                bottom: outer.bottom - (rect.top + box.bottom * rect.height),
                width: rect.width / outer.width,
                offset: (rect.left + rect.width / 2 - (outer.left + outer.width / 2)) / outer.width,
            });
        }
    }

    return results;
}, boxes);

for (const [engineName, engine] of [['chromium', chromium], ['webkit', webkit]]) {
    test.describe(engineName, () => {
        let browser;

        test.skip(() => !existsSync(engine.executablePath()), `${engineName} is not installed`);

        test.beforeAll(async () => {
            if (existsSync(engine.executablePath())) {
                browser = await engine.launch();
            }
        });

        test.afterAll(async () => {
            await browser?.close();
        });

        const open = async (options = {}) => {
            const context = await browser.newContext({ viewport: options.viewport ?? { width: 1440, height: 900 }, reducedMotion: options.motion ?? 'no-preference' });
            const page = await context.newPage();
            const requested = await openArena(page, options);

            return { context, page, requested };
        };

        for (const theme of ['light', 'dark']) {
            test(`keeps every child whole and below the plates in all sizes, ${theme}`, async () => {
                test.setTimeout(180_000);
                const { context, page } = await open({ theme, motion: 'reduce' });

                await page.evaluate((names) => window.arena.preload(names), NAMES);
                const boxes = await figures(page);

                await expect(page.locator('[data-frame="scene"]')).toHaveCSS('filter', theme === 'dark' ? 'brightness(0.88)' : 'none');

                for (const [size, heights] of Object.entries(SIZES)) {
                    const [width, height] = size.split('x').map(Number);

                    await page.setViewportSize({ width, height });

                    for (const [index, arena] of heights.entries()) {
                        const label = `${size} ${KINDS[index]}`;
                        const box = arenaWidth(width, height);

                        await resize(page, box, arena);
                        const rows = await geometry(page, boxes);

                        if (arena <= 64) {
                            expect(rows.filter((row) => row.shown), label).toEqual([]);

                            continue;
                        }

                        const plateBottom = 8 + (box < 640 ? 54 : 70);

                        for (const row of rows) {
                            const where = `${label} lead ${row.lead} ${row.name}`;

                            expect(row.shown, where).toBe(true);
                            expect(Math.min(row.left, row.right), where).toBeGreaterThanOrEqual(-0.5);
                            expect(row.bottom, where).toBeGreaterThanOrEqual(-0.5);
                            expect(row.top, where).toBeGreaterThanOrEqual(plateBottom);
                            expect(row.width, where).toBeLessThanOrEqual(0.821);
                            expect(row.offset, where).toBeCloseTo(-row.lead / 6 * 0.09, 2);
                        }
                    }
                }

                await context.close();
            });
        }

        test('shows the still picture with its children in a low band', async () => {
            const { context, page } = await open({ markup: 'still' });

            await resize(page, 366, 100);
            const frame = page.locator('[data-frame="scene"]');

            await expect(frame).toBeVisible();
            const [picture, band] = [await frame.boundingBox(), await page.locator('[data-part="arena"]').boundingBox()];

            expect(picture.height).toBeGreaterThan(70);
            expect(picture.x).toBeGreaterThanOrEqual(band.x);
            expect(picture.x + picture.width).toBeLessThanOrEqual(band.x + band.width);

            await context.close();
        });

        test('asks for the other moments only on preload and survives a missing one', async () => {
            const { context, page, requested } = await open({ broken: ['blue-pull'] });
            const moments = () => requested.filter((path) => /online-tug\/(blue|red)-/.test(path));

            expect(moments()).toEqual([]);
            await page.evaluate(() => window.arena.preload(['blue-pull', 'red-pull']));
            expect(moments().some((path) => path.includes('red-pull'))).toBe(true);
            expect(await page.evaluate(() => window.failed)).toEqual(['blue-pull']);

            await page.evaluate(() => window.arena.answer('blue'));
            await page.waitForTimeout(300);
            await expect(page.locator('[data-part="arena"]')).toHaveAttribute('data-moment', 'scene');
            await expect(page.locator('[data-frame="scene"]')).toHaveCSS('opacity', '1');

            await context.close();
        });

        test('does not move while nobody answers', async () => {
            const { context, page } = await open();

            await page.evaluate((names) => window.arena.preload(names), NAMES);
            const before = await page.screenshot();

            await page.waitForTimeout(5000);
            expect((await page.screenshot()).equals(before)).toBe(true);
            expect(await page.evaluate(() => document.getAnimations().length)).toBe(0);

            await context.close();
        });

        test('never paints two pictures of the children during a movement', async () => {
            const { context, page } = await open();

            await page.evaluate((names) => window.arena.preload(names), NAMES);
            const seen = await page.evaluate(() => new Promise((resolve) => {
                const frames = [...document.querySelectorAll('[data-frame]')];
                const travel = document.querySelector('[data-arena-travel]');
                const lean = document.querySelector('[data-arena-lean]');
                const result = { counts: new Set(), sequence: [], places: new Set(), leans: new Set() };
                const steps = [
                    [50, () => { window.arena.setLead(1); window.arena.answer('blue'); }],
                    [500, () => { window.arena.setLead(0); window.arena.answer('red'); }],
                    [650, () => { window.arena.setLead(1); window.arena.answer('blue'); }],
                    [1000, () => window.arena.answer('blue')],
                    [2600, () => window.arena.answer('red')],
                    [2650, () => window.arena.finish('red-win')],
                ];
                const start = performance.now();
                const read = () => {
                    const elapsed = performance.now() - start;

                    while (steps.length && steps[0][0] <= elapsed) {
                        steps.shift()[1]();
                    }

                    const visible = frames.filter((frame) => Number(getComputedStyle(frame).opacity) > 0).map((frame) => frame.dataset.frame);

                    result.counts.add(visible.length);

                    if (result.sequence.at(-1) !== visible.join('+')) {
                        result.sequence.push(visible.join('+'));
                    }

                    result.places.add(getComputedStyle(travel).transform);
                    result.leans.add(getComputedStyle(lean).transform);

                    if (elapsed < 3200) {
                        requestAnimationFrame(read);
                    } else {
                        resolve({ counts: [...result.counts], sequence: result.sequence, places: result.places.size, leans: result.leans.size });
                    }
                };

                requestAnimationFrame(read);
            }));

            expect(seen.counts).toEqual([1]);
            expect(seen.sequence).toEqual(['scene', 'blue-pull', 'red-pull', 'blue-pull', 'scene', 'red-win']);
            expect(seen.places).toBeGreaterThan(3);
            expect(seen.leans).toBeGreaterThan(3);

            await context.close();
        });

        test('changes picture and place without a passage under reduced motion, also when set mid-movement', async () => {
            const { context, page } = await open();
            const state = () => page.evaluate(() => ({
                moment: document.querySelector('[data-part="arena"]').dataset.moment,
                place: Math.round(new DOMMatrix(getComputedStyle(document.querySelector('[data-arena-travel]')).transform).m41 * 10) / 10,
                lean: getComputedStyle(document.querySelector('[data-arena-lean]')).transform,
                running: document.getAnimations().length,
            }));

            await page.evaluate((names) => window.arena.preload(names), NAMES);
            await page.evaluate(() => { window.arena.setLead(6); window.arena.answer('blue'); });
            await page.emulateMedia({ reducedMotion: 'reduce' });
            await expect.poll(async () => (await state()).moment).toBe('blue-pull');
            expect(await state()).toMatchObject({ lean: 'none', running: 0, place: -129.6 });

            const at = await page.evaluate(() => {
                window.arena.setLead(-6);
                window.arena.answer('red');

                return {
                    moment: document.querySelector('[data-part="arena"]').dataset.moment,
                    place: Math.round(new DOMMatrix(getComputedStyle(document.querySelector('[data-arena-travel]')).transform).m41 * 10) / 10,
                    running: document.getAnimations().length,
                };
            });

            expect(at).toEqual({ moment: 'red-pull', place: 129.6, running: 0 });

            await context.close();
        });

        test('travels at once on reset and when the page asks for a still arena', async () => {
            const { context, page } = await open();
            const places = await page.evaluate(async () => {
                const travel = document.querySelector('[data-arena-travel]');
                const place = () => Math.round(new DOMMatrix(getComputedStyle(travel).transform).m41 * 10) / 10;

                window.arena.setLead(6);
                await new Promise((resolve) => setTimeout(resolve, 600));
                window.arena.reset();
                const afterReset = place();
                const { createArena } = await import('/arena.js');

                createArena(document.querySelector('[data-part="arena"]'), { reducedMotion: true }).setLead(-6);

                return [afterReset, place()];
            });

            expect(places).toEqual([0, 129.6]);

            await context.close();
        });

        test('is one picture with the text of the state for a screen reader', async () => {
            const { context, page } = await open();

            await page.evaluate(() => window.arena.setText('Ko\'k jamoa 2 qadam oldinda'));
            await expect(page.getByRole('img')).toHaveCount(1);
            await expect(page.getByRole('img', { name: 'Ko\'k jamoa 2 qadam oldinda' })).toBeVisible();

            await context.close();
        });

        test('takes pictures for the eye', async () => {
            test.skip(!SHOTS, 'ARENA_SHOTS names no folder');

            for (const theme of ['light', 'dark']) {
                for (const [size, height] of [['390x844', 211], ['844x390', 324], ['1366x641', 403], ['1440x900', 565]]) {
                    const [width, viewport] = size.split('x').map(Number);
                    const { context, page } = await open({ theme, viewport: { width, height: viewport }, motion: 'reduce' });

                    await resize(page, arenaWidth(width, viewport), height);
                    await page.evaluate((names) => window.arena.preload(names), NAMES);

                    for (const [label, lead, finish] of [['start', 0, null], ['blue', 3, 'blue'], ['red-far', -6, 'red'], ['win', 6, 'blue-win']]) {
                        await page.evaluate(([value, move]) => {
                            window.arena.reset();
                            window.arena.setLead(value);

                            if (move?.endsWith('-win')) {
                                window.arena.finish(move);
                            } else if (move) {
                                window.arena.answer(move);
                            }
                        }, [lead, finish]);
                        await showPlates(page);
                        await page.locator('[data-part="arena"]').screenshot({ path: `${SHOTS}/${engineName}-${size}-${theme}-${label}.png` });
                    }

                    await context.close();
                }
            }
        });
    });
}
