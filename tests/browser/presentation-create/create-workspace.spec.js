import { existsSync, statSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

/**
 * The one-screen create workspace: the configuration panel, the template gallery,
 * the design sample frame and the landing on the stored deck, plus the refusal
 * panel that replaces the form when the allowance is spent (§5.6). The generate
 * call and the attempt poll are stubbed: this case owns the form, the posted body
 * and the landing, not the queue.
 */

const HERE = path.dirname(fileURLToPath(import.meta.url));
const PUBLIC = path.resolve(HERE, '../../../public');
const FIXTURES = path.resolve(HERE, '.artifacts/fixtures');
const ORIGIN = 'http://localhost';
const TEMPLATE_COUNT = 12;
const VIEW_URL = `${ORIGIN}/en/materials/presentation/4e0f1a9c-0000-4000-8000-000000000000`;

let posted = null;
let refuse = false;

const serve = async (page) => {
    posted = null;
    refuse = false;

    await page.context().route('**/*', (route) => {
        const url = new URL(route.request().url());

        if (url.pathname === '/api/v1/presentation/deck') {
            posted = JSON.parse(route.request().postData() || '{}');

            if (refuse) {
                return route.fulfill({
                    status: 422,
                    contentType: 'application/json',
                    body: JSON.stringify({ message: 'AI generatsiyada xatolik yuz berdi.' }),
                });
            }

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

const chooseSubject = async (page, index = 0) => {
    await page.locator('#presentation-subject').click();
    await page.locator('[role="option"]:visible').nth(index).click();
};

const fill = async (page, { topic = 'Fotosintez' } = {}) => {
    await page.locator('.pres-grade').first().click();
    await chooseSubject(page);
    await page.locator('#presentation-topic').fill(topic);
};

test('fills the workspace, states the template count and lands on the stored deck', async ({ page }) => {
    const errors = [];
    page.on('console', (message) => message.type() === 'error' && errors.push(message.text()));

    await serve(page);
    await open(page, 'create-en');

    await expect(page.locator('.topic-step')).toHaveCount(0);
    await expect(page.locator('#stage')).toHaveCount(0);
    await expect(page.locator('.pres-card')).toHaveCount(2);

    await fill(page);

    await expect(page.locator('.presentation-template')).toHaveCount(TEMPLATE_COUNT + 1);
    await expect(page.locator('[data-template-count]')).toContainText(String(TEMPLATE_COUNT));
    await page.locator('.presentation-template').nth(2).click();

    await page.locator('.pres-advanced__toggle').click();
    await page.locator('.pres-segment__item', { hasText: '15' }).first().click();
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

test('paints the chosen template and the entered topic in the design sample', async ({ page }) => {
    await serve(page);
    await open(page, 'create-en');

    await fill(page, { topic: 'Fotosintez' });

    const card = page.locator('.presentation-template').nth(3);
    await card.click();
    await expect(card).toHaveClass(/is-selected/);

    const frame = page.frameLocator('[data-presentation-preview]');

    await expect(frame.locator('#title')).toHaveText('Fotosintez');
    await expect(frame.locator('#kicker')).not.toBeEmpty();

    const theme = await frame.locator('#stage').getAttribute('class');
    expect(theme).toMatch(/^stage th-[a-z]+$/);
    expect(theme).not.toBe('stage th-chalkboard');
});

test('refuses an empty topic, keeps every entered value and posts nothing', async ({ page }) => {
    await serve(page);
    await open(page, 'create-en');

    await page.locator('.pres-grade').first().click();
    await chooseSubject(page);
    await page.locator('#presentation-topic').fill('Fo');

    await page.locator('[data-presentation-submit]').click();

    await expect(page.locator('.pres-error[role="alert"]:visible')).toHaveCount(1);
    expect(posted).toBeNull();
    await expect(page.locator('#presentation-topic')).toHaveValue('Fo');
    await expect(page.locator('#presentation-subject')).not.toHaveText('');
});

test('gives each button radio group one tab stop and moves it with the arrow keys', async ({ page }) => {
    await serve(page);
    await open(page, 'create-en');

    const stops = await page.evaluate(() => [...document.querySelectorAll('[role="radiogroup"]')]
        .map((group) => [...group.querySelectorAll('[role="radio"]')].filter((radio) => radio.tabIndex === 0).length));

    expect(stops.length).toBeGreaterThan(2);
    expect(stops.every((count) => count === 1)).toBe(true);

    await page.locator('#presentation-grade-group [role="radio"]').first().focus();
    await page.keyboard.press('ArrowRight');

    await expect(page.locator('#presentation-grade-group [role="radio"]').nth(1)).toHaveAttribute('aria-checked', 'true');
    await expect(page.locator('#presentation-grade-group [role="radio"]').first()).toHaveAttribute('aria-checked', 'false');

    const focused = await page.evaluate(() => document.activeElement?.getAttribute('aria-checked'));
    expect(focused).toBe('true');
});

test('names the error on the control it belongs to', async ({ page }) => {
    await serve(page);
    await open(page, 'create-en');

    await page.locator('.pres-grade').first().click();
    await chooseSubject(page);
    await page.locator('#presentation-topic').fill('Fo');
    await page.locator('[data-presentation-submit]').click();

    const topic = page.locator('#presentation-topic');
    await expect(topic).toHaveAttribute('aria-invalid', 'true');
    await expect(topic).toHaveAttribute('aria-describedby', /presentation-topic-error/);
    await expect(page.locator('#presentation-topic-error')).toBeVisible();
});

test('drops a catalogue topic when the grade it was picked for changes', async ({ page }) => {
    await serve(page);
    await open(page, 'create-en');

    const grades = page.locator('.pres-grade:not(.pres-grade--other)');

    await grades.first().click();
    await chooseSubject(page);

    // The seeded catalogue carries no topic rows, so the picker cannot be driven
    // from the modal here; this calls the handler its buttons call.
    await page.evaluate(() => window.Alpine.$data(document.querySelector('section[x-data^="presentationMaterial("]'))
        .chooseCatalogTopic({ label: 'Fotosintez' }));

    await expect(page.locator('#presentation-topic')).toHaveValue('Fotosintez');

    await grades.nth(1).click();
    await expect(page.locator('#presentation-topic')).toHaveValue('');

    await page.locator('#presentation-topic').fill('O\'z mavzusi');
    await grades.nth(2).click();
    await expect(page.locator('#presentation-topic')).toHaveValue('O\'z mavzusi');
});

test('reports a failed generation in a dialog that offers another run', async ({ page }) => {
    await serve(page);
    await open(page, 'create-en');

    refuse = true;
    await fill(page);
    await page.locator('[data-presentation-submit]').click();

    const dialog = page.locator('[data-presentation-failure]');
    await expect(dialog).toBeVisible();
    await expect(dialog).toHaveAttribute('role', 'alertdialog');
    await expect(page.locator('.material-outcome')).toHaveCount(0);
    await expect(page.locator('#presentation-topic')).toHaveValue('Fotosintez');

    await expect
        .poll(() => page.evaluate(() => document.querySelector('[data-presentation-failure]').contains(document.activeElement)))
        .toBe(true);

    posted = null;
    await page.locator('[data-presentation-retry]').click();
    await expect.poll(() => posted !== null).toBe(true);
    await expect(dialog).toBeVisible();

    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
});

test('writes a topic typed into the picker back into the field', async ({ page }) => {
    await serve(page);
    await open(page, 'create-en');

    await page.locator('.pres-grade').first().click();
    await chooseSubject(page);
    await page.locator('[data-topic-picker-open]').click();

    await expect(page.locator('[data-topic-use-typed]')).toBeDisabled();

    await page.locator('.pres-picker__input').fill('Fotosintez bosqichlari');
    await page.locator('[data-topic-use-typed]').click();

    await expect(page.locator('#presentation-topic')).toHaveValue('Fotosintez bosqichlari');
    await expect(page.locator('.pres-picker')).toBeHidden();
});

test('shows the refusal panel instead of the workspace once the allowance is spent', async ({ page }) => {
    await serve(page);
    await open(page, 'gated-en');

    await expect(page.locator('[data-presentation-gate]')).toBeVisible();
    await expect(page.locator('.pres-card')).toHaveCount(0);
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

                await expect(page.locator('.pres-card')).toHaveCount(2);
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
            const spilling = await page.evaluate(() => [...document.querySelectorAll('.pres-card button, .pres-card select, .pres-card input')]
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

    await page.locator('.pres-advanced__toggle').click();

    const small = await page.evaluate(() => [...document.querySelectorAll('.pres-card button, .pres-card select, [data-presentation-submit]')]
        .filter((el) => {
            const box = el.getBoundingClientRect();

            return box.width > 0 && box.height > 0 && (box.width < 36 || box.height < 36);
        })
        .map((el) => `${el.className} ${Math.round(el.getBoundingClientRect().width)}x${Math.round(el.getBoundingClientRect().height)}`));

    expect(small).toEqual([]);

    // PREMIUM is the fixture's plan and `plans.presentation_quotas.premium` is 8; the
    // literal is the assertion, because reading the constant under test proves nothing.
    await expect(page.locator('[data-presentation-meter]')).toContainText('8');
});

test('the topic modal traps focus, closes on Escape and gives focus back', async ({ page }) => {
    await serve(page);
    await open(page, 'create-en');

    await page.locator('.pres-grade').first().click();
    await chooseSubject(page);

    await page.locator('[data-topic-picker-open]:visible').click();

    const dialog = page.locator('[aria-labelledby="presentation-topic-modal-title"]');
    await expect(dialog).toBeVisible();

    const state = await page.evaluate((id) => {
        const node = document.querySelector(`[aria-labelledby="${id}"]`);

        return {
            labels: document.querySelectorAll(`#${CSS.escape(id)}`).length,
            modal: node.getAttribute('aria-modal'),
            dimIsOwnLayer: node.parentElement.classList.contains('material-modal-backdrop'),
        };
    }, 'presentation-topic-modal-title');

    expect(state.labels).toBe(1);
    expect(state.modal).toBe('true');
    expect(state.dimIsOwnLayer).toBe(true);

    await expect
        .poll(() => page.evaluate((id) => document.querySelector(`[aria-labelledby="${id}"]`).contains(document.activeElement), 'presentation-topic-modal-title'))
        .toBe(true);

    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();

    await expect
        .poll(() => page.evaluate(() => document.activeElement?.matches('[data-topic-picker-open]') ?? false))
        .toBe(true);
});
