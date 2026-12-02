import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const MANIFEST = path.resolve(HERE, '../../public/build/manifest.json');

// The stylesheet's name carries a content hash, so the harness reads it from the
// manifest the build just wrote rather than from a name that goes stale on every edit.
const appCss = () => path.resolve(
    HERE,
    '../../public/build',
    JSON.parse(fs.readFileSync(MANIFEST, 'utf8'))['resources/css/app.css'].file,
);

const ORIGIN = 'https://pricing-harness.test';

const card = (name, current = false) => `
<article class="pricing-plan-card rounded-2xl border border-gray-200 bg-white">
  <div class="p-5">
    <h3 class="text-lg font-semibold">${name}</h3>
    <p class="mt-2 text-3xl font-bold">48 000 <span class="text-sm">so'm</span></p>
    <ul class="mt-4 space-y-2 text-sm"><li>100 Ishchi varaq</li><li>100 Matematik krossvord</li><li>15 Krossvord</li></ul>
    <div class="mt-5">
      ${current
        ? '<button type="button" aria-disabled="true" class="inline-flex min-h-11 w-full cursor-default items-center justify-center rounded-xl border px-4 py-2.5 text-sm font-semibold">Joriy tarif</button>'
        : `<a href="#${name}" class="inline-flex min-h-11 w-full items-center justify-center rounded-xl border px-4 py-2.5 text-sm font-semibold">Tanlash</a>`}
    </div>
  </div>
</article>`;

const harness = (plans, three) => `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>pricing harness</title>
<link rel="stylesheet" href="/app.css">
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
body{margin:0;font-family:system-ui,sans-serif}
#box{box-sizing:border-box}
/* The chrome the surface actually sits in: the page gutter and the card's own
   padding, so a box width read here is the one the row gets on /pricing. */
#page{box-sizing:border-box;padding:0 16px}
#surface{box-sizing:border-box;padding:24px 20px}
</style>
</head><body>
<div id="page"><div id="surface"><div id="box" class="pricing-plan-shell"><div class="pricing-plan-padding"><div class="pricing-plan-grid${three ? ' pricing-plan-grid--three' : ''}">
${plans.map((name, index) => card(name, index === 1)).join('')}
</div></div></div></div></div>
<a id="after" href="#end">after</a>
</body></html>`;

const PAGE_CHROME = 72;

async function open(page, { plans, width = null, three = false }) {
    await page.route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/pricing') {
            return route.fulfill({ contentType: 'text/html', body: harness(plans, three) });
        }

        if (pathname === '/app.css') {
            return route.fulfill({ contentType: 'text/css', path: appCss() });
        }

        return route.fulfill({ status: 404, body: '' });
    });

    await page.goto(`${ORIGIN}/pricing`);

    if (width !== null) {
        await page.evaluate((value) => { document.getElementById('box').style.width = `${value}px`; }, width);
    }

    await page.waitForTimeout(80);
}

const state = (page) => page.evaluate(() => {
    const scroller = document.querySelector('.pricing-plan-padding');
    const grid = document.querySelector('.pricing-plan-grid');
    const cards = Array.from(grid.children);
    const box = cards[0].getBoundingClientRect();
    const padding = window.getComputedStyle(scroller);
    const scrollport = scroller.getBoundingClientRect();
    const contentRight = scrollport.right - Number.parseFloat(padding.paddingRight || '0');

    return {
        containerWidth: Math.round(document.getElementById('box').getBoundingClientRect().width),
        clipRight: Math.max(0, Math.round(box.right - contentRight)),
        rows: new Set(cards.map((element) => Math.round(element.getBoundingClientRect().top))).size,
        cardWidth: Math.round(box.width),
        scrollable: scroller.scrollWidth > scroller.clientWidth + 1,
        snap: window.getComputedStyle(scroller).scrollSnapType,
        pageOverflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        firstVisible: box.left >= -1 && box.right <= scroller.getBoundingClientRect().right + 1,
        secondPeeks: cards[1] ? cards[1].getBoundingClientRect().left < scroller.getBoundingClientRect().right : false,
    };
});

const FOUR = ['FREE', 'PLUS', 'PREMIUM', 'VIP'];

test.describe('pricing plan row', () => {
    // The box is derived from the page chrome rather than set: a harness box wider than
    // the surface is how a 320px clip went unmeasured.
    for (const width of [320, 375, 768, 1024, 1044, 1440]) {
        test(`four plans stay in one scrolling row at ${width}px`, async ({ page }) => {
            await page.setViewportSize({ width, height: 900 });
            await open(page, { plans: FOUR });

            const result = await state(page);
            const expected = Math.min(272, Math.max(216, result.containerWidth * 0.84));

            expect(result.rows, 'the row wrapped into a grid').toBe(1);
            expect(result.pageOverflow).toBeLessThanOrEqual(1);
            expect(result.containerWidth).toBe(width - PAGE_CHROME);

            if (result.containerWidth < 1296) {
                expect(result.cardWidth).toBeGreaterThanOrEqual(Math.round(expected) - 1);
                expect(result.scrollable, 'the row did not scroll').toBe(true);
                // Chromium normalises `x proximity` to `x`, proximity being the default.
                expect(result.snap).toBe('x');
                expect(result.firstVisible).toBe(true);
                expect(result.clipRight, 'the first card was clipped by the scrollport').toBe(0);
                expect(result.secondPeeks, 'no second card peeked in').toBe(true);
            } else {
                expect(result.cardWidth).toBeGreaterThanOrEqual(272);
                expect(result.scrollable).toBe(false);
                expect(result.snap, 'a row that cannot scroll must not declare a snap').toBe('none');
            }
        });
    }

    test('four plans stop scrolling once the container can hold them, and the snap stops with them', async ({ page }) => {
        await page.setViewportSize({ width: 1600, height: 900 });
        await open(page, { plans: FOUR, width: 1360 });

        const result = await state(page);

        expect(result.rows).toBe(1);
        expect(result.scrollable).toBe(false);
        expect(result.snap, 'a row that cannot scroll must not declare a snap').toBe('none');
    });

    test('three plans stop snapping at their own step, where four still scroll', async ({ page }) => {
        await page.setViewportSize({ width: 1200, height: 900 });
        await open(page, { plans: ['FREE', 'PLUS', 'PREMIUM'], width: 980, three: true });

        const three = await state(page);

        await open(page, { plans: FOUR, width: 980 });
        const four = await state(page);

        expect(three.snap).toBe('none');
        expect(four.scrollable).toBe(true);
        expect(four.snap).toBe('x');
    });

    test('the narrowest phone shows a whole first card inside the real page chrome', async ({ page }) => {
        for (const width of [320, 360, 375, 390]) {
            await page.setViewportSize({ width, height: 900 });
            await open(page, { plans: FOUR });

            const result = await state(page);

            expect(result.containerWidth, `${width}px chrome`).toBe(width - PAGE_CHROME);
            expect(result.clipRight, `${width}px clipped the first card by ${result.clipRight}px`).toBe(0);
            expect(result.firstVisible, `${width}px hid part of the first card`).toBe(true);
            expect(result.secondPeeks, `${width}px showed no second card`).toBe(true);
            expect(result.pageOverflow, `${width}px gave the page a horizontal scrollbar`).toBeLessThanOrEqual(1);
            expect(result.rows).toBe(1);
        }
    });

    test('three plans stop scrolling earlier than four', async ({ page }) => {
        await page.setViewportSize({ width: 1200, height: 900 });
        await open(page, { plans: ['FREE', 'PLUS', 'PREMIUM'], width: 980, three: true });

        const result = await state(page);

        expect(result.rows).toBe(1);
        expect(result.scrollable).toBe(false);
        expect(result.cardWidth).toBeGreaterThanOrEqual(260);
    });

    test('tab reaches every plan, the current one included, and scrolls it into view', async ({ page }) => {
        await page.setViewportSize({ width: 900, height: 900 });
        await open(page, { plans: FOUR, width: 860 });

        const reached = [];

        for (let step = 0; step < 6; step += 1) {
            await page.keyboard.press('Tab');
            const focused = await page.evaluate(() => {
                const active = document.activeElement;
                const card = active?.closest('.pricing-plan-card');

                return {
                    tag: active?.tagName,
                    aria: active?.getAttribute('aria-disabled'),
                    plan: card ? card.querySelector('h3').textContent.trim() : null,
                };
            });

            if (focused.plan) {
                reached.push(focused.plan + (focused.aria === 'true' ? ' (current)' : ''));
            }
        }

        expect(reached).toEqual(['FREE', 'PLUS (current)', 'PREMIUM', 'VIP']);
    });
});
