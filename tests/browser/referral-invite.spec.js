import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

const ORIGIN = 'https://referral-invite.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2', '.mp3': 'audio/mpeg' };
const LOCALES = ['en', 'uz', 'ru', 'de', 'es'];
const NARROW = [320, 360, 390];
const AA_SMALL = 4.5;

const FIXTURE = JSON.parse(readFileSync(path.join(ROOT, 'tests/browser/support/referral-invite-pages.fixture.json'), 'utf8'));

// The fixture holds this page's own subtree, not the whole document: the shell
// around it carries Livewire's injected assets, which CI renders and a developer
// machine does not. The harness rebuilds a document around it.
const pageHtml = (locale) => {
    const page = FIXTURE[locale];
    return `<!doctype html><html ${page.html}><head><meta charset="utf-8"><meta name="viewport" content="${page.viewport}"><title>invite harness</title>
${viteTags(page.entries)}
</head><body ${page.body}>${page.markup}</body></html>`;
};

const serve = (locale) => (route) => {
    const url = new URL(route.request().url());

    if (url.pathname === `/${locale}/dashboard/invite`) {
        return route.fulfill({ status: 200, contentType: 'text/html', body: pageHtml(locale) });
    }

    const file = url.pathname.startsWith('/build/')
        ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
        : path.join(ROOT, 'public', url.pathname);

    if (existsSync(file) && statSync(file).isFile()) {
        return route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) });
    }

    return route.fulfill({ status: 404, body: '' });
};

// The consent notice is left standing: a first-time visitor sees it, and
// dismissing it first measures a state nobody is in.
async function open(page, locale, { dark = false, width = 1280, height = 900 } = {}) {
    await page.setViewportSize({ width, height });
    await page.context().route('**/*', serve(locale));

    if (dark) {
        await page.addInitScript(() => window.localStorage.setItem('edugames:theme', 'dark'));
    }

    await page.goto(`${ORIGIN}/${locale}/dashboard/invite`);
    await expect(page.locator('.dashboard-page-heading')).toBeVisible();

    if (dark) {
        await expect(page.locator('html')).toHaveClass(/\bdark\b/);
    }
    await page.waitForTimeout(350);
}

const luminance = ([r, g, b]) => {
    const f = (v) => {
        const c = v / 255;
        return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
    };

    return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
};

const contrast = (fg, bg) => {
    const [a, b] = [luminance(fg), luminance(bg)].sort((x, y) => y - x);

    return (a + 0.05) / (b + 0.05);
};

const rgb = (value) => value.match(/\d+(\.\d+)?/g).slice(0, 3).map(Number);

// The ground an element sits on, walking up until an ancestor paints one.
async function groundOf(locator) {
    return locator.evaluate((node) => {
        for (let el = node; el; el = el.parentElement) {
            const bg = getComputedStyle(el).backgroundColor;
            const alpha = bg.match(/[\d.]+/g);

            if (bg !== 'transparent' && !(alpha && alpha.length === 4 && Number(alpha[3]) === 0)) {
                return bg;
            }
        }

        return 'rgb(255, 255, 255)';
    });
}

test.describe('referral invite page', () => {
    for (const locale of LOCALES) {
        test(`the invite link stays readable at every width in ${locale}`, async ({ page }) => {
            for (const width of [...NARROW, 430, 768, 1024, 1440]) {
                await open(page, locale, { width });

                const input = page.locator('input[readonly]').first();
                const box = await input.boundingBox();

                expect(box, `${locale} @ ${width}: the link field is not rendered`).not.toBeNull();
                expect(box.width, `${locale} @ ${width}: the link field collapsed to ${Math.round(box.width)}px`).toBeGreaterThanOrEqual(240);

                // The link keeps a row to itself until lg; sharing one with four
                // controls below that leaves it too narrow to read.
                const direction = await input.evaluate((el) => getComputedStyle(el.parentElement).flexDirection);

                expect(direction, `${locale} @ ${width}: the link shares its row`).toBe(width >= 1024 ? 'row' : 'column');
            }
        });

        test(`nothing overflows its box at narrow widths in ${locale}`, async ({ page }) => {
            for (const width of NARROW) {
                await open(page, locale, { width });

                const overflowing = await page.evaluate(() => {
                    const bad = [];

                    for (const el of document.querySelectorAll('.dashboard-page *')) {
                        if (el.scrollWidth > el.clientWidth + 1 && el.clientWidth > 0) {
                            const style = getComputedStyle(el);

                            if (style.overflowX === 'visible') {
                                bad.push(`${el.tagName.toLowerCase()}.${el.className.toString().split(' ')[0]} ${el.scrollWidth}>${el.clientWidth}`);
                            }
                        }
                    }

                    return bad.slice(0, 5);
                });

                expect(overflowing, `${locale} @ ${width}px`).toEqual([]);
            }
        });

        test(`the header description is not clamped mid-sentence in ${locale}`, async ({ page }) => {
            await open(page, locale, { width: 320 });

            const subtitle = page.locator('.dashboard-page-subtitle').first();
            const { scrollHeight, clientHeight } = await subtitle.evaluate((el) => ({
                scrollHeight: el.scrollHeight,
                clientHeight: el.clientHeight,
            }));

            expect(scrollHeight, `${locale}: the subtitle is clipped by the two-line clamp`).toBeLessThanOrEqual(clientHeight + 1);
        });
    }

    for (const dark of [false, true]) {
        const mode = dark ? 'dark' : 'light';

        test(`the QR caption reads at 4.5:1 in ${mode} mode`, async ({ page }) => {
            await open(page, 'uz', { dark });
            await page.getByRole('button', { name: /QR/i }).click();

            const caption = page.locator('#referral-qr p').first();
            await expect(caption).toBeVisible();

            const colour = await caption.evaluate((el) => getComputedStyle(el).color);
            const ratio = contrast(rgb(colour), rgb(await groundOf(caption)));

            expect(ratio, `${mode}: QR caption contrast`).toBeGreaterThanOrEqual(AA_SMALL);
        });

        test(`the copy-failure line reads at 4.5:1 in ${mode} mode`, async ({ page }) => {
            await open(page, 'uz', { dark });

            // Drive the real failure path rather than unhiding the node.
            await page.evaluate(() => {
                Object.defineProperty(navigator, 'clipboard', { configurable: true, value: undefined });
                document.execCommand = () => false;
            });

            await page.getByRole('button', { name: /Nusxalash/i }).click();

            const note = page.locator('[role="status"]').first();
            await expect(note).toBeVisible();

            const colour = await note.evaluate((el) => getComputedStyle(el).color);
            const ratio = contrast(rgb(colour), rgb(await groundOf(note)));

            expect(ratio, `${mode}: failure line contrast`).toBeGreaterThanOrEqual(AA_SMALL);
        });
    }

    test('the failure instruction stays up longer than the copied flash', async ({ page }) => {
        await open(page, 'uz');

        await page.evaluate(() => {
            Object.defineProperty(navigator, 'clipboard', { configurable: true, value: undefined });
            document.execCommand = () => false;
        });

        await page.getByRole('button', { name: /Nusxalash/i }).click();
        await expect(page.locator('[role="status"]').first()).toBeVisible();

        await page.waitForTimeout(2600);

        await expect(page.locator('[role="status"]').first()).toBeVisible();
    });

    test('Alpine is running before load, so the controls answer', async ({ page }) => {
        await open(page, 'uz');

        expect(await page.evaluate(() => typeof window.referralShare)).toBe('function');

        await page.getByRole('button', { name: /QR kod/i }).click();
        await expect(page.locator('#referral-qr')).toBeVisible();

        // toggleQr() awaits import('qrcode') and then toCanvas(), so the canvas is
        // still empty for as long as that chunk takes to arrive. Reading it once
        // measures the network, not the page.
        await expect(async () => {
            const drawn = await page.locator('#referral-qr canvas').evaluate((c) => {
                if (!c.width || !c.height) {
                    return false;
                }

                return c.getContext('2d').getImageData(0, 0, c.width, c.height)
                    .data.some((v, i) => i % 4 !== 3 && v !== 0);
            });

            expect(drawn, 'the QR canvas is blank').toBe(true);
        }).toPass({ timeout: 15000 });
    });

    test('every share control clears the 40x40 target floor', async ({ page }) => {
        await open(page, 'de', { width: 320 });

        const controls = page.locator('.dashboard-surface-body').first().locator('button, a[href]');

        for (let i = 0; i < await controls.count(); i++) {
            const box = await controls.nth(i).boundingBox();

            if (box === null) {
                continue;
            }

            expect(box.height, `control ${i} is ${Math.round(box.height)}px tall`).toBeGreaterThanOrEqual(40);
        }
    });
});
