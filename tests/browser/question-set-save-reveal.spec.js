import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const APP_SOURCE = readFileSync(path.resolve(HERE, '../../resources/js/app.js'), 'utf8');
const BUILDER_SOURCE = APP_SOURCE.slice(
    APP_SOURCE.indexOf('const normalizeBuilderType = (type) =>'),
    APP_SOURCE.indexOf('\nwindow.onlineQuizSubjectForm = '),
);
const REVEAL_MODULE = path.resolve(HERE, '../../resources/js/lib/builder-error-reveal.js');
const ALPINE_SCRIPT = path.resolve(HERE, '../../node_modules/alpinejs/dist/cdn.js');
const FORM_PARTIAL = path.resolve(HERE, '../../resources/views/pages/games/partials/content-set-form.blade.php');
const ORIGIN = 'https://question-set-reveal-harness.test';
const HEADER_HEIGHT = 81;
const APP_CSS = readFileSync(path.resolve(HERE, '../../resources/css/app.css'), 'utf8');
const ANCHOR_CSS_START = APP_CSS.search(/^\.builder-anchor\b/m);
if (ANCHOR_CSS_START < 0) {
    throw new Error('.builder-anchor rules not found in resources/css/app.css');
}
const ANCHOR_CSS = APP_CSS.slice(ANCHOR_CSS_START);

function formOpeningTag() {
    const match = readFileSync(FORM_PARTIAL, 'utf8').match(/<form method="POST" action="\{\{ \$formAction \}\}"[^>]*>/);

    if (!match) {
        throw new Error('builder form tag not found in content-set-form.blade.php');
    }

    return match[0].replace('{{ $formAction }}', '/save');
}

const validQuestion = (prompt) => ({ type: 'test', prompt, correct_option: 0, options: [{ text: 'A' }, { text: 'B' }] });

const configWith = (overrides = {}) => ({
    min: 1,
    max: 10,
    draftKey: '',
    draftSyncUrl: `${ORIGIN}/uz/games/drafts`,
    restoreDraft: false,
    subjects: [{ id: 7, name: 'Ingliz tili', grade_ids: [9] }],
    labels: {
        titleRequired: 'Enter the title.',
        titleMin: 'Title too short.',
        languageRequired: 'Choose the language.',
        gradeRequired: 'Choose the grade.',
        subjectRequired: 'Choose the subject.',
        promptRequired: 'Enter the question.',
        questionsMin: 'Add questions.',
        testOptionsRequired: 'Fill two options.',
        correctOptionRequired: 'Mark the correct option.',
        correctBoolRequired: 'Mark true or false.',
    },
    initial: {
        game_key: 'tug_of_war',
        visibility: 'private',
        title: 'Ingliz tili',
        language: 'uz',
        grade_ids: ['9'],
        subject_id: '',
        questions: [validQuestion('Bir'), validQuestion('Ikki')],
        ...overrides,
    },
});

const filler = '<div style="height:1200px" aria-hidden="true"></div>';

const harnessHtml = (config) => `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><title>question set reveal harness</title>
<style>
body{margin:0}
.app-shell-main{height:100vh;overflow-y:auto}
.app-header{position:sticky;top:0;height:${HEADER_HEIGHT}px;background:#fff;z-index:10}
:root{--app-header-height:${HEADER_HEIGHT}px;--app-bottom-nav-height:0px;--color-error-400:#f97066;--color-error-500:#f04438;--color-error-600:#d92d20;--color-brand-500:#465fff}
${ANCHOR_CSS}
[x-cloak]{display:none}
</style></head>
<body>
<main class="app-shell-main">
<header class="app-header">header</header>
<div id="builder" x-data="gameContentBuilder(window.__config)">
    ${formOpeningTag()}
        <div class="builder-anchor" data-builder-field="title"><label for="title" data-builder-label>Nomi</label><input id="title" name="title" x-model="form.title"></div>
        <div class="builder-anchor" data-builder-field="grade"><button type="button">8</button></div>
        <div class="builder-anchor" data-builder-field="language"><button type="button">uz</button></div>
        ${filler}
        <div class="builder-anchor" data-builder-field="subject" :data-invalid="isMarked('subject') ? 'true' : null">
            <label for="subject_id" data-builder-label>Fan</label>
            <button type="button" id="subject_id" :aria-invalid="isMarked('subject') ? 'true' : null">Fanni tanlang</button>
        </div>
        <div class="builder-anchor" data-builder-field="questions" tabindex="-1">Savollar
            <button type="button" id="tab-test" @click="setActiveType('test')">Test</button>
            <button type="button" id="tab-yes-no" @click="setActiveType('yes_no')">Ha/Yo'q</button>
        </div>
        <template x-for="(question, index) in questions" :key="question.id">
            <template x-if="question.type === activeType">
                <article class="builder-anchor" :data-builder-item="question.id" tabindex="-1">
                    <textarea data-builder-prompt :name="'questions[' + index + '][prompt]'" x-model="question.prompt"></textarea>
                    <div x-show="question.type === 'test'">
                        <template x-for="optionIndex in 4" :key="optionIndex">
                            <div>
                                <button type="button" data-builder-correct @click="setCorrectOption(question, optionIndex - 1)">ok</button>
                                <input type="text" :data-builder-option="optionIndex - 1" :name="'questions[' + index + '][options][' + (optionIndex - 1) + '][text]'" x-model="question.options[optionIndex - 1].text">
                            </div>
                        </template>
                    </div>
                    <div x-show="question.type === 'yes_no'">
                        <button type="button" data-builder-correct-bool @click="setCorrectBool(question, true)">Ha</button>
                    </div>
                </article>
            </template>
        </template>
        <template x-for="(question, index) in questions" :key="'hidden-' + question.id">
            <template x-if="question.type !== activeType">
                <input type="hidden" :name="'questions[' + index + '][prompt]'" :value="question.prompt">
            </template>
        </template>
        ${filler}
        <button id="save" type="submit" :disabled="isSaving()">Saqlash</button>
    </form>
</div>
</main>
<script>
window.__config = ${JSON.stringify(config)};
window.readMigrated = () => null;
window.revokeObjectUrl = () => {};
window.replaceObjectUrl = () => {};
window.resolveCachedImagePreviewUrl = async (url) => url;
window.mediaReference = (uuid, legacy = '') => String(uuid ?? '').trim() || String(legacy ?? '').trim();
window.mediaFieldName = (base) => base + '_uuid';
window.requestJsonWithSessionRecovery = async (url, options = {}) => {
    const response = await fetch(url, { method: options.method || 'GET', body: options.body });
    return { response, payload: await response.json().catch(() => ({})) };
};
</script>
<script type="module">import * as reveal from '/builder-error-reveal.js'; Object.assign(window, reveal);</script>
<script type="module" src="/builder.js"></script>
<script type="module" src="/alpine.js"></script>
</body></html>`;

async function openHarness(page, { config = configWith(), draftDelayMs = 0 } = {}) {
    const posts = [];
    const drafts = [];

    await page.context().route(`${ORIGIN}/**`, async (route) => {
        const request = route.request();
        const { pathname } = new URL(request.url());

        if (pathname === '/') {
            return route.fulfill({ contentType: 'text/html', body: harnessHtml(config) });
        }

        if (pathname === '/builder-error-reveal.js') {
            return route.fulfill({ contentType: 'text/javascript', path: REVEAL_MODULE });
        }

        if (pathname === '/builder.js') {
            return route.fulfill({ contentType: 'text/javascript', body: BUILDER_SOURCE });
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

test('a question set with no subject posts nothing and brings the marked subject below the sticky header', async ({ page }) => {
    const { posts } = await openHarness(page);

    await page.locator('#save').click();

    const subject = page.locator('#subject_id');
    await expect(subject).toBeFocused();
    await expect(subject).toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator('[data-builder-field="subject"]')).toHaveAttribute('data-invalid', 'true');
    const viewport = page.viewportSize();
    await expect.poll(async () => {
        const box = await subject.boundingBox();

        return box.y >= HEADER_HEIGHT && box.y + box.height <= viewport.height;
    }).toBe(true);
    expect(posts).toEqual([]);
});

test('an invalid question on the other tab switches the tab and focuses its answer', async ({ page }) => {
    const config = configWith({
        subject_id: '7',
        questions: [validQuestion('Bir'), { type: 'yes_no', prompt: 'Yer yumaloq', correct_bool: null }],
    });
    const { posts } = await openHarness(page, { config });
    await data(page, "b.activeType = 'test';");

    await page.locator('#save').click();

    await expect(page.locator('[data-builder-correct-bool]')).toBeFocused();
    expect(await data(page, 'return b.activeType;')).toBe('yes_no');
    expect(posts).toEqual([]);
});

test('Enter in an answer option does not submit the question set', async ({ page }) => {
    const { posts } = await openHarness(page, { config: configWith({ subject_id: '7' }) });

    await page.locator('[data-builder-option="1"]').first().focus();
    await page.keyboard.press('Enter');
    await page.waitForTimeout(300);

    expect(posts).toEqual([]);
});

test('a valid edit made while the save waits for a draft write is posted once, with the edit and without empty cards', async ({ page }) => {
    const { posts, drafts } = await openHarness(page, { config: configWith({ subject_id: '7' }), draftDelayMs: 1500 });
    await data(page, "b.questions.push(b.questionTemplate('test')); b.form.title = 'Ingliz tili 8'; b.flushServerDraft();");
    await expect.poll(() => drafts.length).toBe(1);

    await page.locator('#save').click();
    await expect(page.locator('#save')).toBeDisabled();
    await page.fill('#title', 'Ingliz tili 8-sinf');

    await expect.poll(() => posts.length, { timeout: 5000 }).toBe(1);
    expect(posts[0]).toMatch(/name="title"\r\n\r\nIngliz tili 8-sinf\r\n/);
    expect(posts[0]).toContain('name="questions[1][prompt]"');
    expect(posts[0]).not.toContain('name="questions[2]');
});

test('a marked control revealed from the keyboard keeps a visible focus outline', async ({ page }) => {
    await openHarness(page);

    await page.locator('#save').focus();
    await page.keyboard.press('Enter');

    const subject = page.locator('#subject_id');
    await expect(subject).toBeFocused();
    await expect(subject).toHaveAttribute('aria-invalid', 'true');
    const outline = await subject.evaluate((element) => {
        const style = getComputedStyle(element);

        return { style: style.outlineStyle, width: style.outlineWidth };
    });
    expect(outline.style).toBe('solid');
    expect(outline.width).toBe('2px');
});

test('a control taller than half the viewport is aligned to the top below the sticky header', async ({ page }) => {
    const config = configWith({
        subject_id: '7',
        questions: [validQuestion('Bir'), { type: 'test', prompt: '', correct_option: 0, options: [{ text: 'A' }, { text: 'B' }] }],
    });
    await page.setViewportSize({ width: 800, height: 500 });
    await openHarness(page, { config });
    await page.addStyleTag({ content: '[data-builder-prompt]{height:400px}' });

    await page.locator('#save').click();

    const prompt = page.locator('[data-builder-prompt]').nth(1);
    await expect(prompt).toBeFocused();
    await expect.poll(async () => Math.round((await prompt.boundingBox()).y)).toBeGreaterThanOrEqual(HEADER_HEIGHT);
});

test('a double click posts once, also while the save waits for a draft write', async ({ page }) => {
    const { posts, drafts } = await openHarness(page, { config: configWith({ subject_id: '7' }), draftDelayMs: 800 });
    await data(page, "b.form.title = 'Ingliz tili 8'; b.flushServerDraft();");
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
