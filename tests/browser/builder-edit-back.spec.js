import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ALPINE_SCRIPT = path.resolve(HERE, '../../node_modules/alpinejs/dist/cdn.js');
const ORIGIN = 'https://builder-back-harness.test';

const formTag = (form) => {
    const partial = readFileSync(path.resolve(HERE, `../../resources/views/pages/games/partials/${form}-form.blade.php`), 'utf8');
    const match = partial.match(/<form\b(?:"[^"]*"|[^">])*method="POST"(?:"[^"]*"|[^">])*>/);

    if (!match) {
        throw new Error(`form tag not found in ${form}-form.blade.php`);
    }

    return match[0];
};

const editFormTag = (form) => (/@(?:isset\(\$editing\)|if \(\$isEdit\))\s*autocomplete="off"\s*@end(?:isset|if)/.test(formTag(form))
    ? '<form method="POST" action="/save" autocomplete="off">'
    : '<form method="POST" action="/save">');

const pageHtml = (tag, { plain, title, revision }) => `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><title>edit</title></head>
<body>
<div ${plain ? '' : `x-data="{ title: '${title}', revision: '${revision}' }"`}>
    ${tag}
        <input type="hidden" name="revision" value="${revision}" autocomplete="off" ${plain ? '' : ':value="revision"'}>
        <input type="text" name="title" value="${title}" ${plain ? '' : 'x-model="title"'}>
    </form>
</div>
<script type="module" src="/alpine.js"></script>
</body></html>`;

async function postedAfterBack(page, tag, plain) {
    let served = { plain, title: 'Opened title', revision: 'opened' };

    await page.context().route(`${ORIGIN}/**`, async (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/alpine.js') {
            return route.fulfill({ contentType: 'text/javascript', path: ALPINE_SCRIPT });
        }

        return route.fulfill({
            contentType: 'text/html',
            headers: { 'Cache-Control': 'no-store, private' },
            body: pathname === '/edit' ? pageHtml(tag, served) : '<p>elsewhere</p>',
        });
    });

    await page.goto(`${ORIGIN}/edit`);
    await page.waitForFunction(() => Boolean(window.Alpine));
    await page.locator('[name="title"]').fill('Typed in the old tab');
    await page.goto(`${ORIGIN}/elsewhere`);
    served = { plain, title: 'Stored elsewhere', revision: 'stored' };
    await page.goBack();
    await page.waitForFunction(() => Boolean(window.Alpine));
    await page.waitForTimeout(300);

    return page.evaluate(() => Object.fromEntries(new FormData(document.querySelector('form'))));
}

for (const form of ['content-set', 'match-pairs', 'grouping', 'jeopardy', 'tickets', 'online-quiz-subject']) {
    test(`going back to the ${form} editor posts the stored text with the stored version`, async ({ page }) => {
        expect(await postedAfterBack(page, editFormTag(form), form === 'jeopardy')).toEqual({ revision: 'stored', title: 'Stored elsewhere' });
    });
}

test('without the attribute the browser lays the old text over the fresh version', async ({ page }) => {
    expect(await postedAfterBack(page, '<form method="POST" action="/save">', true)).toEqual({ revision: 'stored', title: 'Typed in the old tab' });
});
