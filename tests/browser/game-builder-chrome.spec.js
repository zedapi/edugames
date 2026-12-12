import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

const ORIGIN = 'https://game-builder-chrome.test';
const CONSENT_KEY = 'edugames:cookie-consent';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2', '.mp3': 'audio/mpeg' };

const fixture = (name) => JSON.parse(readFileSync(path.join(ROOT, `tests/browser/support/${name}.fixture.json`), 'utf8'));

// The baseline fixture is the same page rendered from origin/main (103b5e02)
// with only the three WP-2 files reverted, so the two differ in the chrome
// under test and in nothing else.
const PAGES = {
    '/uz/games/create': () => fixture('game-builder-page'),
    '/baseline': () => fixture('game-builder-page.baseline'),
};

const serve = (route) => {
    const url = new URL(route.request().url());
    const page = PAGES[url.pathname];

    if (page) {
        return route.fulfill({
            status: 200,
            contentType: 'text/html',
            body: page().html.replace(/<!--vite:([^>]*)-->/g, (_, list) => viteTags(list.split(','))),
        });
    }

    const file = url.pathname.startsWith('/build/')
        ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
        : path.join(ROOT, 'public', url.pathname);

    if (existsSync(file) && statSync(file).isFile()) {
        return route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) });
    }

    return route.fulfill({ status: 404, body: '' });
};

async function open(page, pathname) {
    await page.context().route('**/*', serve);
    await page.addInitScript((key) => {
        window.localStorage.setItem(key, JSON.stringify({ version: '9999-12-31', analytics: true, decidedAt: new Date(0).toISOString() }));
    }, CONSENT_KEY);

    await page.goto(`${ORIGIN}${pathname}`);
    await expect(page.locator('#title')).toBeVisible();
    await page.waitForTimeout(400);
}

const builderGeometry = () => {
    const header = document.querySelector('form')?.previousElementSibling?.querySelector('h1')?.closest('section')
        ?? document.querySelector('h1').closest('section');
    const panel = document.querySelector('#title').closest('section');
    const controls = [...document.querySelectorAll('form [name]')].map((node) => node.getAttribute('name'));

    return {
        headerHeight: header.getBoundingClientRect().height,
        panelHeight: panel.getBoundingClientRect().height,
        controls: [...new Set(controls)].sort(),
    };
};

test.describe('the builder chrome at 1280', () => {
    test.use({ viewport: { width: 1280, height: 900 } });

    test('is one row tall and no deeper a panel than the three sub-panels it replaces', async ({ page }) => {
        await open(page, '/uz/games/create');
        const now = await page.evaluate(builderGeometry);

        await open(page, '/baseline');
        const before = await page.evaluate(builderGeometry);

        expect(before.headerHeight, 'the baseline is the header WP-2 measured').toBeGreaterThan(110);
        expect(now.headerHeight, 'builder header at 1280').toBeLessThanOrEqual(88);
        expect(now.panelHeight, 'the panel is no taller than today').toBeLessThanOrEqual(before.panelHeight);
        // No field is lost and none is renamed; WP-3 adds grade_other, so the
        // check is that the pre-change set survives, not that the sets match.
        for (const name of before.controls) {
            expect(now.controls, `field ${name} keeps its name`).toContain(name);
        }
    });
});

test.describe('the builder chrome at 390', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    test('is one row tall on a phone', async ({ page }) => {
        await open(page, '/uz/games/create');
        const now = await page.evaluate(builderGeometry);

        expect(now.headerHeight, 'builder header at 390').toBeLessThanOrEqual(110);
    });
});

const hubServe = (route) => {
    const url = new URL(route.request().url());

    if (url.pathname === '/uz/games/tug-of-war') {
        return route.fulfill({
            status: 200,
            contentType: 'text/html',
            body: fixture('game-hub-page').html.replace(/<!--vite:([^>]*)-->/g, (_, list) => viteTags(list.split(','))),
        });
    }

    return serve(route);
};

const dialogWidth = () => {
    const dialog = document.querySelector('[aria-labelledby="hub-edit-meta-title"] [x-ref="dialog"]');
    const rect = dialog.getBoundingClientRect();

    return { width: rect.width, left: rect.left, right: window.innerWidth - rect.right };
};

for (const width of [390, 768, 1280, 1920]) {
    test.describe(`the hub edit dialog at ${width}`, () => {
        test.use({ viewport: { width, height: 900 } });

        test('takes the form width of the scale and never crosses the gutter', async ({ page }) => {
            await page.context().route('**/*', hubServe);
            await page.addInitScript((key) => {
                window.localStorage.setItem(key, JSON.stringify({ version: '9999-12-31', analytics: true, decidedAt: new Date(0).toISOString() }));
            }, CONSENT_KEY);

            await page.goto(`${ORIGIN}/uz/games/tug-of-war`);
            await expect(page.locator('.dashboard-page-heading--centered')).toBeVisible();
            // Reached through the real flow: the card's settings menu, then its
            // own edit item, which is what dispatches open-edit-meta.
            await page.locator('article.group button[aria-label="Savol to\'plam sozlamalari"]').first().click();
            await page.getByRole('menuitem', { name: "Ma'lumotni tahrirlash" }).first().click();
            await expect(page.locator('#hub-edit-meta-name')).toBeVisible();

            const measured = await page.evaluate(dialogWidth);
            const expected = width >= 768 ? Math.min(640, width - 32) : width - 32;

            expect(measured.width, `dialog width at ${width}`).toBeCloseTo(expected, 0);
            expect(measured.left, 'left gutter').toBeGreaterThanOrEqual(15);
            expect(measured.right, 'right gutter').toBeGreaterThanOrEqual(15);
        });
    });
}

// SR-01: WP-3's own acceptance — the Save control is enabled with a free level
// and no grade. The subject list is gated on the grade selection, so a free
// level that wipes the subject makes the set unsavable.
test.describe('the grade picker Other chip at 1280', () => {
    test.use({ viewport: { width: 1280, height: 900 } });

    test('keeps the subject reachable and the set savable with a free level and no grade', async ({ page }) => {
        await open(page, '/uz/games/create');

        // The description floor is a separate requirement; fill it so the only
        // thing under test is the grade and subject pair.
        await page.fill('#description', 'Sinov uchun tayyorlangan qisqacha izoh.');

        const state = () => page.evaluate(() => {
            const builder = window.Alpine.$data(document.querySelector('[x-data^="gameContentBuilder"]'));

            return {
                gradeIds: builder.selectedGradeIds(),
                gradeOther: builder.gradeOtherLabel(),
                subjectId: String(builder.form.subject_id || ''),
                subjectCount: builder.availableSubjects().length,
                gradeError: builder.gradeError(),
                subjectError: builder.subjectError(),
                metadataError: builder.validateRequiredMetadata(),
            };
        });

        // A grade first, then the free level: the chip clears the grades. The
        // dialog's own buttons live in the same field, so the chip is addressed
        // by its label rather than by position.
        await page.locator('[data-builder-field="grade"] button:not([data-grade-other-chip])').first().click();
        await page.locator('[data-grade-other-chip]').click();
        await expect(page.locator('#gradeOtherInput')).toBeVisible();
        await page.locator('#gradeOtherInput').fill('Tayyorlov guruhi');
        await page.locator('#gradeOtherInput').press('Enter');

        const withLevel = await state();

        expect(withLevel.gradeOther).toBe('Tayyorlov guruhi');
        expect(withLevel.gradeIds).toEqual([]);
        expect(withLevel.gradeError, 'the free level stands in for a grade').toBe('');
        expect(withLevel.subjectCount, 'the subject list is offered, not emptied').toBeGreaterThan(0);

        // The subject control is reachable, and choosing one clears the last
        // blocking metadata error.
        await expect(page.locator('#subject_id')).toBeEnabled();
        await page.evaluate(() => {
            const builder = window.Alpine.$data(document.querySelector('[x-data^="gameContentBuilder"]'));
            builder.form.subject_id = String(builder.availableSubjects()[0].id);
        });

        const chosen = await state();

        expect(chosen.subjectId).not.toBe('');
        expect(chosen.subjectError).toBe('');
        expect(chosen.metadataError, 'nothing blocks the save but the questions').toBe('');
    });
});
