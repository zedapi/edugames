import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const BUILDER_SCRIPT = path.resolve(HERE, '../../resources/js/match-pairs-builder.js');
const REVEAL_MODULE = path.resolve(HERE, '../../resources/js/lib/builder-error-reveal.js');
const ALPINE_SCRIPT = path.resolve(HERE, '../../node_modules/alpinejs/dist/cdn.js');
const FORM_PARTIAL = path.resolve(HERE, '../../resources/views/pages/games/partials/match-pairs-form.blade.php');
const ORIGIN = 'https://builder-reveal-harness.test';

function formOpeningTag() {
    const match = readFileSync(FORM_PARTIAL, 'utf8').match(/<form method="POST" action="\{\{ \$formAction \}\}"[^>]*>/);

    if (!match) {
        throw new Error('builder form tag not found in match-pairs-form.blade.php');
    }

    return match[0].replace('{{ $formAction }}', '/save');
}

const CONFIG = {
    min: 1,
    max: 10,
    draftKey: 'edugames:builder:match_pairs:reveal-harness',
    draftSyncUrl: `${ORIGIN}/uz/games/drafts`,
    restoreDraft: false,
    subjects: [{ id: 7, name: 'Biologiya', grade_ids: [9] }],
    labels: {
        titleRequired: 'Enter the title.',
        subjectRequired: 'Choose the subject.',
        gradeRequired: 'Choose the grade.',
        languageRequired: 'Choose the language.',
        leftTextRequired: 'Fill side A.',
        rightTextRequired: 'Fill side B.',
        pairRequired: 'Add a pair.',
    },
    initial: {
        game_key: 'match_pairs',
        visibility: 'private',
        title: 'Hayvonlar',
        language: 'uz',
        grade_ids: ['9'],
        pairs: [{ left_type: 'text', left_text: 'Mushuk', right_type: 'text', right_text: 'Cat' }],
    },
};

const filler = '<div style="height:1400px" aria-hidden="true"></div>';

const harnessHtml = () => `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><title>builder reveal harness</title>
<style>.app-shell-main{height:100vh;overflow-y:auto}.builder-anchor{scroll-margin-top:96px}</style></head>
<body>
<main class="app-shell-main">
<div id="builder" x-data="matchPairsBuilder(window.__config)">
    ${formOpeningTag()}
        <div class="builder-anchor" data-builder-field="title"><label for="title" data-builder-label>Nomi</label><input id="title" name="title" x-model="form.title" required></div>
        <div class="builder-anchor" data-builder-field="grade"><button type="button">8</button></div>
        <div class="builder-anchor" data-builder-field="language"><button type="button">uz</button></div>
        ${filler}
        <div class="builder-anchor" data-builder-field="subject" :data-invalid="isMarked('subject') ? 'true' : null">
            <label for="subject_id" data-builder-label>Fan</label>
            <button type="button" id="subject_id" :aria-invalid="isMarked('subject') ? 'true' : null">Fanni tanlang</button>
            <input id="subject-search" type="text" aria-label="search">
        </div>
        <div class="builder-anchor" data-builder-field="pairs" tabindex="-1">Juftlar</div>
        <template x-for="(pair, index) in pairs" :key="pair.id">
            <article class="builder-anchor" :data-builder-item="pair.id" tabindex="-1">
                <textarea data-builder-side="left_text" :name="'questions[' + index + '][left_text]'" x-model="pair.left_text"></textarea>
                <textarea data-builder-side="right_text" :name="'questions[' + index + '][right_text]'" x-model="pair.right_text"></textarea>
            </article>
        </template>
        ${filler}
        <button id="save" type="submit" :disabled="isSaving()">Saqlash</button>
    </form>
</div>
</main>
<script>window.__config = ${JSON.stringify(CONFIG)};</script>
<script type="module">import * as reveal from '/builder-error-reveal.js'; window.builderErrorReveal = reveal;</script>
<script type="module" src="/match-pairs-builder.js"></script>
<script type="module" src="/alpine.js"></script>
</body></html>`;

async function openHarness(page, { draftDelayMs = 0 } = {}) {
    const posts = [];
    const drafts = [];

    await page.context().route(`${ORIGIN}/**`, async (route) => {
        const request = route.request();
        const { pathname } = new URL(request.url());

        if (pathname === '/') {
            return route.fulfill({ contentType: 'text/html', body: harnessHtml() });
        }

        if (pathname === '/builder-error-reveal.js') {
            return route.fulfill({ contentType: 'text/javascript', path: REVEAL_MODULE });
        }

        if (pathname === '/match-pairs-builder.js') {
            return route.fulfill({ contentType: 'text/javascript', path: BUILDER_SCRIPT });
        }

        if (pathname === '/alpine.js') {
            return route.fulfill({ contentType: 'text/javascript', path: ALPINE_SCRIPT });
        }

        if (pathname === '/uz/games/drafts') {
            drafts.push(request.method());

            if (draftDelayMs > 0) {
                await new Promise((resolve) => setTimeout(resolve, draftDelayMs));
            }

            return route.fulfill({ contentType: 'application/json', body: '{"data":null}' });
        }

        if (pathname === '/save') {
            posts.push(request.postData() || '');

            return route.fulfill({ contentType: 'text/html', body: '<p>saved</p>' });
        }

        return route.fulfill({ status: 404, body: '' });
    });

    await page.goto(`${ORIGIN}/`);
    await page.waitForFunction(() => typeof window.Alpine?.$data(document.querySelector('#title'))?.collectErrors === 'function');

    return { posts, drafts };
}

const data = (page, source) => page.evaluate((body) => new Function('b', body)(window.Alpine.$data(document.querySelector('#title'))), source);

test('a save with a missing subject stays clickable, posts nothing and moves focus to the marked subject field', async ({ page }) => {
    const { posts } = await openHarness(page);
    const save = page.locator('#save');

    await expect(save).toBeEnabled();
    await save.click();

    await expect(page.locator('#subject_id')).toBeFocused();
    await expect(page.locator('#subject_id')).toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator('[data-builder-field="subject"]')).toHaveAttribute('data-invalid', 'true');
    await expect(page.locator('#subject_id')).toBeInViewport();
    expect(posts).toEqual([]);
});

test('repeated clicks walk the errors from the top of the page and the last click posts once', async ({ page }) => {
    const { posts } = await openHarness(page);
    await page.fill('#title', '');

    await page.locator('#save').click();
    await expect(page.locator('#title')).toBeFocused();

    await page.fill('#title', 'Hayvonlar');
    await page.locator('#save').click();
    await expect(page.locator('#subject_id')).toBeFocused();

    await data(page, "b.form.subject_id = '7';");
    await page.locator('#save').click();
    await expect.poll(() => posts.length).toBe(1);
    await expect(page.locator('body')).toContainText('saved');
});

test('Enter in a single-line field never submits the builder form', async ({ page }) => {
    const { posts } = await openHarness(page);
    await data(page, "b.form.subject_id = '7';");

    await page.locator('#title').focus();
    await page.keyboard.press('Enter');
    await page.waitForTimeout(300);

    expect(posts).toEqual([]);
    await expect(page.locator('#save')).toBeEnabled();
    await expect(page.locator('#title')).toBeFocused();
});

test('a field emptied while the save waits for a draft write is revealed instead of posted', async ({ page }) => {
    const { posts, drafts } = await openHarness(page, { draftDelayMs: 1500 });
    await data(page, "b.form.subject_id = '7'; b.form.title = 'Hayvonlar yangi'; b.flushServerDraft();");
    await expect.poll(() => drafts.length).toBe(1);

    await page.locator('#save').click();
    await expect(page.locator('#save')).toBeDisabled();
    await page.evaluate(() => {
        const title = document.querySelector('#title');
        title.value = '';
        title.dispatchEvent(new Event('input', { bubbles: true }));
    });

    await expect(page.locator('#title')).toBeFocused({ timeout: 5000 });
    await expect(page.locator('#save')).toBeEnabled();
    expect(posts).toEqual([]);
});

test('a double click posts once, also while the save waits for a draft write', async ({ page }) => {
    const { posts, drafts } = await openHarness(page, { draftDelayMs: 800 });
    await data(page, "b.form.subject_id = '7'; b.form.title = 'Hayvonlar yangi'; b.flushServerDraft();");
    await expect.poll(() => drafts.length).toBe(1);

    await page.evaluate(() => {
        const submit = HTMLFormElement.prototype.submit;
        HTMLFormElement.prototype.submit = function counted() {
            sessionStorage.setItem('nativeSubmits', String(Number(sessionStorage.getItem('nativeSubmits') || 0) + 1));

            return submit.call(this);
        };
    });
    await page.locator('#save').dblclick({ force: true });
    await page.evaluate(() => document.querySelector('form').requestSubmit());

    await expect.poll(() => posts.length, { timeout: 5000 }).toBe(1);
    await page.waitForTimeout(300);
    expect(posts.length).toBe(1);
    expect(await page.evaluate(() => sessionStorage.getItem('nativeSubmits'))).toBe('1');
});
