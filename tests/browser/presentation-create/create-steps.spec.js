import { existsSync, statSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

/**
 * The six create steps, the template gallery and the landing on the stored deck
 * (`tasks/presentation-workspace-20261208/implementation-tz.md` §2, acceptance 2, 5, 7, 13),
 * plus the refusal panel that replaces the form when the allowance is spent (§5.6).
 * The generate call and the attempt poll are stubbed: this case owns the stepper, the
 * posted body and the landing, not the queue.
 */

const HERE = path.dirname(fileURLToPath(import.meta.url));
const PUBLIC = path.resolve(HERE, '../../../public');
const FIXTURES = path.resolve(HERE, '.artifacts/fixtures');
const ORIGIN = 'http://localhost';
const TEMPLATE_COUNT = 12;
const VIEW_URL = `${ORIGIN}/en/materials/presentation/4e0f1a9c-0000-4000-8000-000000000000`;

let posted = null;

const serve = async (page) => {
    posted = null;

    await page.context().route('**/*', (route) => {
        const url = new URL(route.request().url());

        if (url.pathname === '/api/v1/presentation/deck') {
            posted = JSON.parse(route.request().postData() || '{}');

            return route.fulfill({
                contentType: 'application/json',
                body: JSON.stringify({
                    success: true,
                    status: 'queued',
                    attempt_id: '01JTEST',
                    poll_url: '/api/v1/materials/attempts/01JTEST',
                    poll_interval_ms: 1000,
                    max_wait_ms: 20000,
                    usage: { allowed: true, limit: 8, remaining: 7, used: 1, unlimited: false, feature: 'presentation' },
                    message: 'queued',
                }),
            });
        }

        if (url.pathname === '/api/v1/materials/attempts/01JTEST') {
            return route.fulfill({
                contentType: 'application/json',
                body: JSON.stringify({ status: 'completed', view_url: VIEW_URL, saved: { uuid: 'x' } }),
            });
        }

        if (url.href.startsWith(VIEW_URL)) {
            return route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>deck</title><main id="landed">deck</main>' });
        }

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

const open = async (page, fixture, { width = 1280, scheme = 'light' } = {}) => {
    await page.setViewportSize({ width, height: 900 });
    await page.emulateMedia({ colorScheme: scheme });
    await page.goto(`${ORIGIN}/fixture/${fixture}.html`, { waitUntil: 'load' });
    await page.waitForFunction(() => window.Alpine !== undefined);
};

const step = (page, index) => page.locator('.topic-step').nth(index - 1);

test('walks the six steps, states the template count and lands on the stored deck', async ({ page }) => {
    const errors = [];
    page.on('console', (message) => message.type() === 'error' && errors.push(message.text()));

    await serve(page);
    await open(page, 'create-en');

    await expect(page.locator('.topic-step')).toHaveCount(6);
    await expect(page.locator('#stage')).toHaveCount(0);

    // 1 — grade
    await page.locator('.topic-grade-pill').first().click();
    await expect(step(page, 1)).toHaveClass(/complete/);

    // 2 — subject
    await page.locator('.topic-subject-tile').first().click();
    await expect(step(page, 2)).toHaveClass(/complete/);

    // 3 — topic, refused below three characters
    await page.locator('#presentation-topic').fill('Fo');
    await page.locator('.topic-panel__step:visible .topic-btn--primary').click();
    await expect(page.locator('[role="alert"]:visible')).toBeVisible();
    await expect(step(page, 3)).not.toHaveClass(/complete/);

    await page.locator('#presentation-topic').fill('Fotosintez');
    await page.locator('.topic-panel__step:visible .topic-btn--primary').click();
    await expect(step(page, 3)).toHaveClass(/complete/);

    // 4 — language
    await page.locator('.topic-chip:visible').first().click();
    await expect(step(page, 4)).toHaveClass(/complete/);

    // 5 — the gallery: AI chooses plus every registry template
    await expect(page.locator('.presentation-template')).toHaveCount(TEMPLATE_COUNT + 1);
    await expect(page.locator('[data-template-count]')).toContainText(String(TEMPLATE_COUNT));
    await page.locator('.presentation-template').nth(2).click();
    await expect(step(page, 5)).toHaveClass(/complete/);

    // 6 — settings
    await page.locator('.topic-chip:visible', { hasText: '15' }).first().click();
    await page.locator('#presentation-brief').fill('test');

    await page.locator('[data-presentation-submit]').click();

    await page.waitForURL(VIEW_URL);
    await expect(page.locator('#landed')).toBeVisible();

    expect(posted).toMatchObject({
        topic: 'Fotosintez',
        level: 'school',
        brief: 'test',
        slide_count: 15,
    });
    expect(String(posted.theme)).not.toBe('auto');
    expect(String(posted.lang)).not.toHaveLength(0);
    expect(Number(posted.grade_id) > 0 || String(posted.grade).length > 0).toBe(true);
    expect(Number(posted.subject_id) > 0 || String(posted.subject).length > 0).toBe(true);
    expect(errors).toEqual([]);
});

test('shows the refusal panel instead of the stepper once the allowance is spent', async ({ page }) => {
    await serve(page);
    await open(page, 'gated-en');

    await expect(page.locator('[data-presentation-gate]')).toBeVisible();
    await expect(page.locator('.topic-step')).toHaveCount(0);
    await expect(page.locator('.presentation-template-grid')).toHaveCount(0);
    await expect(page.locator('[data-presentation-gate-action]')).toHaveAttribute('href', /pricing/);
});

for (const locale of ['en', 'uz', 'ru', 'de', 'es']) {
    for (const scheme of ['light', 'dark']) {
        for (const width of [360, 1280]) {
            test(`the create page holds together in ${locale}, ${scheme}, ${width}px`, async ({ page }) => {
                await serve(page);
                await open(page, `create-${locale}`, { width, scheme });

                const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
                expect(overflow).toBeLessThanOrEqual(1);

                await expect(page.locator('.topic-step')).toHaveCount(6);
                await expect(page.locator('[data-presentation-meter]')).not.toBeEmpty();

                const untranslated = await page.evaluate(() => document.body.innerText.match(/materials\.[a-z_.]+/g) || []);
                expect(untranslated).toEqual([]);
            });
        }
    }
}

for (const locale of ['uz', 'ru', 'de']) {
    for (const width of [320, 360, 390, 430]) {
        test(`no control paints outside its own box in ${locale} at ${width}px`, async ({ page }) => {
            await serve(page);
            await open(page, `create-${locale}`, { width });

            // The shell clips with `overflow-x: clip`, so document overflow reads 0 while a
            // label paints across its own border: this measures each element instead.
            const spilling = await page.evaluate(() => [...document.querySelectorAll('.topic-panel button, .topic-panel select, .topic-panel input')]
                .filter((el) => {
                    const style = getComputedStyle(el);

                    return style.overflowX === 'visible' && el.scrollWidth - el.clientWidth > 1;
                })
                .map((el) => `${el.className} ${el.scrollWidth}>${el.clientWidth} "${(el.textContent || '').trim().slice(0, 16)}"`));

            expect(spilling).toEqual([]);
        });
    }
}

test('the create page meets the target floor and states the enforcing presentation limit', async ({ page }) => {
    await serve(page);
    await open(page, 'create-uz', { width: 360 });

    const small = await page.evaluate(() => [...document.querySelectorAll('.topic-panel button, .topic-step, [data-presentation-submit]')]
        .filter((el) => {
            const box = el.getBoundingClientRect();

            return box.width > 0 && box.height > 0 && (box.width < 40 || box.height < 40);
        })
        .map((el) => `${el.className} ${Math.round(el.getBoundingClientRect().width)}x${Math.round(el.getBoundingClientRect().height)}`));

    expect(small).toEqual([]);

    // PREMIUM is the fixture's plan and `plans.presentation_quotas.premium` is 8; the
    // literal is the assertion, because reading the constant under test proves nothing.
    await expect(page.locator('[data-presentation-meter]')).toContainText('8');
});

for (const [name, opener, dialogTitle] of [
    ['language', '[data-language-modal-open]', 'presentation-language-modal-title'],
    ['topic', '[data-topic-picker-open]', 'presentation-topic-modal-title'],
]) {
    test(`the ${name} modal traps focus, closes on Escape and gives focus back`, async ({ page }) => {
        await serve(page);
        await open(page, 'create-en');

        await page.locator('.topic-grade-pill').first().click();
        await page.locator('.topic-subject-tile').first().click();
        await page.locator('#presentation-topic').fill('Fotosintez');

        if (name === 'language') {
            // Step 3 accepts the topic and reveals step 4, which owns the language trigger.
            await page.locator('.topic-panel__step:visible .topic-btn--primary').click();
            await expect(step(page, 3)).toHaveClass(/complete/);
        }

        await page.locator(`${opener}:visible`).click();

        const dialog = page.locator(`[aria-labelledby="${dialogTitle}"]`);
        await expect(dialog).toBeVisible();

        const state = await page.evaluate((id) => {
            const node = document.querySelector(`[aria-labelledby="${id}"]`);

            return {
                labels: document.querySelectorAll(`#${CSS.escape(id)}`).length,
                modal: node.getAttribute('aria-modal'),
                dimIsOwnLayer: node.parentElement.classList.contains('material-modal-backdrop'),
                focusInside: node.contains(document.activeElement),
            };
        }, dialogTitle);

        expect(state.labels).toBe(1);
        expect(state.modal).toBe('true');
        expect(state.dimIsOwnLayer).toBe(true);
        expect(state.focusInside).toBe(true);

        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();

        const returned = await page.evaluate((selector) => document.activeElement?.matches(selector) ?? false, opener);
        expect(returned).toBe(true);
    });
}
