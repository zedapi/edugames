import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const RESOURCES = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../resources');
const ORIGIN = 'https://true-false-harness.test';
const SERVED = /^\/(true-false|js\/lib|js\/game-background|css\/components)\/[\w.-]+\.(js|css)$/;

const picture = (width, height) => 'data:image/svg+xml;utf8,'
    + encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}"><rect width="${width}" height="${height}" fill="#8bc34a"/></svg>`);

const STATEMENT = "Bu rasmdagi jonivor qo'yning bolasi bo'lib, uni qo'zichoq deb ataymiz va u o't yeydi";

const LONG_STATEMENT = `${STATEMENT}. `.repeat(12);

const harness = (question, formulas) => `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>true false picture harness</title>
<link rel="stylesheet" href="/true-false/style.css">
<style>
  *, *::before, *::after { transition: none !important; animation: none !important; }
  .harness-topbar { height: var(--game-play-topbar-block); }
</style>
<script>window.__TRUE_FALSE__ = ${JSON.stringify({ questions: [question].flat(), checkUrl: '/check', i18n: { imageUnavailable: 'Rasm mavjud emas' } })};</script>
${formulas ? `<script>window.QuizMathJax = { renderRichText(node, text) {
    node.textContent = text;
    if (text.includes('no formula')) return;
    window.setTimeout(() => {
        const formula = document.createElement('span');
        formula.className = 'late-formula';
        formula.style.cssText = 'display: inline-block; width: 2em; height: 16em';
        node.append(formula);
    }, Number(new URLSearchParams(location.search).get('after')) || 120);
} };</script>` : ''}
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

async function openCard(page, viewport, question, formulas = false, after = 120) {
    await page.setViewportSize(viewport);
    await page.route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/play') {
            return route.fulfill({ contentType: 'text/html', body: harness(question, formulas) });
        }

        if (SERVED.test(pathname)) {
            return route.fulfill({
                contentType: pathname.endsWith('.css') ? 'text/css' : 'text/javascript',
                path: path.join(RESOURCES, pathname),
            });
        }

        return route.fulfill({ status: 404, body: '' });
    });

    await page.goto(`${ORIGIN}/play?after=${after}`);
    await expect(page.locator('#questionCard')).toBeVisible();
    await page.waitForFunction(() => [...document.images].every((image) => image.complete));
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
        covered: ['#noBtn', '#yesBtn'].filter((selector) => {
            const button = document.querySelector(selector).getBoundingClientRect();
            const card = document.querySelector('#questionCard').getBoundingClientRect();

            return button.left < card.right - 0.5 && button.right > card.left + 0.5
                && button.top < card.bottom - 0.5 && button.bottom > card.top + 0.5;
        }),
        side: content.classList.contains('question-content--side'),
        fontPx: Number.parseFloat(styles.fontSize),
        lines: Math.round(caption.getBoundingClientRect().height / Number.parseFloat(styles.lineHeight)),
        hidden: content.scrollHeight - content.clientHeight,
        card: document.querySelector('#questionCard').getBoundingClientRect().toJSON(),
        screen: { width: window.innerWidth, height: window.innerHeight },
    };
});

const PHONES = [[320, 568], [360, 640], [390, 844], [412, 915], [667, 375], [740, 360], [667, 320], [568, 320]];
const LARGE = [[768, 1024], [1024, 768], [1093, 500], [1280, 720], [1366, 768], [1920, 1080]];

test.describe('True or false: the statement stands below its picture', () => {
    for (const [width, height] of [...PHONES, ...LARGE]) {
        for (const shape of [[1200, 900], [900, 1200]]) {
            test(`${width}x${height}, picture ${shape.join('x')}`, async ({ page }) => {
                await openCard(page, { width, height }, imageQuestion(STATEMENT, shape));

                const card = await geometry(page);
                const phone = PHONES.some(([w, h]) => w === width && h === height);

                expect(card.lines).toBeGreaterThanOrEqual(2);
                expect(card.fontPx).toBeGreaterThanOrEqual(phone ? 20 : 28);
                expect(card.fontPx).toBeLessThanOrEqual(width > 1500 ? 40 : 30);
                expect(card.side ? card.caption.left : card.caption.top).toBeGreaterThanOrEqual(card.side ? card.image.right : card.image.bottom);
                expect((card.image.right - card.image.left) / card.image.height).toBeCloseTo(shape[0] / shape[1], 1);
                expect(card.image.height).toBeLessThanOrEqual(shape[1] * 1.5);
                expect(card.hidden).toBe(0);
                expect(card.image.height).toBeGreaterThanOrEqual(height < 340 ? 40 : 70);
                expect(card.image.top).toBeGreaterThanOrEqual(card.area.top);
                expect(card.caption.bottom).toBeLessThanOrEqual(card.area.bottom);
                expect(card.covered).toEqual([]);
                expect(card.card.bottom).toBeLessThanOrEqual(card.screen.height);
            });
        }
    }

    test('a statement too long for the card scrolls from its start and keeps the picture', async ({ page }) => {
        await openCard(page, { width: 390, height: 844 }, imageQuestion(LONG_STATEMENT));

        const card = await geometry(page);

        expect(card.fontPx).toBe(20);
        expect(card.image.height).toBeGreaterThanOrEqual(55);
        expect(card.image.top).toBeGreaterThanOrEqual(card.area.top);
        await expect(page.locator('#questionCard .question-content')).toHaveClass(/is-scrollable/);
    });

    test('a long statement on a large screen stops shrinking at 28px', async ({ page }) => {
        await openCard(page, { width: 1280, height: 720 }, imageQuestion(LONG_STATEMENT));

        expect((await geometry(page)).fontPx).toBe(28);
        await expect(page.locator('#questionCard .question-content')).toHaveClass(/is-scrollable/);
    });

    test('a picture that cannot be served says so above the statement', async ({ page }) => {
        await openCard(page, { width: 390, height: 844 }, {
            ...imageQuestion(STATEMENT), content: '', image_unavailable: true,
        });

        await expect(page.locator('#questionCard .question-image-unavailable')).toHaveText('Rasm mavjud emas');
        await expect(page.locator('#questionCard .question-caption')).toHaveText(STATEMENT);
        await expect(page.locator('#questionCard .question-caption')).toHaveCSS('font-size', '21px');
    });

    test('a long statement under the unavailable note shrinks and scrolls', async ({ page }) => {
        await openCard(page, { width: 390, height: 640 }, {
            ...imageQuestion(LONG_STATEMENT), content: '', image_unavailable: true,
        });

        await expect(page.locator('#questionCard .question-caption')).toHaveCSS('font-size', '20px');
        await expect(page.locator('#questionCard .question-content')).toHaveClass(/is-scrollable/);
    });

    for (const card of [
        { name: 'under a picture', question: imageQuestion(STATEMENT) },
        { name: 'under the unavailable note', question: { ...imageQuestion(STATEMENT), content: '', image_unavailable: true } },
        { name: 'on its own', question: { id: 1, type: 'text', content: STATEMENT, caption: null } },
    ]) {
        test(`a formula drawn late ${card.name} stays within reach`, async ({ page }) => {
            await openCard(page, { width: 1093, height: 500 }, card.question, true);
            await expect(page.locator('#questionCard .late-formula')).toHaveCount(1);

            const content = page.locator('#questionCard .question-content');
            await expect(content).toHaveClass(/is-scrollable/);
            expect(await content.evaluate((node) => {
                node.scrollTop = node.scrollHeight;

                return Math.round(node.querySelector('.late-formula').getBoundingClientRect().bottom
                    - node.getBoundingClientRect().bottom);
            })).toBeLessThanOrEqual(0);
        });
    }

    test('only one statement stands on the board, so a formula of the next one cannot move this scroll', async ({ page }) => {
        const quiet = { id: 1, type: 'text', content: `no formula ${LONG_STATEMENT.repeat(2)}`, caption: null };
        await page.addInitScript(() => { Math.random = () => 0.999; });
        await openCard(page, { width: 1093, height: 500 }, [quiet, { ...imageQuestion(STATEMENT), id: 2 }], true, 300);

        const content = page.locator('#questionCard .question-content');
        await expect(content).toHaveClass(/is-scrollable/);
        await expect(page.locator('.question-card')).toHaveCount(1);
        const before = await content.evaluate((node) => {
            node.scrollTop = 150;

            return node.scrollTop;
        });
        expect(before).toBeGreaterThan(100);

        await page.waitForTimeout(600);
        await expect(page.locator('.late-formula')).toHaveCount(0);
        expect(await content.evaluate((node) => node.scrollTop)).toBe(before);
    });

    test('a mouse drag over a long statement still moves the card, sideways only', async ({ page }) => {
        await openCard(page, { width: 1280, height: 720 }, imageQuestion(LONG_STATEMENT));
        const centre = async () => {
            const card = await page.locator('#questionCard').boundingBox();

            return [card.x + card.width / 2, card.y + card.height / 2];
        };
        const start = await centre();
        const box = await page.locator('#questionCard .question-content').boundingBox();
        await page.mouse.move(box.x + 200, box.y + 100);
        await page.mouse.down();
        await page.mouse.move(box.x + 280, box.y + 160, { steps: 4 });

        const [x, y] = await centre();
        expect(Math.round(x - start[0])).toBeGreaterThanOrEqual(70);
        expect(Math.abs(y - start[1])).toBeLessThan(8);
        await expect(page.locator('#yesBtn')).toHaveClass(/is-aimed/);
        await expect(page.locator('#noBtn')).not.toHaveClass(/is-aimed/);
        await page.mouse.up();
        await expect(page.locator('#yesBtn')).not.toHaveClass(/is-aimed/);
    });

    test('a picture that fails to load is replaced by the note', async ({ page }) => {
        await openCard(page, { width: 390, height: 844 }, { ...imageQuestion(STATEMENT), content: '/missing.webp' });

        await expect(page.locator('#questionCard .question-image-unavailable')).toHaveText('Rasm mavjud emas');
        await expect(page.locator('#questionCard img')).toHaveCount(0);
        await expect(page.locator('#questionCard .question-caption')).toHaveText(STATEMENT);
    });
});

test.describe('True or false: a long statement under a finger', () => {
    test.use({ hasTouch: true, isMobile: true });

    const drag = async (page, stepX, stepY) => {
        const box = await page.locator('#questionCard .question-content').boundingBox();
        const session = await page.context().newCDPSession(page);
        const from = { x: box.x + box.width / 2, y: box.y + box.height * 0.75 };
        const touch = (type, touchPoints) => session.send('Input.dispatchTouchEvent', { type, touchPoints });

        await touch('touchStart', [from]);
        for (let step = 1; step <= 8; step += 1) {
            await touch('touchMove', [{ x: from.x + stepX * step, y: from.y + stepY * step }]);
        }

        return () => touch('touchEnd', []);
    };
    const scrolled = (page) => page.evaluate(() => document.querySelector('#questionCard .question-content').scrollTop);
    const shift = (page) => page.evaluate(() => {
        const card = document.querySelector('#questionCard').getBoundingClientRect();

        return Math.round(card.left + card.width / 2 - window.innerWidth / 2);
    });

    for (const question of [
        { name: 'under a picture', build: () => imageQuestion(LONG_STATEMENT) },
        { name: 'on its own', build: () => ({ id: 1, type: 'text', content: LONG_STATEMENT, caption: null }) },
    ]) {
        test(`${question.name} scrolls up and down and leaves the card in place`, async ({ page }) => {
            await openCard(page, { width: 390, height: 640 }, question.build());
            await expect(page.locator('#questionCard .question-content')).toHaveClass(/is-scrollable/);

            const lift = await drag(page, 0, -18);
            await expect.poll(() => scrolled(page)).toBeGreaterThan(60);
            expect(await shift(page)).toBe(0);
            await lift();
        });
    }

    test('an exact diagonal scrolls and leaves the card in place', async ({ page }) => {
        await openCard(page, { width: 390, height: 640 }, imageQuestion(LONG_STATEMENT));

        const lift = await drag(page, 15, -15);
        await expect.poll(() => scrolled(page)).toBeGreaterThan(40);
        expect(await shift(page)).toBe(0);
        await lift();
    });

    test('a finger that scrolls and then turns sideways answers nothing', async ({ page }) => {
        const checks = [];
        page.on('request', (request) => request.method() === 'POST' && checks.push(request.url()));
        await openCard(page, { width: 390, height: 640 }, imageQuestion(LONG_STATEMENT));
        const box = await page.locator('#questionCard .question-content').boundingBox();
        const session = await page.context().newCDPSession(page);
        const at = { x: box.x + 60, y: box.y + box.height * 0.75 };
        const touch = (type, touchPoints) => session.send('Input.dispatchTouchEvent', { type, touchPoints });

        await touch('touchStart', [at]);
        for (let step = 1; step <= 4; step += 1) {
            await touch('touchMove', [{ x: at.x, y: at.y - 15 * step }]);
        }
        for (let step = 1; step <= 10; step += 1) {
            await touch('touchMove', [{ x: at.x + 19 * step, y: at.y - 60 }]);
        }
        await touch('touchEnd', []);
        await page.waitForTimeout(150);

        expect(await shift(page)).toBe(0);
        expect(checks).toEqual([]);
        await expect(page.locator('#questionCard')).not.toHaveClass(/swipe-|is-answered/);
    });

    test('a sideways swipe over it moves the card and answers', async ({ page }) => {
        const checks = [];
        page.on('request', (request) => request.method() === 'POST' && checks.push(request.url()));
        await openCard(page, { width: 390, height: 640 }, imageQuestion(LONG_STATEMENT));

        const lift = await drag(page, 21, 1);
        expect(await shift(page)).toBeGreaterThan(60);
        expect(await scrolled(page)).toBe(0);
        await lift();
        await expect.poll(() => checks.length).toBe(1);
    });
});
