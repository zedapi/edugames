import { expect, test } from '@playwright/test';

/**
 * The `/pricing` payment strip, which replaced the two payment group cards on 2026-09-18.
 *
 * The rules under test, none of them an observed measurement (retro-12):
 * `docs/ai/ui-rules.md` — in dark the whole row carries one light plate, the treatment every provider
 * card on the checkout page already gets; nothing overflows the page
 * horizontally at any width; a mark is not distorted by its size utilities. And the strip's own
 * contract: every mark is reachable, including when the viewer asks for reduced motion and the
 * auto-scroll therefore never starts (`resources/js/app.js:827`).
 */

const LOCALES = ['en', 'uz', 'ru', 'de', 'es'];
// The track renders the set twice so the loop can wrap; the second group is aria-hidden and is a
// rendering artefact, so every assertion about the marks themselves reads the authoritative group.
const MARK = '.home-payment-group:not([aria-hidden="true"]) .home-payment-logo';
const TRACK = '[data-home-testimonial-track]';

const gotoPricing = async (page, locale) => {
    await page.goto(`/${locale}/pricing`, { waitUntil: 'networkidle' });
    await page.evaluate((mark) => document.querySelector(mark)?.scrollIntoView({ block: 'center' }), MARK);
    await page.waitForTimeout(300);
};

/** Drag the track one full cycle so every mark passes through the visible box. */
const dragThroughOneCycle = async (page) => {
    const half = await page.evaluate((track) => document.querySelector(track).scrollWidth / 2, TRACK);
    const box = await page.locator('.home-payment-marquee').boundingBox();
    const y = box.y + box.height / 2;
    const from = box.x + box.width - 8;
    const to = box.x + 8;
    const perDrag = from - to;

    await page.mouse.move(from, y);

    for (let moved = 0; moved < half + perDrag; moved += perDrag) {
        await page.mouse.down();
        await page.mouse.move(to, y, { steps: 12 });
        await page.mouse.up();
        await page.mouse.move(from, y);
        await page.waitForTimeout(120);
    }

    await page.waitForLoadState('networkidle');
};

test.describe('pricing payment marks', () => {
    test('every mark loads its asset and keeps its aspect ratio', async ({ page }) => {
        const failed = [];
        page.on('response', (r) => {
            if (r.url().includes('/images/payments/') && r.status() >= 400) {
                failed.push(`${r.status()} ${r.url().split('/').pop()}`);
            }
        });

        await gotoPricing(page, 'uz');
        await dragThroughOneCycle(page);

        const marks = await page.evaluate((mark) => [...document.querySelectorAll(`${mark} img`)]
            .filter((i) => i.getBoundingClientRect().width > 0)
            .map((i) => {
                const r = i.getBoundingClientRect();

                return {
                    file: i.getAttribute('src').split('/').pop(),
                    // An SVG that declares only a viewBox reports naturalWidth 0 however well it
                    // loaded (paypal.svg), so decode is `complete` for those and a real size for raster.
                    loaded: i.complete && (i.naturalWidth > 0 || i.currentSrc.endsWith(".svg")),
                    naturalRatio: i.naturalWidth / (i.naturalHeight || 1),
                    renderedRatio: r.width / (r.height || 1),
                    alt: i.getAttribute('alt'),
                };
            }), MARK);

        expect(failed, 'no payment asset answers 4xx/5xx').toEqual([]);
        expect(marks.length, 'the strip renders its marks').toBeGreaterThan(0);

        for (const mark of marks) {
            expect(mark.loaded, `${mark.file} decoded after it scrolled into view`).toBe(true);
            expect(mark.alt, `${mark.file} names itself`).toBeTruthy();
            // An SVG with only a viewBox reports 0x0 naturally; ratio is meaningless there.
            if (mark.naturalRatio > 0.01) {
                expect(
                    Math.abs(mark.renderedRatio - mark.naturalRatio),
                    `${mark.file} is not stretched by its size utilities`,
                ).toBeLessThan(0.15 * mark.naturalRatio);
            }
        }
    });

    test('in dark mode every mark sits on the same light plate', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'dark' });
        await gotoPricing(page, 'uz');
        await dragThroughOneCycle(page);

        // Measured, not read off a class: the rule is that the row has one ground, and a mark
        // whose tile came out dark is the failure whatever markup produced it (UI-02). A mark
        // whose asset is itself white would be invisible on that ground, so neither may ship.
        const tiles = await page.evaluate((mark) => [...document.querySelectorAll(mark)]
            .map((el) => {
                const shown = [...el.querySelectorAll('img')].find((i) => i.getBoundingClientRect().width > 0);

                return {
                    file: shown?.getAttribute('src')?.split('/').pop() ?? null,
                    background: getComputedStyle(el).backgroundColor,
                    lightAsset: /-white\.|-dark\./.test(shown?.getAttribute('src') ?? ''),
                };
            })
            .filter((m) => m.file), MARK);

        expect(tiles.length, 'the strip renders its marks').toBeGreaterThan(0);

        const offPlate = tiles.filter((m) => m.background !== 'rgb(255, 255, 255)').map((m) => `${m.file} ${m.background}`);
        const invisible = tiles.filter((m) => m.lightAsset).map((m) => m.file);

        expect(offPlate, 'every tile in dark carries the row-wide white plate').toEqual([]);
        expect(invisible, 'no mark ships its white variant onto the white plate').toEqual([]);
    });

    test('a reduced-motion viewer can still reach every mark', async ({ page }) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await gotoPricing(page, 'uz');

        const before = await page.evaluate((track) => getComputedStyle(document.querySelector(track)).transform, TRACK);
        await page.waitForTimeout(1500);
        const after = await page.evaluate((track) => getComputedStyle(document.querySelector(track)).transform, TRACK);

        expect(after, 'the auto-scroll does not run under reduced motion').toBe(before);

        await dragThroughOneCycle(page);

        const unreachable = await page.evaluate((mark) => [...document.querySelectorAll(`${mark} img`)]
            .filter((i) => i.getBoundingClientRect().width > 0)
            .filter((i) => !i.complete || i.naturalWidth === 0)
            .map((i) => i.getAttribute('src').split('/').pop()), MARK);

        expect(unreachable, 'dragging reaches every mark when the auto-scroll is off').toEqual([]);
    });

    test('the page never scrolls horizontally in any locale', async ({ page }) => {
        for (const locale of LOCALES) {
            await gotoPricing(page, locale);

            const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

            expect(overflow, `${locale}: the page box does not overflow`).toBeLessThanOrEqual(0);
        }
    });

    test('the payment panel heading and description fit in every locale', async ({ page }) => {
        for (const locale of LOCALES) {
            await gotoPricing(page, locale);

            const clipped = await page.evaluate(() => {
                const panel = document.querySelector('.home-payment-marquee')?.closest('div[class*="rounded"]');
                const texts = [...(panel?.querySelectorAll('h2, h3, h4, p') ?? [])];

                return texts
                    .filter((el) => el.scrollWidth > el.clientWidth + 1)
                    .map((el) => el.textContent.trim().slice(0, 40));
            });

            expect(clipped, `${locale}: no heading or description is clipped`).toEqual([]);
        }
    });

    test('the identical strip on the home page loads the same marks', async ({ page }) => {
        // `pages/home.blade.php` includes the same partial, so every defect found here was live on
        // both surfaces; QA-01 closed only the one it drove.
        const failed = [];
        page.on('response', (r) => {
            if (r.url().includes('/images/payments/') && r.status() >= 400) {
                failed.push(`${r.status()} ${r.url().split('/').pop()}`);
            }
        });

        await page.goto('/uz', { waitUntil: 'networkidle' });
        await page.evaluate((mark) => document.querySelector(mark)?.scrollIntoView({ block: 'center' }), MARK);
        await page.waitForTimeout(300);
        await dragThroughOneCycle(page);

        const blank = await page.evaluate((mark) => [...document.querySelectorAll(`${mark} img`)]
            .filter((i) => i.getBoundingClientRect().width > 0)
            .filter((i) => !(i.complete && (i.naturalWidth > 0 || i.currentSrc.endsWith('.svg'))))
            .map((i) => i.getAttribute('src').split('/').pop()), MARK);

        expect(failed, 'no payment asset answers 4xx/5xx on the home page').toEqual([]);
        expect(blank, 'every mark on the home page decoded').toEqual([]);
    });

    test('the strip prints as one static row', async ({ page }) => {
        await gotoPricing(page, 'uz');

        // The page box, not a screen width: a `max-width` block with no `screen` qualifier is
        // measured in a state paper never has otherwise. A4 portrait at 10mm margins is ~718px.
        await page.setViewportSize({ width: 718, height: 1000 });
        await page.emulateMedia({ media: 'print' });
        await page.waitForTimeout(200);

        const printed = await page.evaluate((track) => {
            const el = document.querySelector('.home-payment-marquee');
            const trackEl = document.querySelector(track);
            const duplicate = document.querySelector('.home-payment-group[aria-hidden="true"]');

            return {
                marqueeOverflow: getComputedStyle(el).overflow,
                transform: getComputedStyle(trackEl).transform,
                duplicateShown: duplicate ? duplicate.getBoundingClientRect().height > 0 : false,
                clipped: trackEl.scrollWidth > el.clientWidth + 1,
            };
        }, TRACK);

        expect(printed.marqueeOverflow, 'the strip is not clipped on paper').toContain('visible');
        expect(printed.transform, 'the track is not moved on paper').toBe('none');
        expect(printed.duplicateShown, 'the loop duplicate is not printed twice').toBe(false);
        expect(printed.clipped, 'the row wraps instead of running off the page').toBe(false);
    });
    test('the page ships no console output', async ({ page }) => {
        const noisy = [];
        page.on('console', (m) => {
            // laravel/boost is require-dev, so its browser logger never reaches a production build.
            if (m.text().includes('/_boost/')) {
                return;
            }

            if (['log', 'debug', 'info', 'warning', 'error'].includes(m.type())) {
                noisy.push(`${m.type()}: ${m.text()}`.slice(0, 120));
            }
        });

        await gotoPricing(page, 'uz');

        expect(noisy, 'no console.* reaches a visitor').toEqual([]);
    });
});
