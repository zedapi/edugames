import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const CSS = readFileSync(path.resolve(HERE, '../../resources/online-quiz/style.css'), 'utf8');
const PAGES = JSON.parse(
    readFileSync(path.resolve(HERE, 'support/online-quiz-pages.fixture.json'), 'utf8'),
);

const page = () =>
    `<!doctype html><html lang="uz"><head><meta charset="utf-8"><style>${CSS}</style></head>
<body>${PAGES.live}</body></html>`;

const geometry = () => {
    const box = (selector) => {
        const node = document.querySelector(selector);

        return node ? Math.round(node.getBoundingClientRect().width) : 0;
    };

    return {
        wrap: box('.oq-host-page-wrap'),
        hero: box('.oq-hero'),
        heroCopy: box('.oq-hero-copy p'),
        pane: box('.oq-pane--host'),
    };
};

// The lobby is two columns from 1024px: the pane takes the 620px column, so a
// 640px cap on the wrap leaves the hero a one-word strip beside it. That is what
// a host saw on the live page while the room was opening.
for (const width of [1280, 1920]) {
    test(`the host lobby keeps its hero column at ${width}`, async ({ page: tab }) => {
        await tab.setViewportSize({ width, height: 900 });
        await tab.setContent(page(), { waitUntil: 'domcontentloaded' });

        const measured = await tab.evaluate(geometry);

        expect(measured.wrap, 'the wrap is not capped at the single-column width').toBeGreaterThan(640);
        expect(measured.pane, 'the pane keeps its column').toBeGreaterThanOrEqual(560);
        expect(measured.hero, 'the hero is a column, not a strip').toBeGreaterThanOrEqual(320);
        expect(measured.heroCopy, 'the hero paragraph is not one word per line').toBeGreaterThanOrEqual(280);
    });
}

test('the host lobby keeps the narrow cap where it is single-column', async ({ page: tab }) => {
    await tab.setViewportSize({ width: 820, height: 900 });
    await tab.setContent(page(), { waitUntil: 'domcontentloaded' });

    const measured = await tab.evaluate(geometry);

    expect(measured.wrap, 'the tablet range stays centred at 640').toBeLessThanOrEqual(640);
});

// A host who confirmed a set in the catalog is opening that room; the create
// form must not be offered in the window before it opens.
test('the create form is hidden while the confirmed room is opening', async ({ page: tab }) => {
    await tab.setViewportSize({ width: 1280, height: 900 });
    await tab.setContent(page(), { waitUntil: 'domcontentloaded' });

    const before = await tab.evaluate(() =>
        Math.round(document.querySelector('.oq-lobby-grid').getBoundingClientRect().height));

    expect(before, 'the form is there without a pending attempt').toBeGreaterThan(0);

    const after = await tab.evaluate(() => {
        document.querySelector('.oq-lobby').classList.add('is-launching');

        return Math.round(document.querySelector('.oq-lobby-grid').getBoundingClientRect().height);
    });

    expect(after, 'the form is gone while the room opens').toBe(0);
});
