import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';
import { compile } from '@tailwindcss/node';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(HERE, '../..');
const BLOG_POST_FORM_SCRIPT = path.resolve(ROOT, 'resources/js/pages/blog-post-form.js');
const BLOG_POST_FORM_VIEW = path.resolve(ROOT, 'resources/views/pages/blog/manage/form.blade.php');
const BLOG_POST_FORM_STYLESHEET = path.resolve(ROOT, 'resources/css/pages/blog-post-form.css');
const QUILL_STYLESHEET = path.resolve(ROOT, 'node_modules/quill/dist/quill.snow.css');
const ALPINE_MODULE = path.resolve(ROOT, 'node_modules/alpinejs/dist/module.esm.js');
const QUILL_BUNDLE = path.resolve(ROOT, 'node_modules/quill/dist/quill.js');
const ARTIFACT_DIR = process.env.BLOG_EDITOR_ARTIFACT_DIR
    ? path.resolve(process.env.BLOG_EDITOR_ARTIFACT_DIR)
    : path.resolve(ROOT, 'test-results/blog-editor');

const ORIGIN = 'https://blog-editor-harness.test';
const EDITOR_PATH = '/blog/manage/1/edit';

const BLADE_ANCHORS = [
    'id="blog-post-form"',
    'blogPostForm(',
    'id="blog-content-input"',
    'id="blog-content-editor"',
];

const SEEDED_CONTENT = '<div>Seeded server content.</div>';
const NORMALIZED_CONTENT = '<p>Seeded server content.</p>';
const EDITED_CONTENT = '<p>Seeded server content. Edited by QA.</p>';
const EMPTY_CONTENT = '<p><br></p>';

const IMPORT_MAP = JSON.stringify({
    imports: {
        quill: '/node_modules/quill/dist/quill.js',
        'quill/': '/node_modules/quill/',
    },
});

const jsonForScript = (value) => JSON.stringify(value).replace(/</g, '\\u003c');

const CONFIG = jsonForScript({
    published: true,
    scheduleOpen: false,
    initialContent: SEEDED_CONTENT,
    contentPlaceholder: 'Write the post',
});

const EMPTY_CONFIG = jsonForScript({
    published: false,
    scheduleOpen: false,
    initialContent: '',
    contentPlaceholder: 'Write the post',
});

const escapeAttribute = (value) => value
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');

const SHELL_STYLES = `<link rel="stylesheet" href="/styles/quill.snow.css">
<link rel="stylesheet" href="/styles/blog-post-form.css">
<style>
body { margin: 0; padding: 24px; background: #ffffff; font-family: system-ui, sans-serif; }
.dark body { background: #101828; }
.blog-editor { border: 1px solid #d0d5dd; border-radius: 1rem; background: #ffffff; }
.dark .blog-editor { border-color: #344054; background: #101828; }
</style>`;

const harnessHtml = ({ config, content, styled = false }) => `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>blog editor harness</title>
<script type="importmap">${IMPORT_MAP}</script>
${styled ? SHELL_STYLES : ''}
<script>window.__blogPostConfig = ${config};</script>
</head>
<body>
<form method="post" action="/blog/manage/1" id="blog-post-form" x-data="blogPostForm(window.__blogPostConfig)">
<input type="hidden" name="content" id="blog-content-input" value="${escapeAttribute(content)}">
<div class="blog-editor"><div id="blog-content-editor"></div></div>
</form>
<script type="module" src="/blog-post-form.js"></script>
<script type="module" src="/boot.js"></script>
</body></html>`;

const HARNESS_HTML = harnessHtml({ config: CONFIG, content: SEEDED_CONTENT });
const STYLED_HARNESS_HTML = harnessHtml({ config: EMPTY_CONFIG, content: '', styled: true });

const BOOT_SCRIPT = `
import Alpine from '/alpine.js';
window.Alpine = Alpine;
Alpine.start();
setTimeout(() => setTimeout(() => { window.__settled = true; }));
`;

const CSS_STUB = 'export default {};';

const QUILL_MODULE = `${fs.readFileSync(QUILL_BUNDLE, 'utf8')}
export default self.Quill?.default ?? self.Quill;
`;

let pageStylesheet = null;

async function buildPageStylesheet() {
    if (pageStylesheet === null) {
        const compiler = await compile(fs.readFileSync(BLOG_POST_FORM_STYLESHEET, 'utf8'), {
            base: path.dirname(BLOG_POST_FORM_STYLESHEET),
            onDependency: () => {},
        });

        pageStylesheet = compiler.build([]);
    }

    return pageStylesheet;
}

const luminance = (color) => (color.match(/\d+/g) ?? []).map(Number)
    .map((channel) => {
        const ratio = channel / 255;

        return ratio <= 0.03928 ? ratio / 12.92 : ((ratio + 0.055) / 1.055) ** 2.4;
    })
    .reduce((total, value, index) => total + (value * [0.2126, 0.7152, 0.0722][index]), 0);

const contrast = (foreground, background) => {
    const [lighter, darker] = [luminance(foreground), luminance(background)].sort((a, b) => b - a);

    return Math.round(((lighter + 0.05) / (darker + 0.05)) * 100) / 100;
};

async function mountEditor(page, pageErrors, { html = HARNESS_HTML } = {}) {
    page.on('pageerror', (error) => pageErrors.push(`${error.name}: ${error.message}`));

    const stylesheet = html === STYLED_HARNESS_HTML ? await buildPageStylesheet() : '';

    await page.route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === EDITOR_PATH) {
            return route.fulfill({ contentType: 'text/html', body: html });
        }

        if (pathname === '/styles/quill.snow.css') {
            return route.fulfill({ contentType: 'text/css', path: QUILL_STYLESHEET });
        }

        if (pathname === '/styles/blog-post-form.css') {
            return route.fulfill({ contentType: 'text/css', body: stylesheet });
        }

        if (pathname.endsWith('.css')) {
            return route.fulfill({ contentType: 'text/javascript', body: CSS_STUB });
        }

        if (pathname === '/blog-post-form.js') {
            return route.fulfill({ contentType: 'text/javascript', path: BLOG_POST_FORM_SCRIPT });
        }

        if (pathname === '/alpine.js') {
            return route.fulfill({ contentType: 'text/javascript', path: ALPINE_MODULE });
        }

        if (pathname === '/node_modules/quill/dist/quill.js') {
            return route.fulfill({ contentType: 'text/javascript', body: QUILL_MODULE });
        }

        if (pathname === '/boot.js') {
            return route.fulfill({ contentType: 'text/javascript', body: BOOT_SCRIPT });
        }

        return route.fulfill({ status: 404, contentType: 'text/plain', body: 'not found' });
    });

    await page.goto(`${ORIGIN}${EDITOR_PATH}`);
    await page.waitForFunction(() => window.__settled === true);
}

const readEditorColours = (page) => page.evaluate(() => {
    const over = (color, backdrop) => {
        const canvas = document.createElement('canvas');
        canvas.width = 1;
        canvas.height = 1;

        const context = canvas.getContext('2d', { willReadFrequently: true });
        context.fillStyle = backdrop;
        context.fillRect(0, 0, 1, 1);
        context.fillStyle = color;
        context.fillRect(0, 0, 1, 1);

        const [red, green, blue] = context.getImageData(0, 0, 1, 1).data;

        return `rgb(${red}, ${green}, ${blue})`;
    };

    const editor = document.querySelector('#blog-content-editor .ql-editor');
    const label = document.querySelector('.blog-editor .ql-picker.ql-header .ql-picker-label');
    const stroke = label.querySelector('.ql-stroke');
    const options = document.querySelector('.blog-editor .ql-picker.ql-header .ql-picker-options');

    const shell = over(getComputedStyle(document.querySelector('.blog-editor')).backgroundColor, 'rgb(255, 255, 255)');
    const container = over(getComputedStyle(editor.closest('.ql-container')).backgroundColor, shell);
    const toolbar = over(getComputedStyle(document.querySelector('.blog-editor .ql-toolbar')).backgroundColor, shell);
    const placeholder = getComputedStyle(editor, '::before').color;
    const pickerLabel = getComputedStyle(label).color;
    const optionsBackground = getComputedStyle(options).backgroundColor;
    const optionsText = getComputedStyle(options).color;
    const panel = over(optionsBackground, toolbar);

    return {
        container,
        toolbar,
        panel,
        placeholder,
        placeholderOnContainer: over(placeholder, container),
        pickerLabel,
        pickerLabelOnToolbar: over(pickerLabel, toolbar),
        pickerStroke: getComputedStyle(stroke).stroke,
        optionsBackground,
        optionsBorder: getComputedStyle(options).borderTopColor,
        optionsText,
        optionsTextOnPanel: over(optionsText, panel),
    };
});

test('keeps the Alpine-mounted Quill editor synced into the hidden content input', async ({ page }) => {
    const blade = fs.readFileSync(BLOG_POST_FORM_VIEW, 'utf8');
    expect(BLADE_ANCHORS.filter((anchor) => ! blade.includes(anchor))).toEqual([]);

    const pageErrors = [];
    await mountEditor(page, pageErrors);

    expect(pageErrors).toEqual([]);

    const editor = page.locator('#blog-content-editor .ql-editor');
    const hiddenInput = page.locator('#blog-content-input');

    await expect(editor).toBeVisible();
    await expect(hiddenInput).toHaveValue(NORMALIZED_CONTENT);

    await editor.click();
    await page.keyboard.press('Control+End');
    await page.keyboard.type(' Edited by QA.');

    await expect(hiddenInput).toHaveValue(EDITED_CONTENT);

    await page.evaluate(() => {
        document.getElementById('blog-content-input').value = 'stale-server-content';
        document.getElementById('blog-post-form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    });

    await expect(hiddenInput).toHaveValue(EDITED_CONTENT);

    await editor.click();
    await page.keyboard.press('Control+A');
    await page.keyboard.press('Delete');

    await expect(editor).toHaveAttribute('class', /ql-blank/);
    expect(await editor.innerHTML()).toBe(EMPTY_CONTENT);
    await expect(hiddenInput).toHaveValue('');

    expect(pageErrors).toEqual([]);
});

test('keeps the empty editor and the open heading picker readable in light and dark mode', async ({ page }) => {
    const pageErrors = [];
    await mountEditor(page, pageErrors, { html: STYLED_HARNESS_HTML });

    const editor = page.locator('#blog-content-editor .ql-editor');
    const picker = page.locator('.blog-editor .ql-picker.ql-header');
    const pickerLabel = picker.locator('.ql-picker-label');

    await expect(editor).toHaveAttribute('class', /ql-blank/);

    fs.mkdirSync(ARTIFACT_DIR, { recursive: true });
    const measured = {};

    for (const mode of ['light', 'dark']) {
        await page.evaluate((theme) => {
            document.documentElement.classList.toggle('dark', theme === 'dark');
        }, mode);

        for (const width of [390, 1440]) {
            await page.setViewportSize({ width, height: 900 });
            await page.mouse.move(0, 0);

            await page.screenshot({ path: path.join(ARTIFACT_DIR, `empty-${mode}-${width}.png`) });

            await pickerLabel.click();
            await expect(picker).toHaveClass(/ql-expanded/);
            await page.mouse.move(0, 0);

            await page.screenshot({ path: path.join(ARTIFACT_DIR, `picker-${mode}-${width}.png`) });

            const colours = await readEditorColours(page);

            measured[`${mode}-${width}`] = {
                ...colours,
                placeholderContrast: contrast(colours.placeholderOnContainer, colours.container),
                pickerLabelContrast: contrast(colours.pickerLabelOnToolbar, colours.toolbar),
                optionsTextContrast: contrast(colours.optionsTextOnPanel, colours.panel),
            };

            await pickerLabel.click();
            await expect(picker).not.toHaveClass(/ql-expanded/);
        }
    }

    fs.writeFileSync(path.join(ARTIFACT_DIR, 'colours.json'), `${JSON.stringify(measured, null, 4)}\n`);

    for (const [key, state] of Object.entries(measured)) {
        const dark = key.startsWith('dark');

        expect(state.placeholder, `${key} placeholder`).toBe(dark ? 'rgb(152, 162, 179)' : 'rgba(0, 0, 0, 0.6)');
        expect(state.pickerLabel, `${key} expanded picker label`).toBe(dark ? 'rgb(208, 213, 221)' : 'rgb(71, 84, 103)');
        expect(state.pickerStroke, `${key} expanded picker caret`).toBe(dark ? 'rgb(208, 213, 221)' : 'rgb(71, 84, 103)');
        expect(state.optionsBackground, `${key} picker panel`).toBe(dark ? 'rgb(29, 41, 57)' : 'rgb(255, 255, 255)');
        expect(state.optionsBorder, `${key} picker panel border`).toBe(dark ? 'rgb(52, 64, 84)' : 'rgb(204, 204, 204)');

        expect(state.placeholderContrast, `${key} placeholder contrast`).toBeGreaterThanOrEqual(4.5);
        expect(state.pickerLabelContrast, `${key} expanded picker label contrast`).toBeGreaterThanOrEqual(4.5);
        expect(state.optionsTextContrast, `${key} picker panel text contrast`).toBeGreaterThanOrEqual(4.5);
    }

    expect(pageErrors).toEqual([]);
});
