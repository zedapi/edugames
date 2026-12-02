import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const BUILDER_SCRIPT = path.resolve(HERE, '../../resources/js/grouping-builder.js');
const ALPINE_SCRIPT = path.resolve(HERE, '../../node_modules/alpinejs/dist/cdn.js');
const FORM_PARTIAL = path.resolve(HERE, '../../resources/views/pages/games/partials/grouping-form.blade.php');
const ORIGIN = 'https://grouping-builder-harness.test';

function selectMarkup(model) {
    const blade = readFileSync(FORM_PARTIAL, 'utf8');
    const match = blade.match(new RegExp(`<select[^>]*x-model="${model.replace('.', '\\.')}"[\\s\\S]*?</select>`));

    if (!match) {
        throw new Error(`select bound to ${model} not found in grouping-form.blade.php`);
    }

    return match[0].replace(/@js\([^)]*\)\)/g, "'Group'");
}

const CONFIG = {
    initial: {
        metadata: { title: 'Saved set', language: 'uz', grade_id: '1', subject_id: 'other', visibility: 'private' },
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
};

const harnessHtml = () => `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><title>grouping harness</title></head>
<body>
<form id="builder" x-data="groupingBuilder(window.__config)">
    <template x-for="(group, index) in groups" :key="group.clientId"><div data-group>${selectMarkup('group.color')}</div></template>
    <template x-for="(element, index) in elements" :key="element.clientId"><div data-element>${selectMarkup('element.groupKey')}</div></template>
</form>
<script>window.__config = ${JSON.stringify(CONFIG)};</script>
<script src="/grouping-builder.js"></script>
<script defer src="/alpine.js"></script>
</body></html>`;

test.beforeEach(async ({ page }) => {
    await page.context().route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/') {
            return route.fulfill({ contentType: 'text/html', body: harnessHtml() });
        }

        if (pathname === '/grouping-builder.js') {
            return route.fulfill({ contentType: 'text/javascript', path: BUILDER_SCRIPT });
        }

        if (pathname === '/alpine.js') {
            return route.fulfill({ contentType: 'text/javascript', path: ALPINE_SCRIPT });
        }

        return route.fulfill({ status: 200, contentType: 'application/json', body: '{}' });
    });
});

const submitted = (page) => page.evaluate(() => {
    const data = new FormData(document.getElementById('builder'));

    return {
        colors: Array.from(document.querySelectorAll('[data-group] select')).map((select) => select.value),
        groupKeys: Array.from(document.querySelectorAll('[data-element] select')).map((select) => select.value),
        posted: Array.from(data.entries()).filter(([name]) => /\[(color|group_key)\]$/.test(name)).map(([, value]) => value),
    };
});

test('saved group colours and element assignments are what the edit form posts', async ({ page }) => {
    await page.goto(`${ORIGIN}/`);
    await expect(page.locator('[data-element] select')).toHaveCount(2);

    expect(await submitted(page)).toEqual({
        colors: ['emerald', 'amber'],
        groupKeys: ['domestic', 'wild'],
        posted: ['emerald', 'amber', 'domestic', 'wild'],
    });
});

test('a group added in the builder posts the colour it was given', async ({ page }) => {
    await page.goto(`${ORIGIN}/`);
    await expect(page.locator('[data-group] select')).toHaveCount(2);
    await page.evaluate(() => window.Alpine.$data(document.getElementById('builder')).addGroup());
    await expect(page.locator('[data-group] select')).toHaveCount(3);

    expect((await submitted(page)).colors).toEqual(['emerald', 'amber', 'violet']);
});
