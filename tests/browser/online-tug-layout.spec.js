import { expect, test } from '@playwright/test';
import { audit, weak } from './support/online-tug-fit.mjs';
import { check, KINDS, measured, NOTICES, online, open, score, sideways, titled, wrong } from './support/online-tug-layout.mjs';
import { ask, inSafari, LOCALES, LONG_NAMES, openMatch, QUESTIONS, settled, SPECTATOR, turn } from './support/online-tug-match.mjs';

const inFrame = (page, selector) => page.locator(selector).evaluate((node) => {
    const place = node.getBoundingClientRect();
    const frame = document.querySelector('[data-panel]').getBoundingClientRect();
    const middle = document.elementFromPoint(place.left + place.width / 2, place.top + place.height / 2);

    return place.height > 20 && place.top >= frame.top && place.bottom <= Math.min(frame.bottom, innerHeight) && node.contains(middle);
});
const SIZES = ['320x568', '360x640', '390x844', '390x664', '768x1024', '844x390', '667x375', '1024x650', '1280x720', '1366x641', '1440x900', '1908x898'];
const SAFARI_SIZES = ['320x568', '390x844', '844x390', '1024x650'];
const TABLE = {
    '320x568': { arena: [173, 64, 64], question: [32, 18, 18], answers: [64, 64, 56], columns: [2, 2, 1] },
    '360x640': { arena: [194, 64, 64], question: [32, 18, 18], answers: [64, 64, 56], columns: [2, 2, 1] },
    '390x844': { arena: [211, 211, 211], question: [52, 20, 20], answers: [88, 88, 56], columns: [2, 2, 1] },
    '390x664': { arena: [211, 64, 64], question: [32, 18, 18], answers: [64, 64, 56], columns: [2, 2, 1] },
    '768x1024': { arena: [300, 295, 300], question: [52, 28, 28], answers: [88, 88, 88], columns: [2, 2, 2] },
    '844x390': { arena: [324, 56, 56], question: [30, 18, 18], answers: [68, 56, 52], columns: [2, 2, 1] },
    '667x375': { arena: [309, 56, 56], question: [30, 18, 18], answers: [68, 56, 52], columns: [2, 2, 1] },
    '1024x650': { arena: [411, 333, 327], question: [32, 22, 22], answers: [68, 60, 60], columns: [4, 2, 2] },
    '1280x720': { arena: [481, 429, 400], question: [32, 22, 22], answers: [68, 60, 60], columns: [4, 2, 2] },
    '1366x641': { arena: [402, 350, 321], question: [32, 22, 22], answers: [68, 60, 60], columns: [4, 2, 2] },
    '1440x900': { arena: [564, 474, 475], question: [56, 32, 32], answers: [108, 88, 88], columns: [4, 2, 2] },
    '1908x898': { arena: [562, 472, 473], question: [56, 32, 32], answers: [108, 88, 88], columns: [4, 2, 2] },
};
const SCROLLS = { '320x568': ['long', 'longPicture', 'uzbekPicture'] };

const ONE_LINE = ['plain', 'sum', 'chain', 'compare'];

test.describe.configure({ timeout: 180_000 });

for (const size of SIZES) {
    test(`keeps the measured sizes of the approved layout at ${size}${inSafari(SAFARI_SIZES.includes(size))}`, async ({ page }) => {
        const errors = await open(page, size);
        const wanted = TABLE[size];

        for (const [index, kind] of ['plain', 'picture', 'long'].entries()) {
            await ask(page, QUESTIONS[kind]);
            const seen = await check(page, size, kind);

            expect.soft(seen.stage, `arena, ${kind}`).toBeGreaterThanOrEqual(wanted.arena[index] - 2);
            expect.soft(seen.question, `question, ${kind}`).toBe(wanted.question[index]);
            expect.soft(Math.min(...seen.answers), `answers, ${kind}`).toBeGreaterThanOrEqual(wanted.answers[index]);
            expect.soft(seen.columns, `columns, ${kind}`).toBe(wanted.columns[index]);
            expect.soft(seen.strip && sideways(size), `scores as a strip beside it, ${kind}`).toBe(sideways(size) && kind !== 'plain');
            expect.soft(seen.scroll > 0, `scrolls, ${kind}`).toBe((SCROLLS[size] || []).includes(kind));
        }

        expect(errors).toEqual([]);
    });

    test(`keeps text, picture, answers, clock and buttons apart in every question at ${size}`, async ({ page }) => {
        const errors = await open(page, size, { names: LONG_NAMES });

        await score(page, 18, 13);

        for (const kind of KINDS) {
            const { options } = QUESTIONS[kind];

            await ask(page, QUESTIONS[kind]);
            const seen = await check(page, size, `${kind}, open`);

            expect.soft(seen.scroll > 0, `${size} ${kind} scrolls`).toBe((SCROLLS[size] || []).includes(kind));
            expect.soft(ONE_LINE.includes(kind) ? seen.lines : 1, `${size} ${kind}: a sum stays on one line`).toBe(1);
            await page.evaluate(() => window.stage.choose(1));
            const chosen = await check(page, size, `${kind}, chosen`);

            expect.soft(chosen.places, `${size} ${kind}: a press moves nothing`).toEqual(seen.places);

            for (const right of [0, options.length - 1]) {
                await ask(page, QUESTIONS[kind]);
                await wrong(page, right);
                const waiting = await check(page, size, `${kind}, wait after a wrong answer, right one ${right + 1}`);

                expect.soft(waiting.places.stage, `${size} ${kind}: the wait adds no row`).toEqual(seen.places.stage);
                expect.soft(waiting.answers, `${size} ${kind}: the wait keeps the answers`).toEqual(seen.answers);
                expect.soft(waiting.inSight, `${size} ${kind}: the right answer ${right + 1} is in sight`).toBe(true);
            }

            await ask(page, QUESTIONS[kind]);
            await page.evaluate(() => window.stage.answer(1, 1, 700));
            const right = await check(page, size, `${kind}, right`);

            await settled(page);
            expect.soft((await check(page, size, `${kind}, a moment later`)).places, `${size} ${kind}: nothing moves later`).toEqual(right.places);
        }

        expect(errors).toEqual([]);
    });

    test(`shows every notice whole in every language at ${size}${inSafari(SAFARI_SIZES.includes(size))}`, async ({ browserName, page }) => {
        for (const locale of browserName === 'webkit' ? ['de'] : LOCALES) {
            const errors = await open(page, size, { locale, names: LONG_NAMES });

            for (const kind of locale === 'uz' ? ['plain', 'longPicture'] : ['longPicture']) {
                for (const [name, show] of Object.entries(NOTICES)) {
                    await online(page);
                    await ask(page, QUESTIONS[kind]);
                    await page.evaluate(show);
                    expect.soft(await titled(page, name), `${locale} ${name}: its own words`).toBe(true);
                    const seen = await check(page, size, `${locale}, ${name} after ${kind}`);

                    expect.soft(seen.strip, `${size} ${name}: the arena stays`).toBe(false);
                }
            }

            await online(page);
            await page.evaluate((question) => window.stage.deciding(question), QUESTIONS.longPicture);
            await check(page, size, `${locale}, deciding question`);
            await page.evaluate(() => window.stage.answer(3, -1, 0));
            await check(page, size, `${locale}, wrong in the deciding question`);
            expect.soft(await inFrame(page, '[data-spent]'), `${locale} ${size}: the sentence about the used attempt`).toBe(true);
            expect(errors).toEqual([]);
        }
    });

    test(`keeps the parts apart with text at 200 % at ${size}`, async ({ page }) => {
        const errors = await open(page, size, { scale: 2, locale: 'de' });
        const large = { scale: 2, narrow: true };

        await score(page, 18, 13);

        for (const kind of KINDS) {
            await ask(page, QUESTIONS[kind]);
            await check(page, size, `200 %, ${kind}`, large);
            await wrong(page, QUESTIONS[kind].options.length - 1);
            expect.soft((await check(page, size, `200 %, ${kind}, wrong`, large)).inSight, `200 % ${size} ${kind}: the right answer is in sight`).toBe(true);
        }

        for (const [name, show] of Object.entries(NOTICES)) {
            await online(page);
            await page.evaluate(show);
            expect.soft(await titled(page, name), `200 % ${name}: its own words`).toBe(true);
            await check(page, size, `200 %, ${name}`, large);
        }

        expect(errors).toEqual([]);
    });
}

const WATCHED = { plain: [1, 12], longPicture: [120] };
const SETS = { long: "4-sinf matematika: ko'p xonali sonlarni ko'paytirish va bo'lish, qoldiqli bo'lish va matnli masalalar, ikkinchi yarim yil uchun takrorlash", short: 'Kasrlar' };
const placed = (page) => page.evaluate(() => Object.fromEntries(['.og-bar', '[data-set-name]', '[data-clock-value]', '.og-tool', '[data-stage]', '.og-plate', '[data-score]', '[data-question-text]', '[data-answer]'].map((name) => [name, [...document.querySelectorAll(name)].map((node) => {
    const { left, top, width, height } = node.getBoundingClientRect();

    return (name === '[data-set-name]' ? [left] : [left, top, width, height]).map((value) => Math.round(value * 10) / 10).join();
})])));
const eye = (page) => page.locator('[data-match] [data-watchers]');

for (const size of [...SIZES, '1920x1064']) {
    test(`SEC-15: the sign of the viewers moves nothing and lies on nothing at ${size}${inSafari([...SAFARI_SIZES, '1920x1064'].includes(size))}`, async ({ browserName, page }) => {
        const width = Number(size.split('x')[0]);

        for (const [theme, scale, timeLimitSec, name] of [['light', 1, 180, 'long'], ['dark', 1, 600, 'short'], ['light', 2, 300, 'long'], ['dark', 2, 180, 'short']]) {
            const large = scale > 1 ? { scale, narrow: true } : {};
            const errors = await open(page, size, { theme, scale, timeLimitSec, set: SETS[name], ...(scale === 1 && { names: LONG_NAMES }) });
            const watched = (spectatorCount) => page.evaluate(([count, sec]) => window.stage.play({ spectatorCount: count, remainingSec: sec, endsAt: Date.now() + sec * 1000 }), [spectatorCount, timeLimitSec - 1]);

            if (size === '1920x1064' && browserName === 'chromium') {
                await page.locator('[data-menu]').click();
                await page.locator('[data-row="full_screen"]').click();
                await page.locator('[data-settings-close]').click();
                await expect(page.locator('#ogMenu')).toBeHidden();
                expect(await page.evaluate(() => document.fullscreenElement?.id)).toBe('online-game');
            }

            for (const [kind, counts] of Object.entries(WATCHED)) {
                await watched(0);
                await ask(page, QUESTIONS[kind]);
                await expect(eye(page)).toBeHidden();
                const alone = await placed(page);

                for (const count of counts) {
                    const place = `${size} ${theme} ${scale} ${name} name, ${kind} ${count}`;

                    await watched(count);
                    await expect(eye(page), place).toBeVisible();
                    await expect(eye(page)).toHaveText(count > 99 ? '99+' : String(count));
                    await check(page, size, `${theme} ${scale} ${kind}, ${count} viewers`, large);
                    expect.soft(await placed(page), place).toEqual(alone);
                    expect.soft(await weak(page), place).toEqual([]);

                    if (width >= 640 && (scale === 1 || name === 'long')) {
                        expect.soft(await page.locator('[data-set-name]').evaluate((node) => node.scrollWidth > node.clientWidth), `${place}: only a long name gives way`).toBe(name === 'long');
                    }
                }

                await watched(0);
                await expect(eye(page)).toBeHidden();
                expect.soft(await placed(page), `${size} ${theme} ${scale} ${kind}, gone`).toEqual(alone);
            }

            expect(errors).toEqual([]);
        }
    });
}

test('SEC-15: with text at 200 % on the narrowest phone the sign waits until the clock leaves it room', async ({ page }) => {
    await open(page, '320x568', { scale: 2, timeLimitSec: 600 });
    const left = (seconds) => page.evaluate((sec) => window.stage.play({ spectatorCount: 12, remainingSec: sec, endsAt: Date.now() + sec * 1000 }), seconds);

    await ask(page, QUESTIONS.plain);
    await left(600);
    await expect(page.locator('[data-clock-value]')).toHaveText('10:00');
    await expect(eye(page)).toBeHidden();
    await check(page, '320x568', '200 %, 10:00', { scale: 2, narrow: true });
    await left(598);
    await expect(page.locator('[data-clock-value]')).toHaveText(/^9:/);
    await expect(eye(page)).toBeVisible();
    await check(page, '320x568', '200 %, 9:58', { scale: 2, narrow: true });
});

test('REG-11: the right answer stays in sight when the font arrives after a wrong one @turn', async ({ page }) => {
    for (const kind of ['plain', 'chain']) {
        let arrive;
        const font = new Promise((resolve) => { arrive = resolve; });
        const lettered = () => page.evaluate(() => [...document.fonts].some(({ family, status }) => family.includes('Onest') && status === 'loaded'));
        const inSight = async () => (await audit(page, { scale: 2, narrow: true })).inSight;

        await page.emulateMedia({ reducedMotion: 'reduce' });
        await page.setViewportSize({ width: 320, height: 568 });
        await openMatch(page, { scale: 2, font });
        await ask(page, QUESTIONS[kind]);
        await wrong(page, QUESTIONS[kind].options.length - 1);
        await settled(page);
        expect(await lettered(), `${kind}: the font is still on its way`).toBe(false);
        expect(await inSight(), `${kind}, before the font`).toBe(true);

        arrive();
        await expect.poll(lettered, `${kind}: the font is here`).toBe(true);
        await page.evaluate(() => document.fonts.ready);
        await settled(page);
        expect(await inSight(), `${kind}, after the font`).toBe(true);
    }
});

test('looks after a change of question like a page opened with it @turn', async ({ browserName, page }) => {
    const kinds = ['plain', 'picture', 'long', 'longPicture', 'uzbekPicture', 'threeLong', 'words', 'tall'];

    for (const size of browserName === 'webkit' ? ['390x844', '844x390'] : ['320x568', '390x844', '768x1024', '844x390', '1024x650', '1440x900']) {
        const wanted = {};

        for (const kind of kinds) {
            await open(page, size);
            wanted[kind] = await measured(page, size, (target) => ask(target, QUESTIONS[kind]));
        }

        await open(page, size);

        for (const before of kinds) {
            for (const kind of kinds.filter((name) => name !== before)) {
                await ask(page, QUESTIONS[before]);
                await ask(page, QUESTIONS[kind]);
                const seen = await check(page, size, `${kind} after ${before}`);

                expect.soft(seen.places, `${size} ${kind} after ${before}`).toEqual(wanted[kind]);
            }
        }
    }
});

test('keeps the answers under the thumb from question to question @turn', async ({ browserName, page }) => {
    const askings = ['48 + 27 = ?', '6000 + 8000 = ?', '125 x 8 + 375 : 5 - 100 = ?', QUESTIONS.words.question, QUESTIONS.picture.question, QUESTIONS.uzbekPicture.question, QUESTIONS.long.question];
    const sets = { numbers: ['75', '65', '74', '85'], large: ['14000', '1400', '68000', '2000'], words: QUESTIONS.words.options, signs: ['<', '=', '>'], three: ['16', '12', '11'], two: QUESTIONS.two.options, long: QUESTIONS.long.options };
    const tops = async (size, place) => {
        const found = {};
        const rows = {};

        for (const [name, options] of Object.entries(sets)) {
            found[name] = [];

            for (const question of askings) {
                for (const imageUrl of name === 'long' || size.startsWith('320') ? [''] : ['', '/pictures/scale.webp', '/pictures/tall.svg']) {
                    await ask(page, { question, options, imageUrl });
                    const { places, answers, columns, scroll } = await check(page, size, `${place}${name}, ${question}, ${imageUrl}`);
                    const panel = places.panel[1] + places.panel[3];

                    if (scroll) {
                        expect.soft([size, name], 'only the smallest window scrolls').toEqual(['320x568', 'long']);
                        continue;
                    }

                    found[name].push(places.answers[0][1]);

                    if (name !== 'long') {
                        const row = Math.ceil(options.length / columns);

                        (rows[row] ??= []).push(places.answers[0][1]);
                    }

                    expect.soft(panel - places.answers.at(-1)[1] - answers.at(-1), `${size} ${name}: the answers end at the lower edge`).toBeLessThanOrEqual(24);
                }
            }

            expect.soft(Math.max(...found[name]) - Math.min(...found[name]), `${size} ${place}${name}: ${found[name]}`).toBeLessThan(8);
        }

        for (const [row, list] of Object.entries(rows)) {
            expect.soft(Math.max(...list) - Math.min(...list), `${size}: short options in ${row} rows`).toBeLessThan(8);
        }

        return found;
    };

    for (const size of browserName === 'webkit' ? ['320x568', '390x844'] : ['320x568', '360x640', '390x664', '390x844', '412x915', '768x1024']) {
        await open(page, size);
        const before = await tops(size, '');

        if (size === '390x844') {
            await turn(page, 844, 390);
            await turn(page, 390, 844);
            expect.soft(await tops(size, 'after a turn, '), 'after a turn').toEqual(before);
        }
    }
});

test('keeps every part where it is while a picture is on its way, when it comes and when it cannot be loaded', async ({ page }) => {
    const places = () => page.evaluate(() => ['[data-question-text]', '[data-picture-box]', '[data-answers]', '[data-answer="0"]', '[data-answer="3"]'].map((name) => {
        const { left, top, width, height } = document.querySelector(name).getBoundingClientRect();

        return [left, top, width, height].map(Math.round);
    }));

    for (const size of ['320x568', '390x844', '768x1024', '844x390', '1024x650', '1440x900']) {
        for (const comes of [true, false]) {
            let arrive;
            const gate = new Promise((resolve) => {
                arrive = resolve;
            });

            await open(page, size);
            await page.route('**/pictures/scale.webp', async (route) => {
                await gate;
                await (comes ? route.fallback() : route.abort());
            });
            await page.evaluate((question) => window.stage.ask(question), QUESTIONS.picture);
            await expect(page.locator('[data-answer="3"]')).toBeVisible();
            const waiting = await places();
            arrive();

            if (comes) {
                await expect(page.locator('[data-picture-image]')).toHaveJSProperty('complete', true);
                await expect(page.locator('[data-picture-missing]')).toBeHidden();
            } else {
                await expect(page.locator('[data-picture-missing]')).toBeVisible();
            }

            expect.soft(await places(), `${size}, ${comes ? 'came' : 'lost'}`).toEqual(waiting);
        }
    }
});

for (const theme of ['light', 'dark']) {
    test(`has the same places and enough contrast in the ${theme} theme`, async ({ page }) => {
        for (const size of ['390x844', '844x390', '1366x641', '1440x900']) {
            const wanted = {};

            await open(page, size);
            await score(page, 3, 1);

            for (const kind of ['plain', 'longPicture']) {
                wanted[kind] = await measured(page, size, (target) => ask(target, QUESTIONS[kind]));
            }

            await open(page, size, { theme });
            await score(page, 3, 1);

            for (const kind of ['plain', 'longPicture']) {
                await ask(page, QUESTIONS[kind]);
                const { places } = await check(page, size, `${theme}, ${kind}`);

                expect.soft(places, `${theme} ${kind} ${size}`).toEqual(wanted[kind]);
                await wrong(page, 0);
                await check(page, size, `${theme}, ${kind}, wrong`);
                expect.soft(await weak(page), `${theme} ${kind} ${size}`).toEqual([]);
            }

            await page.evaluate(NOTICES.paused);
            expect.soft(await weak(page), `${theme} pause ${size}`).toEqual([]);
        }
    });
}

test('puts a short note over neither the clock nor the scores @turn', async ({ page }) => {
    for (const size of [...SIZES, '1024x768', '640x360']) {
        await open(page, size, { locale: 'de', names: LONG_NAMES });

        for (const kind of ['plain', 'longPicture']) {
            await ask(page, QUESTIONS[kind]);

            for (const text of ['Der Ton ist blockiert.', 'Gerade besteht keine Verbindung. Sobald sie wieder da ist, geht es von selbst weiter.']) {
                expect.soft(await page.evaluate((words) => {
                    const note = document.querySelector('[data-announce="note"]');

                    note.textContent = words;
                    note.hidden = false;
                    const box = note.getBoundingClientRect();
                    const over = ['[data-clock]', '.og-plate[data-side="host"]', '.og-plate[data-side="guest"]'].filter((selector) => {
                        const other = document.querySelector(selector).getBoundingClientRect();

                        return Math.min(box.right, other.right) > Math.max(box.left, other.left) && Math.min(box.bottom, other.bottom) > Math.max(box.top, other.top);
                    });

                    note.hidden = true;

                    return over;
                }, text), `${size} ${kind}`).toEqual([]);
            }
        }
    }
});

test('UI-21: an answer without a reply says after 1.5 seconds that it is on its way, and nothing moves @turn', async ({ browserName, page }) => {
    const said = () => page.evaluate(() => window.game.said.filter((line) => line === 'Antwort wird gesendet').length);

    await page.clock.install();

    for (const size of browserName === 'webkit' ? SAFARI_SIZES : [...SIZES, '360x740', '1024x768', '640x360']) {
        await open(page, size, { locale: 'de', names: LONG_NAMES });
        await score(page, 18, 13);

        for (const kind of ['plain', 'picture', 'long', 'longPicture', 'uzbekPicture']) {
            await ask(page, QUESTIONS[kind]);
            const before = await said();

            await page.evaluate(() => window.stage.choose(1));
            await page.clock.runFor(1400);
            await expect(page.locator('[data-sending]')).toBeHidden();
            const pressed = await check(page, size, `${kind}, pressed`);

            await page.clock.runFor(200);
            await expect(page.locator('[data-sending]')).toHaveText('Antwort wird gesendet');
            await expect(page.locator('[data-sending]')).toBeVisible();
            const waiting = await check(page, size, `${kind}, on its way`);

            expect.soft(waiting.places, `${size} ${kind}: nothing moves`).toEqual(pressed.places);
            expect.soft(await said(), `${size} ${kind}: told once`).toBe(before + 1);
            await page.evaluate(() => window.stage.answer(1, 0));
            await expect(page.locator('[data-sending]')).toBeHidden();
        }
    }
});

test('UI-12: names, roles, marks and score stand on a board as large as in the picture on air', async ({ page }) => {
    const sizes = () => page.evaluate(() => ['[data-score]', '[data-name]', '[data-role]'].map((name) => parseFloat(getComputedStyle(document.querySelector(name)).fontSize)).concat(['[data-step]', '.og-plate__number'].flatMap((name) => {
        const { width, height } = document.querySelector(name).getBoundingClientRect();

        return [width, height];
    })));
    const [first, last] = [{ host: 'Muhammadyusufjonov Abdurahmonjon', guest: 'Konstantinopolskaya Alexandrovna' }, { host: 'Muhammadyusufjonovabdurahmonjon', guest: 'Konstantinopolskayaalexandrovnas' }];

    for (const side of ['host', SPECTATOR]) {
        for (const names of [first, last]) {
            for (const size of ['1600x900', '1908x898', '1920x1080']) {
                await open(page, size, { side, names });
                await score(page, 18, 13);

                for (const kind of ['plain', 'picture', 'long']) {
                    if (side === SPECTATOR) {
                        await page.evaluate((question) => window.stage.watch('host', question), QUESTIONS[kind]);
                    } else {
                        await ask(page, QUESTIONS[kind]);
                    }

                    await check(page, size, `${side}, ${kind}`);
                    expect.soft(await sizes(), `${side} ${size} ${kind}`).toEqual([76, 32, 24, 34, 12, 104, 104]);
                    expect.soft(await page.locator('[data-name]').evaluateAll((nodes) => nodes.map((node) => node.scrollWidth - node.clientWidth)), `${side} ${size} ${kind}: whole names`).toEqual([0, 0]);
                }
            }
        }
    }

    await open(page, '1440x900');
    expect((await sizes()).slice(1, 3)).toEqual([18, 16]);
});

test('keeps the four buttons for the whole match and shows a comparison as three', async ({ page }) => {
    await open(page, '390x844');
    await page.evaluate(() => {
        window.buttons = [...document.querySelectorAll('[data-answer]')];
    });

    for (const kind of KINDS) {
        await ask(page, QUESTIONS[kind]);
        await expect(page.locator('[data-answer]:visible [data-answer-text]')).toHaveText(QUESTIONS[kind].options);
    }

    await ask(page, QUESTIONS.compare);
    await expect(page.locator('[data-answer]:visible [data-answer-text]')).toHaveText(['<', '=', '>']);
    expect(await page.evaluate(() => [...document.querySelectorAll('[data-answer]')].every((button, index) => button === window.buttons[index]))).toBe(true);
});
