import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const RESOURCES = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../resources');
const ORIGIN = 'https://true-false-notice-harness.test';
const SERVED = /^\/(true-false|js\/lib|js\/game-background|css\/components)\/[\w.-]+\.(js|css)$/;
const NOTICE_GAP = 12;

const PICTURE = `data:image/svg+xml;utf8,${encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="1200" height="900"><rect width="1200" height="900" fill="#8bc34a"/></svg>')}`;
const SENTENCE = "Bu rasmdagi jonivor qo'yning bolasi bo'lib, uni qo'zichoq deb ataymiz va u o't yeydi. ";

const textQuestion = (content) => ({ id: 1, type: 'text', content, caption: null });
const pictureQuestion = (caption) => ({
    id: 1, type: 'image', content: PICTURE, content_srcset: '', content_width: 1200, content_height: 900, image_unavailable: false, caption,
});

const harness = (question, noticeHeight) => `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>true false cookie notice harness</title>
<link rel="stylesheet" href="/true-false/style.css">
<style>
  *, *::before, *::after { transition: none !important; animation: none !important; }
  .harness-topbar { height: var(--game-play-topbar-block); }
  #notice { position: fixed; inset: auto ${NOTICE_GAP}px ${NOTICE_GAP}px; z-index: 1000; height: ${noticeHeight}px; background: #fff; }
</style>
<script>window.__TRUE_FALSE__ = ${JSON.stringify({ questions: [question], checkUrl: '/check' })};</script>
<script type="module" src="/true-false/script.js"></script>
</head>
<body>
<div class="harness-topbar"></div>
<div class="zoom-wrapper"><main class="game-container"><div class="tf-board">
<div class="tf-hud">
    <div class="tf-disc tf-disc--time" id="timeDisc"><strong id="timerValue">00:00</strong></div>
    <div class="tf-disc tf-disc--round" id="roundDisc"><strong><span id="currentRound">1</span><span class="tf-disc__of">/</span><span id="totalRounds">1</span></strong></div>
    <div class="tf-disc tf-disc--score" id="scoreDisc"><strong id="scoreValueMini">0</strong></div>
</div>
<button class="answer-btn no-btn" id="noBtn" type="button" aria-label="Noto'g'ri"><span class="answer-btn__disc"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="M6 6l12 12M18 6L6 18"/></svg></span><span class="answer-btn__word">Noto'g'ri</span></button>
<div class="game-wrapper" id="cardStack" aria-live="polite"></div>
<button class="answer-btn yes-btn" id="yesBtn" type="button" aria-label="To'g'ri"><span class="answer-btn__disc"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="M5 12l5 5 9-10"/></svg></span><span class="answer-btn__word">To'g'ri</span></button>
</div></main></div>
${noticeHeight > 0 ? '<div id="notice"></div>' : ''}
<script>document.documentElement.style.setProperty('--app-cookie-consent-reserve', '${noticeHeight > 0 ? noticeHeight + NOTICE_GAP : 0}px');</script>
</body></html>`;

const frames = (page) => page.evaluate(() => new Promise((resolve) => {
    let left = 4;
    const step = () => (left -= 1) > 0 ? window.requestAnimationFrame(step) : resolve();
    window.requestAnimationFrame(step);
}));

async function openCard(page, [width, height], content, noticeHeight) {
    await page.setViewportSize({ width, height });
    await page.route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/play') {
            return route.fulfill({ contentType: 'text/html', body: harness(typeof content === 'string' ? textQuestion(content) : content, noticeHeight) });
        }

        return SERVED.test(pathname)
            ? route.fulfill({
                contentType: pathname.endsWith('.css') ? 'text/css' : 'text/javascript',
                path: path.join(RESOURCES, pathname),
            })
            : route.fulfill({ status: 404, body: '' });
    });
    await page.goto(`${ORIGIN}/play`);
    await expect(page.locator('#questionCard')).toBeVisible();
    await frames(page);
}

const closeNotice = async (page) => {
    await page.evaluate(() => {
        document.getElementById('notice').remove();
        document.documentElement.style.setProperty('--app-cookie-consent-reserve', '0px');
    });
    await frames(page);
};

const measure = (page) => page.evaluate(() => {
    const rect = (selector) => document.querySelector(selector).getBoundingClientRect();
    const content = document.querySelector('#questionCard .question-content');
    const wrapper = content.parentElement.getBoundingClientRect();
    const range = document.createRange();
    range.selectNodeContents(content);
    const text = range.getBoundingClientRect();
    const zoomed = parseFloat(window.getComputedStyle(document.documentElement).getPropertyValue('--tf-zoom'));
    const lineHeight = parseFloat(window.getComputedStyle(content).lineHeight) * zoomed;
    const leading = lineHeight - range.getClientRects()[0].height;
    const box = content.classList.contains('is-scrollable') ? content.getBoundingClientRect() : wrapper;
    const card = rect('#questionCard');

    return {
        zoomed,
        card: Math.round(card.bottom),
        buttons: Math.max(rect('#yesBtn').bottom, rect('#noBtn').bottom),
        covered: ['#noBtn', '#yesBtn'].filter((selector) => {
            const button = rect(selector);

            return button.left < card.right - 0.5 && button.right > card.left + 0.5
                && button.top < card.bottom - 0.5 && button.bottom > card.top + 0.5;
        }),
        notice: document.getElementById('notice')?.getBoundingClientRect().top ?? null,
        font: window.getComputedStyle(content).fontSize,
        scrolls: content.classList.contains('is-scrollable'),
        cut: Math.max(wrapper.top - text.top, text.bottom - wrapper.bottom),
        lines: Math.round((Math.min(text.bottom, box.bottom) - Math.max(text.top, box.top) + leading) / lineHeight * 10) / 10,
    };
});

test.describe('True or false with the cookie notice open', () => {
    for (const [width, height, noticeHeight] of [
        [390, 844, 138],
        [640, 900, 131],
        [768, 1024, 92],
        [844, 390, 52],
        [1024, 600, 74],
        [1280, 720, 74],
        [1366, 641, 74],
        [1366, 768, 74],
        [1440, 900, 74],
    ]) {
        test(`the answers stay above the notice at ${width}x${height}`, async ({ page }) => {
            await openCard(page, [width, height], 'Eng katta okean? — Tinch', noticeHeight);
            const { card, buttons, notice, covered } = await measure(page);

            expect(covered).toEqual([]);
            expect(buttons).toBeLessThan(notice);
            expect(card).toBeLessThanOrEqual(notice);
        });
    }

    for (const [width, height, least] of [
        [568, 320, 1],
        [667, 375, 2],
        [683, 320, 2],
        [740, 300, 2],
        [800, 280, 1.5],
        [844, 310, 2],
        [844, 340, 2],
        [844, 390, 2],
        [1280, 320, 1],
    ]) {
        test(`the words and the answers are both in sight at ${width}x${height}`, async ({ page }) => {
            await openCard(page, [width, height], SENTENCE, 52);
            const { card, buttons, notice, lines, covered } = await measure(page);

            expect(lines).toBeGreaterThanOrEqual(least);
            expect(covered).toEqual([]);
            expect(buttons).toBeLessThanOrEqual(notice);
            expect(card).toBeLessThanOrEqual(notice);
        });
    }

    for (const [width, height, zoom, least] of [
        [844, 390, 60, 2],
        [844, 390, 130, 2],
        [844, 390, 150, 2],
        [812, 375, 150, 2],
        [844, 340, 130, 2],
        [844, 340, 150, 1],
        [1366, 641, 60, 1],
        [1366, 641, 150, 2],
    ]) {
        test(`the words and the answers are both in sight at ${width}x${height} with the board at ${zoom} %`, async ({ page }) => {
            await page.addInitScript((value) => window.localStorage.setItem('edugames:true-false:zoom', value), String(zoom));
            await openCard(page, [width, height], SENTENCE, 52);
            const { card, buttons, notice, lines, zoomed, covered } = await measure(page);

            expect(zoomed).toBe(zoom / 100);
            expect(lines).toBeGreaterThanOrEqual(least);
            expect(covered).toEqual([]);
            expect(buttons).toBeLessThanOrEqual(notice);
            expect(card).toBeLessThanOrEqual(notice);
        });
    }

    for (const [width, height] of [[667, 375], [683, 320], [740, 300], [844, 340], [844, 390]]) {
        test(`a picture, its words and the answers are all in sight at ${width}x${height}`, async ({ page }) => {
            await openCard(page, [width, height], pictureQuestion("Bu jonivor qo'zichoq"), 52);
            await page.waitForFunction(() => document.querySelector('#questionCard img').complete);
            await frames(page);
            const { card, buttons, notice, scrolls, covered } = await measure(page);

            expect(scrolls).toBe(false);
            expect(covered).toEqual([]);
            expect(buttons).toBeLessThanOrEqual(notice);
            expect(card).toBeLessThanOrEqual(notice);
        });
    }

    test('closing the notice gives the card and its words their full size back', async ({ page, context }) => {
        await openCard(page, [1366, 641], SENTENCE.repeat(4), 74);
        const open = await measure(page);
        await closeNotice(page);
        const closed = await measure(page);

        const fresh = await context.newPage();
        await openCard(fresh, [1366, 641], SENTENCE.repeat(4), 0);

        expect(closed).toEqual(await measure(fresh));
        expect(closed.card).toBeGreaterThan(open.card);
        expect(parseFloat(closed.font)).toBeGreaterThan(parseFloat(open.font));
    });

    for (const [width, height] of [[320, 568], [1366, 641]]) {
        for (const sentences of [3, 4]) {
            for (const noticeHeight of [0, 74]) {
                test(`no line of ${sentences} sentences is cut at ${width}x${height}, notice ${noticeHeight}`, async ({ page }) => {
                    await openCard(page, [width, height], SENTENCE.repeat(sentences), noticeHeight);
                    const { cut, scrolls, lines } = await measure(page);

                    expect(scrolls || cut <= 0.5).toBe(true);
                    expect(lines).toBeGreaterThanOrEqual(2);
                });
            }
        }
    }

    test('a statement that is not cut keeps its full size', async ({ page }) => {
        await openCard(page, [1366, 768], SENTENCE.repeat(2), 0);
        const { cut, font, scrolls } = await measure(page);

        expect(scrolls).toBe(false);
        expect(cut).toBeLessThanOrEqual(0.5);
        expect(font).toBe('38px');
    });
});
