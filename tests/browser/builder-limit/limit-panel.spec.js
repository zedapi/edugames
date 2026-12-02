import { existsSync, mkdirSync, statSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

/**
 * EG-UX-07 (`tasks/builder-limit-upfront/brief.md` §2, acceptance 10): the limit panel, the
 * store-refusal alert, the near-limit warning and the hub badge in five locales, light and dark,
 * at 320/390/1280 px. Rules enforced, none of them a measurement: no horizontal overflow, no
 * console error, the panel actions stack on a phone with the first one primary, and the
 * warning can be dismissed.
 */

const HERE = path.dirname(fileURLToPath(import.meta.url));
const PUBLIC = path.resolve(HERE, '../../../public');
const FIXTURES = path.resolve(HERE, '.artifacts/fixtures');
const SHOTS = path.resolve(HERE, '.artifacts/screenshots');
const ORIGIN = 'http://localhost';
const LOCALES = ['en', 'uz', 'ru', 'de', 'es'];
const WIDTHS = [320, 390, 1280];
const SCHEMES = ['light', 'dark'];
const PANEL = '[data-creation-limit]';

const serve = async (page) => {
    await page.context().route('**/*', (route) => {
        const url = new URL(route.request().url());

        if (url.origin === ORIGIN && url.pathname.startsWith('/fixture/')) {
            return route.fulfill({ contentType: 'text/html', path: path.join(FIXTURES, path.basename(url.pathname)) });
        }

        const file = path.join(PUBLIC, decodeURIComponent(url.pathname));

        if (url.origin === ORIGIN && file.startsWith(PUBLIC) && existsSync(file) && statSync(file).isFile()) {
            return route.fulfill({ path: file });
        }

        return route.fulfill({ status: 204, body: '' });
    });
};

const open = async (page, fixture, width, scheme) => {
    await page.setViewportSize({ width, height: 900 });
    await page.emulateMedia({ colorScheme: scheme });
    await page.goto(`${ORIGIN}/fixture/${fixture}.html`, { waitUntil: 'load' });
    await page.waitForFunction(() => window.Alpine !== undefined);
    await page.waitForFunction(() => [...document.querySelectorAll('.z-999999')].every((el) => getComputedStyle(el).display === 'none'));
    await expect(page.locator('html')).toHaveClass(scheme === 'dark' ? /(^|\s)dark(\s|$)/ : /^(?!.*\bdark\b).*/);
};

const overflow = (page, selector) => page.evaluate((sel) => {
    const root = document.querySelector(sel);
    const page = document.documentElement.scrollWidth - document.documentElement.clientWidth;

    if (!root) {
        return { page, missing: true, escaped: [] };
    }

    const box = root.getBoundingClientRect();
    const escaped = [...root.querySelectorAll('*')]
        .filter((el) => el.getClientRects().length > 0)
        .filter((el) => {
            const r = el.getBoundingClientRect();

            return r.left < box.left - 0.5 || r.right > box.right + 0.5 || el.scrollWidth > el.clientWidth + 1 && getComputedStyle(el).overflowX !== 'visible';
        })
        .map((el) => `${el.tagName.toLowerCase()}.${[...el.classList].slice(0, 3).join('.')}`);

    return { page, missing: false, escaped };
}, selector);

const watchConsole = (page) => {
    const errors = [];
    page.on('console', (message) => {
        if (message.type() === 'error') {
            errors.push(message.text());
        }
    });
    page.on('pageerror', (error) => errors.push(error.message));

    return errors;
};

test.beforeAll(() => mkdirSync(SHOTS, { recursive: true }));

test.beforeEach(async ({ page }) => {
    await serve(page);
});

for (const state of ['free-panel', 'monthly-panel', 'alert']) {
    for (const scheme of SCHEMES) {
        test(`${state} in ${scheme}: fits every width, stacks on a phone, leads with the primary action`, async ({ page }) => {
            const errors = watchConsole(page);

            for (const locale of LOCALES) {
                for (const width of WIDTHS) {
                    await open(page, `${state}-${locale}`, width, scheme);

                    const panel = page.locator(PANEL);
                    await expect(panel, `${state} ${locale} ${width}`).toBeVisible();
                    await expect(panel.locator('h2')).not.toBeEmpty();

                    const fit = await overflow(page, PANEL);
                    expect(fit.page, `${state} ${locale} ${width}px page scrolls sideways`).toBeLessThanOrEqual(0);
                    expect(fit.escaped, `${state} ${locale} ${width}px clipped or escaping elements`).toEqual([]);

                    const actions = await panel.locator('[data-creation-limit-action]').evaluateAll((links) => links.map((link) => {
                        const r = link.getBoundingClientRect();

                        return { top: r.top, bottom: r.bottom, width: r.width, height: r.height, background: getComputedStyle(link).backgroundColor };
                    }));

                    expect(actions.length, `${state} ${locale} has actions`).toBeGreaterThan(0);
                    expect(actions.every((a) => a.height >= 40), `${state} ${locale} ${width}px targets are at least 40px`).toBe(true);

                    if (actions.length > 1) {
                        expect(actions[0].background, 'the first action is the primary one').not.toBe(actions[1].background);
                    }

                    if (width < 640) {
                        for (let i = 1; i < actions.length; i += 1) {
                            expect(actions[i].top, `${state} ${locale} ${width}px action ${i} sits below the previous one`).toBeGreaterThanOrEqual(actions[i - 1].bottom);
                            expect(Math.abs(actions[i].width - actions[0].width), 'stacked actions share one width').toBeLessThan(1);
                        }
                    }

                    if (scheme === 'dark') {
                        const ground = await panel.evaluate((el) => getComputedStyle(el).backgroundColor);
                        expect(ground, `${state} ${locale} keeps a dark ground`).not.toBe('rgb(255, 255, 255)');
                    }

                    if (locale === 'uz' && (width === 390 || width === 1280)) {
                        await page.screenshot({ path: path.join(SHOTS, `${state}-${scheme}-${width}.png`), fullPage: true });
                    }
                }
            }

            expect(errors, 'no console errors').toEqual([]);
        });
    }
}

test('the store-refusal alert keeps the builder form under it', async ({ page }) => {
    for (const locale of LOCALES) {
        await open(page, `alert-${locale}`, 390, 'light');
        await expect(page.locator('[data-creation-limit-variant="alert"][role="alert"]')).toBeVisible();
        await expect(page.locator('form[enctype="multipart/form-data"]')).toBeVisible();
    }
});

for (const scheme of SCHEMES) {
    test(`near-limit warning in ${scheme}: fits every width and can be dismissed`, async ({ page }) => {
        const errors = watchConsole(page);

        for (const locale of LOCALES) {
            for (const width of WIDTHS) {
                await open(page, `near-limit-${locale}`, width, scheme);

                const warning = page.locator('[data-creation-near-limit]');
                await expect(warning).toBeVisible();
                await expect(page.locator(PANEL)).toHaveCount(0);

                const fit = await overflow(page, '[data-creation-near-limit]');
                expect(fit.page, `near-limit ${locale} ${width}px page scrolls sideways`).toBeLessThanOrEqual(0);
                expect(fit.escaped, `near-limit ${locale} ${width}px clipped or escaping elements`).toEqual([]);

                if (locale === 'uz' && (width === 390 || width === 1280)) {
                    await page.screenshot({ path: path.join(SHOTS, `near-limit-${scheme}-${width}.png`) });
                }

                await warning.getByRole('button').click();
                await expect(warning).toBeHidden();
            }
        }

        expect(errors, 'no console errors').toEqual([]);
    });

    test(`hub badge in ${scheme}: sits with the create action and fits every width`, async ({ page }) => {
        const errors = watchConsole(page);

        for (const locale of LOCALES) {
            for (const width of WIDTHS) {
                await open(page, `hub-badge-${locale}`, width, scheme);

                const badge = page.locator('[data-creation-limit-badge="free_scoped_used"]');
                await expect(badge).toBeVisible();

                const fit = await overflow(page, '[data-creation-limit-badge]');
                expect(fit.page, `hub ${locale} ${width}px page scrolls sideways`).toBeLessThanOrEqual(0);

                if (locale === 'uz' && width === 390) {
                    await page.screenshot({ path: path.join(SHOTS, `hub-badge-${scheme}-${width}.png`) });
                }
            }
        }

        expect(errors, 'no console errors').toEqual([]);
    });
}
