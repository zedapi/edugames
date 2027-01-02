import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const RESOURCES = path.resolve(HERE, '../../resources');
const ALPINE_SCRIPT = path.resolve(HERE, '../../node_modules/alpinejs/dist/cdn.js');
const FORM_PARTIAL = readFileSync(path.resolve(RESOURCES, 'views/pages/games/partials/jeopardy-form.blade.php'), 'utf8');
const APP_JS = readFileSync(path.resolve(RESOURCES, 'js/app.js'), 'utf8');
const APP_CSS = readFileSync(path.resolve(RESOURCES, 'css/app.css'), 'utf8');
const ORIGIN = 'https://jeopardy-reveal-harness.test';
const HEADER_HEIGHT = 81;

const sliceBetween = (source, start, end, what) => {
    const from = source.indexOf(start);
    const to = source.indexOf(end, from);

    if (from < 0 || to < 0) {
        throw new Error(`${what} not found`);
    }

    return source.slice(from, to);
};

const TOAST_STORE = sliceBetween(APP_JS, "document.addEventListener('alpine:init', () => {\n    Alpine.store('toasts', {", '\nconst csrfReloadStorageKey', 'the app toast store');
const ANCHOR_CSS = APP_CSS.slice(APP_CSS.search(/^\.builder-anchor\b/m));
const themeColor = (name) => {
    const match = APP_CSS.match(new RegExp(`--color-${name}:\\s*(#[0-9a-fA-F]{6});`));

    if (!match) {
        throw new Error(`--color-${name} not found in app.css`);
    }

    return match[1];
};

const SHIPPED_MARKUP = [
    '<form id="jeopardyBuilderForm" method="POST" action="{{ $formAction }}" novalidate',
    '<div class="builder-anchor" data-builder-field="title">',
    '<label for="jeopardyTitle" data-builder-label',
    'required data-builder-control class=',
    '<p id="jeopardyTitleError" data-builder-error',
    '<div class="builder-anchor" data-builder-field="description">',
    '<p id="jeopardyDescriptionError" data-builder-error',
    '<div class="builder-anchor" data-builder-field="grade" role="group" aria-labelledby="jeopardyGradeLabel">',
    '<div id="jeopardyGradeLabel" data-builder-label',
    '<p id="jeopardyGradeError" data-builder-error',
    '<div class="builder-anchor" data-builder-field="cover">',
    '<p id="jeopardyCoverError" data-builder-error',
    'data-builder-field="language"',
    'role="group" aria-labelledby="jeopardyLanguageLabel" data-builder-control',
    '<p id="jeopardyLanguageError" data-builder-error',
    '<div class="builder-anchor" data-builder-field="subject" tabindex="-1">',
    '<label for="jeopardySubjectSelect" data-builder-label',
    '<select id="jeopardySubjectSelect" name="subject_id" required data-builder-control',
    '<p id="jeopardySubjectError" data-builder-error',
    '<div class="builder-anchor" data-builder-field="visibility" role="group" aria-labelledby="jeopardyVisibilityLabel">',
    '<p id="jeopardyVisibilityError" data-builder-error',
    '<div class="qb-head builder-anchor" data-builder-field="board" tabindex="-1">',
    '<h2 class="qb-title" data-builder-label>',
    '<p id="jeopardyBoardError" data-builder-error',
    '<button id="jeopardyBuilderSubmitBtn" type="submit" disabled aria-busy="false"',
    '<textarea id="qbQuestionText" rows="4" maxlength="2000"',
    '<input type="text" id="qbImageCaption" maxlength="255"',
    '<textarea id="qbAnswerText" rows="3" maxlength="2000"',
];

for (const fragment of SHIPPED_MARKUP) {
    if (!FORM_PARTIAL.includes(fragment)) {
        throw new Error(`jeopardy-form.blade.php no longer ships: ${fragment}`);
    }
}

const CATEGORIES = ['Tarix', 'Geografiya', 'Matematika'];

const cell = (category, points, overrides = {}) => ({
    persistedId: '',
    category,
    points,
    content_type: 'text',
    prompt: `${category} ${points}`,
    caption: '',
    answer: `Javob ${category} ${points}`,
    existing_media_uuid: '',
    temp_image_uuid: '',
    remove_image: false,
    ...overrides,
});

const fullBoard = (categories = CATEGORIES, rows = 3) => categories.flatMap((category) => Array.from({ length: rows }, (_, row) => cell(category, (row + 1) * 100)));

const LABELS = {
    title_required: 'Nomini kiriting.',
    title_min: 'Nom kamida 3 belgi.',
    grade_required: 'Sinfni tanlang.',
    language_required: 'Tilni tanlang.',
    subject_required: 'Fanni tanlang.',
    subject_grade: 'Fan sinfga mos emas.',
    uploading: 'Yuklanmoqda...',
    image_required: 'Rasm yuklang.',
    question_required: 'Savol matnini kiriting.',
    answer_required: 'Javobni kiriting.',
    category_duplicate: 'Bunday kategoriya bor.',
    category_max: 'Kategoriya nomi 120 belgidan oshmasin.',
    description_max: 'Tavsif 300 belgidan oshmasin.',
    description_min: 'Tavsif kamida :min belgidan iborat bo\'lsin.',
    description_required: 'Tavsif yozing.',
    max_categories_reached: 'Ko‘pi bilan :count kategoriya.',
    complete_board: 'Barcha kataklarni to‘ldiring.',
    no_changes: 'Saqlash uchun o‘zgarish yo‘q.',
    acknowledge: 'Tushunarli',
};

const bootWith = (overrides = {}) => ({
    gameKey: 'jeopardy',
    isEdit: false,
    categories: CATEGORIES,
    questions: fullBoard(),
    minCategories: 3,
    maxCategories: 5,
    minRows: 3,
    rows: 3,
    maxRows: 6,
    maxCells: 30,
    pointStep: 100,
    csrfToken: 'harness-token',
    draftKey: '',
    restoreDraft: false,
    selectedGradeIds: ['6'],
    selectedSubjectId: '1',
    subjects: [{ id: 1, name: 'Tarix', grade_ids: [6] }, { id: 2, name: 'Fizika', grade_ids: [7] }, { id: 3, name: 'Adabiyot', grade_ids: [6] }],
    languageCodes: ['uz', 'ru', 'en', 'de', 'es'],
    serverErrors: {},
    postedQuestionSlots: [],
    rejectedSubmission: false,
    labels: LABELS,
    urls: { coverUpload: '/cover-upload' },
    ...overrides,
});

const filler = '<div style="height:1400px" aria-hidden="true"></div>';

const harnessHtml = (boot, { title = 'Jeopardy taxtasi', grades = ['6'], buttonDisabled = true, visibility = 'private', editing = '' } = {}) => `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><title>jeopardy reveal harness</title>
<link rel="stylesheet" href="/resources/jeopardy/builder.css">
<style>
body{margin:0}
.app-shell-main{height:100vh;overflow-y:auto}
.app-header{position:sticky;top:0;height:${HEADER_HEIGHT}px;background:#fff;z-index:10}
:root{--app-header-height:${HEADER_HEIGHT}px;--app-bottom-nav-height:0px;--color-error-200:${themeColor('error-200')};--color-error-400:#f97066;--color-error-500:#f04438;--color-error-600:#d92d20;--color-brand-500:#465fff}
${ANCHOR_CSS}
</style></head>
<body>
<main class="app-shell-main">
<header class="app-header">header</header>
<form id="jeopardyBuilderForm" method="POST" action="/save" novalidate enctype="multipart/form-data">
    ${editing}
    <input type="hidden" id="jeopardyCoverMediaInput" name="cover_media_uuid" value="">
    <input type="hidden" id="jeopardyExistingCoverInput" name="existing_cover_media_uuid" value="">
    <input type="hidden" id="jeopardyRemoveCoverInput" name="remove_cover_image" value="0">
    <div class="builder-anchor" data-builder-field="title">
        <label for="jeopardyTitle" data-builder-label>Nomi</label>
        <input id="jeopardyTitle" name="title" value="${title}" maxlength="150" required data-builder-control>
        <p id="jeopardyTitleError" data-builder-error hidden></p>
    </div>
    <div class="builder-anchor" data-builder-field="description">
        <label for="jeopardyDescription" data-builder-label>Tavsif</label>
        <textarea id="jeopardyDescription" name="description" maxlength="300" data-builder-control>Jeopardy taxtasi uchun qisqacha izoh.</textarea>
        <p id="jeopardyDescriptionError" data-builder-error hidden></p>
    </div>
    <div class="builder-anchor" data-builder-field="grade" role="group" aria-labelledby="jeopardyGradeLabel">
        <div id="jeopardyGradeLabel" data-builder-label>Sinf</div>
        <input type="hidden" id="jeopardyGradeSelect" name="grade_id" value="${grades[0] || ''}">
        <div id="jeopardyGradeFields">${grades.map((grade) => `<input type="hidden" name="grade_ids[]" value="${grade}">`).join('')}</div>
        <div id="jeopardyGradeGroup">
            <button type="button" data-grade-option data-grade-id="6" aria-pressed="false">6</button>
            <button type="button" data-grade-option data-grade-id="7" aria-pressed="false">7</button>
        </div>
        <p id="jeopardyGradeError" data-builder-error hidden></p>
    </div>
    <div class="builder-anchor" data-builder-field="cover">
        <div data-builder-label>Muqova</div>
        <div id="jeopardyCoverGrid" data-has-cover="0">
            <div id="jeopardyCoverChooser">
                <input id="jeopardyCoverInput" type="file" name="cover_image" accept="image/png" class="hidden" style="display:none">
                <button type="button" id="jeopardyChooseCoverBtn"><span id="jeopardyChooseCoverText">Muqova</span><span id="jeopardyCoverStatus"></span></button>
            </div>
            <div id="jeopardyCoverPreview" hidden>
                <img id="jeopardyCoverPreviewImage" src="" alt="">
                <span id="jeopardyCoverPreviewName"></span>
                <button type="button" id="jeopardyChangeCoverBtn">Almashtirish</button>
                <button type="button" id="jeopardyRemoveCoverBtn">O‘chirish</button>
            </div>
        </div>
        <p id="jeopardyCoverError" data-builder-error hidden></p>
    </div>
    ${filler}
    <div class="builder-anchor" data-builder-field="language">
        <div data-builder-label><span id="jeopardyLanguageLabel">Til</span></div>
        <input type="hidden" id="jeopardyLanguage" name="language" value="uz">
        <div role="group" aria-labelledby="jeopardyLanguageLabel" data-builder-control><button type="button" id="languageUz">O‘zbek</button></div>
        <p id="jeopardyLanguageError" data-builder-error hidden></p>
    </div>
    <div class="builder-anchor" data-builder-field="subject" tabindex="-1">
        <label for="jeopardySubjectSelect" data-builder-label>Fan</label>
        <select id="jeopardySubjectSelect" name="subject_id" required data-builder-control><option value="">-</option></select>
        <p id="jeopardySubjectError" data-builder-error hidden></p>
    </div>
    <div class="builder-anchor" data-builder-field="visibility" role="group" aria-labelledby="jeopardyVisibilityLabel">
        <div id="jeopardyVisibilityLabel" data-builder-label>Ko‘rinish</div>
        <label data-visibility-card="private"><input type="radio" name="visibility" value="private" data-visibility-input${visibility === 'private' ? ' checked' : ''}> Shaxsiy</label>
        <label data-visibility-card="public"><input type="radio" name="visibility" value="public" data-visibility-input${visibility === 'public' ? ' checked' : ''}> Ommaviy</label>
        <p id="jeopardyVisibilityError" data-builder-error hidden></p>
    </div>
    <section>
        <div class="qb-head builder-anchor" data-builder-field="board" tabindex="-1">
            <h2 class="qb-title" data-builder-label>Doska</h2>
            <p id="jeopardyBoardError" data-builder-error hidden></p>
        </div>
        <div class="qb-toolbar"><button type="button" id="qbAddColumnBtn">+ kategoriya</button><button type="button" id="qbAddRowBtn">+ qator</button><button type="button" id="qbRemoveRowBtn">- qator</button></div>
        <div class="qb-board-shell"><div class="qb-board-scroll"><div id="qbBoard" class="qb-board"></div></div></div>
    </section>
    ${filler}
    <button id="jeopardyBuilderSubmitBtn" type="submit" ${buttonDisabled ? 'disabled ' : ''}aria-busy="false"><span data-submit-idle>Saqlash</span><span data-submit-busy hidden>Saqlanmoqda...</span></button>
    <div id="jeopardyBuilderSubmitFields"></div>
    <div id="qbModal" class="qb-modal" hidden>
        <div class="qb-modal-card" role="dialog" aria-modal="true" tabindex="-1">
            <button type="button" data-modal-close>x</button>
            <h3 id="qbModalTitle" data-add-title="Qo‘shish" data-edit-title="Tahrirlash">Qo‘shish</h3>
            <span id="qbModalCategory"></span><span id="qbModalPoints"></span>
            <div id="qbModalForm">
                <input type="hidden" id="qbModalQuestionId" value="">
                <input type="hidden" id="qbModalCellCategory" value="">
                <input type="hidden" id="qbModalCellPoints" value="">
                <input type="hidden" id="qbContentType" value="text">
                <button type="button" data-content-type="text">Matn</button><button type="button" data-content-type="image">Rasm</button>
                <div id="qbTextBlock"><textarea id="qbQuestionText" maxlength="2000"></textarea></div>
                <div id="qbImageBlock" style="display:none">
                    <div id="qbImagePreview" style="display:none"></div>
                    <button type="button" id="qbImageViewBtn" hidden>ko‘rish</button><button type="button" id="qbImageRemoveBtn" hidden>o‘chirish</button>
                    <button type="button" id="qbUploadBtn">yuklash</button>
                    <p id="qbImageStatus" hidden></p>
                    <input type="file" id="qbFileInput" style="display:none">
                    <input type="hidden" id="qbImageUrl" value="">
                    <input type="text" id="qbImageCaption" maxlength="255">
                </div>
                <textarea id="qbAnswerText" maxlength="2000"></textarea>
                <button type="button" id="qbDeleteQuestionBtn" style="display:none">o‘chirish</button>
                <button type="button" id="qbSaveQuestionBtn">Saqlash</button>
            </div>
        </div>
    </div>
    <div id="qbDialog" class="qb-modal" hidden>
        <div class="qb-modal-card" role="alertdialog" aria-modal="true" tabindex="-1">
            <h3 id="qbDialogTitle"></h3><p id="qbDialogMessage"></p>
            <button type="button" id="qbDialogCancel">Bekor</button><button type="button" id="qbDialogOk">OK</button>
        </div>
    </div>
</form>
</main>
<script>
window.QUIZ_BOARD_BOOT = ${JSON.stringify(boot)};
${TOAST_STORE}
</script>
<script src="/alpine.js"></script>
<script type="module" src="/resources/jeopardy/builder.js"></script>
</body></html>`;

async function openBuilder(page, { boot = bootWith(), html = {}, holdDrafts = false, coverUpload = null, blockBuilder = false, localDraft = null, serverDraft = null } = {}) {
    const posts = [];
    const drafts = [];
    const draftBodies = [];
    const heldDrafts = [];

    await page.addInitScript(() => {
        window.__scrolls = [];
        const nativeSubmit = HTMLFormElement.prototype.submit;
        HTMLFormElement.prototype.submit = function submit() {
            window.sessionStorage.setItem('nativeSubmits', String(Number(window.sessionStorage.getItem('nativeSubmits') || 0) + 1));

            return nativeSubmit.call(this);
        };
        const scrollIntoView = Element.prototype.scrollIntoView;
        Element.prototype.scrollIntoView = function scroll(options) {
            window.__scrolls.push(options && typeof options === 'object' ? { ...options, target: this.dataset?.builderField || this.id || '' } : options);

            return scrollIntoView.call(this, options);
        };
    });

    if (localDraft) {
        await page.addInitScript(([key, value]) => window.localStorage.setItem(key, value), [localDraft.key, JSON.stringify(localDraft.value)]);
    }

    await page.context().route(`${ORIGIN}/**`, async (route) => {
        const request = route.request();
        const { pathname } = new URL(request.url());

        if (pathname === '/builder') {
            return route.fulfill({ contentType: 'text/html', body: harnessHtml(boot, html) });
        }

        if (pathname === '/alpine.js') {
            return route.fulfill({ contentType: 'text/javascript', path: ALPINE_SCRIPT });
        }

        if (pathname === '/resources/jeopardy/builder.js' && blockBuilder) {
            return route.abort();
        }

        if (pathname.startsWith('/resources/') && (pathname.endsWith('.js') || pathname.endsWith('.css'))) {
            return route.fulfill({
                contentType: pathname.endsWith('.css') ? 'text/css' : 'text/javascript',
                path: path.join(RESOURCES, pathname.slice('/resources/'.length)),
            });
        }

        if (pathname === '/uz/games/drafts' && request.method() === 'GET' && serverDraft) {
            await new Promise((resolve) => setTimeout(resolve, serverDraft.delayMs));

            return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ data: { payload: serverDraft.payload } }) });
        }

        if (pathname === '/uz/games/drafts') {
            drafts.push(request.method());
            draftBodies.push(request.postData() || '');

            if (holdDrafts) {
                await new Promise((resolve) => heldDrafts.push(resolve));
            }

            return route.fulfill({ contentType: 'application/json', body: '{"data":null}' });
        }

        if (pathname === '/cover-upload' && coverUpload) {
            return coverUpload(route);
        }

        if (pathname === '/save') {
            posts.push(request.postData() || '');

            return route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>saved</title>' });
        }

        return route.fulfill({ status: 404, body: '' });
    });

    await page.goto(`${ORIGIN}/builder`);

    if (!blockBuilder) {
        await expect(page.locator('#qbBoard .qb-cell').first()).toBeVisible();
    }

    const releaseDrafts = () => heldDrafts.splice(0).forEach((resolve) => resolve());

    return { posts, drafts, draftBodies, releaseDrafts };
}

const save = (page) => page.locator('#jeopardyBuilderSubmitBtn');
const visibleToasts = (page) => page.evaluate(() => window.Alpine.store('toasts').items.filter((toast) => toast.visible).map((toast) => [toast.type, toast.message]));
const describedText = (locator) => locator.evaluate((element) => document.getElementById(element.getAttribute('aria-describedby') || '')?.textContent || '');

async function expectBelowHeader(page, locator) {
    const viewport = page.viewportSize();

    await expect.poll(async () => {
        const box = await locator.boundingBox();

        return box !== null && box.y >= HEADER_HEIGHT && box.y + box.height <= viewport.height;
    }).toBe(true);
}

test('the server-rendered Save stays disabled until the builder binds its submit, then it is enabled (BSV-01)', async ({ page }) => {
    await openBuilder(page, { blockBuilder: true });
    await page.waitForTimeout(500);
    await expect(save(page)).toBeDisabled();

    const other = await page.context().newPage();
    await openBuilder(other);
    await expect(save(other)).toBeEnabled();
    await expect(save(other)).toHaveAttribute('aria-disabled', 'false');
});

for (const viewport of [{ width: 1280, height: 800 }, { width: 360, height: 740 }]) {
    test(`a board with no subject posts nothing and marks the subject below the header at ${viewport.width} px (T-4, T-7)`, async ({ page }) => {
        await page.setViewportSize(viewport);
        const { posts } = await openBuilder(page, { boot: bootWith({ selectedSubjectId: '' }) });
        await expect(page.locator('#jeopardySubjectError')).toBeHidden();
        await expect(page.locator('[data-builder-field="subject"]')).not.toHaveAttribute('data-invalid', 'true');

        await save(page).click();

        const subject = page.locator('#jeopardySubjectSelect');
        await expect(subject).toBeFocused();
        await expect(subject).toHaveAttribute('aria-invalid', 'true');
        await expect(page.locator('[data-builder-field="subject"]')).toHaveAttribute('data-invalid', 'true');
        await expect(page.locator('#jeopardySubjectError')).toHaveText('Fanni tanlang.');
        expect(await describedText(subject)).toBe('Fanni tanlang.');
        expect(await visibleToasts(page)).toEqual([['warning', 'Fanni tanlang.']]);
        await expectBelowHeader(page, page.locator('[data-builder-field="subject"] [data-builder-label]'));
        expect(await page.evaluate(() => window.__scrolls.map((options) => options?.target))).toEqual(['subject']);
        await page.waitForTimeout(300);
        expect(posts).toEqual([]);
    });
}

test('repeated clicks walk title, subject and the first empty cell top to bottom, then post once (T-5)', async ({ page }) => {
    const questions = fullBoard().filter((question) => !(question.category === 'Geografiya' && question.points === 200));
    const { posts } = await openBuilder(page, { boot: bootWith({ selectedSubjectId: '', questions }), html: { title: '' } });

    await save(page).click();
    await expect(page.locator('#jeopardyTitle')).toBeFocused();
    await expect(page.locator('#jeopardyTitle')).toHaveAttribute('aria-invalid', 'true');
    await page.fill('#jeopardyTitle', 'Tarix doskasi');

    await save(page).click();
    await expect(page.locator('#jeopardySubjectSelect')).toBeFocused();
    await expect(page.locator('#jeopardyTitle')).not.toHaveAttribute('aria-invalid', 'true');
    await page.selectOption('#jeopardySubjectSelect', '1');

    await save(page).click();
    const emptyCell = page.locator('[data-slot="1:2"]');
    await expect(emptyCell).toBeFocused();
    await expect(emptyCell).toHaveAttribute('data-invalid', 'true');
    await expect(emptyCell).toHaveAttribute('aria-invalid', 'true');
    expect(await emptyCell.evaluate((element) => getComputedStyle(element).scrollMarginTop)).toBe(`${HEADER_HEIGHT + 16}px`);
    expect(await describedText(emptyCell)).toBe('Barcha kataklarni to‘ldiring.');
    await expect(page.locator('#jeopardyBoardError')).toHaveText('Barcha kataklarni to‘ldiring.');
    expect(await visibleToasts(page)).toEqual([['warning', 'Barcha kataklarni to‘ldiring.']]);
    expect(posts).toEqual([]);

    await emptyCell.click();
    await page.fill('#qbQuestionText', 'Poytaxt?');
    await page.fill('#qbAnswerText', 'Toshkent');
    await page.locator('#qbSaveQuestionBtn').click();
    await expect(page.locator('[data-slot="1:2"]')).toBeFocused();
    await expect(page.locator('[data-slot="1:2"]')).not.toHaveAttribute('data-invalid', 'true');

    await save(page).click();
    await expect.poll(() => posts.length).toBe(1);
    expect(posts[0]).toContain('name="title"\r\n\r\nTarix doskasi\r\n');
    expect(posts[0]).toMatch(/name="questions\[4\]\[answer\]"\r\n\r\nToshkent\r\n/);
});

test('an image question without media is revealed at its cell with the image message (BSV-13)', async ({ page }) => {
    const questions = fullBoard().map((question) => (question.category === 'Tarix' && question.points === 100
        ? { ...question, content_type: 'image', prompt: '' }
        : question));
    const { posts } = await openBuilder(page, { boot: bootWith({ questions }) });

    await save(page).click();

    const target = page.locator('[data-slot="0:1"]');
    await expect(target).toBeFocused();
    await expect(target).toHaveAttribute('data-invalid', 'true');
    expect(await describedText(target)).toBe('Rasm yuklang.');
    expect(await visibleToasts(page)).toEqual([['warning', 'Rasm yuklang.']]);
    expect(await target.evaluate((element) => getComputedStyle(element, '::after').borderTopColor)).toBe('rgb(254, 205, 202)');
    expect(posts).toEqual([]);
});

const RING_PROBE = () => {
    const rgb = (value) => (String(value).match(/\d+(\.\d+)?/g) || []).slice(0, 3).map(Number);
    const luminance = ([r, g, b]) => {
        const channel = (value) => {
            const c = value / 255;

            return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
    };
    const contrast = (a, b) => {
        const [high, low] = [luminance(a), luminance(b)].sort((x, y) => y - x);

        return Math.round(((high + 0.05) / (low + 0.05)) * 100) / 100;
    };
    const cell = document.querySelector('.qb-cell[data-invalid="true"]');
    const ring = getComputedStyle(cell, '::after');
    const color = rgb(ring.borderTopColor);
    const front = rgb(getComputedStyle(cell.querySelector('.qb-front')).backgroundColor);
    const back = rgb(getComputedStyle(cell.querySelector('.qb-back')).backgroundColor);
    const board = (getComputedStyle(document.querySelector('.qb-board-shell')).backgroundImage.match(/rgba?\([^)]*\)/g) || []).map(rgb);
    const selected = document.querySelector('.qb-header-cell.is-selected, .qb-cell.is-selected:not([data-invalid="true"])');
    const selectedColor = selected ? rgb(getComputedStyle(selected, selected.classList.contains('qb-cell') ? '::after' : null).borderTopColor) : null;

    return {
        color,
        width: ring.borderTopWidth,
        front: contrast(color, front),
        back: contrast(color, back),
        board: board.map((stop) => contrast(color, stop)),
        selected: selectedColor,
    };
};

test('the ring of a marked cell takes the error token and keeps at least 3:1 against every cell face and the board in light and dark (UI-05)', async ({ page }) => {
    const questions = fullBoard().map((question) => (question.category === 'Tarix' && question.points === 100 ? { ...question, answer: '' } : question));
    await openBuilder(page, { boot: bootWith({ questions }) });

    await save(page).click();
    await expect(page.locator('[data-slot="0:1"]')).toHaveAttribute('data-invalid', 'true');

    for (const theme of ['light', 'dark']) {
        await page.evaluate((dark) => document.documentElement.classList.toggle('dark', dark), theme === 'dark');
        const probe = await page.evaluate(RING_PROBE);
        const token = await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--color-error-200').trim());

        expect(probe.width).toBe('3px');
        expect(probe.front).toBeGreaterThanOrEqual(3);
        expect(probe.back).toBeGreaterThanOrEqual(3);
        expect(probe.board.length).toBe(2);
        probe.board.forEach((ratio) => expect(ratio).toBeGreaterThanOrEqual(3));
        expect(probe.selected).not.toBeNull();
        expect(probe.color).not.toEqual(probe.selected);
        expect(probe.color).toEqual([1, 3, 5].map((start) => parseInt(token.slice(start, start + 2), 16)));
    }

    await page.evaluate(() => document.documentElement.style.setProperty('--color-error-200', '#00ff00'));
    expect((await page.evaluate(RING_PROBE)).color).toEqual([0, 255, 0]);
});

test('categories above the maximum and a duplicate restored from old input are kept and flagged; nothing posts until they are fixed (T-17)', async ({ page }) => {
    const categories = ['Tarix', 'Geografiya', 'tarix', 'Fizika', 'Kimyo', 'Biologiya'];
    const { posts } = await openBuilder(page, { boot: bootWith({ categories: categories.slice(0, 5), questions: fullBoard(categories) }) });

    await expect(page.locator('.qb-header-cell')).toHaveCount(6);
    await expect(page.locator('.qb-category-input').nth(2)).toHaveValue('tarix');

    await save(page).click();
    const board = page.locator('[data-builder-field="board"]');
    await expect(board).toBeFocused();
    await expect(board).toHaveAttribute('data-invalid', 'true');
    expect(await describedText(board)).toBe('Ko‘pi bilan 5 kategoriya.');

    await page.locator('.qb-header-cell[data-index="5"] .qb-category-input').focus();
    await page.locator('.qb-header-cell[data-index="5"] [data-action="delete"]').click();
    await page.locator('#qbDialogOk').click();
    await expect(page.locator('.qb-header-cell')).toHaveCount(5);

    await save(page).click();
    const duplicate = page.locator('.qb-header-cell[data-index="2"] .qb-category-input');
    await expect(duplicate).toBeFocused();
    await expect(duplicate).toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator('.qb-header-cell[data-index="2"]')).toHaveAttribute('data-invalid', 'true');
    expect(await describedText(duplicate)).toBe('Bunday kategoriya bor.');
    expect(await duplicate.evaluate((element) => getComputedStyle(element).borderTopColor)).toBe('rgb(249, 112, 102)');
    expect(await page.locator('.qb-header-cell[data-index="2"]').evaluate((element) => getComputedStyle(element).scrollMarginTop)).toBe(`${HEADER_HEIGHT + 16}px`);

    expect(posts).toEqual([]);

    await duplicate.fill('Adabiyot');
    await duplicate.blur();
    await save(page).click();
    await expect.poll(() => posts.length).toBe(1);
});

test('renaming a category onto the name of another, in any case, is refused and keeps both columns with their questions (T-17)', async ({ page }) => {
    const { posts } = await openBuilder(page);
    const second = page.locator('.qb-header-cell[data-index="1"] .qb-category-input');

    await second.fill('tarix');
    await second.blur();

    await expect(page.locator('#qbDialog')).toBeVisible();
    await expect(page.locator('#qbDialogMessage')).toHaveText('Bunday kategoriya bor.');
    await page.locator('#qbDialogOk').click();

    await expect(page.locator('.qb-category-input').nth(0)).toHaveValue('Tarix');
    await expect(page.locator('.qb-category-input').nth(1)).toHaveValue('Geografiya');
    await expect(page.locator('[data-slot="0:1"]')).toHaveClass(/has-question/);
    await expect(page.locator('[data-slot="1:1"]')).toHaveClass(/has-question/);

    await save(page).click();
    await expect.poll(() => posts.length).toBe(1);
    expect(posts[0]).toContain('name="categories[1]"\r\n\r\nGeografiya\r\n');
});

test('a board booted above the plan cell maximum posts nothing and reveals the plan limit at the board (BSV-13)', async ({ page }) => {
    const { posts } = await openBuilder(page, { boot: bootWith({ maxCells: 6, labels: { ...LABELS, plan_limit_reached: 'Tarifingizda ko‘pi bilan :max ta savol.' } }) });

    await expect(page.locator('#qbBoard .qb-cell')).toHaveCount(9);
    await save(page).click();

    const board = page.locator('[data-builder-field="board"]');
    await expect(board).toBeFocused();
    await expect(board).toHaveAttribute('data-invalid', 'true');
    await expect(page.locator('#jeopardyBoardError')).toHaveText('Tarifingizda ko‘pi bilan 6 ta savol.');
    expect(await visibleToasts(page)).toEqual([['warning', 'Tarifingizda ko‘pi bilan 6 ta savol.']]);
    await page.waitForTimeout(300);
    expect(posts).toEqual([]);
});

test('before a grade is chosen the subject select offers no subject, not even the fallback, and keeps none restored (BSV-13)', async ({ page }) => {
    const subjects = [{ id: 1, name: 'Tarix', grade_ids: [6] }, { id: 'other', name: 'Boshqa', grade_id: null, grade_ids: [], is_fallback: true }];
    await openBuilder(page, { boot: bootWith({ selectedGradeIds: [], selectedSubjectId: 'other', subjects }), html: { grades: [] } });

    const subject = page.locator('#jeopardySubjectSelect');
    await expect(subject).toBeDisabled();
    await expect(subject.locator('option')).toHaveCount(1);
    await expect(subject).toHaveValue('');

    await page.locator('[data-grade-option][data-grade-id="6"]').click();
    await expect(subject).toBeEnabled();
    await expect(subject.locator('option')).toHaveCount(3);
});

test('a server error on visibility focuses the checked option, not the first one (BSV-07)', async ({ page }) => {
    await openBuilder(page, {
        boot: bootWith({ serverErrors: { visibility: ['Server rad etdi.'] }, rejectedSubmission: true }),
        html: { visibility: 'public' },
    });

    await expect(page.locator('input[value="public"]')).toBeChecked();
    await expect(page.locator('input[value="public"]')).toBeFocused();
    await expect(page.locator('[data-builder-field="visibility"]')).toHaveAttribute('data-invalid', 'true');
});

const exactDuplicateDraft = (categories) => ({
    v: 2,
    updatedAt: new Date().toISOString(),
    gameKey: 'jeopardy',
    title: 'Qoralama',
    description: 'Sinov uchun tayyorlangan qisqacha izoh.',
    language: 'uz',
    grade_ids: ['6'],
    subject_id: '1',
    visibility: 'private',
    rows: 3,
    pointStep: 100,
    categories,
    cover: {},
    questions: fullBoard([...new Set(categories)]),
});

const draftBoot = () => bootWith({ categories: [], questions: [], draftKey: 'edugames:builder:jeopardy:draft', restoreDraft: true });

test('an exact duplicate category restored from a draft keeps both columns, and renaming one leaves the other with its questions (T-17)', async ({ page }) => {
    const boot = draftBoot();
    const { posts } = await openBuilder(page, { boot, html: { title: '' }, localDraft: { key: boot.draftKey, value: exactDuplicateDraft(['Tarix', 'Tarix', 'Fizika']) } });

    await expect(page.locator('.qb-header-cell')).toHaveCount(3);
    await expect(page.locator('.qb-category-input').nth(1)).toHaveValue('Tarix');

    await save(page).click();
    const second = page.locator('.qb-header-cell[data-index="1"] .qb-category-input');
    await expect(second).toBeFocused();
    await expect(second).toHaveAttribute('aria-invalid', 'true');
    expect(await describedText(second)).toBe('Bunday kategoriya bor.');

    await second.fill('Adabiyot');
    await second.blur();
    await expect(page.locator('.qb-category-input').nth(0)).toHaveValue('Tarix');
    await expect(page.locator('.qb-category-input').nth(1)).toHaveValue('Adabiyot');
    await expect(page.locator('[data-slot="0:1"]')).toHaveClass(/has-question/);
    await expect(page.locator('[data-slot="1:1"]')).not.toHaveClass(/has-question/);

    await save(page).click();
    await expect(page.locator('[data-slot="1:1"]')).toBeFocused();
    expect(posts).toEqual([]);
});

test('removing one of two exactly duplicated columns keeps the other column and its questions (T-17)', async ({ page }) => {
    const boot = draftBoot();
    await openBuilder(page, { boot, html: { title: '' }, localDraft: { key: boot.draftKey, value: exactDuplicateDraft(['Tarix', 'Tarix', 'Fizika', 'Kimyo']) } });
    await expect(page.locator('.qb-header-cell')).toHaveCount(4);

    await page.locator('.qb-header-cell[data-index="1"] .qb-category-input').focus();
    await page.locator('.qb-header-cell[data-index="1"] [data-action="delete"]').click();
    await page.locator('#qbDialogOk').click();

    await expect(page.locator('.qb-header-cell')).toHaveCount(3);
    await expect(page.locator('.qb-category-input').nth(0)).toHaveValue('Tarix');
    await expect(page.locator('[data-slot="0:3"]')).toHaveClass(/has-question/);
});

test('a category name restored above 120 characters is kept and flagged instead of cut (T-17)', async ({ page }) => {
    const long = 'k'.repeat(125);
    const categories = ['Tarix', long, 'Matematika'];
    const { posts } = await openBuilder(page, { boot: bootWith({ categories, questions: fullBoard(categories) }) });

    await expect(page.locator('.qb-category-input').nth(1)).toHaveValue(long);
    await save(page).click();

    const header = page.locator('.qb-header-cell[data-index="1"] .qb-category-input');
    await expect(header).toBeFocused();
    expect(await describedText(header)).toBe('Kategoriya nomi 120 belgidan oshmasin.');
    expect(posts).toEqual([]);
});

test('an unchanged edit posts nothing and says there is nothing to save; one change posts once (T-9, BSV-06)', async ({ page }) => {
    const { posts } = await openBuilder(page, { boot: bootWith({ isEdit: true }) });

    await expect(save(page)).toBeEnabled();
    await save(page).click();
    await expect.poll(() => visibleToasts(page)).toEqual([['primary', 'Saqlash uchun o‘zgarish yo‘q.']]);
    await page.waitForTimeout(300);
    expect(posts).toEqual([]);
    await expect(save(page)).toBeEnabled();

    await page.fill('#jeopardyTitle', 'Jeopardy taxtasi (tahrir)');
    await save(page).click();
    await expect.poll(() => posts.length).toBe(1);
});

test('a rejected edit shown again with its old input counts as changed and posts on the next click (T-9, BSV-06)', async ({ page }) => {
    const { posts } = await openBuilder(page, { boot: bootWith({ isEdit: true, rejectedSubmission: true }) });

    await save(page).click();
    await expect.poll(() => posts.length).toBe(1);
});

test('a cover still uploading blocks the save with the uploading message at the cover (T-10)', async ({ page }) => {
    const { posts } = await openBuilder(page, { coverUpload: () => new Promise(() => {}) });

    await page.locator('#jeopardyCoverInput').setInputFiles({ name: 'muqova.png', mimeType: 'image/png', buffer: Buffer.from('png') });
    await save(page).click();

    await expect(page.locator('[data-builder-field="cover"]')).toHaveAttribute('data-invalid', 'true');
    await expect(page.locator('#jeopardyChangeCoverBtn')).toBeFocused();
    await expect(page.locator('#jeopardyCoverError')).toHaveText('Yuklanmoqda...');
    expect(await visibleToasts(page)).toEqual([['warning', 'Yuklanmoqda...']]);
    await expect(page.locator('#qbDialog')).toBeHidden();
    await page.waitForTimeout(300);
    expect(posts).toEqual([]);
});

test('a server error after a redirect back reveals its cell once and keeps blocking until that cell changes (T-11, BSV-07)', async ({ page }) => {
    const questions = fullBoard();
    const { posts } = await openBuilder(page, {
        boot: bootWith({
            questions,
            serverErrors: { 'questions.4.answer': ['Javob juda uzun.'], 'mystery_key': ['Noma‘lum xato.'] },
            postedQuestionSlots: questions.map((question) => ({ category: question.category, points: question.points })),
            rejectedSubmission: true,
        }),
    });

    const target = page.locator('[data-slot="1:2"]');
    await expect(target).toBeFocused();
    await expect(target).toHaveAttribute('data-invalid', 'true');
    expect(await describedText(target)).toBe('Javob juda uzun.');
    expect(await visibleToasts(page)).toEqual([['warning', 'Javob juda uzun.']]);

    await save(page).click();
    await page.waitForTimeout(300);
    expect(posts).toEqual([]);

    await target.click();
    await page.fill('#qbAnswerText', 'Qisqa javob');
    await page.locator('#qbSaveQuestionBtn').click();
    await save(page).click();
    await expect.poll(() => posts.length).toBe(1);
});

test('Enter in the title or a category name does not submit the board (T-13)', async ({ page }) => {
    const { posts } = await openBuilder(page);

    await page.locator('#jeopardyTitle').focus();
    await page.keyboard.press('Enter');
    await page.waitForTimeout(300);
    expect(posts).toEqual([]);
    await expect(page.locator('#jeopardyTitle')).toBeFocused();

    await page.locator('.qb-category-input').first().focus();
    await page.keyboard.press('Enter');
    await page.waitForTimeout(300);

    expect(posts).toEqual([]);
    expect(await page.evaluate(() => Number(window.sessionStorage.getItem('nativeSubmits') || 0))).toBe(0);
});

test('a blocked click keeps the draft autosave running (T-15)', async ({ page }) => {
    const { drafts, draftBodies } = await openBuilder(page, {
        boot: bootWith({ selectedSubjectId: '', draftKey: 'edugames:builder:jeopardy:draft', draftSyncUrl: `${ORIGIN}/uz/games/drafts`, draftServerDebounceMs: 1000 }),
    });

    await save(page).click();
    await expect(page.locator('#jeopardySubjectSelect')).toBeFocused();
    await page.fill('#jeopardyTitle', 't'.repeat(140));

    await expect.poll(() => drafts.filter((method) => method === 'PUT').length, { timeout: 4000 }).toBe(1);
    expect(JSON.parse(draftBodies[0]).payload.title).toBe('t'.repeat(140));
});

test('a field emptied while the save waits for a draft write stops the post and is revealed; a valid edit is posted once (T-16, BSV-04b)', async ({ page }) => {
    const boot = bootWith({ draftKey: 'edugames:builder:jeopardy:draft', draftSyncUrl: `${ORIGIN}/uz/games/drafts`, draftServerDebounceMs: 1000 });
    const { posts, drafts, releaseDrafts } = await openBuilder(page, { boot, holdDrafts: true });

    await page.fill('#jeopardyTitle', 'Jeopardy taxtasi 2');
    await expect.poll(() => drafts.length, { timeout: 4000 }).toBe(1);
    await save(page).click();
    await expect(save(page)).toBeDisabled();
    await page.fill('#jeopardyTitle', '');
    releaseDrafts();

    await expect(page.locator('#jeopardyTitle')).toBeFocused();
    await expect(page.locator('#jeopardyTitle')).toHaveAttribute('aria-invalid', 'true');
    await expect(save(page)).toBeEnabled();
    await page.waitForTimeout(300);
    expect(posts).toEqual([]);

    const before = drafts.length;
    await page.fill('#jeopardyTitle', 'Jeopardy taxtasi 3');
    await expect.poll(() => drafts.length, { timeout: 4000 }).toBeGreaterThan(before);
    await save(page).click();
    await expect(save(page)).toBeDisabled();
    await page.fill('#jeopardyTitle', 'Jeopardy taxtasi 4');
    releaseDrafts();

    await expect.poll(() => posts.length).toBe(1);
    expect(posts[0]).toContain('name="title"\r\n\r\nJeopardy taxtasi 4\r\n');
    expect(await page.evaluate(() => Number(window.sessionStorage.getItem('nativeSubmits') || 0))).toBe(1);
});

test('a reveal scrolls smoothly, and instantly under reduced motion (T-8)', async ({ browser }) => {
    for (const [reducedMotion, behavior] of [['no-preference', 'smooth'], ['reduce', 'instant']]) {
        const context = await browser.newContext({ reducedMotion });
        const page = await context.newPage();
        await openBuilder(page, { boot: bootWith({ selectedSubjectId: '' }) });

        await save(page).click();
        await expect(page.locator('#jeopardySubjectSelect')).toBeFocused();
        expect(await page.evaluate(() => window.__scrolls.map((options) => options?.behavior))).toEqual([behavior]);
        await context.close();
    }
});

test('a valid new board posts on the first click with nothing edited: the no-changes rule is for edits only (BSV-06)', async ({ page }) => {
    const { posts } = await openBuilder(page);

    await save(page).click();
    await expect.poll(() => posts.length).toBe(1);
});

test('an edit changed and changed back still posts, as the dirty edit did before (BSV-06)', async ({ page }) => {
    const { posts } = await openBuilder(page, { boot: bootWith({ isEdit: true }) });

    await page.fill('#jeopardyTitle', 'Boshqa nom');
    await page.fill('#jeopardyTitle', 'Jeopardy taxtasi');
    await save(page).click();
    await expect.poll(() => posts.length).toBe(1);
});

test('a deselected grade is not replaced by the grade the page loaded with: the grade group is revealed (BSV-13)', async ({ page }) => {
    const { posts } = await openBuilder(page);

    await page.locator('[data-grade-id="6"]').click();
    await save(page).click();

    const group = page.locator('[data-builder-field="grade"]');
    await expect(page.locator('[data-grade-id="6"]')).toBeFocused();
    await expect(group).toHaveAttribute('data-invalid', 'true');
    await expect(group).toHaveAttribute('aria-describedby', 'jeopardyGradeError');
    await expect(group).not.toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator('#jeopardyGradeError')).toHaveText('Sinfni tanlang.');
    expect(posts).toEqual([]);
});

test('a description restored above 300 characters and a language outside the configured codes are each revealed at their field', async ({ page }) => {
    await openBuilder(page);
    await page.evaluate(() => {
        document.getElementById('jeopardyDescription').value = 'd'.repeat(301);
        document.getElementById('jeopardyLanguage').value = 'xx';
    });

    await save(page).click();
    await expect(page.locator('#jeopardyDescription')).toBeFocused();
    await expect(page.locator('#jeopardyDescription')).toHaveAttribute('aria-invalid', 'true');
    expect(await describedText(page.locator('#jeopardyDescription'))).toBe('Tavsif 300 belgidan oshmasin.');

    await page.fill('#jeopardyDescription', 'Qisqa, ammo yangi chegaradan uzun izoh.');
    await save(page).click();
    await expect(page.locator('#languageUz')).toBeFocused();
    await expect(page.locator('[data-builder-field="language"] [data-builder-control]')).toHaveAttribute('aria-describedby', 'jeopardyLanguageError');
    await expect(page.locator('[data-builder-field="language"] [data-builder-control]')).not.toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator('#jeopardyLanguageError')).toHaveText('Tilni tanlang.');
});

for (const [key, act, focus, extra = {}] of [
    ['title', (page) => page.fill('#jeopardyTitle', 'Yangi nom'), '#jeopardyTitle'],
    ['description', (page) => page.fill('#jeopardyDescription', 'Yangi tavsif: yangi chegaradan uzun.'), '#jeopardyDescription'],
    ['subject_id', (page) => page.selectOption('#jeopardySubjectSelect', '3'), '#jeopardySubjectSelect'],
    ['subject_id', (page) => page.selectOption('#jeopardySubjectSelect', ''), '#jeopardySubjectSelect', { expectPost: false, title: 'emptied' }],
    ['grade_ids', (page) => page.locator('[data-grade-id="7"]').click(), '[data-grade-id="6"]'],
    ['language', (page) => page.evaluate(() => {
        const input = document.getElementById('jeopardyLanguage');
        input.value = 'ru';
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }), '#languageUz'],
    ['cover_image', (page) => page.locator('#jeopardyCoverInput').setInputFiles({ name: 'muqova.png', mimeType: 'image/png', buffer: Buffer.from('png') }), '#jeopardyChooseCoverBtn', { coverUpload: true }],
    ['categories', async (page) => {
        await page.locator('.qb-header-cell[data-index="3"] .qb-category-input').focus();
        await page.locator('.qb-header-cell[data-index="3"] [data-action="delete"]').click();
        await page.locator('#qbDialogOk').click();
    }, '[data-builder-field="board"]', { categories: ['Tarix', 'Geografiya', 'Matematika', 'Fizika'] }],
    ['visibility', (page) => page.locator('input[value="public"]').check(), 'input[value="private"]'],
    ['categories.1', async (page) => {
        await page.locator('.qb-header-cell[data-index="1"] .qb-category-input').fill('Adabiyot');
        await page.locator('.qb-header-cell[data-index="1"] .qb-category-input').blur();
    }, '.qb-header-cell[data-index="1"] .qb-category-input'],
]) {
    test(`a server error on ${key}${extra.title ? ` (${extra.title})` : ''} is revealed on load and blocks until that field changes (BSV-07)`, async ({ page }) => {
        const categories = extra.categories || CATEGORIES;
        const { posts } = await openBuilder(page, {
            boot: bootWith({ categories, questions: fullBoard(categories), serverErrors: { [key]: ['Server rad etdi.'] }, rejectedSubmission: true }),
            coverUpload: extra.coverUpload
                ? (route) => route.fulfill({ contentType: 'application/json', body: JSON.stringify({ data: { media_uuid: '9f0c2a1e-5b6d-4c3a-8e7f-1a2b3c4d5e6f', preview_url: '/cover.png', original_name: 'muqova.png' } }) })
                : null,
        });

        await expect(page.locator(focus)).toBeFocused();
        expect(await visibleToasts(page)).toEqual([['warning', 'Server rad etdi.']]);
        await save(page).click();
        await page.waitForTimeout(300);
        expect(posts).toEqual([]);

        await act(page);
        await save(page).click();

        if (extra.expectPost === false) {
            await expect(page.locator('#jeopardySubjectError')).toHaveText('Fanni tanlang.');
            expect(await visibleToasts(page)).toEqual([['warning', 'Fanni tanlang.']]);
            expect(posts).toEqual([]);

            return;
        }

        await expect.poll(() => posts.length).toBe(1);
    });
}

test('a click with an error while a draft write is in flight reveals at once, without holding the save (BSV-04b)', async ({ page }) => {
    const boot = bootWith({ selectedSubjectId: '', draftKey: 'edugames:builder:jeopardy:draft', draftSyncUrl: `${ORIGIN}/uz/games/drafts`, draftServerDebounceMs: 1000 });
    const { drafts, releaseDrafts } = await openBuilder(page, { boot, holdDrafts: true });

    await page.fill('#jeopardyTitle', 'Jeopardy taxtasi 2');
    await expect.poll(() => drafts.length, { timeout: 4000 }).toBe(1);
    await save(page).click();

    await expect(page.locator('#jeopardySubjectSelect')).toBeFocused({ timeout: 1000 });
    await expect(save(page)).toBeEnabled();
    await expect(save(page)).toHaveAttribute('aria-busy', 'false');
    releaseDrafts();
});

test('a page rejected only for a key the builder cannot map still shows the client errors inline on load (BSV-07)', async ({ page }) => {
    await openBuilder(page, { boot: bootWith({ selectedSubjectId: '', serverErrors: { mystery_key: ['Noma\u2018lum xato.'] }, rejectedSubmission: true }) });

    await expect(page.locator('#jeopardySubjectError')).toHaveText('Fanni tanlang.');
    await expect(page.locator('#jeopardySubjectSelect')).toBeFocused();
});

test('a revealed cell keeps focus when a late server draft re-renders the board (BSV-04 step 6)', async ({ page }) => {
    const questions = fullBoard().filter((question) => !(question.category === 'Geografiya' && question.points === 200));
    const payload = {
        v: 2,
        updatedAt: new Date().toISOString(),
        gameKey: 'jeopardy',
        title: 'Serverdagi nom',
        language: 'uz',
        grade_ids: ['6'],
        subject_id: '1',
        visibility: 'private',
        rows: 3,
        pointStep: 100,
        categories: CATEGORIES,
        cover: {},
        questions,
    };
    await openBuilder(page, {
        boot: bootWith({ isEdit: true, allowDraftRestoreOnSeed: true, restoreDraft: true, draftKey: 'edugames:builder:jeopardy:edit', draftLoadUrl: `${ORIGIN}/uz/games/drafts`, questions }),
        serverDraft: { payload, delayMs: 1500 },
    });

    await save(page).click();
    await expect(page.locator('[data-slot="1:2"]')).toBeFocused();
    await expect(page.locator('#jeopardyTitle')).toHaveValue('Serverdagi nom', { timeout: 4000 });

    await expect(page.locator('[data-slot="1:2"]')).toBeFocused();
    await expect(page.locator('[data-slot="1:2"]')).toHaveAttribute('data-invalid', 'true');
});

test('a local draft with more categories than the maximum restores every column and flags the board (T-17)', async ({ page }) => {
    const boot = draftBoot();
    const categories = ['Tarix', 'Geografiya', 'Matematika', 'Fizika', 'Kimyo', 'Biologiya'];
    const { posts } = await openBuilder(page, { boot, html: { title: '' }, localDraft: { key: boot.draftKey, value: exactDuplicateDraft(categories) } });

    await expect(page.locator('.qb-header-cell')).toHaveCount(6);
    await save(page).click();
    await expect(page.locator('[data-builder-field="board"]')).toBeFocused();
    expect(await describedText(page.locator('[data-builder-field="board"]'))).toBe('Ko\u2018pi bilan 5 kategoriya.');
    expect(posts).toEqual([]);
});

test('the question dialog does not take focus back from a field already reached (T-6)', async ({ page }) => {
    await openBuilder(page, { boot: bootWith({ questions: fullBoard() }) });

    // Open the dialog and reach the answer field in the same task, which is the window the dialog's
    // own focus frame used to redirect typing into the question field.
    await page.evaluate(() => {
        document.querySelector('[data-slot="1:2"]').click();
        document.getElementById('qbAnswerText').focus();
    });

    await expect(page.locator('#qbAnswerText')).toBeFocused();
    await page.waitForTimeout(120);

    await expect(page.locator('#qbAnswerText'), 'the dialog stole focus after it was already inside').toBeFocused();
});

test('the question dialog still takes focus when the operator has not reached it (T-7)', async ({ page }) => {
    await openBuilder(page, { boot: bootWith({ questions: fullBoard() }) });

    await page.locator('[data-slot="1:2"]').click();

    await expect(page.locator('#qbQuestionText')).toBeFocused();
});

test('a double click on a changed edit posts once, also while the save waits for a draft write', async ({ page }) => {
    const { posts, drafts, releaseDrafts } = await openBuilder(page, { boot: bootWith({ isEdit: true, draftKey: 'edugames:builder:jeopardy:double', draftSyncUrl: `${ORIGIN}/uz/games/drafts`, draftServerDebounceMs: 1000 }), holdDrafts: true });

    await page.fill('#jeopardyTitle', 'Jeopardy taxtasi (tahrir)');
    await expect.poll(() => drafts.length, { timeout: 8000 }).toBe(1);
    await save(page).dblclick({ force: true });
    await page.evaluate(() => document.querySelector('#jeopardyBuilderForm').requestSubmit());
    expect(posts).toEqual([]);
    releaseDrafts();

    await expect.poll(() => posts.length, { timeout: 5000 }).toBe(1);
    await page.waitForTimeout(300);
    expect(posts.length).toBe(1);
    expect(await page.evaluate(() => sessionStorage.getItem('nativeSubmits'))).toBe('1');
});

const editFields = (notice = '') => `<input type="hidden" name="revision" value="stored-now" autocomplete="off"><input type="hidden" name="draft_revision" value="opened" autocomplete="off">${notice}`;
const versionsOf = (page) => page.evaluate(() => ['revision', 'draft_revision'].map((name) => document.querySelector(`#jeopardyBuilderForm [name="${name}"]`).value));
const versionedBoot = (overrides = {}) => bootWith({ isEdit: true, contentSetUuid: 'set-uuid', allowDraftRestoreOnSeed: true, draftKey: 'edugames:builder:jeopardy:versions', draftSyncUrl: `${ORIGIN}/uz/games/drafts`, revision: 'stored-now', draftRevision: 'stored-now', ...overrides });
const localVersion = (page) => page.evaluate(() => JSON.parse(localStorage.getItem('edugames:builder:jeopardy:versions') || 'null'));

for (const [written, draft, expected] of [['with the version it was made from', { revision: 'opened' }, 'opened'], ['before versions were kept', {}, '']]) {
    test(`a draft written ${written} puts that into the form over a newer board`, async ({ page }) => {
        const boot = versionedBoot({ restoreDraft: true });
        await openBuilder(page, { boot, html: { editing: editFields() }, localDraft: { key: boot.draftKey, value: { ...exactDuplicateDraft(CATEGORIES), ...draft } } });

        await expect(page.locator('#jeopardyTitle')).toHaveValue('Qoralama');
        expect(await versionsOf(page)).toEqual([expected, expected]);
    });
}

test('a refused board shows its notice first, posts on the next click and keeps the old version in the draft', async ({ page }) => {
    const boot = versionedBoot({ draftRevision: 'opened', rejectedSubmission: true, serverErrors: { revision: ['Changed.'] } });
    const { posts } = await openBuilder(page, { boot, html: { editing: editFields('<div data-builder-summary role="alert" tabindex="-1">Changed.</div>') } });

    await expect(page.locator('[data-builder-summary]')).toBeFocused();
    await expectBelowHeader(page, page.locator('[data-builder-summary]'));
    await page.fill('#jeopardyTitle', 'Rad etilgandan keyin');
    await expect.poll(async () => (await localVersion(page))?.revision).toBe('opened');

    await save(page).click();
    await expect.poll(() => posts.length).toBe(1);
    expect(posts[0]).toMatch(/name="revision"\r\n\r\nstored-now\r\n/);
});

test('the saved version writes no draft until something is typed there', async ({ page }) => {
    const { drafts } = await openBuilder(page, { boot: versionedBoot({ savedVersion: true }), html: { editing: editFields() } });
    await page.evaluate(() => {
        document.querySelector('#jeopardyTitle').value = 'Differs from the snapshot';
        Object.defineProperty(document, 'visibilityState', { value: 'hidden', configurable: true });
        document.dispatchEvent(new Event('visibilitychange'));
        window.dispatchEvent(new Event('pagehide'));
    });
    await page.waitForTimeout(600);
    expect([drafts, await localVersion(page)]).toEqual([[], null]);

    await page.fill('#jeopardyTitle', 'Saqlangan nusxada yozilgan');
    await expect.poll(async () => (await localVersion(page))?.revision).toBe('stored-now');
});

test('a save pressed while a category is being renamed waits and posts the version the rename wrote', async ({ page }) => {
    const renames = [];
    await page.route(`${ORIGIN}/rename`, (route) => { renames.push(route); });
    const { posts } = await openBuilder(page, { boot: versionedBoot({ draftSyncUrl: '', urls: { coverUpload: '/cover-upload', renameCategory: `${ORIGIN}/rename` } }), html: { editing: editFields() } });

    const name = page.locator('#qbBoard input').first();
    await name.fill('Yangi nom');
    await name.press('Enter');
    await expect.poll(() => renames.length).toBe(1);
    await page.fill('#jeopardyTitle', 'Nom almashayotganda yozilgan');
    await save(page).click();
    await page.waitForTimeout(400);
    expect(posts).toEqual([]);

    await renames[0].fulfill({ contentType: 'application/json', body: JSON.stringify({ data: { categories: ['Yangi nom', ...CATEGORIES.slice(1)], revision: 'renamed' } }) });
    await expect.poll(() => posts.length).toBe(1);
    expect(posts[0]).toMatch(/name="revision"\r\n\r\nrenamed\r\n/);
});

test('Back gives the typed board again from its draft, with the version it was opened with', async ({ page }) => {
    const boot = (title, revision) => [versionedBoot({ restoreDraft: true, revision, draftRevision: revision }), { title, editing: editFields().replaceAll(/value="(?:stored-now|opened)"/g, `value="${revision}"`) }];
    const [opened, html] = boot('Saqlangan taxta', 'opened');
    await openBuilder(page, { boot: opened, html });
    await page.fill('#jeopardyTitle', 'Yozilgan taxta');
    await page.goto(`${ORIGIN}/elsewhere`);

    await page.route(`${ORIGIN}/builder`, (route) => route.fulfill({ contentType: 'text/html', body: harnessHtml(...boot('Boshqa oynada saqlangan', 'moved')) }));
    await page.goBack();

    await expect(page.locator('#jeopardyTitle')).toHaveValue('Yozilgan taxta');
    expect(await versionsOf(page)).toEqual(['opened', 'opened']);
});
