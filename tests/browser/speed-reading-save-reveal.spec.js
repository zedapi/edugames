import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const read = (file) => readFileSync(path.resolve(HERE, '../..', file), 'utf8');
const FORM_VIEW = read('resources/views/pages/games/speed-reading-form.blade.php');
const APP_CSS = read('resources/css/app.css');
const ANCHOR_CSS = APP_CSS.slice(APP_CSS.search(/^\.builder-anchor\b/m));
const ORIGIN = 'https://speed-reading-reveal-harness.test';
const HEADER_HEIGHT = 81;
const BOTTOM_NAV_HEIGHT = 64;

if (!ANCHOR_CSS.startsWith('.builder-anchor')) {
    throw new Error('the .builder-anchor rules were not found');
}

function viewTag(pattern, edit = true) {
    const match = FORM_VIEW.match(pattern);

    if (!match) {
        throw new Error(`${pattern} not found in speed-reading-form.blade.php`);
    }

    return match[0].replace(/@if \(\$passage\)(.*?)@endif/, edit ? '$1' : '');
}

const notice = () => read('resources/views/partials/builder-changed-notice.blade.php')
    .replace(/<x-menu\.icon[^>]*\/>/g, '')
    .replace(/@(?:if|endif)[^\n]*/g, '')
    .replace(/href="\{\{[^"]*\}\}"/, 'href="/edit"')
    .replace(/\{\{[^}]*\}\}/g, 'text');

const harnessHtml = ({ title, body, revision, refused = false, edit = true }) => `<!doctype html>
<html>
<head>
<meta charset="utf-8">
<style>
:root { --app-header-height: ${HEADER_HEIGHT - 1}px; --app-bottom-nav-height: ${BOTTOM_NAV_HEIGHT}px; }
body { margin: 0; padding-bottom: ${BOTTOM_NAV_HEIGHT}px; }
.app-header { position: sticky; top: 0; z-index: 10; height: ${HEADER_HEIGHT}px; background: #fff; }
.bottom-nav { position: fixed; right: 0; bottom: 0; left: 0; height: ${BOTTOM_NAV_HEIGHT}px; background: #fff; }
${ANCHOR_CSS}
</style>
<script>
window.__scrolls = [];
const scrollIntoView = Element.prototype.scrollIntoView;
Element.prototype.scrollIntoView = function (options) {
    window.__scrolls.push(options.behavior);
    return scrollIntoView.call(this, options);
};
</script>
<script type="module">
import * as reveal from '/builder-error-reveal.js';
window.builderErrorReveal = reveal;
</script>
<script type="module" src="/speed-reading-form.js"></script>
<script type="module" src="/alpine.js"></script>
</head>
<body>
<header class="app-header">header</header>
<div x-data="speedReadingForm({ titleLength: 0, bodyText: '', visibility: 'private', language: 'uz', messages: {} })">
    <div style="height: 900px">generator</div>
    ${viewTag(/<form method="POST" action="\{\{ \$action \}\}"[^\n]*>/, edit).replace('{{ $action }}', '/save')}
        ${edit ? viewTag(/<input type="hidden" name="revision"[^>]*>/).replace('{{ $revision }}', revision) : ''}
        ${refused ? notice() : ''}
        <input name="title" value="${title}" x-ref="title" required>
        <textarea name="body" x-ref="body">${body}</textarea>
        <div style="height: 900px"></div>
        ${viewTag(/<button type="submit"[^\n]*>/).replace('<button', '<button id="save"')}Save</button>
    </form>
</div>
<nav class="bottom-nav">nav</nav>
</body>
</html>`;

async function openHarness(page, state, { stays = false } = {}) {
    const current = { ...state };
    const posts = [];

    await page.context().route(`${ORIGIN}/**`, async (route) => {
        const { pathname } = new URL(route.request().url());
        const scripts = {
            '/builder-error-reveal.js': 'resources/js/lib/builder-error-reveal.js',
            '/speed-reading-form.js': 'resources/js/speed-reading-form.js',
            '/alpine.js': 'node_modules/alpinejs/dist/cdn.js',
        };

        if (scripts[pathname]) {
            return route.fulfill({ contentType: 'text/javascript', body: read(scripts[pathname]) });
        }

        if (pathname === '/') {
            return route.fulfill({ contentType: 'text/html', headers: { 'Cache-Control': 'no-cache, private' }, body: harnessHtml(current) });
        }

        if (pathname === '/save') {
            posts.push(route.request().postData() || '');

            if (stays) {
                return route.fulfill({ status: 204 });
            }
        }

        return route.fulfill({ contentType: 'text/html', body: '<h1>another page</h1>' });
    });

    await open(page, () => page.goto(`${ORIGIN}/`));

    return { current, posts };
}

async function open(page, go) {
    await go();
    await page.waitForFunction(() => typeof window.Alpine?.$data(document.querySelector('[x-data]'))?.bodyWordCount === 'function');
}

for (const [motion, behavior] of [['no-preference', 'smooth'], ['reduce', 'instant']]) {
    test(`a save refused because the passage changed meanwhile brings its notice into view, motion ${motion}`, async ({ page }) => {
        await page.emulateMedia({ reducedMotion: motion });
        await page.setViewportSize({ width: 390, height: 700 });
        const { posts } = await openHarness(page, { title: 'Typed title', body: 'Typed text', revision: 'fresh', refused: true });
        const summary = page.locator('[data-builder-summary]');

        await expect(summary).toBeFocused();
        await expect.poll(async () => {
            const box = await summary.boundingBox();

            return box !== null && box.y >= HEADER_HEIGHT && box.y + box.height <= 700 - BOTTOM_NAV_HEIGHT;
        }).toBe(true);
        expect(await page.evaluate(() => window.__scrolls)).toEqual([behavior]);
        await expect(page.locator('[name="title"]')).toHaveValue('Typed title');

        await page.locator('#save').click();
        await expect.poll(() => posts.length).toBe(1);
        expect(posts[0]).toMatch(/name="revision"\s+fresh\s/);
    });
}

test('a page without the notice keeps its place and its focus', async ({ page }) => {
    await openHarness(page, { title: 'Title', body: 'Text', revision: 'first' });
    await page.evaluate(() => new Promise((resolve) => window.Alpine.nextTick(() => setTimeout(resolve, 50))));

    expect(await page.evaluate(() => [window.__scrolls.length, window.scrollY, document.activeElement === document.body])).toEqual([0, 0, true]);
});

test('going back to a changed passage keeps the text and the fingerprint of one page together', async ({ page }) => {
    const { current } = await openHarness(page, { title: 'Old title', body: 'Old text', revision: 'first' });
    await page.fill('[name="title"]', 'Typed over the old title');
    await page.fill('[name="body"]', 'Typed over the old text');
    await page.goto(`${ORIGIN}/elsewhere`);

    Object.assign(current, { title: 'New title', body: 'New text', revision: 'second' });
    await open(page, () => page.goBack());

    const shown = await page.evaluate(() => ['revision', 'title', 'body'].map((name) => document.querySelector(`[name="${name}"]`).value));
    expect([
        ['first', 'Old title', 'Old text'],
        ['first', 'Typed over the old title', 'Typed over the old text'],
        ['second', 'New title', 'New text'],
    ]).toContainEqual(shown);
});

for (const edit of [true, false]) {
    test(`a double click or a second Enter posts the ${edit ? 'edit' : 'create'} form once and a page brought back can send it again`, async ({ page }) => {
        const { posts } = await openHarness(page, { title: 'Title', body: 'Text', revision: 'first', edit }, { stays: true });
        const save = page.locator('#save');

        await save.dblclick();
        await expect.poll(() => posts.length).toBe(1);
        await expect(save).toBeDisabled();
        await expect(save).toHaveAttribute('aria-busy', 'true');
        await page.locator('[name="title"]').press('Enter');
        await page.evaluate(() => document.querySelector('form').requestSubmit());
        await page.waitForTimeout(300);
        expect(posts.length).toBe(1);

        await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
        await expect(save).toBeEnabled();
        await expect(save).toHaveAttribute('aria-busy', 'false');
        await page.locator('[name="title"]').press('Enter');
        await expect.poll(() => posts.length).toBe(2);
    });
}

test('a save the browser stops for an empty field can be sent once the field is filled', async ({ page }) => {
    const { posts } = await openHarness(page, { title: '', body: 'Text', revision: 'first' }, { stays: true });
    const save = page.locator('#save');

    await save.click();
    await expect(page.locator('[name="title"]')).toBeFocused();
    await expect(save).toBeEnabled();
    expect(posts).toEqual([]);

    await page.fill('[name="title"]', 'Title');
    await save.click();
    await expect.poll(() => posts.length).toBe(1);
});
