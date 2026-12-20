import { expect, test } from '@playwright/test';

const DASHBOARD = '/admin';

const NEW_CARDS = [
    { id: 'dash-registered-countries-title', name: 'registered countries' },
    { id: 'dash-attribution-title', name: 'acquisition sources' },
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

    test('the panel paints the scheme this project asked for', async ({ page }, testInfo) => {
        const dark = await page.evaluate(() => document.documentElement.classList.contains('dark'));

        expect(dark, 'the dark project must actually render the dark theme, or it is a silent duplicate')
            .toBe(testInfo.project.name === 'dark');
    });

    test('no widget pushes the page sideways', async ({ page }) => {
        const overflow = await page.evaluate(
            () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
        );

        expect(overflow, 'the dashboard must not scroll horizontally at this width').toBeLessThanOrEqual(1);
    });

    test('every dashboard table is a scroller, and a table wider than its card reaches its last column', async ({ page }) => {
        const boxes = await page.evaluate(() => {
            const out = [];

            for (const el of document.querySelectorAll('.admin-dash-table-scroll')) {
                const overflow = el.scrollWidth - el.clientWidth;
                const reached = overflow > 1 ? ((el.scrollLeft = el.scrollWidth), Math.round(el.scrollLeft)) : 0;

                out.push({
                    card: el.closest('.admin-dash-card')?.querySelector('[id$="-title"]')?.id ?? 'unknown',
                    overflowX: getComputedStyle(el).overflowX,
                    needed: Math.round(Math.max(overflow, 0)),
                    reached,
                });
            }

            return out;
        });

        // The reachability half only speaks when the data makes a table overflow, so the
        // CSS contract is asserted on every box: an empty database must not turn this
        // case into a pass that measured nothing.
        expect(boxes.length, 'the dashboard must render at least one table').toBeGreaterThan(0);

        for (const box of boxes) {
            expect(box.overflowX, `${box.card}: a dashboard table must scroll, not spill over the card edge`)
                .not.toBe('visible');

            if (box.needed > 1) {
                expect(box.reached, `${box.card}: the last column must be reachable`).toBeGreaterThanOrEqual(box.needed - 1);
            }
        }
    });

    test('the range control of the countries card holds every range', async ({ page }) => {
        const card = page.locator('.admin-dash-card:has(#dash-registered-countries-title)').first();
        const group = card.locator('.admin-dash-segmented').first();
        await expect(group).toBeVisible();

        const buttons = group.locator('.admin-dash-segmented__btn');
        await expect(buttons.first()).toBeVisible();

        const pressed = await group.evaluate((el) => ({
            total: el.querySelectorAll('.admin-dash-segmented__btn').length,
            on: [...el.querySelectorAll('.admin-dash-segmented__btn[aria-pressed="true"]')].map((btn) => btn.textContent.trim()),
            clipped: [...el.querySelectorAll('.admin-dash-segmented__btn')].filter((btn) => {
                const box = btn.getBoundingClientRect();
                const frame = el.getBoundingClientRect();

                return box.right > frame.right + 1 && getComputedStyle(el).overflowX === 'visible';
            }).length,
        }));

        expect(pressed.total, 'every configured range must have a button').toBeGreaterThanOrEqual(2);
        expect(pressed.on, 'exactly one range is pressed on load').toHaveLength(1);
        expect(pressed.clipped, 'no range button may sit outside a control that cannot scroll').toBe(0);
    });

    test('a range press moves the pressed state', async ({ page }) => {
        const card = page.locator('.admin-dash-card:has(#dash-registered-countries-title)').first();
        const group = card.locator('.admin-dash-segmented').first();
        const buttons = group.locator('.admin-dash-segmented__btn');

        const before = group.locator('.admin-dash-segmented__btn[aria-pressed="true"]');
        await expect(before).toHaveCount(1);
        const pressedLabel = (await before.first().textContent()).trim();

        const other = buttons.filter({ hasNotText: pressedLabel }).first();
        await other.click();

        await expect(other, 'the pressed range follows the press').toHaveAttribute('aria-pressed', 'true', { timeout: 30_000 });
        await expect(
            group.locator('.admin-dash-segmented__btn[aria-pressed="true"]'),
            'only one range stays pressed',
        ).toHaveCount(1);
        await expect(card.locator('.admin-dash-state--error')).toHaveCount(0);
    });

    test('the text of the new cards holds its contrast against the card', async ({ page }) => {
        const failures = await page.evaluate((ids) => {
            // The panel serves its colours as `oklch(...)`, so a regex over the computed
            // value measures the wrong numbers. Painting onto an opaque white 1x1 canvas
            // returns exact sRGB bytes for any colour syntax and any alpha.
            const canvas = document.createElement('canvas');
            canvas.width = 1;
            canvas.height = 1;
            const brush = canvas.getContext('2d', { willReadFrequently: true });

            const WHITE = [255, 255, 255];

            const alphaOf = (value) => {
                brush.clearRect(0, 0, 1, 1);
                brush.fillStyle = value;
                brush.fillRect(0, 0, 1, 1);

                return brush.getImageData(0, 0, 1, 1).data[3] / 255;
            };

            const over = (value, bottom) => {
                brush.clearRect(0, 0, 1, 1);
                brush.fillStyle = `rgb(${bottom.join(',')})`;
                brush.fillRect(0, 0, 1, 1);
                brush.fillStyle = value;
                brush.fillRect(0, 0, 1, 1);
                const data = brush.getImageData(0, 0, 1, 1).data;

                return [data[0], data[1], data[2]];
            };

            // The shell paints a gradient (`.dark .fi-layout`, #0f172a to #111827 under a
            // 0.18 blue wash), whose two ends differ by less than 0.003 in luminance, so
            // ancestor images are composited as their colour layers. Text sitting directly
            // on an image is reported instead: there the measurement would be meaningless.
            const backgroundBehind = (node) => {
                const layers = [];
                const painted = getComputedStyle(node).backgroundImage !== 'none';

                for (let el = node; el && !painted; el = el.parentElement) {
                    const style = getComputedStyle(el);
                    const alpha = alphaOf(style.backgroundColor);

                    if (alpha === 0) {
                        continue;
                    }

                    layers.push(style.backgroundColor);

                    if (alpha > 0.999) {
                        break;
                    }
                }

                // An unresolved stack is composited over white rather than guessed at, and a
                // painted background is reported instead of being measured wrongly.
                let base = WHITE;

                for (let index = layers.length - 1; index >= 0; index -= 1) {
                    base = over(layers[index], base);
                }

                return { rgb: base, painted };
            };

            const luminance = (rgb) => {
                const channel = (value) => {
                    const c = value / 255;

                    return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
                };

                return 0.2126 * channel(rgb[0]) + 0.7152 * channel(rgb[1]) + 0.0722 * channel(rgb[2]);
            };

            const ownText = (el) => [...el.childNodes]
                .some((node) => node.nodeType === Node.TEXT_NODE && node.textContent.trim() !== '');

            const out = [];

            for (const id of ids) {
                const card = document.querySelector(`.admin-dash-card:has(#${id})`);

                if (!card) {
                    continue;
                }

                // Every element carrying its own text, not a hand-written class list: a list
                // is what lets a new surface ship unmeasured.
                for (const el of card.querySelectorAll('*')) {
                    if (!ownText(el) || !el.getClientRects().length) {
                        continue;
                    }

                    const style = getComputedStyle(el);

                    if (style.visibility === 'hidden' || Number(style.opacity) === 0) {
                        continue;
                    }

                    const behind = backgroundBehind(el);

                    if (behind.painted) {
                        out.push({ id, cls: el.className.toString(), text: el.textContent.trim().slice(0, 30), ratio: 'background-image' });

                        continue;
                    }

                    const text = over(style.color, behind.rgb);
                    const light = Math.max(luminance(text), luminance(behind.rgb));
                    const dark = Math.min(luminance(text), luminance(behind.rgb));
                    const ratio = (light + 0.05) / (dark + 0.05);

                    if (ratio < 4.5) {
                        out.push({
                            id,
                            cls: el.className.toString(),
                            text: el.textContent.trim().slice(0, 30),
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
