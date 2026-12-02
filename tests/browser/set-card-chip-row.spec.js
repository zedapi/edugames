import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const MANIFEST = path.resolve(HERE, '../../public/build/manifest.json');

// The card is the one the hubs render: `BrowserFixtureParityTest` fails the moment this
// file and `hub-set-card.blade.php` disagree, so a chip hidden or collapsed in the partial
// reaches these cases instead of passing them by.
const FIXTURE = fs.readFileSync(path.resolve(HERE, 'support/set-card.fixture.html'), 'utf8');

// The stylesheet's name carries a content hash, so the harness reads it from the
// manifest the build just wrote rather than from a name that goes stale on every edit.
const appCss = () => path.resolve(
    HERE,
    '../../public/build',
    JSON.parse(fs.readFileSync(MANIFEST, 'utf8'))['resources/css/app.css'].file,
);

const ORIGIN = 'https://set-card-harness.test';

// The longest real label of each locale, in the order the card renders its chips:
// game type, question count, play count, grade, subject, language.
const LOCALE_CHIPS = {
    uz: ["To'g'ri / Noto'g'ri", '20 ta savol', '3 574 marta o’ynalgan', '5-7-sinf', 'Matematika', 'UZ'],
    ru: ['Перетягивание каната', '20 вопросов', '3 574 игр', '5-7 классы', 'Математика', 'RU'],
    de: ['Richtig / Falsch', '20 Fragen', '3 574 Spiele', 'Klassen 5-7', 'Mathematik', 'DE'],
    en: ['Match Pairs', '20 questions', '3 574 plays', 'Grades 5-7', 'Mathematics', 'EN'],
    es: ['Verdadero / Falso', '20 preguntas', '3 574 partidas', 'Grados 5-7', 'Matemáticas', 'ES'],
};

const FROZEN_LABEL = 'Muzlatilgan';
const GRID_CLASS = 'grid w-full grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4';

// The shell clips what leaves it, exactly as `.app-shell-content` and
// `.dashboard-surface` do in production: a card that breaks out of its column is
// not reachable by scrolling, so the spec has to measure the break, not the scroll.
const harness = (count) => `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>set card harness</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="/app.css">
<style>body{margin:0;font-family:system-ui,sans-serif}#shell{overflow-x:clip;width:100%}#surface{overflow-x:hidden;padding:0 16px}</style>
</head><body>
<div id="shell"><div id="surface">
  <div id="grid" class="${GRID_CLASS}">
    ${Array.from({ length: count }, () => FIXTURE).join('')}
  </div>
</div></div>
<script type="module" src="/boot.js"></script>
</body></html>`;

// Alpine never boots here, so `x-data` stays inert markup and every measurement is of
// the card's own CSS. The labels are rewritten in place: the chips, their classes and
// their icons stay the partial's.
const BOOT = `
const chipsOf = (row) => Array.from(row.querySelectorAll('[data-chip]'));
const labelOf = (chip) => chip.querySelector('span');
const rowsOf = () => Array.from(document.querySelectorAll('article .flex-wrap'));
const authorOf = (article) => article.querySelector('.text-xs span.truncate');

window.__harness = {
    applyLabels(labels) {
        rowsOf().forEach((row) => chipsOf(row).forEach((chip, index) => {
            if (labels[index] !== undefined) {
                labelOf(chip).textContent = labels[index];
            }
        }));
    },
    // The frozen badge is the seventh chip and renders only for a frozen set, so the
    // case clones a chip of the partial and relabels it rather than hand-writing one.
    addFrozenChip(label) {
        rowsOf().forEach((row) => {
            const clone = chipsOf(row)[0].cloneNode(true);
            labelOf(clone).textContent = label;
            row.insertBefore(clone, row.firstChild);
        });
    },
    retitle(title) {
        document.querySelectorAll('article h2').forEach((node) => { node.textContent = title; });
    },
    rename(author) {
        document.querySelectorAll('article').forEach((article) => { authorOf(article).textContent = author; });
    },
    rowState(index = 0) {
        const row = rowsOf()[index];
        const chips = chipsOf(row);
        const visible = chips.filter((c) => window.getComputedStyle(c).display !== 'none');
        const author = authorOf(row.closest('article'));

        return {
            chips: chips.length,
            visible: visible.length,
            visibleLabels: visible.map((c) => c.textContent.trim()),
            rows: new Set(visible.map((c) => Math.round(c.getBoundingClientRect().top))).size,
            widest: Math.round(Math.max(...chips.map((c) => c.getBoundingClientRect().width))),
            rowWidth: Math.round(row.clientWidth),
            clippedLabels: chips.filter((c) => labelOf(c).scrollWidth > labelOf(c).clientWidth).length,
            overflowBadges: document.querySelectorAll('[data-chip-overflow]').length,
            rowOverflow: row.scrollWidth - row.clientWidth,
            authorLines: Math.round(author.getBoundingClientRect().height / 16),
            authorClipped: author.scrollWidth > author.clientWidth,
        };
    },
    cardState() {
        const cards = Array.from(document.querySelectorAll('article'));
        const limit = window.innerWidth;

        return {
            columnTrack: window.getComputedStyle(document.getElementById('grid')).gridTemplateColumns,
            cardWidth: Math.round(cards[0].getBoundingClientRect().width),
            widestRight: Math.round(Math.max(...cards.map((c) => c.getBoundingClientRect().right))),
            pastViewport: cards.filter((c) => c.getBoundingClientRect().right > limit + 1).length,
            documentOverflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
            viewport: limit,
        };
    },
    dropColumnFloor() {
        document.getElementById('grid').classList.remove('grid-cols-1');
    },
};
document.documentElement.dataset.ready = '1';
`;

async function open(page, labels, { cards = 1 } = {}) {
    await page.route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/card') {
            return route.fulfill({ contentType: 'text/html', body: harness(cards) });
        }

        if (pathname === '/app.css') {
            return route.fulfill({ contentType: 'text/css', path: appCss() });
        }

        if (pathname === '/boot.js') {
            return route.fulfill({ contentType: 'text/javascript', body: BOOT });
        }

        return route.fulfill({ status: 404, body: '' });
    });

    await page.goto(`${ORIGIN}/card`);
    await page.waitForSelector('html[data-ready="1"]');
    await page.evaluate((applied) => window.__harness.applyLabels(applied), labels);
    await page.evaluate(() => document.fonts.ready);
}

const PHONE_WIDTHS = [320, 360, 375, 390, 414, 480, 560, 639];
const CARD_WIDTHS = [375, 768, 1536];
const LONG_AUTHOR = 'Muallif: Sayyora Abdulazizovna Toshkent 25-maktab o’qituvchisi';

test.describe('set card chip strip', () => {
    for (const [locale, chips] of Object.entries(LOCALE_CHIPS)) {
        for (const width of CARD_WIDTHS) {
            test(`${locale} shows every chip at a ${width}px viewport`, async ({ page }) => {
                await page.setViewportSize({ width, height: 900 });
                await open(page, chips);

                const state = await page.evaluate(() => window.__harness.rowState());

                expect(state.chips, 'the partial must still render its six chips').toBe(chips.length);
                expect(state.visible, `${locale}@${width} hid a chip`).toBe(chips.length);
                expect(state.visibleLabels).toEqual(chips);
                expect(state.overflowBadges, `${locale}@${width} collapsed chips into a badge`).toBe(0);
                expect(state.rowOverflow, `${locale}@${width} overflowed its card`).toBeLessThanOrEqual(1);
            });
        }
    }

    for (const width of PHONE_WIDTHS) {
        test(`every card stays inside its column at ${width}px`, async ({ page }) => {
            await page.setViewportSize({ width, height: 880 });
            await open(page, LOCALE_CHIPS.ru, { cards: 6 });

            const state = await page.evaluate(() => window.__harness.cardState());

            expect(state.pastViewport, `${width}px: cards clipped out of reach`).toBe(0);
            expect(state.widestRight).toBeLessThanOrEqual(state.viewport);
            expect(state.documentOverflow).toBe(0);
        });
    }

    test('a frozen card wraps its seventh chip inside its column', async ({ page }) => {
        await page.setViewportSize({ width: 320, height: 880 });
        await open(page, LOCALE_CHIPS.ru, { cards: 6 });
        await page.evaluate((label) => window.__harness.addFrozenChip(label), FROZEN_LABEL);

        const state = await page.evaluate(() => window.__harness.rowState());
        const cards = await page.evaluate(() => window.__harness.cardState());

        expect(state.chips).toBe(LOCALE_CHIPS.ru.length + 1);
        expect(state.visible).toBe(LOCALE_CHIPS.ru.length + 1);
        expect(state.visibleLabels[0]).toBe(FROZEN_LABEL);
        expect(state.rowOverflow).toBeLessThanOrEqual(1);
        expect(cards.pastViewport).toBe(0);
        expect(cards.documentOverflow).toBe(0);
    });

    // `grid-cols-1` is load-bearing and stays: a title with no break opportunity raises the
    // card's min-content width, and the implicit auto track the grid falls back to without
    // the floor is sized by it. The markup guard lives in SetPageDescriptionTest.
    test('the column floor holds a card whose title cannot break inside its track', async ({ page }) => {
        await page.setViewportSize({ width: 375, height: 880 });
        await open(page, LOCALE_CHIPS.ru, { cards: 3 });
        await page.evaluate(() => window.__harness.retitle('Takrorlashtoplamimatematikasinflaruchunjudauzunnom'));

        const held = await page.evaluate(() => window.__harness.cardState());

        await page.evaluate(() => window.__harness.dropColumnFloor());
        const broken = await page.evaluate(() => window.__harness.cardState());

        expect(held.pastViewport).toBe(0);
        expect(held.documentOverflow).toBe(0);
        expect(broken.pastViewport, 'the implicit auto track must be what breaks the card out').toBeGreaterThan(0);
        expect(broken.cardWidth).toBeGreaterThan(held.cardWidth);
    });

    test('a chip wider than the card is cut with an ellipsis instead of overflowing it', async ({ page }) => {
        await page.setViewportSize({ width: 375, height: 900 });
        await open(page, ['Perkataanyangsangatpanjangsekaliuntuksatucipyangtunggaldanpenuh']);

        const state = await page.evaluate(() => window.__harness.rowState());

        expect(state.widest).toBeLessThanOrEqual(state.rowWidth);
        expect(state.clippedLabels).toBe(1);
        expect(state.rowOverflow).toBeLessThanOrEqual(1);
    });

    test('a long author name stays on one line and is cut with an ellipsis', async ({ page }) => {
        await page.setViewportSize({ width: 375, height: 900 });
        await open(page, LOCALE_CHIPS.uz);
        await page.evaluate((author) => window.__harness.rename(author), LONG_AUTHOR);

        const state = await page.evaluate(() => window.__harness.rowState());

        expect(state.authorLines).toBeLessThanOrEqual(1);
        expect(state.authorClipped).toBe(true);
    });
});
