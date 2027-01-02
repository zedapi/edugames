import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const BUILDER_SCRIPT = path.resolve(HERE, '../../resources/js/grouping-builder.js');
const ALPINE_SCRIPT = path.resolve(HERE, '../../node_modules/alpinejs/dist/cdn.js');
const FORM_PARTIAL = path.resolve(HERE, '../../resources/views/pages/games/partials/grouping-form.blade.php');
const ORIGIN = 'https://grouping-draft-harness.test';

function formOpeningTag() {
    const match = readFileSync(FORM_PARTIAL, 'utf8').match(/<form method="POST" action="\{\{ \$formAction \}\}"[^>]*>/);

    if (!match) {
        throw new Error('builder form tag not found in grouping-form.blade.php');
    }

    return match[0].replace('{{ $formAction }}', '/save');
}

const CONFIG = {
    initial: {
        metadata: { title: 'Saved set', description: 'Sinov uchun tayyorlangan qisqacha izoh.', language: 'uz', grade_id: '1', grade_ids: ['1'], subject_id: 'other', visibility: 'private' },
        groups: [
            { id: 1, key: 'domestic', name: 'Domestic', color: 'emerald' },
            { id: 2, key: 'wild', name: 'Wild', color: 'amber' },
        ],
        elements: [
            { id: 3, group_key: 'domestic', type: 'text', text: 'Cat' },
            { id: 4, group_key: 'wild', type: 'text', text: 'Lion' },
        ],
    },
    subjects: [{ id: 'other', name: 'Other', is_fallback: true }],
    limits: { min_groups: 2, max_groups: 8, min_elements: 2, max_elements: 100 },
    draftKey: 'edugames:builder:grouping:draft:edit:set-uuid',
    draftSyncUrl: `${ORIGIN}/uz/games/drafts`,
    contentSetUuid: 'set-uuid',
};

const harnessHtml = (config = CONFIG) => `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><title>grouping draft harness</title></head>
<body>
<div id="builder" x-data="groupingBuilder(window.__config)" x-effect="draftEffect()">
    ${formOpeningTag()}
        <input name="title" x-model="form.title">
        <button type="submit">Saqlash</button>
    </form>
</div>
<script>window.__config = ${JSON.stringify(config)};</script>
<script src="/grouping-builder.js"></script>
<script defer src="/alpine.js"></script>
</body></html>`;

test('a saved grouping form sends no draft write after the save starts, even when the page is hidden while it navigates away', async ({ page }) => {
    const draftWrites = [];
    let saveStarted = false;
    let releaseSave;
    const saveHeld = new Promise((resolve) => { releaseSave = resolve; });

    await page.context().route(`${ORIGIN}/**`, async (route) => {
        const request = route.request();
        const { pathname } = new URL(request.url());

        if (pathname === '/') {
            return route.fulfill({ contentType: 'text/html', body: harnessHtml() });
        }

        if (pathname === '/grouping-builder.js') {
            return route.fulfill({ contentType: 'text/javascript', path: BUILDER_SCRIPT });
        }

        if (pathname === '/alpine.js') {
            return route.fulfill({ contentType: 'text/javascript', path: ALPINE_SCRIPT });
        }

        if (pathname === '/uz/games/drafts' && request.method() === 'PUT') {
            draftWrites.push({ afterSave: saveStarted });
        }

        if (pathname === '/save') {
            saveStarted = true;
            await saveHeld;

            return route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>saved</title>' });
        }

        return route.fulfill({ status: 200, contentType: 'application/json', body: '{}' });
    });

    await page.goto(`${ORIGIN}/`);
    await page.waitForFunction(() => window.Alpine?.$data(document.getElementById('builder'))?.serverSyncReady === true);
    await page.locator('input[name="title"]').fill('Saved set (edited)');
    await page.waitForTimeout(700);

    await page.evaluate(() => {
        document.querySelector('form').addEventListener('submit', () => window.setTimeout(() => {
            Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'hidden' });
            document.dispatchEvent(new Event('visibilitychange'));
            window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: false }));
            window.__hiddenDispatched = true;
        }, 200));
    });
    await page.locator('button[type="submit"]').click({ noWaitAfter: true });
    await expect.poll(() => saveStarted).toBe(true);
    await page.waitForTimeout(600);
    releaseSave();
    await page.waitForURL(`${ORIGIN}/save`);

    expect(draftWrites).toEqual([]);
});

async function serveHarness(page, { config = CONFIG, onDraftWrite = async () => {}, onSave = () => {} } = {}) {
    await page.context().route(`${ORIGIN}/**`, async (route) => {
        const request = route.request();
        const { pathname } = new URL(request.url());

        if (pathname === '/') {
            return route.fulfill({ contentType: 'text/html', body: harnessHtml(config) });
        }

        if (pathname === '/grouping-builder.js') {
            return route.fulfill({ contentType: 'text/javascript', path: BUILDER_SCRIPT });
        }

        if (pathname === '/alpine.js') {
            return route.fulfill({ contentType: 'text/javascript', path: ALPINE_SCRIPT });
        }

        if (pathname === '/uz/games/drafts' && request.method() === 'PUT') {
            await onDraftWrite(route);

            return undefined;
        }

        if (pathname === '/save') {
            onSave();

            return route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>saved</title>' });
        }

        return route.fulfill({ status: 200, contentType: 'application/json', body: '{}' });
    });
}

const FAST_DRAFT_CONFIG = { ...CONFIG, draftServerDebounceMs: 1000 };
const builderReady = (page) => page.waitForFunction(() => window.Alpine?.$data(document.getElementById('builder'))?.serverSyncReady === true);

test('a save clicked while a draft write is in flight waits for that write, then posts once with no further draft write', async ({ page }) => {
    const events = [];
    let releaseDraft;
    const draftHeld = new Promise((resolve) => { releaseDraft = resolve; });

    await serveHarness(page, {
        config: FAST_DRAFT_CONFIG,
        onDraftWrite: async (route) => {
            events.push('draft');
            await draftHeld;
            await route.fulfill({ status: 200, contentType: 'application/json', body: '{}' }).catch(() => {});
        },
        onSave: () => events.push('save'),
    });

    await page.goto(`${ORIGIN}/`);
    await builderReady(page);
    await page.locator('input[name="title"]').fill('Saved set (edited)');
    await expect.poll(() => events, { timeout: 5000 }).toEqual(['draft']);

    await page.locator('button[type="submit"]').click({ noWaitAfter: true });
    await page.waitForTimeout(800);
    expect(events).toEqual(['draft']);
    await page.locator('button[type="submit"]').click({ noWaitAfter: true });
    await page.waitForTimeout(300);
    expect(events).toEqual(['draft']);

    releaseDraft();
    await page.waitForURL(`${ORIGIN}/save`);
    await page.waitForTimeout(300);

    expect(events).toEqual(['draft', 'save']);
});

test('a save held behind a draft write that never settles still posts once after a bounded wait', async ({ page }) => {
    const events = [];

    await serveHarness(page, {
        config: FAST_DRAFT_CONFIG,
        onDraftWrite: async () => {
            events.push('draft');
            await new Promise(() => {});
        },
        onSave: () => events.push('save'),
    });

    await page.goto(`${ORIGIN}/`);
    await builderReady(page);
    await page.locator('input[name="title"]').fill('Saved set (edited)');
    await expect.poll(() => events, { timeout: 5000 }).toEqual(['draft']);

    const clickedAt = Date.now();
    await page.locator('button[type="submit"]').click({ noWaitAfter: true });
    await page.waitForURL(`${ORIGIN}/save`, { timeout: 8000 });
    const heldMs = Date.now() - clickedAt;

    expect(events).toEqual(['draft', 'save']);
    expect(heldMs).toBeGreaterThanOrEqual(2500);
    expect(heldMs).toBeLessThan(6000);
});

test('a save blocked by validation posts nothing and keeps drafting', async ({ page }) => {
    const events = [];

    await serveHarness(page, {
        config: FAST_DRAFT_CONFIG,
        onDraftWrite: async (route) => {
            events.push('draft');
            await route.fulfill({ status: 200, contentType: 'application/json', body: '{}' });
        },
        onSave: () => events.push('save'),
    });

    await page.goto(`${ORIGIN}/`);
    await builderReady(page);
    await page.locator('input[name="title"]').fill('');

    await page.locator('button[type="submit"]').click({ noWaitAfter: true });
    await page.waitForTimeout(300);
    expect(await page.evaluate(() => window.Alpine.$data(document.getElementById('builder')).submitting)).toBe(false);
    expect(events).not.toContain('save');

    await page.locator('input[name="title"]').fill('Saved set (edited)');
    await expect.poll(() => events.includes('draft'), { timeout: 5000 }).toBe(true);
    expect(events).not.toContain('save');
});

const EDIT_RESTORE_CONFIG = { ...CONFIG, allowDraftRestoreOnSeed: true };

const IMAGE_SET_CONFIG = {
    ...EDIT_RESTORE_CONFIG,
    initial: {
        ...CONFIG.initial,
        elements: [
            { id: 3, group_key: 'domestic', type: 'image', text: 'Caption', image_url: '/uz/images/cat-uuid', existing_media_uuid: 'cat-uuid', image_name: 'cat.webp' },
            { id: 5, group_key: 'wild', type: 'image', text: 'Caption', image_url: '/uz/images/lion-uuid', existing_media_uuid: 'lion-uuid', image_name: 'lion.webp' },
            { id: 4, group_key: 'wild', type: 'text', text: 'Lion' },
        ],
    },
};

const legacyDraft = (elements) => ({
    version: 1,
    updatedAt: Date.now(),
    metadata: { title: 'Draft title', description: 'Sinov uchun tayyorlangan qisqacha izoh.', language: 'uz', grade_id: '1', grade_ids: ['1'], subject_id: 'other', visibility: 'private' },
    groups: [{ key: 'domestic', name: 'Domestic', color: 'emerald' }, { key: 'wild', name: 'Wild', color: 'amber' }],
    elements,
});

async function bootWithLocalDraft(page, config, draft) {
    await page.addInitScript(([key, value]) => window.localStorage.setItem(key, value), [config.draftKey, JSON.stringify(draft)]);
    await serveHarness(page, { config });
    await page.goto(`${ORIGIN}/`);
    await builderReady(page);

    return page.evaluate((key) => {
        const builder = window.Alpine.$data(document.getElementById('builder'));
        const stored = window.localStorage.getItem(key);

        return {
            title: builder.form.title,
            elements: builder.elements.map((element) => [element.id, element.groupKey, element.type, element.existingId]),
            legacyDraftKept: Boolean(stored) && JSON.parse(stored).elements.some((element) => !('id' in element)),
        };
    }, config.draftKey);
}

test('an id-less edit draft whose same-caption images were swapped between groups is discarded, not restored with the swap reverted', async ({ page }) => {
    const state = await bootWithLocalDraft(page, IMAGE_SET_CONFIG, legacyDraft([
        { group_key: 'wild', type: 'image', text: 'Caption' },
        { group_key: 'domestic', type: 'image', text: 'Caption' },
        { group_key: 'wild', type: 'text', text: 'Lion' },
    ]));

    expect(state).toEqual({
        title: 'Saved set',
        elements: [['3', 'domestic', 'image', 'cat-uuid'], ['5', 'wild', 'image', 'lion-uuid'], ['4', 'wild', 'text', '']],
        legacyDraftKept: false,
    });
});

test('an id-less text-only edit draft is still restored with its saved item ids', async ({ page }) => {
    const state = await bootWithLocalDraft(page, EDIT_RESTORE_CONFIG, legacyDraft([
        { group_key: 'domestic', type: 'text', text: 'Cat' },
        { group_key: 'wild', type: 'text', text: 'Lion' },
    ]));

    expect(state.title).toBe('Draft title');
    expect(state.elements).toEqual([['3', 'domestic', 'text', ''], ['4', 'wild', 'text', '']]);
});

test('a double click posts once, also while the save waits for a draft write', async ({ page }) => {
    let drafts = 0;
    let posts = 0;
    await serveHarness(page, {
        config: FAST_DRAFT_CONFIG,
        onDraftWrite: async (route) => {
            drafts += 1;
            await new Promise((resolve) => setTimeout(resolve, 800));
            await route.fulfill({ contentType: 'application/json', body: '{}' });
        },
        onSave: () => { posts += 1; },
    });
    await page.goto(`${ORIGIN}/`);
    await builderReady(page);
    await page.locator('input[name="title"]').fill('Saved set (edited)');
    await expect.poll(() => drafts, { timeout: 5000 }).toBe(1);

    await page.evaluate(() => {
        const submit = HTMLFormElement.prototype.submit;
        HTMLFormElement.prototype.submit = function counted() {
            sessionStorage.setItem('nativeSubmits', String(Number(sessionStorage.getItem('nativeSubmits') || 0) + 1));

            return submit.call(this);
        };
    });
    await page.locator('button[type="submit"]').dblclick({ force: true });
    await page.evaluate(() => document.querySelector('form').requestSubmit());

    await expect.poll(() => posts, { timeout: 5000 }).toBe(1);
    await page.waitForTimeout(300);
    expect(posts).toBe(1);
    expect(await page.evaluate(() => sessionStorage.getItem('nativeSubmits'))).toBe('1');
});
