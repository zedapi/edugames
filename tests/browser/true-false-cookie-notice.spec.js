import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const RESOURCES = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../resources');
const ORIGIN = 'https://true-false-notice-harness.test';
const SERVED = /^\/(true-false|js\/lib|css\/components)\/[\w.-]+\.(js|css)$/;
const NOTICE_GAP = 12;

const SENTENCE = "Bu rasmdagi jonivor qo'yning bolasi bo'lib, uni qo'zichoq deb ataymiz va u o't yeydi. ";

const harness = (content, noticeHeight) => `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>true false cookie notice harness</title>
<link rel="stylesheet" href="/true-false/style.css">
<style>
  *, *::before, *::after { transition: none !important; animation: none !important; }
  .harness-topbar { height: var(--game-play-topbar-block); }
  #notice { position: fixed; inset: auto ${NOTICE_GAP}px ${NOTICE_GAP}px; z-index: 1000; height: ${noticeHeight}px; background: #fff; }
</style>
<script>window.__TRUE_FALSE__ = ${JSON.stringify({ questions: [{ id: 1, type: 'text', content, caption: null }], checkUrl: '/check' })};</script>
<script type="module" src="/true-false/script.js"></script>
</head>
<body>
<div class="harness-topbar"></div>
<template data-icon-template="x"><svg viewBox="0 0 24 24"><path d="M4 4l16 16"/></svg></template>
<template data-icon-template="check"><svg viewBox="0 0 24 24"><path d="M4 12l6 6L20 6"/></svg></template>
<div class="zoom-wrapper"><main class="game-container"><div class="game-wrapper" id="cardStack"></div></main></div>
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
            return route.fulfill({ contentType: 'text/html', body: harness(content, noticeHeight) });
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
    const bottom = (selector) => document.querySelector(selector).getBoundingClientRect().bottom;
    const content = document.querySelector('#questionCard .question-content');
    const wrapper = content.parentElement.getBoundingClientRect();
    const range = document.createRange();
    range.selectNodeContents(content);
    const text = range.getBoundingClientRect();

    return {
        card: Math.round(bottom('#questionCard')),
        buttons: Math.max(bottom('#yesBtn'), bottom('#noBtn')),
        notice: document.getElementById('notice')?.getBoundingClientRect().top ?? null,
        font: window.getComputedStyle(content).fontSize,
        scrolls: content.classList.contains('is-scrollable'),
        cut: Math.max(wrapper.top - text.top, text.bottom - wrapper.bottom),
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
            const { card, buttons, notice } = await measure(page);

            expect(buttons).toBeLessThan(notice);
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
                    const { cut, scrolls } = await measure(page);

                    expect(scrolls || cut <= 0.5).toBe(true);
                });
            }
        }
    }

    test('a statement that is not cut keeps its size on a phone on its side', async ({ page }) => {
        await openCard(page, [844, 390], SENTENCE.repeat(4), 0);
        const { cut, scrolls } = await measure(page);

        expect(scrolls).toBe(false);
        expect(cut).toBeLessThanOrEqual(0.5);
    });
});
