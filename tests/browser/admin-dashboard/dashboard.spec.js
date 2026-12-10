import { expect, test } from '@playwright/test';

const DASHBOARD = '/admin';

const NEW_CARDS = [
    { id: 'dash-registered-countries-title', name: 'registered countries' },
    { id: 'dash-guest-experiment-title', name: 'guest experiment' },
];

async function openDashboard(page) {
    await page.goto(DASHBOARD, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('.admin-dash-widget').first()).toBeVisible({ timeout: 30_000 });
    // The widgets are not lazy, but Livewire still settles the ones that answer a
    // press; a fixed settle keeps the measurements off a half-painted grid.
    await page.waitForTimeout(2_000);
}

test.describe('admin dashboard', () => {
    test.beforeEach(async ({ page }) => {
        await openDashboard(page);
    });

    for (const card of NEW_CARDS) {
        test(`shows the ${card.name} card`, async ({ page }) => {
            const title = page.locator(`#${card.id}`);
            await expect(title).toBeVisible();

            const body = page.locator(`.admin-dash-card:has(#${card.id})`).first();
            await expect(body).toBeVisible();
            await expect(
                body.locator('.admin-dash-state--error'),
                'a widget that fails its query renders the error state instead of its numbers',
            ).toHaveCount(0);
        });
    }

    test('no widget pushes the page sideways', async ({ page }) => {
        const overflow = await page.evaluate(
            () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
        );

        expect(overflow, 'the dashboard must not scroll horizontally at this width').toBeLessThanOrEqual(1);
    });

    test('every table wider than its card can be scrolled to its last column', async ({ page }) => {
        const boxes = await page.evaluate(() => {
            const out = [];

            for (const el of document.querySelectorAll('.admin-dash-table-scroll')) {
                const overflow = el.scrollWidth - el.clientWidth;

                if (overflow <= 1) {
                    continue;
                }

                el.scrollLeft = el.scrollWidth;

                out.push({
                    card: el.closest('.admin-dash-card')?.querySelector('[id$="-title"]')?.id ?? 'unknown',
                    overflowX: getComputedStyle(el).overflowX,
                    reached: Math.round(el.scrollLeft),
                    needed: Math.round(overflow),
                });
            }

            return out;
        });

        for (const box of boxes) {
            expect(box.overflowX, `${box.card}: a table wider than its card must scroll, not spill over the card edge`)
                .not.toBe('visible');
            expect(box.reached, `${box.card}: the last column must be reachable`).toBeGreaterThanOrEqual(box.needed - 1);
        }
    });

    test('the range control of the countries card is reachable', async ({ page }) => {
        const group = page.locator('.admin-dash-card:has(#dash-registered-countries-title) .admin-dash-segmented').first();
        await expect(group).toBeVisible();

        const reachable = await group.evaluate((el) => ({
            overflow: el.scrollWidth - el.clientWidth,
            overflowX: getComputedStyle(el).overflowX,
        }));

        if (reachable.overflow > 1) {
            expect(reachable.overflowX, 'a range control wider than the card must scroll inside it').not.toBe('visible');
        }

        const buttons = group.locator('.admin-dash-segmented__btn');
        await expect(buttons).toHaveCount(3);
    });

    test('a range press moves the pressed state', async ({ page }) => {
        const group = page.locator('.admin-dash-card:has(#dash-registered-countries-title) .admin-dash-segmented').first();
        const first = group.locator('.admin-dash-segmented__btn').first();
        const last = group.locator('.admin-dash-segmented__btn').last();

        await expect(last).toHaveAttribute('aria-pressed', 'true');

        await first.click();
        await expect(first).toHaveAttribute('aria-pressed', 'true', { timeout: 30_000 });
        await expect(last).toHaveAttribute('aria-pressed', 'false');
        await expect(
            page.locator('.admin-dash-card:has(#dash-registered-countries-title) .admin-dash-state--error'),
        ).toHaveCount(0);
    });

    test('the text of the new cards holds its contrast against the card', async ({ page }) => {
        const failures = await page.evaluate((ids) => {
            // The panel serves its colours as `oklch(...)`, so a regex over the computed
            // value measures the wrong numbers. A 1x1 canvas returns the sRGB bytes the
            // viewer actually sees, whatever colour syntax produced them.
            const canvas = document.createElement('canvas');
            canvas.width = 1;
            canvas.height = 1;
            const brush = canvas.getContext('2d', { willReadFrequently: true });

            const toRgba = (value) => {
                brush.clearRect(0, 0, 1, 1);
                brush.fillStyle = value;
                brush.fillRect(0, 0, 1, 1);
                const data = brush.getImageData(0, 0, 1, 1).data;

                return { rgb: [data[0], data[1], data[2]], alpha: data[3] / 255 };
            };

            const over = (top, topAlpha, bottom) => top.map(
                (channel, index) => Math.round(channel * topAlpha + bottom[index] * (1 - topAlpha)),
            );

            const backgroundBehind = (node) => {
                const layers = [];

                for (let el = node; el; el = el.parentElement) {
                    const layer = toRgba(getComputedStyle(el).backgroundColor);

                    if (layer.alpha === 0) {
                        continue;
                    }

                    layers.push(layer);

                    if (layer.alpha > 0.999) {
                        break;
                    }
                }

                let base = layers.length ? layers[layers.length - 1].rgb : [255, 255, 255];

                for (let index = layers.length - 2; index >= 0; index -= 1) {
                    base = over(layers[index].rgb, layers[index].alpha, base);
                }

                return base;
            };

            const luminance = (rgb) => {
                const channel = (value) => {
                    const c = value / 255;

                    return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
                };

                return 0.2126 * channel(rgb[0]) + 0.7152 * channel(rgb[1]) + 0.0722 * channel(rgb[2]);
            };

            const selector = [
                '.admin-dash-summary__value',
                '.admin-dash-summary__label',
                '.admin-dash-table__label',
                '.admin-dash-table__num',
                '.admin-dash-caption',
                '.admin-dash-experiment-summary__arm',
            ].join(', ');

            const out = [];

            for (const id of ids) {
                const card = document.querySelector(`.admin-dash-card:has(#${id})`);

                if (!card) {
                    continue;
                }

                for (const el of card.querySelectorAll(selector)) {
                    if (!el.innerText.trim() || !el.getClientRects().length) {
                        continue;
                    }

                    const behind = backgroundBehind(el);
                    const ink = toRgba(getComputedStyle(el).color);
                    const text = ink.alpha > 0.999 ? ink.rgb : over(ink.rgb, ink.alpha, behind);

                    const light = Math.max(luminance(text), luminance(behind));
                    const dark = Math.min(luminance(text), luminance(behind));
                    const ratio = (light + 0.05) / (dark + 0.05);

                    if (ratio < 4.5) {
                        out.push({
                            id,
                            cls: el.className.toString(),
                            text: el.innerText.slice(0, 30),
                            ratio: Math.round(ratio * 100) / 100,
                        });
                    }
                }
            }

            return out;
        }, NEW_CARDS.map((card) => card.id));

        expect(failures, 'every text of the new cards must clear 4.5:1 against the surface behind it').toEqual([]);
    });
});
