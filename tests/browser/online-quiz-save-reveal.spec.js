import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const APP_SOURCE = readFileSync(path.resolve(HERE, '../../resources/js/app.js'), 'utf8');
const BUILDER_SOURCE = APP_SOURCE.slice(
    APP_SOURCE.indexOf('const normalizeBuilderType = (type) =>'),
    APP_SOURCE.indexOf('\nconst startAlpine = () =>'),
);
const TOAST_STORE_START = APP_SOURCE.indexOf("document.addEventListener('alpine:init', () => {\n    Alpine.store('toasts', {");
const TOAST_STORE_SOURCE = APP_SOURCE.slice(TOAST_STORE_START, APP_SOURCE.indexOf('\n});', TOAST_STORE_START) + 4);
const REVEAL_MODULE = path.resolve(HERE, '../../resources/js/lib/builder-error-reveal.js');
const ALPINE_SCRIPT = path.resolve(HERE, '../../node_modules/alpinejs/dist/cdn.js');
const FORM_PARTIAL = path.resolve(HERE, '../../resources/views/pages/games/partials/online-quiz-subject-form.blade.php');
const ORIGIN = 'https://online-quiz-reveal-harness.test';
const HEADER_HEIGHT = 81;
const BOTTOM_NAV_HEIGHT = 64;
const APP_CSS = readFileSync(path.resolve(HERE, '../../resources/css/app.css'), 'utf8');
const ANCHOR_CSS = APP_CSS.slice(APP_CSS.search(/^\.builder-anchor\b/m));

if (TOAST_STORE_START < 0 || !ANCHOR_CSS.startsWith('.builder-anchor')) {
    throw new Error('the toast store or the .builder-anchor rules were not found');
}

function formOpeningTag() {
    const match = readFileSync(FORM_PARTIAL, 'utf8').match(/<form method="POST" action="\{\{ \$action \}\}"[^>]*>/);

    if (!match) {
        throw new Error('builder form tag not found in online-quiz-subject-form.blade.php');
    }

    return match[0].replace('{{ $action }}', '/save').replace(' data-consent-yield', ' id="form"');
}

function saveButton() {
    const match = readFileSync(FORM_PARTIAL, 'utf8').match(/<button type="submit" [^>]*>/);

    if (!match) {
        throw new Error('save button not found in online-quiz-subject-form.blade.php');
    }

    return match[0].replace('<button ', '<button id="save" ');
}

function partialMatch(pattern, what) {
    const match = readFileSync(FORM_PARTIAL, 'utf8').match(pattern);

    if (!match) {
        throw new Error(`${what} not found in online-quiz-subject-form.blade.php`);
    }

    return match[0];
}

const TIME_BINDING = () => partialMatch(/x-model[.a-z]*="question\.time_limit_sec"/, 'time binding');
const POINTS_BINDING = () => partialMatch(/x-model[.a-z]*="question\.points"/, 'points binding');
const COVER_ANCHOR = () => partialMatch(/<div class="builder-anchor" data-builder-field="cover"[^>]*>/, 'cover anchor');
const withoutBlade = (markup) => markup.replace(/\{\{[^}]*\}\}/g, 'text');
const NAME_ANCHOR = () => partialMatch(/<div class="builder-anchor" data-builder-field="name"[^>]*>/, 'name anchor');
const NAME_INPUT = () => withoutBlade(partialMatch(/<input id="onlineQuizSubjectName"[^>]*>/, 'name input'));
const DESCRIPTION_INPUT = () => withoutBlade(partialMatch(/<textarea id="onlineQuizSubjectDescription"[^>]*><\/textarea>/, 'description textarea'));
const CLIENT_LINE = (id) => partialMatch(new RegExp(`<p id="${id}"[^>]*></p>`), `${id} line`);
const SERVER_MESSAGES = {
    name: 'Server name.',
    description: 'Server description.',
    grade_ids: 'Server grade.',
    language: 'Server language.',
    subject_id: 'Server subject.',
    questions: 'Server questions.',
};
const COVER_VISIBILITY_MESSAGES = {
    cover_image: 'Server cover.',
    visibility: 'Server visibility.',
};

function serverLine(key) {
    const [, open, tag] = partialMatch(new RegExp(`@error\\('${key.replace('.', '\\.')}'\\)\\s*(<(p|div) [^>]*>)\\{\\{ \\$message \\}\\}`), `${key} server line`).match(/(<(p|div) [^>]*>)\{\{/);

    return `${open}${SERVER_MESSAGES[key] ?? COVER_VISIBILITY_MESSAGES[key]}</${tag}>`;
}

function gradeServerBlock() {
    const open = partialMatch(/<div :id="[^"]*builderGradeServerError[^"]*"[^>]*>/, 'grade server block');

    return `${open}${serverLine('grade_ids')}</div>`;
}

const CHANGED_NOTICE = () => readFileSync(path.resolve(HERE, '../../resources/views/pages/games/partials/online-quiz-changed-notice.blade.php'), 'utf8')
    .replace(/<x-menu\.icon[^>]*\/>/g, '')
    .replace(/href="\{\{[^"]*\}\}"/, 'href="/edit"')
    .replace(/\{\{[^}]*changed_open[^}]*\}\}/, 'Open the saved version')
    .replace(/\{\{[^}]*\}\}/g, 'text');

const question = (text, overrides = {}) => ({ question_text: text, option_a: 'A', option_b: 'B', correct_option: 0, time_limit_sec: 20, points: 1000, ...overrides });

const configWith = (initial = {}, extra = {}) => ({
    subjects: [{ id: 7, name: 'Kimyo', grade_ids: [9] }],
    minQuestions: 5,
    maxQuestions: 100,
    validationErrors: {},
    serverErrors: {},
    labels: {
        titleRequired: 'Enter the name.',
        titleMin: 'Name too short.',
        languageRequired: 'Choose the language.',
        gradeRequired: 'Choose the grade.',
        subjectRequired: 'Choose the subject.',
        promptRequired: 'Enter the question.',
        optionRequired: ':attribute is required.',
        optionPlaceholder: 'Option :letter',
        correctOptionRequired: 'Mark the correct option.',
        timeRange: 'Time must be 5 to 120.',
        timeInteger: 'Time must be a whole number.',
        pointsRange: 'Points must be 100 to 5000.',
        pointsInteger: 'Points must be a whole number.',
        imageUploading: 'Uploading...',
        addQuestion: 'Add a question.',
    },
    ...extra,
    initial: {
        name: 'Kimyo viktorinasi',
        language: 'uz',
        grade_ids: ['9'],
        subject_id: '',
        questions: [question('Bir'), question('Ikki')],
        ...initial,
    },
});

const filler = '<div style="height:900px" aria-hidden="true"></div>';

const harnessHtml = (config) => `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><title>online quiz reveal harness</title>
<style>
body{margin:0}
.app-shell-main{height:100vh;overflow-y:auto}
.app-header{position:sticky;top:0;height:${HEADER_HEIGHT}px;background:#fff;z-index:10}
.mobile-bottom-nav{position:fixed;left:0;right:0;bottom:0;height:${BOTTOM_NAV_HEIGHT}px;background:#eee;z-index:10}
:root{--app-header-height:${HEADER_HEIGHT}px;--app-bottom-nav-height:${BOTTOM_NAV_HEIGHT}px;--color-error-400:#f97066;--color-error-500:#f04438;--color-error-600:#d92d20;--color-brand-500:#465fff}
${ANCHOR_CSS}
[x-cloak]{display:none}
</style></head>
<body>
<main class="app-shell-main">
<header class="app-header">header</header>
<div x-data="onlineQuizSubjectForm(window.__config)">
    ${formOpeningTag()}
        ${config.serverErrors.revision ? filler + CHANGED_NOTICE() : ''}
        ${NAME_ANCHOR()}
            <label for="onlineQuizSubjectName" data-builder-label>Nomi</label>
            ${NAME_INPUT()}
            ${CLIENT_LINE('builderNameError')}
            ${serverLine('name')}
        </div>
        <div class="builder-anchor" data-builder-field="description">
            <label for="onlineQuizSubjectDescription" data-builder-label>Tavsif</label>
            ${DESCRIPTION_INPUT()}
            ${CLIENT_LINE('builderDescriptionError')}
            ${serverLine('description')}
        </div>
        <div class="builder-anchor" data-builder-field="grade"><button type="button">9</button>${CLIENT_LINE('builderGradeError')}${gradeServerBlock()}</div>
        ${COVER_ANCHOR()}<span data-builder-label>Muqova</span><button type="button" :disabled="coverUploading">Yuklash</button>${serverLine('cover_image')}</div>
        <div class="builder-anchor" data-builder-field="language"><button type="button">uz</button><input type="hidden" name="language" x-model="form.language">${CLIENT_LINE('builderLanguageError')}${serverLine('language')}</div>
        <div class="builder-anchor" data-builder-field="visibility"><button type="button" @click="form.visibility = 'private'">Yopiq</button>${serverLine('visibility')}</div>
        ${filler}
        <div class="builder-anchor" data-builder-field="subject" :data-invalid="isMarked('subject') ? 'true' : null">
            <label for="subject_id" data-builder-label>Fan</label>
            <input type="hidden" name="subject_id" x-model="form.subject_id">
            <button type="button" id="subject_id" :aria-invalid="isMarked('subject') ? 'true' : null" :aria-describedby="isMarked('subject') ? 'builderSubjectError' : null">Fanni tanlang</button>
            ${CLIENT_LINE('builderSubjectError')}
            ${serverLine('subject_id')}
        </div>
        <div class="builder-anchor" data-builder-field="questions" tabindex="-1">Savollar
            <button type="button" data-builder-add-question @click="addQuestion($el)">+</button>
            ${CLIENT_LINE('builderQuestionsError')}
        </div>
        ${serverLine('questions')}
        <template x-for="(question, index) in questions" :key="question.uid">
            <article class="builder-anchor" :data-builder-item="question.uid" tabindex="-1" :data-invalid="isQuestionMarked(question) ? 'true' : null">
                <textarea :id="'onlineQuizQuestionText-' + question.uid" :name="questionField(index, 'question_text')" x-model="question.question_text" required></textarea>
                <input type="file" data-builder-image class="sr-only" :disabled="question.imageUploading">
                <template x-for="key in optionKeys" :key="key">
                    <div>
                        <button type="button" data-builder-correct :disabled="!optionSelectable(question, 'option_' + key)" @click="setCorrectOption(question, optionKeys.indexOf(key), 'option_' + key)">ok</button>
                        <input type="text" :id="'onlineQuizOption' + key.toUpperCase() + '-' + question.uid" :name="questionField(index, 'option_' + key)" x-model="question['option_' + key]">
                    </div>
                </template>
                <input type="hidden" :name="questionField(index, 'correct_option')" :value="questionCorrectOptionValue(question)">
                ${filler}
                <label :for="'onlineQuizTime-' + question.uid">Vaqt</label>
                <input type="number" min="5" max="120" :id="'onlineQuizTime-' + question.uid" :name="questionField(index, 'time_limit_sec')" ${TIME_BINDING()} :aria-invalid="isMarked(questionErrorKey(question, 'time')) ? 'true' : null" :aria-describedby="isMarked(questionErrorKey(question, 'time')) ? 'oq-' + question.uid + '-time-error' : null">
                <p :id="'oq-' + question.uid + '-time-error'" x-show="fieldError(index, 'time_limit_sec')" x-text="fieldError(index, 'time_limit_sec')"></p>
                <input type="number" min="100" max="5000" :id="'onlineQuizPoints-' + question.uid" :name="questionField(index, 'points')" ${POINTS_BINDING()} :aria-invalid="isMarked(questionErrorKey(question, 'points')) ? 'true' : null">
            </article>
        </template>
        ${saveButton()}
            Saqlash
        </button>
        <div style="height:${BOTTOM_NAV_HEIGHT * 2}px" aria-hidden="true"></div>
    </form>
</div>
</main>
<nav class="mobile-bottom-nav">nav</nav>
<script>
window.__config = ${JSON.stringify(config)};
window.readMigrated = () => null;
window.revokeObjectUrl = () => {};
window.replaceObjectUrl = () => '';
window.imageUploadError = () => '';
window.resolveCachedImagePreviewUrl = async (url) => url;
window.mediaReference = (uuid, legacy = '') => String(uuid ?? '').trim() || String(legacy ?? '').trim();
window.mediaFieldName = (base) => base + '_uuid';
window.temporaryMediaDeleteUrl = (template, mediaId) => String(template).replace('__MEDIA__', mediaId);
window.destroyTemporaryMedia = async () => true;
window.requestJsonWithSessionRecovery = async () => ({ response: { ok: true, status: 200 }, payload: {} });
</script>
<script>${TOAST_STORE_SOURCE}</script>
<script type="module">import * as reveal from '/builder-error-reveal.js'; Object.assign(window, reveal);</script>
<script type="module" src="/builder.js"></script>
<script type="module" src="/alpine.js"></script>
</body></html>`;

async function openHarness(page, config = configWith()) {
    const posts = [];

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

        if (pathname === '/edit') {
            return route.fulfill({ contentType: 'text/html', body: '<h1>editor</h1>' });
        }

        if (pathname === '/save') {
            posts.push(request.postData() || '');

            return route.fulfill({ contentType: 'text/html', body: '<p>saved</p>' });
        }

        return route.fulfill({ status: 404, body: '' });
    });

    await page.goto(`${ORIGIN}/`);
    await page.waitForFunction(() => typeof window.Alpine?.$data(document.querySelector('#form'))?.collectErrors === 'function');

    return { posts };
}

const data = (page, source) => page.evaluate((body) => new Function('b', body)(window.Alpine.$data(document.querySelector('#form'))), source);
const visibleToasts = (page) => page.evaluate(() => window.Alpine.store('toasts').items.filter((toast) => toast.visible).map((toast) => toast.message));

async function expectInsideVisibleArea(page, locator) {
    const viewport = page.viewportSize();

    await expect.poll(async () => {
        const box = await locator.boundingBox();

        return box !== null && box.y >= HEADER_HEIGHT && box.y + box.height <= viewport.height - BOTTOM_NAV_HEIGHT;
    }).toBe(true);
}

test('a quiz with no subject posts nothing and brings the marked subject below the sticky header', async ({ page }) => {
    const { posts } = await openHarness(page);

    await expect(page.locator('#save')).toBeEnabled();
    await page.locator('#save').click();

    const subject = page.locator('#subject_id');
    await expect(subject).toBeFocused();
    await expect(subject).toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator('[data-builder-field="subject"]')).toHaveAttribute('data-invalid', 'true');
    await expect(page.locator('#builderSubjectError')).toHaveText('Choose the subject.');
    await expectInsideVisibleArea(page, page.locator('[data-builder-field="subject"] label'));
    expect(await visibleToasts(page)).toEqual(['Choose the subject.']);
    expect(posts).toEqual([]);
});

test('repeated clicks walk the errors top to bottom and the fixed form posts once', async ({ page }) => {
    const { posts } = await openHarness(page, configWith({ name: '' }));

    await page.locator('#save').click();
    await expect(page.locator('#onlineQuizSubjectName')).toBeFocused();
    await page.fill('#onlineQuizSubjectName', 'Kimyo viktorinasi');

    await page.locator('#save').click();
    await expect(page.locator('#subject_id')).toBeFocused();
    expect(await visibleToasts(page)).toEqual(['Choose the subject.']);
    await data(page, "b.form.subject_id = '7';");

    await page.locator('#save').click();
    await expect.poll(() => posts.length).toBe(1);
    expect(posts[0]).toContain('subject_id=7');
});

test('a fractional time limit is refused at its field and points that are not a multiple of 50 post', async ({ page }) => {
    const { posts } = await openHarness(page, configWith({ subject_id: '7' }));
    const time = page.locator('input[id^="onlineQuizTime-"]').nth(1);

    await time.fill('7.5');
    await page.locator('#save').click();

    await expect(time).toBeFocused();
    await expect(time).toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator(`[id="${await time.getAttribute('aria-describedby')}"]`)).toHaveText('Time must be a whole number.');
    expect(posts).toEqual([]);

    await time.fill('30');
    await page.locator('input[id^="onlineQuizPoints-"]').nth(1).fill('130');
    await page.locator('#save').click();
    await expect.poll(() => posts.length).toBe(1);
    expect(posts[0]).toContain('questions%5B1%5D%5Btime_limit_sec%5D=30');
    expect(posts[0]).toContain('questions%5B1%5D%5Bpoints%5D=130');
});

test('a time limit or points typed over an existing value as 020 or 1000.0 is refused before the post', async ({ page }) => {
    const { posts } = await openHarness(page, configWith({ subject_id: '7' }));
    const time = page.locator('input[id^="onlineQuizTime-"]').first();
    const points = page.locator('input[id^="onlineQuizPoints-"]').first();

    await time.fill('020');
    await page.locator('#save').click();
    await expect(time).toBeFocused();
    await expect(page.locator(`[id="${await time.getAttribute('aria-describedby')}"]`)).toHaveText('Time must be a whole number.');
    await page.waitForTimeout(300);
    expect(posts).toEqual([]);

    await time.fill('20');
    await points.fill('1000.0');
    await page.locator('#save').click();
    await expect(points).toBeFocused();
    await expect(points).toHaveAttribute('aria-invalid', 'true');
    await page.waitForTimeout(300);
    expect(posts).toEqual([]);

    await points.fill('1000');
    await page.locator('#save').click();
    await expect.poll(() => posts.length).toBe(1);
    expect(posts[0]).toContain('questions%5B0%5D%5Btime_limit_sec%5D=20&');
});

test('a Save during a cover upload moves focus to the cover group', async ({ page }) => {
    const { posts } = await openHarness(page, configWith({ subject_id: '7' }));
    await data(page, 'b.coverUploading = true;');

    await page.locator('#save').click();

    await expect(page.locator('[data-builder-field="cover"]')).toBeFocused();
    expect(await visibleToasts(page)).toEqual(['Uploading...']);
    expect(posts).toEqual([]);
});

test('a double click on a valid quiz posts once', async ({ page }) => {
    const { posts } = await openHarness(page, configWith({ subject_id: '7' }));

    await page.locator('#save').dblclick();
    await expect.poll(() => posts.length).toBe(1);
    await page.waitForTimeout(300);
    expect(posts.length).toBe(1);
});

test('the back-forward cache restore clears a save that was in flight', async ({ page }) => {
    await openHarness(page, configWith({ subject_id: '7' }));

    await data(page, 'b.submitting = true;');
    await expect(page.locator('#save')).toBeDisabled();
    await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));

    await expect(page.locator('#save')).toBeEnabled();
});

test('a second submit while the first is in flight never reaches the native submit', async ({ page }) => {
    await openHarness(page, configWith({ subject_id: '7' }));

    const submits = await page.evaluate(async () => {
        let count = 0;
        const original = HTMLFormElement.prototype.submit;
        HTMLFormElement.prototype.submit = function () { count += 1; };
        const builder = window.Alpine.$data(document.querySelector('#form'));
        const form = document.querySelector('#form');
        builder.prepareForSubmit({ preventDefault() {}, target: form });
        builder.prepareForSubmit({ preventDefault() {}, target: form });
        await new Promise((resolve) => setTimeout(resolve, 200));
        HTMLFormElement.prototype.submit = original;

        return count;
    });

    expect(submits).toBe(1);
});

test('an edit made before the render tick is caught by the re-check and nothing is posted', async ({ page }) => {
    const { posts } = await openHarness(page, configWith({ subject_id: '7' }));

    const started = await data(page, "b.prepareForSubmit({ preventDefault() {}, target: document.querySelector('#form') }); const value = b.submitting; b.questions[0].option_b = ''; return value;");
    expect(started).toBe(true);
    await page.waitForTimeout(300);

    expect(posts).toEqual([]);
    expect(await data(page, 'return [b.submitting, b.revealedKey === `oq.${b.questions[0].uid}.option_b`];')).toEqual([false, true]);
    await expect(page.locator('#save')).toBeEnabled();
});

test('Enter in an answer option or the name never submits and does not move the page', async ({ page }) => {
    const { posts } = await openHarness(page, configWith({ subject_id: '7' }));

    const scrollTop = () => page.evaluate(() => document.querySelector('.app-shell-main').scrollTop);

    await page.locator('input[id^="onlineQuizOptionB-"]').first().focus();
    const before = await scrollTop();
    await page.keyboard.press('Enter');
    await page.waitForTimeout(300);
    expect(posts).toEqual([]);
    expect(await scrollTop()).toBe(before);

    await page.locator('#onlineQuizSubjectName').focus();
    await page.keyboard.press('Enter');
    await page.waitForTimeout(300);

    expect(posts).toEqual([]);
    expect(await data(page, 'return [b.revealedKey, b.submitting];')).toEqual(['', false]);
});

test('a pending question image keeps Save enabled, names the upload and brings its card into view', async ({ page }) => {
    const { posts } = await openHarness(page, configWith({ subject_id: '7' }));
    await data(page, 'b.questions[1].imageUploading = true;');

    await expect(page.locator('#save')).toBeEnabled();
    await page.locator('#save').click();

    const card = page.locator('article[data-builder-item]').nth(1);
    await expect(card).toBeFocused();
    await expect(card).toHaveAttribute('data-invalid', 'true');
    expect(await visibleToasts(page)).toEqual(['Uploading...']);
    expect(posts).toEqual([]);
});

test('a server error after a redirect back is revealed at its field with one toast and stops the next click until it changes', async ({ page }) => {
    const { posts } = await openHarness(page, configWith({ subject_id: '7' }, { serverErrors: { 'questions.1.points': ['Server refused these points.'], 'theme.preset': ['Theme.'] } }));
    const points = page.locator('input[id^="onlineQuizPoints-"]').nth(1);

    await expect(points).toBeFocused();
    await expect(points).toHaveAttribute('aria-invalid', 'true');
    expect(await visibleToasts(page)).toEqual(['Server refused these points.']);

    await page.locator('#save').click();
    await page.waitForTimeout(300);
    expect(posts).toEqual([]);
    expect(await visibleToasts(page)).toEqual(['Server refused these points.']);

    await points.fill('900');
    await page.locator('#save').click();
    await expect.poll(() => posts.length).toBe(1);
});

test('a save refused because the quiz changed meanwhile brings its notice into view, opens the saved version and saves on the next click', async ({ page, context }) => {
    await page.setViewportSize({ width: 390, height: 700 });
    const { posts } = await openHarness(page, configWith({ subject_id: '7' }, { serverErrors: { revision: ['Changed.'] } }));
    const notice = page.locator('[data-builder-summary]');

    await expect(notice).toBeFocused();
    await expectInsideVisibleArea(page, notice);
    expect(await visibleToasts(page)).toEqual([]);

    const [editor] = await Promise.all([
        context.waitForEvent('page'),
        notice.getByRole('link', { name: 'Open the saved version' }).click(),
    ]);
    await expect(editor.getByRole('heading', { name: 'editor' })).toBeVisible();
    expect(new URL(editor.url()).pathname).toBe('/edit');

    await page.locator('#save').click();
    await expect.poll(() => posts.length).toBe(1);
});

test('a server line under a field disappears once that field changes and the others stay until theirs change', async ({ page }) => {
    const serverErrors = Object.fromEntries(Object.entries(SERVER_MESSAGES).map(([key, message]) => [key, [message]]));
    await openHarness(page, configWith({ subject_id: '7', description: 'Tavsif' }, { serverErrors, subjects: [{ id: 7, name: 'Kimyo', grade_ids: [9] }, { id: 8, name: 'Fizika', grade_ids: [9] }] }));

    const lines = {
        name: page.locator('#builderNameServerError'),
        description: page.locator('#builderDescriptionServerError'),
        grade: page.locator('#builderGradeServerError'),
        language: page.locator('#builderLanguageServerError'),
        subject: page.locator('#builderSubjectServerError'),
        questions: page.locator('#builderQuestionsServerError'),
    };
    const texts = {
        name: page.getByText(SERVER_MESSAGES.name),
        description: page.getByText(SERVER_MESSAGES.description),
        grade: page.getByText(SERVER_MESSAGES.grade_ids),
        language: page.getByText(SERVER_MESSAGES.language),
        subject: page.getByText(SERVER_MESSAGES.subject_id),
        questions: page.getByText(SERVER_MESSAGES.questions),
    };
    const clientLines = ['#builderNameError', '#builderDescriptionError', '#builderGradeError', '#builderLanguageError', '#builderSubjectError', '#builderQuestionsError'];
    const expectShown = async (shown) => {
        for (const id of clientLines) {
            await expect(page.locator(id)).toBeHidden();
        }

        for (const field of Object.keys(lines)) {
            if (shown.includes(field)) {
                await expect(lines[field]).toBeVisible();
                await expect(texts[field]).toBeVisible();
            } else {
                await expect(lines[field]).toHaveCount(0);
                await expect(texts[field]).toBeHidden();
            }
        }
    };

    await expect(page.locator('#onlineQuizSubjectName')).toBeFocused();
    await expectShown(['name', 'description', 'grade', 'language', 'subject', 'questions']);

    await page.fill('#onlineQuizSubjectName', 'Kimyo viktorinasi 2');
    await expectShown(['description', 'grade', 'language', 'subject', 'questions']);

    await page.fill('#onlineQuizSubjectDescription', 'Yangi tavsif');
    await expectShown(['grade', 'language', 'subject', 'questions']);

    await data(page, "b.form.language = 'ru';");
    await expectShown(['grade', 'subject', 'questions']);

    await data(page, "b.form.subject_id = '8';");
    await expectShown(['grade', 'questions']);

    await page.locator('[data-builder-add-question]').click();
    await expectShown(['grade']);

    await data(page, "b.toggleGrade('10');");
    await expectShown([]);
});

test('the cover and visibility server lines leave once their field changes and the cover line stays hidden while the client reports the cover', async ({ page }) => {
    const serverErrors = Object.fromEntries(Object.entries(COVER_VISIBILITY_MESSAGES).map(([key, message]) => [key, [message]]));
    await openHarness(page, configWith({ subject_id: '7' }, { serverErrors }));

    const cover = page.locator('#builderCoverServerError');
    const coverText = page.getByText(COVER_VISIBILITY_MESSAGES.cover_image);
    const visibility = page.locator('#builderVisibilityServerError');
    const visibilityText = page.getByText(COVER_VISIBILITY_MESSAGES.visibility);

    await expect(cover).toBeVisible();
    await expect(coverText).toBeVisible();
    await expect(visibility).toBeVisible();
    await expect(visibilityText).toBeVisible();

    await data(page, "b.coverError = 'Upload failed.';");
    await expect(cover).toHaveCount(0);
    await expect(coverText).toBeHidden();
    await expect(visibility).toBeVisible();

    await data(page, "b.coverError = '';");
    await expect(cover).toBeVisible();
    await expect(coverText).toBeVisible();

    await data(page, "b.coverMediaId = 'new-cover';");
    await expect(cover).toHaveCount(0);
    await expect(coverText).toBeHidden();
    await expect(visibility).toBeVisible();
    await expect(visibilityText).toBeVisible();

    await page.locator('[data-builder-field="visibility"] button').click();
    await expect(visibility).toHaveCount(0);
    await expect(visibilityText).toBeHidden();
});

test('a server line stays hidden while the client reports the same field', async ({ page }) => {
    await openHarness(page, configWith({ name: 'ab', subject_id: '7' }, { serverErrors: { name: [SERVER_MESSAGES.name] } }));

    await expect(page.locator('#onlineQuizSubjectName')).toBeFocused();
    await expect(page.locator('#builderNameError')).toHaveText('Name too short.');
    await expect(page.locator('#builderNameServerError')).toHaveCount(0);
    await expect(page.getByText(SERVER_MESSAGES.name)).toBeHidden();
});

test('the revealed control is already marked and described when it receives focus', async ({ page }) => {
    await openHarness(page, configWith({ name: '', subject_id: '7' }));
    await page.evaluate(() => {
        window.focusStates = [];
        document.addEventListener('focusin', (event) => {
            const target = event.target;

            if (!target.closest('[data-builder-field]')) {
                return;
            }

            window.focusStates.push([
                target.id,
                target.getAttribute('aria-invalid'),
                target.getAttribute('aria-describedby'),
                target.closest('[data-builder-field]')?.getAttribute('data-invalid') ?? null,
            ]);
        });
    });

    await page.locator('#save').click();
    await expect(page.locator('#onlineQuizSubjectName')).toBeFocused();

    expect(await page.evaluate(() => window.focusStates)).toEqual([
        ['onlineQuizSubjectName', 'true', 'builderNameError builderNameServerError', 'true'],
    ]);
});

test.describe('on a 360 px phone', () => {
    test.use({ viewport: { width: 360, height: 740 } });

    test('the revealed control of a tall card is not covered by the header or the bottom nav', async ({ page }) => {
        await openHarness(page, configWith({ subject_id: '7', questions: [question('Bir'), question('Ikki', { time_limit_sec: 200 })] }));

        await page.locator('#save').click();

        const time = page.locator('input[id^="onlineQuizTime-"]').nth(1);
        await expect(time).toBeFocused();
        await expectInsideVisibleArea(page, time);
        await expectInsideVisibleArea(page, page.locator('label[for^="onlineQuizTime-"]').nth(1));
    });
});

test.describe('with reduced motion', () => {
    test('the reveal scrolls instantly', async ({ page }) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await openHarness(page);

        const behaviors = await page.evaluate(async () => {
            const seen = [];
            const original = Element.prototype.scrollIntoView;
            Element.prototype.scrollIntoView = function (options) { seen.push(options?.behavior); return original.call(this, options); };
            document.querySelector('#save').click();
            await new Promise((resolve) => setTimeout(resolve, 200));
            Element.prototype.scrollIntoView = original;

            return seen;
        });

        expect(behaviors).toEqual(['instant']);
        await expectInsideVisibleArea(page, page.locator('[data-builder-field="subject"] label'));
    });
});
