import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const RESOURCES = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../resources');
const ORIGIN = 'https://true-false-harness.test';
const SERVED = /^\/(true-false|js\/lib|css\/components)\/[\w.-]+\.(js|css)$/;

const picture = (width, height) => 'data:image/svg+xml;utf8,'
    + encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}"><rect width="${width}" height="${height}" fill="#8bc34a"/></svg>`);

const STATEMENT = "Bu rasmdagi jonivor qo'yning bolasi bo'lib, uni qo'zichoq deb ataymiz va u o't yeydi";

const harness = (question) => `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>true false picture harness</title>
<link rel="stylesheet" href="/true-false/style.css">
<style>
  *, *::before, *::after { transition: none !important; animation: none !important; }
  .harness-topbar { height: var(--game-play-topbar-block); }
</style>
<script>window.__TRUE_FALSE__ = ${JSON.stringify({ questions: [question], i18n: { imageUnavailable: 'Rasm mavjud emas' } })};</script>
<script type="module" src="/true-false/script.js"></script>
</head>
<body>
<div class="harness-topbar"></div>
<template data-icon-template="x"><svg viewBox="0 0 24 24"><path d="M4 4l16 16"/></svg></template>
<template data-icon-template="check"><svg viewBox="0 0 24 24"><path d="M4 12l6 6L20 6"/></svg></template>
<div class="zoom-wrapper"><main class="game-container"><div class="game-wrapper" id="cardStack"></div></main></div>
</body></html>`;

const imageQuestion = (caption, [width, height] = [1200, 900]) => ({
    id: 1,
    type: 'image',
    content: picture(width, height),
    content_srcset: '',
    content_width: width,
    content_height: height,
    image_unavailable: false,
    caption,
});

async function openCard(page, viewport, question) {
    await page.setViewportSize(viewport);
    await page.route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/play') {
            return route.fulfill({ contentType: 'text/html', body: harness(question) });
        }

        if (SERVED.test(pathname)) {
            return route.fulfill({
                contentType: pathname.endsWith('.css') ? 'text/css' : 'text/javascript',
                path: path.join(RESOURCES, pathname),
            });
        }

        return route.fulfill({ status: 404, body: '' });
    });

    await page.goto(`${ORIGIN}/play`);
    await expect(page.locator('#questionCard')).toBeVisible();
    await page.waitForFunction(() => [...document.images].every((image) => image.complete && image.naturalWidth > 0));
    await page.evaluate(() => new Promise((resolve) => {
        window.requestAnimationFrame(() => window.requestAnimationFrame(resolve));
    }));
}

const geometry = (page) => page.evaluate(() => {
    const box = (selector) => {
        const rect = document.querySelector(`#questionCard ${selector}`).getBoundingClientRect();

        return { top: rect.top, bottom: rect.bottom, left: rect.left, right: rect.right, height: rect.height };
    };
    const content = document.querySelector('#questionCard .question-content');
    const caption = document.querySelector('#questionCard .question-caption');
    const styles = window.getComputedStyle(caption);

    return {
        area: box('.question-content-wrapper'),
        image: box('img'),
        caption: box('.question-caption'),
        buttons: box('.button-container'),
        fontPx: Number.parseFloat(styles.fontSize),
        lines: Math.round(caption.getBoundingClientRect().height / Number.parseFloat(styles.lineHeight)),
        hidden: content.scrollHeight - content.clientHeight,
        card: document.querySelector('#questionCard').getBoundingClientRect().toJSON(),
        screen: { width: window.innerWidth, height: window.innerHeight },
    };
});

const PHONES = [[320, 568], [360, 640], [390, 844], [412, 915], [667, 375], [740, 360]];
const LARGE = [[768, 1024], [1024, 768], [1280, 720], [1366, 768], [1920, 1080]];

test.describe('True or false: the statement stands below its picture', () => {
    for (const [width, height] of [...PHONES, ...LARGE]) {
        for (const shape of [[1200, 900], [900, 1200]]) {
            test(`${width}x${height}, picture ${shape.join('x')}`, async ({ page }) => {
                await openCard(page, { width, height }, imageQuestion(STATEMENT, shape));

                const card = await geometry(page);
                const phone = PHONES.some(([w, h]) => w === width && h === height);

                expect(card.lines).toBeGreaterThanOrEqual(2);
                expect(card.fontPx).toBeGreaterThanOrEqual(phone ? 20 : 28);
                expect(card.fontPx).toBeLessThanOrEqual(32);
                expect(card.caption.top).toBeGreaterThanOrEqual(card.image.bottom);
                expect(card.hidden).toBe(0);
                expect(card.image.height).toBeGreaterThanOrEqual(70);
                expect(card.image.top).toBeGreaterThanOrEqual(card.area.top);
                expect(card.caption.bottom).toBeLessThanOrEqual(card.area.bottom);
                expect(card.caption.bottom).toBeLessThanOrEqual(card.buttons.top);
                expect(card.card.bottom).toBeLessThanOrEqual(card.screen.height);
            });
        }
    }

    test('a statement too long for the card scrolls from its start and keeps the picture', async ({ page }) => {
        await openCard(page, { width: 390, height: 844 }, imageQuestion(`${STATEMENT}. `.repeat(12)));

        const card = await geometry(page);

        expect(card.fontPx).toBe(20);
        expect(card.image.height).toBeGreaterThanOrEqual(70);
        expect(card.image.top).toBeGreaterThanOrEqual(card.area.top);
        await expect(page.locator('#questionCard .question-content')).toHaveClass(/is-scrollable/);
    });

    test('a picture that cannot be served says so above the statement', async ({ page }) => {
        await openCard(page, { width: 390, height: 844 }, {
            ...imageQuestion(STATEMENT), content: '', image_unavailable: true,
        });

        await expect(page.locator('#questionCard .question-image-unavailable')).toHaveText('Rasm mavjud emas');
        await expect(page.locator('#questionCard .question-caption')).toHaveCSS('font-size', '22px');
    });
});
