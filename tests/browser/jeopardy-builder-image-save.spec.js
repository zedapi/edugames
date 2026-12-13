import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const RESOURCES = path.resolve(HERE, '../../resources');
const ORIGIN = 'https://jeopardy-builder-harness.test';
const CATEGORIES = ['Tarix', 'Geografiya', 'Matematika'];
const MEDIA_UUID = '9f0c2a1e-5b6d-4c3a-8e7f-1a2b3c4d5e6f';

const textQuestion = (category, points, id) => ({
    persistedId: id ? String(id) : '',
    category,
    points,
    content_type: 'text',
    prompt: `${category} ${points}`,
    caption: '',
    answer: `Javob ${category} ${points}`,
    existing_media_uuid: '',
    temp_image_uuid: '',
    remove_image: false,
});

const imageQuestion = (media) => ({
    ...textQuestion('Tarix', 100, media.existing ? 1 : 0),
    content_type: 'image',
    prompt: media.existing ? '' : `/media/${MEDIA_UUID}.png`,
    caption: 'Rasm izohi',
    imageName: 'savol.png',
    imagePreviewUrl: `/media/${MEDIA_UUID}.png`,
    existing_media_uuid: media.existing ? MEDIA_UUID : '',
    temp_image_uuid: media.temp ? MEDIA_UUID : '',
});

const board = (media) => CATEGORIES.flatMap((category, column) => [100, 200, 300].map((points, row) => (
    column === 0 && row === 0 ? imageQuestion(media) : textQuestion(category, points, media.existing ? 10 + column * 3 + row : 0)
)));

const harnessHtml = (boot) => `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><title>jeopardy builder harness</title></head>
<body>
<form id="jeopardyBuilderForm" method="POST" action="/save">
    <input id="jeopardyTitle" name="title" value="Jeopardy taxtasi" required>
    <textarea id="jeopardyDescription" name="description">Sinov uchun tayyorlangan qisqacha izoh.</textarea>
    <input type="hidden" id="jeopardyLanguage" name="language" value="uz">
    <input type="hidden" id="jeopardyGradeSelect" name="grade_id" value="6">
    <div id="jeopardyGradeFields"><input type="hidden" name="grade_ids[]" value="6"></div>
    <select id="jeopardySubjectSelect" name="subject_id"><option value="">-</option><option value="1" selected>Tarix</option></select>
    <label data-visibility-card="private"><input type="radio" name="visibility" value="private" data-visibility-input checked></label>
    <div id="qbBoard"></div>
    <div id="jeopardyBuilderSubmitFields"></div>
    <button id="jeopardyBuilderSubmitBtn" type="submit" disabled aria-busy="false"><span data-submit-idle>Saqlash</span><span data-submit-busy hidden>Saqlanmoqda...</span></button>
</form>
<script>window.QUIZ_BOARD_BOOT = ${JSON.stringify(boot)};</script>
<script type="module" src="/resources/jeopardy/builder.js"></script>
</body></html>`;

const bootFor = (media) => ({
    gameKey: 'jeopardy',
    isEdit: Boolean(media.existing),
    categories: CATEGORIES,
    questions: board(media),
    minCategories: 3,
    maxCategories: 5,
    minRows: 3,
    rows: 3,
    maxRows: 6,
    maxCells: 12,
    pointStep: 100,
    csrfToken: 'harness-token',
    draftKey: '',
    restoreDraft: false,
    selectedGradeIds: ['6'],
    selectedSubjectId: '1',
    subjects: [{ id: 1, name: 'Tarix', grade_id: null, grade_ids: [6] }],
    labels: {},
    urls: {},
});

async function openBuilder(page, media) {
    await page.route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/builder') {
            return route.fulfill({ contentType: 'text/html', body: harnessHtml(bootFor(media)) });
        }

        if (pathname.startsWith('/resources/') && pathname.endsWith('.js')) {
            return route.fulfill({ contentType: 'text/javascript', path: path.join(RESOURCES, pathname.slice('/resources/'.length)) });
        }

        return route.fulfill({ contentType: 'application/json', body: '{}' });
    });

    await page.goto(`${ORIGIN}/builder`);
    await expect(page.locator('#qbBoard .qb-cell')).toHaveCount(9);
}

test.describe('jeopardy builder saves a board holding an image question (server rule: an image question needs a temp or an existing media)', () => {
    test('an edited board whose image question carries only its stored media posts nothing while unchanged, and posts after one change', async ({ page }) => {
        const posts = [];
        page.on('request', (request) => {
            if (new URL(request.url()).pathname === '/save') {
                posts.push(request.postData() || '');
            }
        });
        await openBuilder(page, { existing: true });

        await expect(page.locator('#jeopardyBuilderSubmitBtn')).toBeEnabled();
        await page.locator('#jeopardyBuilderSubmitBtn').click();
        await page.waitForTimeout(300);
        expect(posts).toEqual([]);

        await page.locator('#jeopardyTitle').fill('Jeopardy taxtasi (tahrir)');
        await page.locator('#jeopardyBuilderSubmitBtn').click();
        await expect.poll(() => posts.length).toBe(1);
        expect(new URLSearchParams(posts[0]).get('questions[0][existing_media_uuid]')).toBe(MEDIA_UUID);
    });

    test('a new board whose image question carries a freshly uploaded media can be saved', async ({ page }) => {
        await openBuilder(page, { temp: true });

        await expect(page.locator('#jeopardyBuilderSubmitBtn')).toBeEnabled();
    });

    test('an image question left without any media keeps Save enabled after init, and a click reveals that cell instead of posting', async ({ page }) => {
        const posts = [];
        page.on('request', (request) => {
            if (new URL(request.url()).pathname === '/save') {
                posts.push(request.method());
            }
        });
        await openBuilder(page, {});

        await expect(page.locator('#jeopardyBuilderSubmitBtn')).toBeEnabled();
        await page.locator('#jeopardyBuilderSubmitBtn').click();

        await expect(page.locator('[data-slot="0:1"]')).toBeFocused();
        await expect(page.locator('[data-slot="0:1"]')).toHaveAttribute('data-invalid', 'true');
        await page.waitForTimeout(300);
        expect(posts).toEqual([]);
    });
});

test('a saved board sends no draft write after the save starts, neither from the pending autosave nor from hiding the page', async ({ page }) => {
    const draftWrites = [];
    let saveStarted = false;
    let releaseSave;
    const saveHeld = new Promise((resolve) => { releaseSave = resolve; });
    const boot = {
        ...bootFor({ temp: true }),
        draftKey: 'edugames:builder:jeopardy:draft',
        draftSyncUrl: `${ORIGIN}/uz/games/drafts`,
        draftServerDebounceMs: 1000,
    };

    await page.route(`${ORIGIN}/**`, async (route) => {
        const request = route.request();
        const { pathname } = new URL(request.url());

        if (pathname === '/builder') {
            return route.fulfill({ contentType: 'text/html', body: harnessHtml(boot) });
        }

        if (pathname.startsWith('/resources/') && pathname.endsWith('.js')) {
            return route.fulfill({ contentType: 'text/javascript', path: path.join(RESOURCES, pathname.slice('/resources/'.length)) });
        }

        if (pathname === '/uz/games/drafts' && request.method() === 'PUT') {
            draftWrites.push({ afterSave: saveStarted });
        }

        if (pathname === '/save') {
            saveStarted = true;
            await saveHeld;

            return route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>saved</title>' });
        }

        return route.fulfill({ contentType: 'application/json', body: '{}' });
    });

    await page.goto(`${ORIGIN}/builder`);
    await expect(page.locator('#jeopardyBuilderSubmitBtn')).toBeEnabled();
    await page.locator('#jeopardyTitle').fill('Jeopardy taxtasi (yangi)');
    await page.waitForTimeout(500);
    await page.evaluate(() => {
        document.getElementById('jeopardyBuilderForm').addEventListener('submit', () => window.setTimeout(() => {
            Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'hidden' });
            document.dispatchEvent(new Event('visibilitychange'));
            window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: false }));
        }, 200));
    });

    await page.locator('#jeopardyBuilderSubmitBtn').click({ noWaitAfter: true });
    await expect.poll(() => saveStarted).toBe(true);
    await page.waitForTimeout(1500);
    releaseSave();
    await page.waitForURL(`${ORIGIN}/save`);

    expect(draftWrites).toEqual([]);
});

async function openDraftingBuilder(page, { answerDraft, saveDelayMs = 0 }) {
    const log = [];
    const boot = {
        ...bootFor({ temp: true }),
        draftKey: 'edugames:builder:jeopardy:draft',
        draftSyncUrl: `${ORIGIN}/uz/games/drafts`,
        draftServerDebounceMs: 1000,
    };

    await page.route(`${ORIGIN}/**`, async (route) => {
        const request = route.request();
        const { pathname } = new URL(request.url());

        if (pathname === '/builder') {
            return route.fulfill({ contentType: 'text/html', body: harnessHtml(boot) });
        }

        if (pathname.startsWith('/resources/') && pathname.endsWith('.js')) {
            return route.fulfill({ contentType: 'text/javascript', path: path.join(RESOURCES, pathname.slice('/resources/'.length)) });
        }

        if (pathname === '/uz/games/drafts' && request.method() === 'PUT') {
            log.push({ event: 'draft-received', at: Date.now() });
            await answerDraft();
            log.push({ event: 'draft-answered', at: Date.now() });

            return route.fulfill({ contentType: 'application/json', body: '{}' });
        }

        if (pathname === '/save') {
            log.push({ event: 'save-received', at: Date.now(), method: request.method() });
            await new Promise((resolve) => { setTimeout(resolve, saveDelayMs); });

            return route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>saved</title>' });
        }

        return route.fulfill({ contentType: 'application/json', body: '{}' });
    });

    await page.goto(`${ORIGIN}/builder`);
    await expect(page.locator('#jeopardyBuilderSubmitBtn')).toBeEnabled();
    await page.locator('#jeopardyTitle').fill('Jeopardy taxtasi (yangi)');
    await expect.poll(() => log.map((entry) => entry.event)).toEqual(['draft-received']);

    return log;
}

test('a save clicked while a draft write is in flight is sent only after that write is answered, so the store clear cannot be overtaken by it (UI-03)', async ({ page }) => {
    let answerDraft;
    const draftAnswered = new Promise((resolve) => { answerDraft = resolve; });
    const log = await openDraftingBuilder(page, { answerDraft: () => draftAnswered });

    await page.locator('#jeopardyBuilderSubmitBtn').click({ noWaitAfter: true });
    await page.waitForTimeout(1200);
    expect(log.map((entry) => entry.event)).toEqual(['draft-received']);
    await expect(page.locator('#jeopardyBuilderSubmitBtn')).toBeDisabled();
    await page.evaluate(() => document.getElementById('jeopardyBuilderForm').requestSubmit());

    answerDraft();
    await page.waitForURL(`${ORIGIN}/save`);
    await page.waitForTimeout(300);

    expect(log.map((entry) => entry.event)).toEqual(['draft-received', 'draft-answered', 'save-received']);
    expect(log[2].method).toBe('POST');
});

test('a draft write that never answers holds the save for at most the 3 s bounded wait, and a second submit meanwhile sends no second save (UI-03)', async ({ page }) => {
    const log = await openDraftingBuilder(page, { answerDraft: () => new Promise(() => {}), saveDelayMs: 2500 });

    const clickedAt = Date.now();
    await page.locator('#jeopardyBuilderSubmitBtn').click({ noWaitAfter: true });
    await page.waitForTimeout(1500);
    await page.evaluate(() => document.getElementById('jeopardyBuilderForm').requestSubmit());
    await expect.poll(() => page.url(), { timeout: 9000 }).toBe(`${ORIGIN}/save`);
    await page.waitForTimeout(500);

    const save = log.find((entry) => entry.event === 'save-received');
    expect(log.map((entry) => entry.event)).toEqual(['draft-received', 'save-received']);
    expect(save.at - clickedAt).toBeGreaterThanOrEqual(2500);
    expect(save.at - clickedAt).toBeLessThan(5000);
});

test('a save held behind an in-flight draft write shows the button busy and disabled until the write answers (UI-02)', async ({ page }) => {
    let answerDraft;
    const draftAnswered = new Promise((resolve) => { answerDraft = resolve; });
    await openDraftingBuilder(page, { answerDraft: () => draftAnswered });
    const button = page.locator('#jeopardyBuilderSubmitBtn');

    await expect(button).toHaveAttribute('aria-busy', 'false');
    await expect(button.locator('[data-submit-busy]')).toBeHidden();
    await button.click({ noWaitAfter: true });

    await expect(button).toHaveAttribute('aria-busy', 'true');
    await expect(button).toBeDisabled();
    await expect(button.locator('[data-submit-busy]')).toBeVisible();
    await expect(button.locator('[data-submit-idle]')).toBeHidden();

    answerDraft();
    await page.waitForURL(`${ORIGIN}/save`);
});

test('a save that goes out without a hold disables the button so repeated clicks send one POST', async ({ page }) => {
    let answerDraft;
    const draftAnswered = new Promise((resolve) => { answerDraft = resolve; });
    const log = await openDraftingBuilder(page, { answerDraft: () => draftAnswered, saveDelayMs: 1500 });
    answerDraft();
    await expect.poll(() => log.map((entry) => entry.event)).toEqual(['draft-received', 'draft-answered']);
    const button = page.locator('#jeopardyBuilderSubmitBtn');

    const disabledAfterFirstClick = await button.evaluate((element) => new Promise((resolve) => {
        element.click();
        const disabled = element.disabled;
        setTimeout(() => element.click(), 200);
        setTimeout(() => element.form.requestSubmit(), 400);
        setTimeout(() => resolve(disabled), 600);
    }));
    await page.waitForURL(`${ORIGIN}/save`);

    expect(disabledAfterFirstClick).toBe(true);

    expect(log.filter((entry) => entry.event === 'save-received')).toHaveLength(1);
});

test('a held save is cleared when the page comes back from the back-forward cache', async ({ page }) => {
    await openDraftingBuilder(page, { answerDraft: () => new Promise(() => {}) });
    const button = page.locator('#jeopardyBuilderSubmitBtn');
    await button.click({ noWaitAfter: true });
    await expect(button).toHaveAttribute('aria-busy', 'true');

    await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));

    await expect(button).toHaveAttribute('aria-busy', 'false');
    await expect(button.locator('[data-submit-idle]')).toBeVisible();
});

test('a draft write refused with 409 stops further draft writes and shows the superseded notice once (UI-03)', async ({ page }) => {
    let draftWrites = 0;
    const boot = {
        ...bootFor({ temp: true }),
        draftKey: 'edugames:builder:jeopardy:draft',
        draftSyncUrl: `${ORIGIN}/uz/games/drafts`,
        draftServerDebounceMs: 1000,
        labels: { draft_superseded: 'Bu qoralama eskirgan' },
    };

    await page.addInitScript(() => {
        window.__toasts = [];
        window.addEventListener('toast', (event) => window.__toasts.push(event.detail));
    });
    await page.route(`${ORIGIN}/**`, async (route) => {
        const request = route.request();
        const { pathname } = new URL(request.url());

        if (pathname === '/builder') {
            return route.fulfill({ contentType: 'text/html', body: harnessHtml(boot) });
        }

        if (pathname.startsWith('/resources/') && pathname.endsWith('.js')) {
            return route.fulfill({ contentType: 'text/javascript', path: path.join(RESOURCES, pathname.slice('/resources/'.length)) });
        }

        if (pathname === '/uz/games/drafts' && request.method() === 'PUT') {
            draftWrites += 1;

            return route.fulfill({ status: 409, contentType: 'application/json', body: JSON.stringify({ message: 'server text' }) });
        }

        return route.fulfill({ contentType: 'application/json', body: '{}' });
    });

    await page.goto(`${ORIGIN}/builder`);
    await expect(page.locator('#jeopardyBuilderSubmitBtn')).toBeEnabled();
    await page.locator('#jeopardyTitle').fill('Jeopardy taxtasi (yangi)');
    await expect.poll(() => draftWrites).toBe(1);
    await expect.poll(() => page.evaluate(() => window.__toasts)).toEqual([{ type: 'warning', message: 'Bu qoralama eskirgan' }]);

    await page.locator('#jeopardyTitle').fill('Jeopardy taxtasi (boshqa)');
    await page.waitForTimeout(2500);
    await page.evaluate(() => {
        Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'hidden' });
        document.dispatchEvent(new Event('visibilitychange'));
    });
    await page.waitForTimeout(500);

    expect(draftWrites).toBe(1);
    expect(await page.evaluate(() => window.__toasts.length)).toBe(1);
    expect(await page.evaluate(() => window.localStorage.getItem('edugames:builder:jeopardy:draft'))).toContain('Jeopardy taxtasi (boshqa)');
});
