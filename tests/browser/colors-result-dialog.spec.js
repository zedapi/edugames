import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const MANIFEST = path.resolve(HERE, '../../public/build/manifest.json');
const FIXTURE = path.resolve(HERE, 'support/colors-result.fixture.html');

// The page loads the shared base sheet from a chunk of its own, so an entry's `css`
// alone is half the cascade: the harness walks the imports the way `@vite` does.
const colorsCss = () => {
    const manifest = JSON.parse(fs.readFileSync(MANIFEST, 'utf8'));
    const files = [];
    const seen = new Set();

    const walk = (key) => {
        if (seen.has(key) || !manifest[key]) {
            return;
        }

        seen.add(key);
        (manifest[key].imports ?? []).forEach(walk);
        (manifest[key].css ?? []).forEach((file) => {
            if (!files.includes(file)) {
                files.push(file);
            }
        });
    };

    walk('resources/free-games/colors/entry.js');

    return files.map((file) => path.resolve(HERE, '../../public/build', file));
};

const ORIGIN = 'https://colors-harness.test';

const harness = () => `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><title>colors result harness</title>
${colorsCss().map((_, index) => `<link rel="stylesheet" href="/colors-${index}.css">`).join('')}<style>body{margin:0}</style>
</head><body>
<div class="free-game-page" data-game="colors">${fs.readFileSync(FIXTURE, 'utf8')}</div>
<script>
    const modal = document.getElementById('modal');
    modal.classList.add('is-open');
    // What the game writes: script.js sets the hero and the score stat from one value.
    document.getElementById('result-score').textContent = '130';
    const scoreStat = document.getElementById('final-score');
    if (scoreStat) { scoreStat.textContent = '130'; }
    document.getElementById('final-level').textContent = '14';
    document.getElementById('final-time').textContent = '33s';
    document.getElementById('result-motivation').textContent = 'Diqqatni jamlab, farqli rangni topishga harakat qiling.';
</script>
</body></html>`;

async function open(page, size) {
    await page.route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/result') {
            return route.fulfill({ contentType: 'text/html', body: harness() });
        }

        const sheet = pathname.match(/^\/colors-(\d+)\.css$/);

        if (sheet) {
            return route.fulfill({ contentType: 'text/css', path: colorsCss()[Number(sheet[1])] });
        }

        return route.fulfill({ status: 404, body: '' });
    });

    await page.setViewportSize(size);
    await page.goto(`${ORIGIN}/result`);
    await page.waitForTimeout(80);
}

const state = (page) => page.evaluate(() => {
    const card = document.querySelector('.modal-card');
    const buttons = document.querySelector('.modal-buttons');
    const box = card.getBoundingClientRect();
    const buttonsBox = buttons.getBoundingClientRect();
    const numbers = Array.from(card.querySelectorAll('.modal-score, .modal-stat-value')).map((node) => node.textContent.trim());

    return {
        cardScrolls: card.scrollHeight - card.clientHeight,
        cardHeight: Math.round(box.height),
        actionsVisible: buttonsBox.bottom <= window.innerHeight + 1 && buttonsBox.bottom <= box.bottom + 1,
        actionRows: new Set(Array.from(buttons.children).map((child) => Math.round(child.getBoundingClientRect().top))).size,
        numbers,
        duplicates: numbers.length - new Set(numbers).size,
        feedbackHeight: Math.round(document.querySelector('.result-feedback-slot').getBoundingClientRect().height),
        statColumns: window.getComputedStyle(document.querySelector('.modal-stats')).gridTemplateColumns.split(' ').length,
    };
});

const showNotice = (page) => page.evaluate(() => {
    const notice = document.getElementById('score-save-notice');
    notice.textContent = 'Bu natija reytingga saqlanmadi. Aloqani tekshirib, yana o‘ynang.';
    notice.hidden = false;
});

const SIZES = [
    { width: 1366, height: 768 },
    { width: 1440, height: 900 },
    { width: 390, height: 844 },
];

// A phone turned sideways: the brief named only portrait, and the dialog scrolled its
// own actions out of reach here.
const LANDSCAPE = [
    { width: 844, height: 390 },
    { width: 740, height: 360 },
];

test.describe('colors result dialog', () => {
    for (const size of SIZES) {
        test(`shows its whole result at ${size.width}x${size.height}`, async ({ page }) => {
            await open(page, size);

            const result = await state(page);

            expect(result.cardScrolls, 'the dialog scrolls inside itself').toBeLessThanOrEqual(1);
            expect(result.actionsVisible, 'the actions fell below the fold').toBe(true);
            expect(result.duplicates, `the same number twice: ${result.numbers.join(', ')}`).toBe(0);
            expect(result.feedbackHeight, 'a band is reserved for a hidden notice').toBeLessThanOrEqual(8);
        });
    }

    for (const size of LANDSCAPE) {
        test(`keeps its actions reachable at ${size.width}x${size.height}`, async ({ page }) => {
            await open(page, size);

            const result = await state(page);

            expect(result.actionsVisible, 'the actions fell below the fold').toBe(true);
            expect(result.cardScrolls, 'the dialog scrolls its own actions away').toBeLessThanOrEqual(1);

            await showNotice(page);
            const warned = await state(page);

            expect(warned.actionsVisible, 'the save warning pushed the actions out of reach').toBe(true);
        });
    }

    for (const size of [{ width: 320, height: 568 }, { width: 360, height: 760 }, { width: 390, height: 844 }]) {
        test(`holds the two result numbers in one row at ${size.width}px`, async ({ page }) => {
            await open(page, size);

            const result = await state(page);

            expect(result.statColumns, 'the stats stacked where this dialog keeps them side by side').toBe(2);
            expect(result.duplicates).toBe(0);
        });
    }

    test('reserves nothing for a warning that is usually absent, and stays reachable when one lands', async ({ page }) => {
        await open(page, { width: 390, height: 844 });

        const idle = await state(page);

        await showNotice(page);
        const warned = await state(page);

        expect(idle.feedbackHeight, 'a band is held for a notice that is not there').toBeLessThanOrEqual(8);
        expect(warned.feedbackHeight).toBeGreaterThan(20);
        expect(warned.actionsVisible, 'the warning pushed the actions out of reach').toBe(true);
        expect(warned.cardHeight).toBeGreaterThan(idle.cardHeight);
    });

    test('prints a record line and a save warning one under the other, never on top', async ({ page }) => {
        await open(page, { width: 390, height: 844 });

        await page.evaluate(() => {
            document.getElementById('new-record-text').textContent = 'Yangi rekord!';
        });
        await showNotice(page);

        const boxes = await page.evaluate(() => {
            const record = document.getElementById('new-record-text').getBoundingClientRect();
            const alert = document.querySelector('.result-save-alert').getBoundingClientRect();

            return { recordBottom: Math.round(record.bottom), alertTop: Math.round(alert.top), recordTop: Math.round(record.top) };
        });

        expect(boxes.alertTop).toBeGreaterThanOrEqual(boxes.recordBottom);
        expect(boxes.alertTop).toBeGreaterThan(boxes.recordTop);
    });

    test('stacks its three actions on a narrow phone instead of cramming them', async ({ page }) => {
        await open(page, { width: 360, height: 760 });

        const result = await state(page);

        expect(result.actionRows).toBe(3);
        expect(result.actionsVisible).toBe(true);
    });
});
