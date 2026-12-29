import { expect, test } from '@playwright/test';
import { check, dimensions, KINDS, measured, NOTICES, online, open, score, wrong } from './support/online-tug-layout.mjs';
import { ask, inSafari, LONG_NAMES, QUESTIONS, settled, turn } from './support/online-tug-match.mjs';

test.describe.configure({ timeout: 180_000 });

for (const [upright, side] of [['390x844', '844x390'], ['390x664', '750x342'], ['320x568', '568x320'], ['360x640', '640x360'], ['375x667', '667x375'], ['768x1024', '1024x768']]) {
    test(`looks after a turn like a page opened that way, ${upright} and ${side}${inSafari(['390x844', '768x1024'].includes(upright))}`, async ({ browser, page }) => {
        const options = { locale: 'de', names: LONG_NAMES };
        const wanted = {};
        const states = {
            ...Object.fromEntries(KINDS.map((kind) => [kind, (target) => ask(target, QUESTIONS[kind])])),
            wrong: async (target) => {
                await ask(target, QUESTIONS.longPicture);
                await wrong(target, 3);
            },
            ...Object.fromEntries(['paused', 'offline', 'finished', 'countdown', 'tiebreak'].map((name) => [name, async (target) => {
                await ask(target, QUESTIONS.longPicture);
                await target.evaluate(NOTICES[name]);
            }])),
        };

        const still = await browser.newPage();

        for (const size of [upright, side]) {
            await open(still, size, options);

            for (const [name, prepare] of Object.entries(states)) {
                await online(still);
                wanted[name] = { ...wanted[name], [size]: await measured(still, size, prepare) };
            }
        }

        await still.close();
        await open(page, upright, options);

        for (const [name, prepare] of Object.entries(states)) {
            await online(page);
            await prepare(page);

            for (const size of [side, upright, side, upright]) {
                await turn(page, ...dimensions(size));
                const seen = await check(page, size, `${name} after a turn`);

                expect.soft(seen.places, `${name} at ${size} after a turn`).toEqual(wanted[name][size]);
                expect.soft(seen.inSight, `${name} at ${size} after a turn: the right answer is in sight`).toBe(true);
            }
        }
    });
}

test('holds between the measured sizes too', async ({ page }) => {
    await open(page, '320x480', { locale: 'de', names: LONG_NAMES });
    await score(page, 9, 12);

    for (const kind of ['plain', 'longPicture', 'long', 'threePicture', 'words']) {
        await ask(page, QUESTIONS[kind]);

        for (const width of [320, 412, 479, 480, 560, 639, 640, 700, 767, 820, 932, 1023, 1024, 1180, 1379, 1600, 1920]) {
            for (const height of [320, 342, 375, 430, 480, 500, 501, 540, 600, 699, 701, 760, 761, 859, 860, 1000, 1180]) {
                if (height < 480 && width < 480) {
                    continue;
                }

                await page.setViewportSize({ width, height });
                await settled(page);
                await check(page, `${width}x${height}`, kind);
            }
        }
    }
});
