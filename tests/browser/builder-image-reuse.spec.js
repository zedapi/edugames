import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(HERE, '../..');
const BUILD_DIR = path.join(ROOT, 'public/build');
const ORIGIN = 'https://image-reuse-harness.test';
const MEDIA_UUID = '5f0c2a1e-5b6d-4c3a-8e7f-1a2b3c4d5e6f';
const QUESTION_COUNT = 10;
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');

const read = (relative) => readFileSync(path.join(ROOT, relative), 'utf8');

const translate = (locale, key) => {
    const [group, ...rest] = key.split('.');
    const leaf = rest.at(-1);
    const source = read(`lang/${locale}/${group}.php`);
    const match = source.match(new RegExp(`^\\s*'${leaf}' => (?:'((?:\\\\'|[^'])*)'|"([^"]*)")`, 'm'));

    if (!match) {
        throw new Error(`missing translation ${locale}.${key}`);
    }

    return match[1] !== undefined ? match[1].replace(/\\'/g, "'") : match[2];
};

const escapeHtml = (value) => value.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const jsString = (value) => escapeHtml(`'${value.replace(/\\/g, '\\\\').replace(/'/g, "\\'")}'`);

const renderBlade = (source, locale) => source
    .replace(/^\s*@(if|endif)\b.*$/gm, '')
    // `@js(__('key', ['a' => '__A__', …]))`: the dictionary string with each
    // :placeholder swapped for the token the view replaces at runtime.
    .replace(/@js\(__\('([^']+)', \[([^\]]*)\]\)\)/g, (_, key, args) => {
        const tokens = [...args.matchAll(/'([a-z_]+)' => '([^']*)'/g)];

        return jsString(tokens.reduce((text, [, name, token]) => text.replace(`:${name}`, token), translate(locale, key)));
    })
    .replace(/@js\(__\('([^']+)'\)\)/g, (_, key) => jsString(translate(locale, key)))
    .replace(/\{\{\s*__\('([^']+)'\)\s*\}\}/g, (_, key) => escapeHtml(translate(locale, key)))
    .replace(/<x-menu\.icon\s+name="[^"]*"([^>]*?)\s*\/>/g, '<svg viewBox="0 0 24 24"$1></svg>');

const toolbarSnippets = () => {
    const form = read('resources/views/pages/games/partials/content-set-form.blade.php');
    const blocks = [...form.matchAll(/@if \(\$imageReuseEnabled \?\? false\)([\s\S]*?)@endif/g)].map((match) => match[1]);

    if (blocks.length !== 2) {
        throw new Error('expected the reuse button and the shared chip in content-set-form.blade.php');
    }

    return blocks;
};

const manifestAsset = (entry) => JSON.parse(readFileSync(path.join(BUILD_DIR, 'manifest.json'), 'utf8'))[entry].file;

const harnessHtml = (locale) => {
    const [reuseButton, sharedChip] = toolbarSnippets().map((block) => renderBlade(block, locale));
    const dialog = renderBlade(read('resources/views/pages/games/partials/question-image-reuse-dialog.blade.php'), locale);
    const config = {
        min: 1,
        max: 20,
        draftKey: 'edugames:builder:tug_of_war:draft',
        imageUploadUrl: `${ORIGIN}/upload`,
        tempMediaDeleteUrlTemplate: '/temp-media/__MEDIA__',
        restoreDraft: false,
        initial: {
            game_key: 'tug_of_war',
            visibility: 'private',
            questions: Array.from({ length: QUESTION_COUNT }, (_, index) => ({
                type: 'test',
                prompt: `Savol ${index + 1}`,
                options: [{ text: 'A' }, { text: 'B' }],
            })),
        },
        labels: {},
        imageReuse: { enabled: true, applied: translate(locale, 'games.builder.reuse_image_applied') },
    };

    return `<!doctype html>
<html lang="${locale}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="harness-token"><title>image reuse harness</title>
<link rel="stylesheet" href="/build/${manifestAsset('resources/css/app.css')}"></head>
<body class="bg-gray-50 dark:bg-gray-950">
<div x-data="gameContentBuilder(window.__config)" class="mx-auto max-w-3xl space-y-3 p-4">
    <form id="builder" method="POST" action="/save">
        <template x-for="(question, index) in questions" :key="question.id">
            <article class="rounded-2xl border border-gray-200 bg-white p-3" data-question>
                <input type="hidden" data-temp :name="questionField(index, questionTempMediaField(question))" :value="questionTempMediaValue(question)">
                <p class="text-sm" x-text="question.prompt"></p>
                <div class="mt-2 flex flex-wrap items-center gap-2">
                    <img x-show="questionHasImage(question) && question.imagePreviewUrl" :src="question.imagePreviewUrl" alt="" class="h-10 w-10 rounded-lg object-cover">
                    <button type="button" data-clear x-show="questionHasImage(question)" @click="clearQuestionImage(question)" class="inline-flex h-10 w-10 items-center justify-center rounded-lg border" aria-label="clear">x</button>
                    ${reuseButton}
                    <label class="relative inline-flex h-10 items-center rounded-lg border border-dashed px-3 text-sm"><span>upload</span>
                        <input type="file" data-file class="sr-only" @change="uploadQuestionImage(question, $event)"></label>
                    ${sharedChip}
                </div>
            </article>
        </template>
    </form>
    ${dialog}
</div>
<script>window.__config = ${JSON.stringify(config)};</script>
<script type="module" src="/build/${manifestAsset('resources/js/app.js')}"></script>
</body></html>`;
};

async function openHarness(page, locale = 'en') {
    const deletes = [];
    const uploads = [];

    await page.route(`${ORIGIN}/**`, async (route) => {
        const request = route.request();
        const { pathname } = new URL(request.url());

        if (pathname === '/') {
            return route.fulfill({ contentType: 'text/html', body: harnessHtml(locale) });
        }

        if (pathname.startsWith('/build/')) {
            return route.fulfill({ path: path.join(BUILD_DIR, pathname.replace('/build/', '')) });
        }

        if (pathname === '/upload' && request.method() === 'POST') {
            uploads.push(request.postData() || '');

            return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ data: { media_uuid: MEDIA_UUID, original_name: 'img-5383.png', preview_url: '/preview.png' } }) });
        }

        if (pathname === '/preview.png') {
            return route.fulfill({ contentType: 'image/png', body: PNG });
        }

        if (pathname.startsWith('/temp-media/') && request.method() === 'DELETE') {
            deletes.push(pathname);

            return route.fulfill({ status: 204, body: '' });
        }

        return route.fulfill({ status: 404, body: '' });
    });

    await page.goto(`${ORIGIN}/`);
    await expect(page.locator('[data-question]')).toHaveCount(QUESTION_COUNT);
    await page.locator('[data-question]').first().locator('[data-file]').setInputFiles({ name: 'img-5383.png', mimeType: 'image/png', buffer: PNG });
    await expect(page.locator('[data-temp]').first()).toHaveValue(MEDIA_UUID);

    return { deletes, uploads };
}

const tempValues = (page) => page.locator('[data-temp]').evaluateAll((inputs) => inputs.map((input) => input.value));

const dialogMetrics = (page) => page.evaluate(() => {
    const dialog = document.querySelector('[data-image-reuse-dialog] [role="dialog"]');
    const box = dialog.getBoundingClientRect();
    const controls = [...dialog.querySelectorAll('button, label')]
        .filter((element) => element.offsetParent !== null)
        .map((element) => element.getBoundingClientRect())
        .map((rect) => ({ width: rect.width, height: rect.height }));

    return {
        left: box.left,
        width: box.width,
        top: box.top,
        bottom: box.bottom,
        viewportWidth: window.innerWidth,
        viewportHeight: window.innerHeight,
        pageOverflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        dialogOverflow: dialog.scrollWidth - dialog.clientWidth,
        smallestControl: controls.reduce((min, rect) => Math.min(min, rect.width, rect.height), Infinity),
    };
});

test.describe('use this image in other questions on a 360px touch screen (TZ 4.3, ui-rules 40px floor)', () => {
    test.use({ viewport: { width: 360, height: 800 }, hasTouch: true, isMobile: true, deviceScaleFactor: 3 });

    test('one upload is applied to every question through the bottom sheet, and clearing one card sends no DELETE', async ({ page }) => {
        const { deletes, uploads } = await openHarness(page, 'ru');
        const reuse = page.locator('[data-question]').first().getByRole('button', { name: translate('ru', 'games.builder.reuse_image') });

        await reuse.tap();
        const dialog = page.getByRole('dialog', { name: translate('ru', 'games.builder.reuse_image_title') });
        await expect(dialog).toBeVisible();
        await expect(dialog.locator('[data-image-reuse-row]')).toHaveCount(QUESTION_COUNT - 1);
        await expect(dialog.locator('[data-image-reuse-row]:checked')).toHaveCount(QUESTION_COUNT - 1);
        await expect(dialog.locator('[data-image-reuse-row]').first()).toBeFocused();

        const sheet = await dialogMetrics(page);
        expect(sheet.left).toBe(0);
        expect(sheet.width).toBe(sheet.viewportWidth);
        expect(Math.abs(sheet.bottom - sheet.viewportHeight)).toBeLessThanOrEqual(1);
        expect(sheet.top).toBeGreaterThanOrEqual(sheet.viewportHeight * 0.15 - 1);
        expect(sheet.pageOverflow).toBeLessThanOrEqual(0);
        expect(sheet.dialogOverflow).toBeLessThanOrEqual(0);
        expect(sheet.smallestControl).toBeGreaterThanOrEqual(40);

        await dialog.locator('label').nth(1).tap();
        await expect(dialog.locator('[data-image-reuse-row]:checked')).toHaveCount(QUESTION_COUNT - 2);
        await dialog.getByRole('button', { name: translate('ru', 'games.builder.reuse_image_select_all') }).tap();
        await expect(dialog.locator('[data-image-reuse-row]:checked')).toHaveCount(QUESTION_COUNT - 1);

        await page.setViewportSize({ width: 360, height: 420 });
        await expect(dialog.locator('[data-image-reuse-apply]')).toBeInViewport();
        await dialog.locator('[data-image-reuse-apply]').tap();
        await expect(dialog).toBeHidden();

        expect(await tempValues(page)).toEqual(Array(QUESTION_COUNT).fill(MEDIA_UUID));
        expect(uploads).toHaveLength(1);
        await expect(page.locator('[data-question]').first()).toContainText(translate('ru', 'games.builder.image_shared_count').replace(':count', String(QUESTION_COUNT)));

        await page.locator('[data-question]').nth(1).locator('[data-clear]').tap();
        await page.waitForTimeout(100);
        expect(deletes).toEqual([]);
        expect(await tempValues(page)).toEqual([MEDIA_UUID, '', ...Array(QUESTION_COUNT - 2).fill(MEDIA_UUID)]);
    });
});

test.describe('replacing a picture from the picker on a 320px dark touch screen (TZ 4.3 inline warning, O-179 Q3)', () => {
    test.use({ viewport: { width: 320, height: 640 }, hasTouch: true, isMobile: true, deviceScaleFactor: 2, colorScheme: 'dark' });

    test('announces the replace count in a live region that is always rendered and keeps the Apply label on one line', async ({ page }) => {
        await openHarness(page, 'de');
        await page.evaluate(() => {
            document.documentElement.classList.add('dark');
            const builder = window.Alpine.$data(document.querySelector('[x-data^="gameContentBuilder"]'));
            builder.questions[1].existing_media_id = '6a0c2a1e-5b6d-4c3a-8e7f-1a2b3c4d5e6f';
            builder.questions[1].imagePreviewUrl = '/preview.png';
        });

        await page.locator('[data-question]').first().getByRole('button', { name: translate('de', 'games.builder.reuse_image') }).tap();
        const dialog = page.getByRole('dialog', { name: translate('de', 'games.builder.reuse_image_title') });
        await expect(dialog).toBeVisible();

        const status = dialog.locator('[data-image-reuse-replace-status]');
        await expect(status).toHaveAttribute('role', 'status');
        await expect(status).toBeAttached();
        await expect(status.locator('p')).toBeHidden();
        await expect(dialog.getByRole('status')).toHaveCount(1);
        await expect(dialog.locator('[data-image-reuse-row]:checked')).toHaveCount(QUESTION_COUNT - 2);

        await dialog.getByRole('button', { name: translate('de', 'games.builder.reuse_image_select_all') }).tap();
        await expect(status.locator('p')).toBeVisible();
        await expect(status).toHaveText(translate('de', 'games.builder.reuse_image_replace_warning').replace(':count', '1'));

        const apply = dialog.locator('[data-image-reuse-apply]');
        await expect(apply).toBeInViewport();
        const label = await apply.locator('span').evaluate((span) => ({ lines: span.getClientRects().length, height: span.getBoundingClientRect().height, lineHeight: parseFloat(getComputedStyle(span).lineHeight) }));
        expect(label.lines).toBe(1);
        expect(label.height).toBeLessThanOrEqual(label.lineHeight + 1);
        expect((await dialogMetrics(page)).pageOverflow).toBeLessThanOrEqual(0);

        await apply.tap();
        await expect(dialog).toBeHidden();
        expect(await tempValues(page)).toEqual(Array(QUESTION_COUNT).fill(MEDIA_UUID));
    });
});

// WP-5: the second control is a filter over the visible list, and the selection
// is kept against the unfiltered candidates, so a hidden tick still applies.
test.describe('filtering the picker on a 390px touch screen', () => {
    test.use({ viewport: { width: 390, height: 780 }, deviceScaleFactor: 3, isMobile: true, hasTouch: true });

    test('hides rows without dropping their ticks, and Select all adds the visible ones', async ({ page }) => {
        await openHarness(page, 'en');
        await page.evaluate(() => {
            const builder = window.Alpine.$data(document.querySelector('[x-data^="gameContentBuilder"]'));
            builder.questions[1].existing_media_id = '6a0c2a1e-5b6d-4c3a-8e7f-1a2b3c4d5e6f';
            builder.questions[1].imagePreviewUrl = '/preview.png';
        });

        await page.locator('[data-question]').first().getByRole('button', { name: translate('en', 'games.builder.reuse_image') }).tap();
        const dialog = page.getByRole('dialog', { name: translate('en', 'games.builder.reuse_image_title') });
        await expect(dialog).toBeVisible();

        const filter = dialog.locator('[data-image-reuse-filter]');
        const status = dialog.locator('[data-image-reuse-selection-status]');
        const rows = dialog.locator('[data-image-reuse-row]');
        const allRows = await rows.count();

        await expect(filter).toHaveAttribute('aria-pressed', 'false');
        await expect(status).toContainText('0');

        // One candidate already carries a picture, so Select all ticks it too and
        // the replace warning counts it.
        await dialog.getByRole('button', { name: translate('en', 'games.builder.reuse_image_select_all') }).tap();
        await expect(rows.locator(':checked')).toHaveCount(0); // :checked is read on the inputs below
        const checkedBefore = await dialog.locator('[data-image-reuse-row]:checked').count();
        expect(checkedBefore).toBe(allRows);

        // With the filter on, the row that has a picture is hidden — and its tick
        // survives, which the status line states and Apply still honours.
        await filter.tap();
        await expect(filter).toHaveAttribute('aria-pressed', 'true');
        await expect(rows).toHaveCount(allRows - 1);
        await expect(status).toContainText(String(checkedBefore));
        await expect(status).toContainText('1');

        await dialog.locator('[data-image-reuse-apply]').tap();
        await expect(dialog).toBeHidden();
        expect(await tempValues(page)).toEqual(Array(QUESTION_COUNT).fill(MEDIA_UUID));
    });
});

test.describe('use this image in other questions with a keyboard at 1280px', () => {
    test.use({ viewport: { width: 1280, height: 800 } });

    test('opens as a centred dialog, traps Tab, toggles with Space, closes with Escape and returns focus', async ({ page }) => {
        await openHarness(page, 'uz');
        const reuse = page.locator('[data-question]').first().getByRole('button', { name: translate('uz', 'games.builder.reuse_image') });
        await expect(reuse).toContainText(translate('uz', 'games.builder.reuse_image'));

        await reuse.focus();
        await page.keyboard.press('Enter');
        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();

        const box = await dialogMetrics(page);
        expect(box.width).toBeLessThanOrEqual(576);
        expect(Math.abs(box.left + box.width / 2 - box.viewportWidth / 2)).toBeLessThanOrEqual(1);
        expect(box.bottom).toBeLessThan(box.viewportHeight);

        const firstRow = dialog.locator('[data-image-reuse-row]').first();
        await expect(firstRow).toBeFocused();
        await page.keyboard.press('Space');
        await expect(firstRow).not.toBeChecked();
        await expect(dialog.locator('[data-image-reuse-apply]')).toContainText(translate('uz', 'games.builder.reuse_image_apply').replace(':count', String(QUESTION_COUNT - 2)));

        for (let step = 0; step < 30; step += 1) {
            await page.keyboard.press('Tab');
            expect(await page.evaluate(() => Boolean(document.activeElement?.closest('[role="dialog"]')))).toBe(true);
        }

        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        await expect(reuse).toBeFocused();
        expect(await tempValues(page)).toEqual([MEDIA_UUID, ...Array(QUESTION_COUNT - 1).fill('')]);

        await page.keyboard.press('Enter');
        await expect(dialog).toBeVisible();
        const watcherClosed = await page.evaluate(() => {
            const modal = window.Alpine.$data(document.querySelector('[data-image-reuse-dialog]'));
            if (typeof window.CloseWatcher !== 'function' || !modal.closeWatcher) {
                return false;
            }
            modal.closeWatcher.requestClose();

            return true;
        });
        expect(watcherClosed).toBe(true);
        await expect(dialog).toBeHidden();
        await expect(reuse).toBeFocused();
        expect(await page.evaluate(() => window.Alpine.$data(document.querySelector('[data-image-reuse-dialog]')).closeWatcher)).toBeNull();

        await page.keyboard.press('Enter');
        await expect(dialog).toBeVisible();
        await expect(firstRow).toBeFocused();
        await dialog.locator('[data-image-reuse-apply]').focus();
        await page.keyboard.press('Enter');
        await expect(dialog).toBeHidden();
        await expect(reuse).toBeFocused();
        expect(await tempValues(page)).toEqual(Array(QUESTION_COUNT).fill(MEDIA_UUID));
    });
});
