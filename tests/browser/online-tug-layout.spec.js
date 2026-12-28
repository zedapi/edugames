import { expect, test } from '@playwright/test';
import { audit } from './support/online-tug-fit.mjs';
import { ask, LOCALES, LONG_NAMES, openMatch, QUESTIONS, settled, turn } from './support/online-tug-match.mjs';

const SIZES = ['320x568', '360x640', '390x844', '390x664', '768x1024', '844x390', '667x375', '1024x650', '1280x720', '1366x641', '1440x900', '1908x898'];
const KINDS = Object.keys(QUESTIONS);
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

const NOTICES = {
    paused: () => window.stage.pause(),
    paused_both: () => window.stage.pause(38_000, true),
    offline: () => window.stage.connection('reconnecting'),
    updating: () => window.stage.connection('updating'),
    replaced: () => window.stage.connection('replaced'),
    session_ended: () => window.stage.connection('session_ended'),
    finished: () => window.stage.finished(),
    next: () => window.stage.unanswered(),
    countdown: () => window.stage.countdown('start', 60_000),
    resume: () => window.stage.countdown('resume', 60_000),
    tiebreak: () => {
        window.stage.play();
        window.stage.tiebreak();
    },
};

const dimensions = (size) => size.split('x').map(Number);
const sideways = (size) => {
    const [width, height] = dimensions(size);

    return width >= 480 && height <= 500 && width / height >= 7 / 5;
};

const check = async (page, size, place, options = {}) => {
    const seen = await audit(page, { short: sideways(size), ...options });

    expect.soft(seen.faults, `${size} ${place}`).toEqual([]);

    return seen;
};

const score = (page, host, guest) => page.evaluate((points) => window.stage.score(...points), [host, guest]);

const online = (page) => page.evaluate(() => {
    window.stage.connection('online');
    window.stage.play();
});

const open = async (page, size, options = {}) => {
    const [width, height] = dimensions(size);

    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.setViewportSize({ width, height });

    return openMatch(page, options);
};

const wrong = async (page, right) => {
    await page.evaluate((index) => window.stage.answer(index === 0 ? 1 : 0, index), right);
};

test.describe.configure({ mode: 'default', timeout: 180_000 });

for (const size of SIZES) {
    test(`keeps the measured sizes of the approved layout at ${size} @turn`, async ({ page }) => {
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

    test(`keeps text, picture, answers, clock and buttons apart in every question at ${size} @turn`, async ({ page }) => {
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

    test(`shows every notice whole in five languages at ${size} @turn`, async ({ page }) => {
        for (const locale of LOCALES) {
            const errors = await open(page, size, { locale, names: LONG_NAMES });

            for (const kind of locale === 'uz' ? ['plain', 'longPicture'] : ['longPicture']) {
                for (const [name, show] of Object.entries(NOTICES)) {
                    await online(page);
                    await ask(page, QUESTIONS[kind]);
                    await page.evaluate(show);
                    expect.soft(await page.locator('[data-notice-title]').textContent(), `${locale} ${name}`).not.toBe('');
                    const seen = await check(page, size, `${locale}, ${name} after ${kind}`);

                    expect.soft(seen.strip, `${size} ${name}: the arena stays`).toBe(false);
                }
            }

            await page.evaluate(() => window.stage.connection('online'));
            await page.evaluate((question) => window.stage.deciding(question), QUESTIONS.longPicture);
            await check(page, size, `${locale}, deciding question`);
            await wrong(page, 3);
            await check(page, size, `${locale}, wrong in the deciding question`);
            expect(errors).toEqual([]);
        }
    });

    test(`keeps the parts apart with text at 200 % at ${size} @turn`, async ({ page }) => {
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
            await check(page, size, `200 %, ${name}`, large);
        }

        expect(errors).toEqual([]);
    });
}

const measured = async (page, size, prepare) => {
    await prepare(page);

    return (await audit(page, { short: sideways(size) })).places;
};

for (const [upright, side] of [['390x844', '844x390'], ['390x664', '750x342'], ['320x568', '568x320'], ['360x640', '640x360'], ['375x667', '667x375'], ['768x1024', '1024x768']]) {
    test(`looks after a turn like a page opened that way, ${upright} and ${side} @turn`, async ({ browser, page }) => {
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

test('looks after a change of question like a page opened with it @turn', async ({ page }) => {
    const kinds = ['plain', 'picture', 'long', 'longPicture', 'uzbekPicture', 'threeLong', 'words', 'tall'];

    for (const size of ['320x568', '390x844', '768x1024', '844x390', '1024x650', '1440x900']) {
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

test('keeps the answers under the thumb from question to question @turn', async ({ page }) => {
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

    for (const size of ['320x568', '360x640', '390x664', '390x844', '412x915', '768x1024']) {
        await open(page, size);
        const before = await tops(size, '');

        if (size === '390x844') {
            await turn(page, 844, 390);
            await turn(page, 390, 844);
            expect.soft(await tops(size, 'after a turn, '), 'after a turn').toEqual(before);
        }
    }
});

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

for (const theme of ['light', 'dark']) {
    test(`has the same places and enough contrast in the ${theme} theme @turn`, async ({ page }) => {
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

const weak = (page) => page.evaluate(() => {
    const pen = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
    const paint = (color, below = [255, 255, 255]) => {
        pen.fillStyle = `rgb(${below.join()})`;
        pen.fillRect(0, 0, 1, 1);
        pen.fillStyle = color;
        pen.fillRect(0, 0, 1, 1);

        return [...pen.getImageData(0, 0, 1, 1).data].slice(0, 3);
    };
    const light = (color) => {
        const [red, green, blue] = color.map((value) => (value / 255 <= 0.04045 ? value / 255 / 12.92 : ((value / 255 + 0.055) / 1.055) ** 2.4));

        return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
    };
    const contrast = (a, b) => (Math.max(light(a), light(b)) + 0.05) / (Math.min(light(a), light(b)) + 0.05);
    const ground = (node) => {
        const layers = [];

        for (let parent = node; parent; parent = parent.parentElement) {
            layers.unshift(getComputedStyle(parent).backgroundColor);
        }

        return layers.reduce((below, color) => paint(color, below), [255, 255, 255]);
    };
    const shown = (node) => node.checkVisibility({ visibilityProperty: true }) && !node.closest('[data-mark="pale"]');
    const found = [];

    for (const node of document.querySelectorAll('[data-clock-value], [data-set-name], [data-score], [data-tag], [data-name], [data-role], [data-question-text], .og-answer__letter, [data-answer-text], [data-verdict], [data-notice-title], [data-notice-text], [data-notice-time], [data-notice-action]')) {
        if (shown(node) && node.textContent.trim()) {
            const back = ground(node);
            const value = contrast(paint(getComputedStyle(node).color, back), back);

            if (value < 4.5) {
                found.push(`${node.className || Object.keys(node.dataset)} text ${value.toFixed(2)}`);
            }
        }
    }

    for (const node of document.querySelectorAll('.og-tool, .og-answer')) {
        if (shown(node)) {
            const back = ground(node.parentElement);
            const value = contrast(paint(getComputedStyle(node).borderTopColor, back), back);

            if (value < 3) {
                found.push(`${node.className} border ${value.toFixed(2)}`);
            }
        }
    }

    for (const node of document.querySelectorAll('.og-answer__badge svg, .og-notice__icon svg, .og-tool svg')) {
        if (shown(node) && node.getBoundingClientRect().width) {
            const back = ground(node);
            const value = contrast(paint(getComputedStyle(node).color, back), back);

            if (value < 3) {
                found.push(`${node.parentElement.className} icon ${value.toFixed(2)}`);
            }
        }
    }

    return found;
});
