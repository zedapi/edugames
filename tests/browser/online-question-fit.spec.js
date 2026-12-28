import { readFileSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { gamePages } from './support/game-pages.mjs';
import { openRoom } from './support/online-tug-room.mjs';
import { ROOT } from './support/play-page.mjs';

const PICTURE = `data:image/webp;base64,${readFileSync(path.join(ROOT, 'database/official-sets/pictures/math-uz-scale-04.webp')).toString('base64')}`;
const NUMBERS = ['45', '25', '35', '5'];
const PLAIN = { question: "Noma'lum sondan 15 ayirilsa, 20 qoladi. U qaysi son?", options: NUMBERS, imageUrl: '' };
const DRAWN = { question: 'Tarozi teng. Bitta quti necha gramm keladi, toping?', options: NUMBERS, imageUrl: PICTURE };
const LONG = {
    question: "Tarozining chap pallasida 3 ta bir xil quti va 200 g tosh, o'ng pallasida 1 kg 400 g yuk turibdi. Tarozi teng. Bitta quti necha gramm keladi?",
    options: ["To'rt yuz gramm, chunki 1400 dan 200 ni ayirib 3 ga bo'lamiz", 'Besh yuz gramm', 'Olti yuz gramm', 'Yetti yuz gramm, chunki yarmini olamiz'],
    imageUrl: PICTURE,
};
const COMPARE = { question: '7 + 5 ... 13', options: ['<', '=', '>'], imageUrl: '' };
const MATCH = [['plain', PLAIN], ['picture', DRAWN], ['picture', DRAWN], ['long', LONG], ['plain', PLAIN], ['plain', PLAIN]];
const GERMAN_PLAIN = { ...PLAIN, question: 'Von einer unbekannten Zahl werden 15 abgezogen, es bleiben 20. Welche Zahl ist es?' };
const GERMAN_DRAWN = { ...DRAWN, question: 'Die Waage ist im Gleichgewicht. Wie viel Gramm wiegt eine Kiste?' };
const GERMAN_MATCH = [['plain', GERMAN_PLAIN], ['picture', GERMAN_DRAWN], ['picture', GERMAN_DRAWN], ['plain', GERMAN_PLAIN]];
const WINDOWS = [[1908, 898], [1366, 768], [1366, 650], [1280, 720], [1024, 768], [820, 1180], [390, 844], [360, 640], [844, 390], [667, 375]];
const FULL_WINDOWS = [[1366, 641], [1024, 650], [1920, 1080], [768, 1024], [390, 844], [360, 640], [844, 390], [667, 375]];
const SIDES = ['host', 'guest', 'spectator'];
const TURN = { tag: '@turn' };

const isSideways = (size) => size[1] < 500;

const settled = (page) => page.evaluate(async () => {
    const image = document.querySelector('#questionImage');

    if (! image.classList.contains('hidden')) {
        await image.decode().catch(() => image.decode());
    }

    await new Promise((resolve) => setTimeout(resolve, 120));
});

const measure = (page) => page.evaluate(() => {
    const box = (target) => (typeof target === 'string' ? document.querySelector(target) : target).getBoundingClientRect();
    const words = document.createRange();
    words.selectNodeContents(document.querySelector('#questionText'));

    const stage = document.querySelector('#roomStage');
    const card = box('.question-card');
    const answers = box('#answersGrid');
    const labels = [...document.querySelectorAll('.question-head > *, .spectator-feedback-row:not(.hidden) > *')].filter((label) => label.offsetWidth);
    const image = document.querySelector('#questionImage');
    const style = getComputedStyle(image);
    const frame = (...sides) => sides.reduce((sum, side) => sum + parseFloat(style[`padding${side}`]) + parseFloat(style[`border${side}Width`]), 0);
    const scale = box(stage).width / stage.offsetWidth;
    const scroller = document.fullscreenElement ?? document.querySelector('.app-shell-main');

    return {
        full: Boolean(document.fullscreenElement),
        scale: Math.round(scale * 1000) / 10,
        outside: Math.round(answers.bottom - card.bottom),
        window: Math.round(answers.bottom + scroller.scrollTop - window.innerHeight),
        spill: Math.round(Math.max(box('#leaveBtn').bottom, box('.room-timer').bottom) - box('.arena-card').top),
        dock: Math.round(answers.bottom - box('#viewControls').top),
        labels: Math.round(Math.max(...labels.map((label) => box(label).bottom)) - words.getBoundingClientRect().top),
        button: document.querySelector('.answer-btn').offsetHeight,
        rope: document.querySelector('.arena-card').offsetHeight,
        question: document.querySelector('.question-card').offsetHeight,
        picture: image.offsetWidth
            ? Math.round(scale * Math.min(image.offsetHeight - frame('Top', 'Bottom'), (image.offsetWidth - frame('Left', 'Right')) * image.naturalHeight / image.naturalWidth))
            : 0,
        columns: getComputedStyle(document.querySelector('#answersGrid')).gridTemplateColumns.split(' ').length,
        cut: [...document.querySelectorAll('#roomTopbar, #scoreboard, #questionText, .answer-value, .answer-btn')].filter((node) => node.scrollWidth > node.clientWidth + 1 || node.scrollHeight > node.clientHeight + 1).length,
        sideways: Math.max(0, scroller.scrollWidth - scroller.clientWidth, Math.ceil(box(stage).right - window.innerWidth)),
    };
});

const enter = async (page, { side = 'host', size, full = false, ...options }) => {
    await page.addInitScript(() => {
        const { requestFullscreen } = Element.prototype;
        Element.prototype.requestFullscreen = function (...options) {
            return ['click', 'pointerdown', 'keydown'].includes(window.event?.type)
                ? requestFullscreen.apply(this, options)
                : Promise.reject(new TypeError('Full screen needs a gesture.'));
        };
    });
    const { errors } = await openRoom(page, { side, mode: 'subject', status: 'active', names: ['Anvar', "Bot (O'rta)"], size, ...options });
    await expect(page.locator('#roomShell')).toBeVisible();

    if (full) {
        await page.evaluate(() => document.querySelector('#fullscreenBtn').click());
        await expect.poll(() => page.evaluate(() => document.fullscreenElement?.id)).toBe('roomShell');
    }

    return errors;
};

const ask = async (page, question, score = 0) => {
    await page.evaluate((value) => window.relay.send({ guest: { score: value } }), score);
    await settled(page);
    await page.evaluate((value) => window.relay.put(value), question);
    await expect(page.locator('#questionText')).toHaveText(question.question);
    await settled(page);

    return measure(page);
};

const play = async (page, match = MATCH) => {
    const rows = [];

    for (const [index, [kind, question]] of match.entries()) {
        rows.push({ kind, ...await ask(page, question, index + 1) });

        if (index < match.length - 1) {
            await page.evaluate((selected) => window.relay.answer(selected), index % 2);
        }
    }

    return rows;
};

const expectFit = (rows, size, full = false) => {
    const phone = size[0] < 768;
    const upright = size[1] > size[0];

    for (const [index, row] of rows.entries()) {
        const name = `question ${index + 1} (${row.kind})`;

        expect.soft(row.full, `${name}: full screen`).toBe(full);

        if (! phone) {
            expect.soft(row.outside, `${name}: answers inside the card`).toBeLessThanOrEqual(0);
        }

        if (! isSideways(size)) {
            expect.soft(row.window, `${name}: answers inside the window`).toBeLessThanOrEqual(0);
            expect.soft(row.labels, `${name}: labels above the text`).toBeLessThanOrEqual(0);

            if (upright) {
                expect.soft(row.dock, `${name}: answers above the buttons of the view`).toBeLessThanOrEqual(0);
            }

            if (row.kind === 'picture') {
                expect.soft(row.picture, `${name}: picture to be seen`).toBeGreaterThanOrEqual(phone ? 80 : 90);
            }
        }

        if (row.kind === 'picture' && ! phone) {
            expect.soft(row.button, `${name}: height of a button`).toBe(upright ? 78 : 58);
        }

        if (isSideways(size)) {
            expect.soft(row.scale, `${name}: scale to be read`).toBeGreaterThanOrEqual(95);
            expect.soft(row.outside, `${name}: answers inside the card`).toBeLessThanOrEqual(0);
        }

        expect.soft(row.spill, `${name}: buttons of the top bar above the rope card`).toBeLessThanOrEqual(0);
        expect.soft(row.cut, `${name}: parts cut`).toBe(0);
        expect.soft(row.sideways, `${name}: sideways scroll`).toBe(0);
        expect.soft(row.rope, `${name}: height of the rope card`).toBe(rows[0].rope);
        expect.soft(row.scale, `${name}: scale of the same question`).toBe(rows.find(({ kind }) => kind === row.kind).scale);
    }
};

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

for (const side of SIDES) {
    for (const [size, full] of [...WINDOWS.map((size) => [size, false]), ...FULL_WINDOWS.map((size) => [size, true])]) {
        test(`keeps the answers of a match in the card: ${side}, ${size.join('x')}${full ? ' full screen' : ''}`, async ({ page }) => {
            const errors = await enter(page, { side, size, full });
            const rows = await play(page);

            expectFit(rows, size, full);
            expect(errors).toEqual([]);
        });
    }
}

for (const side of ['host', 'spectator']) {
    for (const theme of ['light', 'dark']) {
        test(`keeps the answers in the card in German: ${side}, ${theme}`, async ({ page }) => {
            const size = [1366, 641];
            await enter(page, { side, size, locale: 'de', theme });
            const rows = await play(page, GERMAN_MATCH);

            expectFit(rows, size);
        });
    }
}

for (const side of SIDES) {
    test(`leaves the stage alone when the room reports without a new question: ${side}`, async ({ page }) => {
        await enter(page, { side, size: [390, 844] });
        const first = await ask(page, DRAWN);

        for (const score of [1, 2]) {
            await page.evaluate((value) => window.relay.send({ guest: { score: value } }), score);
            await settled(page);

            expect(await measure(page)).toEqual(first);
        }
    });
}

const scrolled = (page) => page.evaluate(() => Math.round((document.fullscreenElement ?? document.querySelector('.app-shell-main')).scrollTop));

for (const side of SIDES) {
    for (const [size, full] of [[844, 390], [667, 375]].flatMap((size) => [[size, false], [size, true]])) {
        test(`shows a phone held sideways its first question once: ${side}, ${size.join('x')}${full ? ' full screen' : ''}`, async ({ page }) => {
            await enter(page, { side, size, full });
            expect(await scrolled(page)).toBe(0);

            await ask(page, PLAIN);
            const top = await page.locator('#questionText').evaluate((text) => Math.round(text.getBoundingClientRect().top));
            expect(top).toBeGreaterThanOrEqual(0);
            expect(top).toBeLessThan(size[1] / 3);

            const free = await page.evaluate(() => {
                const scroller = document.fullscreenElement ?? document.querySelector('.app-shell-main');
                scroller.scrollTop = scroller.scrollHeight;

                return Math.round(document.querySelector('#viewControls').getBoundingClientRect().top - document.querySelector('#answersGrid').getBoundingClientRect().bottom);
            });
            expect(free).toBeGreaterThanOrEqual(0);

            await page.locator('.answer-btn').last().evaluate((answer) => answer.scrollIntoView({ block: 'end' }));
            const place = await scrolled(page);
            const answersEnd = () => page.locator('#answersGrid').evaluate((answers) => Math.round(answers.getBoundingClientRect().bottom));

            for (const [index, question] of [PLAIN, DRAWN, DRAWN, PLAIN, LONG, PLAIN].entries()) {
                await page.evaluate(() => window.relay.answer(1));
                await settled(page);

                const answered = side === 'spectator' ? await scrolled(page) : place;
                const answeredEnd = await answersEnd();
                await ask(page, question, index + 1);
                const now = await scrolled(page);

                if (side === 'spectator' && now !== answered) {
                    expect.soft(Math.abs(await answersEnd() - answeredEnd), `question ${index + 1}: answers stay`).toBeLessThanOrEqual(1);
                } else {
                    expect.soft(now, `question ${index + 1}: page stays`).toBe(answered);
                }
            }
        });
    }
}

for (const side of SIDES) {
    for (const [size, full] of [[844, 390], [667, 375]].flatMap((size) => [[size, false], [size, true]])) {
        test(`keeps the buttons of the view off the page of a phone held sideways: ${side}, ${size.join('x')}${full ? ' full screen' : ''}`, async ({ page }) => {
            await enter(page, { side, size, full });

            for (const [index, question] of [PLAIN, DRAWN, LONG].entries()) {
                await ask(page, question, index);
                expect(await page.evaluate(() => {
                    const scroller = document.fullscreenElement ?? document.querySelector('.app-shell-main');
                    const place = scroller.scrollTop;
                    const box = (node) => node.getBoundingClientRect();
                    let covered = 0;

                    for (const top of [place, 0, scroller.scrollHeight / 3, scroller.scrollHeight]) {
                        scroller.scrollTop = top;
                        const buttons = box(document.querySelector('#viewControls'));
                        covered += [...document.querySelectorAll('#roomTopbar, #scoreboard, .arena-card, .question-card')].filter((part) => box(part).bottom > buttons.top && box(part).top < buttons.bottom).length;
                    }

                    scroller.scrollTop = place;

                    return covered;
                }), `question ${index + 1}`).toBe(0);
            }

            await page.locator('#languageMenuBtn').click();
            await expect(page.locator('#languageMenu a').first()).toBeInViewport({ ratio: 1 });
            await page.locator('#viewCollapseBtn').click();
            await expect(page.locator('#zoomOutBtn')).toBeInViewport({ ratio: 1 });
        });
    }
}

for (const side of SIDES) {
    for (const [size, scale, picture] of [[[820, 1180], 85, 229], [[768, 1024], 74, 197]]) {
        for (const full of [false, true]) {
            test(`gives an upright tablet a rope card without an empty half: ${side}, ${size.join('x')}${full ? ' full screen' : ''}`, async ({ page }) => {
                await enter(page, { side, size, full });
                const plain = await ask(page, PLAIN);
                const drawn = await ask(page, DRAWN);

                expect.soft(plain.scale).toBeGreaterThanOrEqual(scale);
                expect.soft(drawn.scale).toBeGreaterThanOrEqual(scale);
                expect(drawn.picture).toBeGreaterThanOrEqual(picture);

                const rope = await page.evaluate(() => {
                    const card = document.querySelector('.arena-card');
                    const board = document.querySelector('.arena-board');
                    const film = document.querySelector('#arenaMainVideo');

                    return {
                        empty: Math.round(card.getBoundingClientRect().bottom - board.getBoundingClientRect().bottom),
                        drawing: board.clientHeight / (film.offsetWidth * 848 / 1280),
                        width: film.offsetWidth / board.clientWidth,
                    };
                });
                expect.soft(rope.empty).toBeLessThanOrEqual(20);
                expect(rope.drawing).toBeGreaterThan(0.6);
                expect(rope.width).toBeGreaterThan(0.74);
            });
        }
    }
}

for (const size of [[1366, 768], [1366, 650], [1180, 820], [820, 1180]]) {
    test(`gives a question the same size in the window and in full screen: ${size.join('x')}`, async ({ page }) => {
        await enter(page, { size });
        const inWindow = await ask(page, DRAWN);
        expect(inWindow.full).toBe(false);
        await page.evaluate(() => document.querySelector('#fullscreenBtn').click());
        await expect.poll(() => page.evaluate(() => document.fullscreenElement?.id)).toBe('roomShell');
        const inFull = await ask(page, DRAWN);
        expect(inFull.full).toBe(true);

        for (const part of ['scale', 'rope', 'question', 'picture']) {
            expect(Math.abs(inFull[part] - inWindow[part]), part).toBeLessThanOrEqual(1);
        }
    });
}

test('lets a picture question stand 52 px over the rope card in a low window', async ({ page }) => {
    await enter(page, { size: [1366, 650] });
    const plain = await ask(page, PLAIN);
    const drawn = await ask(page, DRAWN);

    expect(plain.question).toBe(plain.rope);
    expect(drawn.rope).toBe(plain.rope);
    expect(drawn.question).toBe(drawn.rope + 52);
    expect(drawn.picture).toBeGreaterThanOrEqual(140);

    for (const height of [600, 540, 501]) {
        await page.setViewportSize({ width: 1366, height });
        expect((await ask(page, DRAWN)).picture, `at a height of ${height}`).toBeGreaterThanOrEqual(90);
    }
});

test('lets taps through where the buttons of the view cannot be seen', async ({ page }) => {
    await enter(page, { size: [820, 1180] });
    await ask(page, DRAWN);

    expect(await page.evaluate(() => {
        const dock = document.querySelector('#viewControls').getBoundingClientRect();
        const last = document.querySelector('#languageMenuBtn').getBoundingClientRect();

        return [(last.right + dock.right) / 2, (document.querySelector('#viewCollapseBtn').getBoundingClientRect().right + last.left) / 2]
            .map((x) => Boolean(document.elementFromPoint(x, dock.top + dock.height / 2)?.closest('#viewControls')));
    })).toEqual([false, false]);
    await page.locator('#viewCollapseBtn').click();
    await page.locator('#zoomOutBtn').click();
    await page.locator('#viewCollapseBtn').click();
    await page.locator('#languageMenuBtn').click();
    await expect(page.locator('#languageMenu')).toBeVisible();
});

test('keeps the place of a picture that comes late on a phone', async ({ page }) => {
    await enter(page, { size: [390, 844] });
    let send;
    const wait = new Promise((resolve) => {
        send = resolve;
    });
    await page.route('**/late.webp', async (route) => {
        await wait;
        await route.fulfill({ contentType: 'image/webp', body: Buffer.from(PICTURE.split(',')[1], 'base64') });
    });
    await page.evaluate((question) => window.relay.put(question), { ...DRAWN, imageUrl: '/late.webp' });
    await page.waitForTimeout(300);
    const place = () => page.evaluate(() => [document.querySelector('#roomStage'), document.querySelector('.answer-btn')].map((node) => {
        const { top, width, height } = node.getBoundingClientRect();

        return [top, width, height].map(Math.round);
    }));
    const before = await place();
    send();
    await expect.poll(() => page.evaluate(() => document.querySelector('#questionImage').naturalWidth)).toBeGreaterThan(0);
    await settled(page);

    expect(await place()).toEqual(before);
});

for (const size of [[1366, 768], [1024, 768], [844, 390], [390, 844]]) {
    test(`sends the answer of the first tap of a guest and then goes to full screen: ${size.join('x')}`, async ({ page }) => {
        await enter(page, { side: 'guest', size });
        await ask(page, PLAIN);
        const spot = await page.locator('.answer-btn').nth(1).evaluate((answer) => {
            const { left, top, width, height } = answer.getBoundingClientRect();

            return [left + width / 2, top + height / 2];
        });
        await page.mouse.move(...spot);
        await page.mouse.down();
        await page.waitForTimeout(90);
        expect(await page.evaluate(() => document.fullscreenElement)).toBe(null);
        await page.mouse.up();

        await expect.poll(() => page.evaluate(() => window.relay.sent.filter((event) => event === 'game:answer').length)).toBe(1);
        await expect.poll(() => page.evaluate(() => document.fullscreenElement?.id)).toBe('roomShell');
    });
}

test('goes to full screen with a later tap when the first one could not', async ({ page }) => {
    await enter(page, { side: 'guest', size: [390, 844] });
    await ask(page, PLAIN);
    await page.locator('#languageMenuBtn').click();
    expect(await page.evaluate(() => document.fullscreenElement)).toBe(null);
    await page.locator('.arena-board').click();
    await expect.poll(() => page.evaluate(() => document.fullscreenElement?.id)).toBe('roomShell');
});

for (const [size, plain, picture] of [[[390, 844], 86, 68], [[360, 640], 64, 54]]) {
    for (const side of SIDES) {
        test(`keeps the bar of a match in one row on a phone held upright: ${side}, ${size.join('x')}`, async ({ page }) => {
            await enter(page, { side, size, full: true });
            const first = await ask(page, PLAIN);
            const second = await ask(page, DRAWN);

            if (side !== 'spectator') {
                expect.soft(first.scale).toBeGreaterThanOrEqual(plain);
                expect.soft(second.scale).toBeGreaterThanOrEqual(picture);
            }

            const bar = await page.evaluate(() => {
                const middle = (node) => {
                    const { top, bottom } = node.getBoundingClientRect();

                    return Math.round((top + bottom) / 2);
                };
                const parts = [...document.querySelectorAll('.room-topbar-main button, .room-timer')].filter((node) => node.offsetWidth);
                const board = document.querySelector('.arena-board');
                const film = document.querySelector('#arenaMainVideo');

                return {
                    height: document.querySelector('#roomTopbar').offsetHeight,
                    rows: new Set(parts.map(middle)).size,
                    small: parts.filter((node) => node.offsetWidth < 44 || node.offsetHeight < 44).length,
                    disabled: parts.filter((node) => node.disabled).length,
                    drawing: board.clientHeight / (film.offsetWidth * 848 / 1280),
                    width: film.offsetWidth / board.clientWidth,
                };
            });
            expect(bar.height).toBeLessThanOrEqual(60);
            expect(bar.rows).toBe(1);
            expect(bar.small).toBe(0);
            expect(bar.disabled).toBe(0);
            expect(bar.drawing).toBeGreaterThan(0.6);
            expect(bar.width).toBeGreaterThan(0.84);
            expect(second.rope).toBeLessThanOrEqual(205);
            await expect(page.getByRole('button', { name: 'Chiqish', exact: true })).toBeVisible();
        });
    }
}

test('leaves the bar as it is until the match starts', async ({ page }) => {
    await enter(page, { size: [390, 844], status: 'ready' });
    await expect(page.locator('#roomCodeBox > .copy-btn')).toHaveCount(4);

    for (const button of await page.locator('#roomCodeBox > .copy-btn').all()) {
        await expect(button).toBeVisible();
    }

    await page.locator('#startBtn').click();
    await expect(page.locator('#questionText')).toHaveText('1 + 1 = ?');
    await expect(page.locator('#qrCodeBtn')).toBeHidden();
    await expect(page.locator('#spectatorLinkBtn')).toBeVisible();
});

const resize = async (page, [width, height]) => {
    await page.evaluate((size) => {
        window.resized = size === `${window.innerWidth}x${window.innerHeight}`
            ? Promise.resolve()
            : new Promise((resolve) => window.addEventListener('resize', () => resolve(), { once: true }));
    }, `${width}x${height}`);

    if (page.context().browser().browserType().name() === 'chromium') {
        page.cdp ??= await page.context().newCDPSession(page);
        await page.cdp.send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: false });
    } else {
        await page.setViewportSize({ width, height });
    }

    await page.evaluate(() => window.resized);
    await expect.poll(() => page.evaluate(() => `${window.innerWidth}x${window.innerHeight}`)).toBe(`${width}x${height}`);
    await settled(page);
};

const view = (page) => page.evaluate(() => {
    const box = (target) => document.querySelector(target).getBoundingClientRect();
    const answers = [...document.querySelectorAll('.answer-btn')];

    return {
        question: Math.round(box('#questionText').top),
        clock: Math.round(box('.room-timer').top),
        last: Math.round(window.innerHeight - answers.at(-1).getBoundingClientRect().bottom),
        full: document.fullscreenElement?.id ?? null,
    };
});

const expectQuestion = (seen, height) => {
    expect(seen.question).toBeGreaterThanOrEqual(0);
    expect(seen.question).toBeLessThan(height / 3);
};

const scrollRoom = (page, top) => page.evaluate((value) => {
    (document.fullscreenElement ?? document.querySelector('.app-shell-main')).scrollTop = value;
}, top);

for (const side of SIDES) {
    for (const full of [false, true]) {
        test(`shows the question or the clock when the phone is turned during a match: ${side}${full ? ', full screen' : ''}`, TURN, async ({ page }) => {
            await enter(page, { side, size: [390, 844], full });
            await ask(page, PLAIN);

            for (const question of [DRAWN, PLAIN]) {
                await resize(page, [844, 390]);
                expectQuestion(await view(page), 390);
                await ask(page, question);
                const sideways = await view(page);
                expectQuestion(sideways, 390);
                expect(sideways.full).toBe(full ? 'roomShell' : null);

                await scrollRoom(page, 10_000);
                await resize(page, [390, 844]);
                const upright = await view(page);
                expect(upright.clock).toBeGreaterThanOrEqual(0);
                expect(upright.last).toBeGreaterThanOrEqual(0);
            }
        });
    }
}

test('leaves the page where the player scrolled it when only the address bar moves or two fingers enlarge it', async ({ browser }) => {
    const context = await browser.newContext({ viewport: { width: 844, height: 390 }, hasTouch: true, isMobile: true });
    const page = await context.newPage();
    await enter(page, { side: 'spectator', size: [844, 390] });
    await ask(page, PLAIN);
    await scrollRoom(page, 120);

    for (const height of [340, 390]) {
        await page.setViewportSize({ width: 844, height });
        await settled(page);
        expect(await scrolled(page), `at a height of ${height}`).toBe(120);
    }

    await page.evaluate(() => Object.defineProperty(window, 'innerWidth', { get: () => Math.round(window.visualViewport.width) }));
    const cdp = await context.newCDPSession(page);
    await cdp.send('Emulation.setPageScaleFactor', { pageScaleFactor: 2 });
    await expect.poll(() => page.evaluate(() => window.innerWidth)).toBe(422);
    await settled(page);
    expect(await scrolled(page)).toBe(120);
    await context.close();
});

for (const [size, steps] of [[[844, 390], [[844, 600], [390, 600]]], [[667, 375], [[667, 667], [375, 600]]]]) {
    test(`shows the question or the clock when width and height arrive one after the other: ${size.join('x')}`, TURN, async ({ page }) => {
        const upright = [size[1], size[0]];
        await enter(page, { side: 'spectator', size: upright });
        await ask(page, PLAIN);

        await resize(page, steps[0]);
        await resize(page, size);
        expectQuestion(await view(page), size[1]);

        await scrollRoom(page, 10_000);
        await resize(page, steps[1]);
        await resize(page, upright);
        expect((await view(page)).clock).toBeGreaterThanOrEqual(0);
    });
}

for (const [size, top] of [[[844, 390], 90], [[390, 844], 40]]) {
    test(`leaves the page and a chosen zoom alone from the first movement of two fingers, as in Safari: ${size.join('x')}`, async ({ browser }) => {
        const context = await browser.newContext({ viewport: { width: size[0], height: size[1] }, hasTouch: true, isMobile: true });
        const page = await context.newPage();
        await enter(page, { side: 'spectator', size });
        const { scale } = await ask(page, PLAIN);
        await page.locator('#viewCollapseBtn').click();
        await page.locator('#zoomOutBtn').click();
        await page.locator('#viewCollapseBtn').click();
        expect((await measure(page)).scale).toBe(scale - 5);
        await scrollRoom(page, top);
        expect(await scrolled(page)).toBe(top);

        await page.evaluate(() => Object.defineProperty(window, 'innerWidth', { get: () => Math.round(window.visualViewport.width) }));
        const cdp = await context.newCDPSession(page);

        for (const pageScaleFactor of [1.004, 1.3, 2, 1.004, 1]) {
            await cdp.send('Emulation.setPageScaleFactor', { pageScaleFactor });
            await expect.poll(() => page.evaluate(() => window.innerWidth)).toBe(Math.round(size[0] / pageScaleFactor));
            await settled(page);
            expect.soft(await scrolled(page), `page at ${pageScaleFactor}`).toBe(top);
            expect.soft((await measure(page)).scale, `zoom at ${pageScaleFactor}`).toBe(scale - 5);
        }

        await context.close();
    });
}

test('leaves the page where it is when a desktop window gets a little narrower', async ({ page }) => {
    await enter(page, { side: 'spectator', size: [1366, 560] });
    await ask(page, LONG);
    await scrollRoom(page, 40);
    expect(await scrolled(page)).toBe(40);
    await page.setViewportSize({ width: 1360, height: 560 });
    await settled(page);
    expect(await scrolled(page)).toBe(40);
});

test('shows the question sideways after the start of the host and after the first tap of the guest', async ({ browser }) => {
    for (const side of ['host', 'guest']) {
        const page = await browser.newPage();
        await enter(page, { side, size: [844, 390], status: side === 'host' ? 'ready' : 'active' });

        if (side === 'guest') {
            await ask(page, PLAIN);
            await page.locator('.answer-btn').nth(1).click();
        } else {
            await page.locator('#startBtn').click();
        }

        await expect.poll(async () => (await view(page)).full).toBe('roomShell');
        await settled(page);
        expectQuestion(await view(page), 390);
        await page.close();
    }
});

test('shows the first question of a second match sideways after the player had scrolled up', async ({ page }) => {
    await enter(page, { size: [844, 390] });
    await ask(page, PLAIN);
    await scrollRoom(page, 0);
    await page.evaluate(() => window.relay.send({ status: 'ready' }));
    await settled(page);
    await page.evaluate(() => window.relay.send({ status: 'active' }));
    await ask(page, DRAWN);
    const seen = await view(page);
    expectQuestion(seen, 390);
    expect(seen.full).toBe(null);
});

for (const side of SIDES) {
    test(`shows the last answer of the first question at 667x375: ${side}`, async ({ page }) => {
        await enter(page, { side, size: [667, 375] });
        await ask(page, PLAIN);
        const seen = await view(page);
        expect(seen.question).toBeGreaterThanOrEqual(0);
        expect(seen.last).toBeGreaterThanOrEqual(0);
    });
}

test('does not force a player back who left full screen', async ({ page }) => {
    await enter(page, { side: 'guest', size: [390, 844] });
    await ask(page, PLAIN);
    await page.locator('.answer-btn').first().click();
    await expect.poll(async () => (await view(page)).full).toBe('roomShell');
    await page.evaluate(() => document.exitFullscreen());
    await expect.poll(async () => (await view(page)).full).toBe(null);

    await page.locator('.answer-btn:enabled').nth(1).click();
    await expect(page.locator('#questionText')).toHaveText('3 + 1 = ?');
    await page.keyboard.press('Shift');
    await page.waitForTimeout(400);
    expect((await view(page)).full).toBe(null);
});

test('fits the question at once when a phone window grows without getting wider', async ({ page }) => {
    await enter(page, { side: 'spectator', size: [390, 844] });
    const { scale } = await ask(page, DRAWN);

    await page.setViewportSize({ width: 390, height: 664 });
    await settled(page);
    const low = await ask(page, DRAWN);
    expect(low.scale).toBeLessThan(scale);
    expect(low.window).toBeLessThanOrEqual(0);
    await page.setViewportSize({ width: 390, height: 844 });
    await settled(page);
    expect((await measure(page)).scale).toBe(scale);
});

test('fits the next question after a zoom was taken back to the largest', async ({ page }) => {
    await enter(page, { side: 'spectator', size: [390, 844] });
    const { scale } = await ask(page, PLAIN);
    await page.locator('#viewCollapseBtn').click();
    await page.locator('#zoomOutBtn').click();
    expect((await measure(page)).scale).toBe(scale - 5);
    await page.locator('#zoomInBtn').click();
    expect((await measure(page)).scale).toBe(scale);

    const long = await ask(page, LONG);
    expect(long.window).toBeLessThanOrEqual(0);
    expect(long.dock).toBeLessThanOrEqual(0);
});

test('keeps a zoom chosen by hand through answers and questions until the window changes', async ({ page }) => {
    await enter(page, { size: [1366, 768] });
    await ask(page, PLAIN);
    await page.locator('.arena-board').click();
    await expect.poll(() => page.evaluate(() => document.fullscreenElement?.id)).toBe('roomShell');
    await settled(page);
    const fitted = (await measure(page)).scale;
    await page.locator('#viewCollapseBtn').click();
    await page.locator('#zoomOutBtn').click();
    await page.locator('#zoomOutBtn').click();
    const chosen = (await measure(page)).scale;
    expect(chosen).toBe(fitted - 10);

    for (const [index, question] of [DRAWN, LONG, PLAIN].entries()) {
        await page.evaluate(() => window.relay.answer(1));
        expect((await ask(page, question, index + 1)).scale).toBe(chosen);
    }

    await page.evaluate(() => document.exitFullscreen());
    await expect.poll(async () => (await measure(page)).scale).toBe(fitted);
});

test('gives up a zoom chosen by hand when the window gets another size', async ({ page }) => {
    await enter(page, { side: 'spectator', size: [1366, 768] });
    const fitted = (await ask(page, PLAIN)).scale;
    await page.locator('#viewCollapseBtn').click();
    await page.locator('#zoomOutBtn').click();
    expect((await measure(page)).scale).toBe(fitted - 5);

    await page.setViewportSize({ width: 1280, height: 720 });
    await expect.poll(async () => (await measure(page)).scale).toBe(fitted);
});

test('fits the stage again when the window or full screen changes', async ({ page }) => {
    await enter(page, { size: [1024, 768] });
    await ask(page, LONG);
    await page.setViewportSize({ width: 390, height: 844 });
    await settled(page);
    const turned = await measure(page);
    expect(turned.full).toBe(false);
    expect(turned.window).toBeLessThanOrEqual(0);
    expect(await ask(page, LONG)).toEqual(turned);

    await page.setViewportSize({ width: 1024, height: 768 });
    expect((await measure(page)).full).toBe(false);
    await page.evaluate(() => document.querySelector('#fullscreenBtn').click());
    await expect.poll(() => page.evaluate(() => document.fullscreenElement?.id)).toBe('roomShell');
    await settled(page);
    const full = await measure(page);
    expect(full.window).toBeLessThanOrEqual(0);
    expect(await ask(page, LONG)).toEqual(full);
});

test('gives plain questions two columns in a low window and comparison questions three in every window', async ({ page }) => {
    await enter(page, { size: [1366, 768] });
    expect((await ask(page, PLAIN)).columns).toBe(2);
    expect((await ask(page, COMPARE)).columns).toBe(3);
    expect((await ask(page, { ...COMPARE, imageUrl: PICTURE })).columns).toBe(3);

    await page.setViewportSize({ width: 1908, height: 898 });
    expect((await ask(page, PLAIN)).columns).toBe(1);
    expect((await ask(page, COMPARE)).columns).toBe(3);
});

test('lets the picture fill the card over two columns of answers in a high window', async ({ page }) => {
    await enter(page, { size: [1908, 898] });
    const drawn = await ask(page, DRAWN);

    expect(drawn.full).toBe(false);
    expect(drawn.columns).toBe(2);
    expect(drawn.question).toBe(drawn.rope);
    expect(await page.evaluate(() => {
        const card = document.querySelector('.question-card');
        const end = card.getBoundingClientRect().bottom - parseFloat(getComputedStyle(card).paddingBottom);

        return Math.round(end - document.querySelector('#answersGrid').getBoundingClientRect().bottom);
    })).toBeLessThanOrEqual(2);
    expect(drawn.picture).toBeGreaterThanOrEqual(320);
});

test('fits the stage of the next room although a zoom was chosen in the last one', async ({ page }) => {
    await page.addInitScript(() => {
        Element.prototype.requestFullscreen = () => Promise.reject(new Error('refused'));
    });
    await enter(page, { size: [390, 844] });
    const { scale } = await ask(page, PLAIN);
    await page.locator('#viewCollapseBtn').click();
    await page.locator('#zoomOutBtn').click();
    expect((await measure(page)).scale).toBe(scale - 5);
    await page.locator('#viewCollapseBtn').click();

    await page.locator('#leaveBtn').click();
    await page.locator('#confirmLeaveBtn').click();
    await expect(page.locator('#roomShell')).toBeHidden();
    expect((await ask(page, PLAIN)).scale).toBe(scale);
});

test('keeps a zoom chosen by hand on a phone whose address bar comes and goes', async ({ page }) => {
    await enter(page, { side: 'spectator', size: [390, 844] });
    const { scale } = await ask(page, PLAIN);
    await page.locator('#viewCollapseBtn').click();
    await page.locator('#zoomOutBtn').click();

    for (const height of [700, 844]) {
        await page.setViewportSize({ width: 390, height });
        await settled(page);
        expect((await measure(page)).scale, `at a height of ${height}`).toBe(scale - 5);
    }
});

for (const size of [[390, 844], [1366, 768]]) {
    test(`leaves the stage alone when the page is enlarged with two fingers: ${size.join('x')}`, async ({ browser }) => {
        const context = await browser.newContext({ viewport: { width: size[0], height: size[1] }, hasTouch: true, isMobile: true });
        const page = await context.newPage();
        await enter(page, { side: 'spectator', size });
        const { scale, rope } = await ask(page, DRAWN);
        const cdp = await context.newCDPSession(page);
        await cdp.send('Emulation.setPageScaleFactor', { pageScaleFactor: 2 });
        await expect.poll(() => page.evaluate(() => Math.round(window.visualViewport.scale * 10))).toBe(20);
        await settled(page);

        expect(await measure(page)).toMatchObject({ scale, rope });
        expect(await ask(page, DRAWN, 1)).toMatchObject({ scale, rope });
        await context.close();
    });
}

test('keeps a zoom chosen by hand when enlarging changes the inner size, as Safari does', async ({ browser }) => {
    const context = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });
    const page = await context.newPage();
    await enter(page, { side: 'spectator', size: [390, 844] });
    const { scale } = await ask(page, PLAIN);
    await page.locator('#viewCollapseBtn').click();
    await page.locator('#zoomOutBtn').click();
    await page.evaluate(() => Object.defineProperty(window, 'innerWidth', { get: () => Math.round(window.visualViewport.width) }));
    const cdp = await context.newCDPSession(page);
    await cdp.send('Emulation.setPageScaleFactor', { pageScaleFactor: 2 });
    await expect.poll(() => page.evaluate(() => window.innerWidth)).toBe(195);
    await settled(page);

    expect((await measure(page)).scale).toBe(scale - 5);
    await context.close();
});

test('gives up the place of a picture that cannot be loaded', async ({ page }) => {
    await enter(page, { size: [390, 844] });
    const told = await ask(page, { ...DRAWN, imageUrl: '', imageUnavailable: true });
    await page.route('**/broken.webp', (route) => route.abort());
    await page.evaluate((question) => window.relay.put(question), { ...DRAWN, imageUrl: '/broken.webp' });
    await expect(page.locator('#questionImage')).toBeHidden();
    await expect(page.locator('#questionImageUnavailable')).toBeVisible();
    await settled(page);

    expect(await measure(page)).toEqual(told);
    expect((await ask(page, DRAWN)).picture).toBeGreaterThanOrEqual(80);
});

test('draws a question once for a viewer and marks the answer in it', async ({ page }) => {
    await enter(page, { side: 'spectator', size: [390, 844] });
    await ask(page, DRAWN);
    const state = () => page.evaluate(() => [...document.querySelectorAll('.answer-btn')].map((button) => `${button === window.drawn?.[button.dataset.index] ? 'same' : 'new'} ${['correct', 'wrong'].filter((mark) => button.classList.contains(mark)).join()}`.trim()));
    await page.evaluate(() => {
        window.drawn = [...document.querySelectorAll('.answer-btn')];
    });

    await page.evaluate(() => window.relay.send({ guest: { score: 1 } }));
    expect(await state()).toEqual(['same', 'same', 'same', 'same']);
    await page.evaluate(() => window.relay.answer(0));
    expect(await state()).toEqual(['same wrong', 'same correct', 'same', 'same']);
    await expect(page.locator('#spectatorFeedbackTag')).not.toBeEmpty();
    await page.evaluate(() => window.relay.send({ guest: { score: 2 } }));
    expect(await state()).toEqual(['same wrong', 'same correct', 'same', 'same']);
    await ask(page, DRAWN);
    expect(await state()).toEqual(['new', 'new', 'new', 'new']);
});

const waiting = (page) => page.evaluate(() => {
    const stage = document.querySelector('#roomStage');

    return {
        scale: Math.round(stage.getBoundingClientRect().width / stage.offsetWidth * 100),
        free: Math.round(document.querySelector('#viewControls').getBoundingClientRect().top - document.querySelector('.question-card').getBoundingClientRect().bottom),
    };
});

test('fits the waiting screen when a guest comes and when a question goes', async ({ page }) => {
    await enter(page, { side: 'spectator', size: [390, 844], status: 'waiting' });
    await page.evaluate(() => window.relay.send({ status: 'waiting', guest: { connected: false } }));
    await settled(page);
    await page.evaluate(() => window.relay.send({ status: 'ready', guest: { connected: true } }));
    await settled(page);
    expect((await waiting(page)).free).toBeGreaterThanOrEqual(0);

    await page.evaluate(() => window.relay.send({ status: 'active' }));
    const drawn = await ask(page, DRAWN);
    await page.evaluate(() => window.relay.send({ status: 'paused', question: null }));
    await settled(page);
    await expect(page.locator('#questionText')).toBeHidden();
    const paused = await waiting(page);
    expect(paused.scale).toBeGreaterThanOrEqual(Math.min(100, drawn.scale + 15));
    expect(paused.free).toBeGreaterThanOrEqual(0);

    await page.evaluate(() => window.relay.send({ guest: { score: 5 } }));
    await settled(page);
    expect(await waiting(page)).toEqual(paused);
});

for (const [size, side] of [[[390, 844], 'host'], [[375, 667], 'guest'], [[820, 1180], 'spectator']]) {
    test(`keeps the cards within the stage after a turn, even when the board keeps its former height: ${size.join('x')}`, TURN, async ({ page }) => {
        const columns = () => page.evaluate(() => {
            const board = document.querySelector('#arenaBoard');
            const spill = () => {
                const stage = document.querySelector('#roomStage').getBoundingClientRect();

                return Math.max(...[...document.querySelectorAll('.play-area > *, #questionText, .answer-btn')].map((node) => Math.round(node.getBoundingClientRect().right - stage.right)));
            };
            const drawn = spill();
            board.style.height = `${window.innerWidth}px`;
            const kept = spill();
            board.style.height = '';

            return { drawn, kept };
        });
        const turned = async () => {
            await resize(page, [size[1], size[0]]);
            await resize(page, size);
            const { drawn, kept } = await columns();
            expect(drawn).toBeLessThanOrEqual(0);
            expect(kept).toBeLessThanOrEqual(0);
        };

        await enter(page, { side, size, status: 'ready' });
        await turned();
        await page.evaluate(() => window.relay.send({ status: 'active' }));

        for (const question of [PLAIN, DRAWN, LONG, COMPARE]) {
            await ask(page, question);
            await turned();
        }
    });
}

for (const size of [[360, 640], [375, 667]]) {
    test(`lets a waiting viewer choose whom to follow after a turn: ${size.join('x')}`, TURN, async ({ page }) => {
        await enter(page, { side: 'spectator', size, status: 'ready' });
        await settled(page);
        await resize(page, [size[1], size[0]]);
        const touched = await page.evaluate(() => {
            const follow = document.querySelector('#followHostBtn');
            follow.scrollIntoView({ block: 'center' });
            const { left, top, width, height } = follow.getBoundingClientRect();
            const target = document.elementFromPoint(left + width / 2, top + height / 2);

            return (target.closest('button') ?? target).id;
        });
        expect(touched).toBe('followHostBtn');
    });
}

test('shows a viewer the first question of a second match after one that nobody answered', TURN, async ({ page }) => {
    await enter(page, { side: 'spectator', size: [667, 375] });
    await ask(page, PLAIN);
    await ask(page, LONG);
    await page.evaluate(() => window.relay.finish('host'));
    await expect(page.locator('#winnerModal')).toBeVisible();
    await page.evaluate(() => window.relay.send({ status: 'active' }));
    await ask(page, DRAWN);
    expectQuestion(await view(page), 375);
});

test('leaves the answers where a viewer scrolled them when the first answer comes', TURN, async ({ page }) => {
    const answers = () => page.evaluate(() => document.querySelector('.answer-btn').getBoundingClientRect().top);
    await enter(page, { side: 'spectator', size: [667, 375] });
    await ask(page, PLAIN);
    await ask(page, LONG);
    await scrollRoom(page, await scrolled(page) + 60);
    await settled(page);
    const before = await answers();
    await page.evaluate(() => window.relay.answer(1));
    await expect(page.locator('#spectatorFeedbackTag')).not.toBeEmpty();
    await settled(page);
    expect(Math.abs(await answers() - before)).toBeLessThanOrEqual(2);
});

const PILLS = '#resultText, #spectatorFeedbackTag, #arenaIdleLabel, .room-status';

const pills = (page) => page.evaluate((selector) => {
    const canvas = document.createElement('canvas');
    canvas.width = 1;
    canvas.height = 1;
    const paint = canvas.getContext('2d', { willReadFrequently: true });
    const light = (rgb) => rgb.map((part) => part / 255).map((part) => (part <= 0.04045 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4)).reduce((sum, part, index) => sum + part * [0.2126, 0.7152, 0.0722][index], 0);
    const draw = (colors) => {
        paint.clearRect(0, 0, 1, 1);
        colors.forEach((color) => {
            paint.fillStyle = color;
            paint.fillRect(0, 0, 1, 1);
        });

        return light([...paint.getImageData(0, 0, 1, 1).data].slice(0, 3));
    };

    return [...document.querySelectorAll(selector)].filter((pill) => pill.offsetWidth && pill.textContent.trim() && pill.checkVisibility({ visibilityProperty: true })).map((pill) => {
        const grounds = [];

        for (let node = pill; node; node = node.parentElement) {
            grounds.unshift(getComputedStyle(node).backgroundColor);
        }

        const words = pill.querySelector('strong') ?? pill;
        const ratios = ['#000000', '#ffffff'].map((base) => {
            const ground = draw([base, ...grounds]);
            const ink = draw([base, ...grounds, getComputedStyle(words).color]);

            return (Math.max(ground, ink) + 0.05) / (Math.min(ground, ink) + 0.05);
        });

        return { text: pill.textContent.trim().replace(/\s+/g, ' '), ratio: Math.min(...ratios) };
    });
}, PILLS);

for (const side of SIDES) {
    test(`shows the state of the match in words that can be read in dark mode: ${side}`, async ({ page }) => {
        const seen = new Set();
        const read = async () => {
            for (const { text, ratio } of await pills(page)) {
                seen.add(text);
                expect.soft(ratio, text).toBeGreaterThanOrEqual(4.5);
            }
        };

        await enter(page, { side, size: [1366, 768], status: 'ready', theme: 'dark' });
        await expect(page.locator('html')).toHaveClass(/dark/);
        await read();
        await page.evaluate(() => window.relay.send({ status: 'active' }));
        await settled(page);
        await read();

        for (const answer of [1, 0]) {
            await ask(page, PLAIN);
            await read();
            await page.evaluate((selected) => window.relay.answer(selected), answer);
            await read();
        }

        await page.evaluate(() => window.relay.send({ status: 'paused', question: null }));
        await settled(page);
        await read();

        const words = side === 'spectator'
            ? ["Anvar to'g'ri javob berdi", "Anvar noto'g'ri javob berdi"]
            : ['Javobni tanlang', "To'g'ri!", "Noto'g'ri"];
        expect([...seen]).toEqual(expect.arrayContaining(words));
        expect(seen.size).toBeGreaterThanOrEqual(words.length + 3);
    });
}
