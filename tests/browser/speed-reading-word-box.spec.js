import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

/**
 * The split word's box on the shipped board markup
 * (tests/browser/support/speed-reading-board.fixture.json, kept equal to the Blade render
 * by SpeedReadingBoardFixtureTest). What it guards: a syllable-split word at the largest
 * font step neither pushes the paragraph past a phone viewport nor breaks inside one
 * syllable, under a coarse pointer and a fine one, and a token the splitter keeps whole
 * still wraps on its own break opportunities instead of overflowing.
 */
const ORIGIN = 'https://speed-reading-word-box.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2', '.woff': 'font/woff', '.mp3': 'audio/mpeg' };
const FIXTURE = JSON.parse(readFileSync(new URL('./support/speed-reading-board.fixture.json', import.meta.url), 'utf8'));
const WIDTHS = [320, 360, 390];
const LARGEST_FONT_STEP = '4';
const WHOLE_TOKENS = ['ijtimoiy-iqtisodiy-madaniy', "ijtimoiy-iqtisodiy-madaniy-ma'rifiy-huquqiy-siyosiy"];

const page = (theme) => `<!doctype html><html lang="uz" class="h-full${theme === 'dark' ? ' dark' : ''}"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="harness">
<title>reading word box harness</title>
${viteTags(FIXTURE.entries)}
${FIXTURE.scene}
</head><body class="h-full${theme === 'dark' ? ' dark bg-gray-900' : ''}">${FIXTURE.consents.uz}${FIXTURE.boards.uz_syllables}</body></html>`;

const serve = (theme) => (route) => {
    const url = new URL(route.request().url());

    if (url.origin !== ORIGIN) {
        return route.abort();
    }

    if (url.pathname === '/' || url.pathname.startsWith('/uz/games/speed-reading')) {
        return route.fulfill({ status: 200, contentType: 'text/html', body: page(theme) });
    }

    const file = url.pathname.startsWith('/build/')
        ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
        : path.join(ROOT, 'public', url.pathname);

    if (existsSync(file) && statSync(file).isFile()) {
        return route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) });
    }

    return route.fulfill({ status: 404, body: '' });
};

async function open(page, { theme = 'light', width = 390, height = 844 } = {}) {
    await page.setViewportSize({ width, height });
    await page.context().route('**/*', serve(theme));
    await page.addInitScript(([mode, step]) => {
        window.localStorage.setItem('edugames:theme', mode);
        window.localStorage.setItem('edugames:speed-reading:font-step', step);
    }, [theme, LARGEST_FONT_STEP]);
    await page.emulateMedia({ colorScheme: theme });
    await page.goto(`${ORIGIN}/`);
    await page.waitForFunction(() => Boolean(document.querySelector('.sread-board')?._x_dataStack));
    await page.evaluate(() => document.fonts.ready);
    await page.waitForFunction(() => getComputedStyle(document.querySelector('.sread-board')).getPropertyValue('--sread-font-scale').trim() === '1.6');

    expect(await page.evaluate(() => document.documentElement.classList.contains('dark'))).toBe(theme === 'dark');
    expect(await page.evaluate(() => Boolean(document.getElementById('cookieConsentBanner')) && !document.getElementById('cookieConsentBanner').hidden)).toBe(true);
}

const measure = (page) => page.evaluate(() => {
    const words = [...document.querySelectorAll('.sread-word')].map((word) => {
        const paragraph = word.closest('.sread-paragraph');
        const syllables = [...word.querySelectorAll('.sread-syllable')];

        // A syllable is a flex item, so its own border box is one rect however its text wraps;
        // a range over its contents reports a rect per line box.
        const lines = (node) => {
            const range = document.createRange();
            range.selectNodeContents(node);

            return new Set([...range.getClientRects()].map((rect) => Math.round(rect.top))).size;
        };

        return {
            text: word.textContent,
            syllables: syllables.length,
            overflowsParagraph: Math.round(word.getBoundingClientRect().right - paragraph.getBoundingClientRect().right),
            textLines: Math.max(1, ...syllables.map(lines)),
            splitSyllables: syllables
                .filter((syllable) => lines(syllable) > 1)
                .map((syllable) => syllable.textContent),
        };
    });

    return {
        fontSize: parseFloat(getComputedStyle(document.querySelector('.sread-word')).fontSize),
        documentScrollWidth: document.documentElement.scrollWidth,
        documentClientWidth: document.documentElement.clientWidth,
        paragraphOverflow: [...document.querySelectorAll('.sread-paragraph')]
            .map((paragraph) => paragraph.scrollWidth - paragraph.clientWidth),
        split: words.filter((word) => word.syllables > 1),
        whole: words.filter((word) => word.syllables === 1),
    };
});

for (const [pointer, hasTouch] of [['touch', true], ['mouse', false]]) {
    test.describe(`${pointer} pointer`, () => {
        test.use({ hasTouch });

        for (const theme of ['light', 'dark']) {
            for (const width of WIDTHS) {
                test(`the split word stays inside its box at ${width}px in ${theme}`, async ({ page }) => {
                    await open(page, { theme, width });

                    const measured = await measure(page);

                    expect(measured.split.length).toBeGreaterThan(0);
                    expect(measured.fontSize).toBeGreaterThan(24);
                    expect(measured.documentScrollWidth).toBeLessThanOrEqual(measured.documentClientWidth + 1);

                    for (const overflow of measured.paragraphOverflow) {
                        expect(overflow).toBeLessThanOrEqual(1);
                    }

                    for (const word of measured.split) {
                        expect(word.overflowsParagraph, `${word.text} overflows its paragraph`).toBeLessThanOrEqual(1);
                        expect(word.splitSyllables, `${word.text} broke inside a syllable`).toEqual([]);
                    }

                    for (const token of WHOLE_TOKENS) {
                        const word = measured.whole.find((candidate) => candidate.text === token);

                        expect(word, `${token} is not on the board`).toBeTruthy();
                        expect(word.overflowsParagraph, `${token} overflows its paragraph`).toBeLessThanOrEqual(1);
                        expect(word.textLines, `${token} never wrapped`).toBeGreaterThan(1);
                    }
                });
            }
        }
    });
}
