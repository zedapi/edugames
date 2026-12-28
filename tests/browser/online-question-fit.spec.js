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

const isSideways = (size) => size[1] < 500;

const settled = (page) => page.evaluate(async () => {
    const image = document.querySelector('#questionImage');

    if (! image.classList.contains('hidden')) {
        await image.decode();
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
        scale: Math.round(scale * 1000) / 10,
        outside: Math.round(answers.bottom - card.bottom),
        window: Math.round(answers.bottom + scroller.scrollTop - window.innerHeight),
        spill: Math.round(Math.max(box('#leaveBtn').bottom, box('.room-timer').bottom) - box('.arena-card').top),
        dock: Math.round(answers.bottom - box('#viewControls').top),
        labels: Math.round(Math.max(...labels.map((label) => box(label).bottom)) - words.getBoundingClientRect().top),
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

    for (const [index, row] of rows.entries()) {
        const name = `question ${index + 1} (${row.kind})`;

        if (! phone) {
            expect.soft(row.outside, `${name}: answers inside the card`).toBeLessThanOrEqual(0);
        }

        if (! isSideways(size)) {
            expect.soft(row.window, `${name}: answers inside the window`).toBeLessThanOrEqual(0);
            expect.soft(row.labels, `${name}: labels above the text`).toBeLessThanOrEqual(0);

            if (phone) {
                expect.soft(row.dock, `${name}: answers above the buttons of the view`).toBeLessThanOrEqual(5);
            }

            if (row.kind === 'picture') {
                expect.soft(row.picture, `${name}: picture to be seen`).toBeGreaterThanOrEqual(phone ? 80 : 90);
            }
        }

        if (full && isSideways(size)) {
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

for (const side of SIDES) {
    for (const size of [[844, 390], [667, 375]]) {
        test(`leaves the scroll position of a phone held sideways alone: ${side}, ${size.join('x')} full screen`, async ({ page }) => {
            const scrolled = () => page.evaluate(() => Math.round(document.fullscreenElement.scrollTop));
            await enter(page, { side, size, full: true });
            await ask(page, PLAIN);
            await page.locator('.answer-btn').last().evaluate((answer) => answer.scrollIntoView({ block: 'end' }));
            const place = await scrolled();
            expect(place).toBeGreaterThan(100);

            for (const [index, question] of [PLAIN, DRAWN, DRAWN, PLAIN, LONG, PLAIN].entries()) {
                await page.evaluate(() => window.relay.answer(1));
                await ask(page, question, index + 1);
                expect.soft(await scrolled(), `question ${index + 1}`).toBe(place);
            }
        });
    }
}

test('keeps a zoom chosen by hand through answers and questions until the window changes', async ({ page }) => {
    await enter(page, { size: [1366, 768] });
    await ask(page, PLAIN);
    await page.locator('#viewCollapseBtn').click();
    await expect.poll(() => page.evaluate(() => document.fullscreenElement?.id)).toBe('roomShell');
    await settled(page);
    const fitted = (await measure(page)).scale;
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
    expect(turned.window).toBeLessThanOrEqual(0);
    expect(await ask(page, LONG)).toEqual(turned);

    await page.setViewportSize({ width: 1024, height: 768 });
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
