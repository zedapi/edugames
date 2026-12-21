import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

/**
 * The advantage bar's number, built by the shipped module (resources/chess/evalbar.js)
 * against the shipped stylesheet. What it guards: the readout carried the colour of the
 * band it was guessed to sit on, so at a five-to-ten-pawn lead it took the band's own
 * colour and disappeared. The ground behind it is now its own, in every orientation and
 * at every score.
 */
const ORIGIN = 'https://chess-evalbar.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.woff2': 'font/woff2', '.woff': 'font/woff' };
const WIDTHS = [390, 1280];
const SCORES = [-1000, -950, -800, -600, -500, -300, -100, 0, 100, 300, 500, 600, 800, 950, 1000];

const page = (theme) => `<!doctype html><html lang="en" class="h-full${theme === 'dark' ? ' dark' : ''}"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>chess eval bar harness</title>
${viteTags(['resources/chess/bot.js'], { scripts: false })}
<style>body { margin: 0 } #host { display: flex; align-items: stretch; height: 320px; width: 60px; margin: 20px }</style>
</head><body class="h-full"><div id="host"></div>
<script type="module">
import {createEvalBar} from '/src/chess/evalbar.js';
const bar = createEvalBar({t: (key) => key});
document.getElementById('host').append(bar.node);
window.evalBar = bar;
</script>
</body></html>`;

const serve = (theme) => (route) => {
    const url = new URL(route.request().url());

    if (url.origin !== ORIGIN) {
        return route.abort();
    }

    if (url.pathname === '/') {
        return route.fulfill({ status: 200, contentType: 'text/html', body: page(theme) });
    }

    const file = url.pathname.startsWith('/build/')
        ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
        : path.join(ROOT, 'resources', url.pathname.slice('/src/'.length));

    if (url.pathname.startsWith('/src/') || url.pathname.startsWith('/build/')) {
        if (existsSync(file) && statSync(file).isFile()) {
            return route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) });
        }
    }

    return route.fulfill({ status: 404, body: '' });
};

function ratio(foreground, background) {
    const luminance = (rgb) => {
        const channel = rgb.map((value) => {
            const unit = value / 255;

            return unit <= 0.03928 ? unit / 12.92 : ((unit + 0.055) / 1.055) ** 2.4;
        });

        return 0.2126 * channel[0] + 0.7152 * channel[1] + 0.0722 * channel[2];
    };
    const [a, b] = [luminance(foreground), luminance(background)].sort((x, y) => y - x);

    return (a + 0.05) / (b + 0.05);
}

const rgbOf = (text) => text.match(/\d+(\.\d+)?/g).slice(0, 3).map(Number);
const alphaOf = (text) => {
    const parts = text.match(/\d+(\.\d+)?/g) || [];

    return parts.length > 3 ? Number(parts[3]) : 1;
};

async function open(page, { theme = 'light', width = 390 } = {}) {
    await page.setViewportSize({ width, height: 900 });
    await page.context().route('**/*', serve(theme));
    await page.goto(`${ORIGIN}/`);
    await page.waitForFunction(() => Boolean(window.evalBar));
}

const readout = (page, cp, flipped) => page.evaluate(async ([score, flip]) => {
    window.evalBar.setOrientation(flip ? 'black' : 'white');
    window.evalBar.set({ cp: score, mate: null }, 'w');
    await new Promise((resolve) => setTimeout(resolve, 450));

    const value = document.querySelector('.chess-eval__value');
    const style = getComputedStyle(value);
    const box = value.getBoundingClientRect();

    return {
        text: value.textContent,
        color: style.color,
        background: style.backgroundColor,
        fillHeight: getComputedStyle(document.querySelector('.chess-eval__fill')).height,
        topmost: document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2) === value,
    };
}, [cp, flipped]);

for (const width of WIDTHS) {
    for (const theme of ['light', 'dark']) {
        for (const flipped of [false, true]) {
            test(`the readout keeps its ground at ${width}px in ${theme}, ${flipped ? 'black' : 'white'} at the bottom`, async ({ page }) => {
                await open(page, { theme, width });

                for (const cp of SCORES) {
                    const measured = await readout(page, cp, flipped);
                    const where = `cp ${cp}, ${theme}, flip ${flipped}, fill ${measured.fillHeight}`;

                    expect(measured.text, where).not.toBe('');
                    expect(alphaOf(measured.background), `${where}: readout ground is see-through`).toBe(1);
                    expect(measured.topmost, `${where}: the fill paints over the readout`).toBe(true);
                    expect(ratio(rgbOf(measured.color), rgbOf(measured.background)), where).toBeGreaterThanOrEqual(4.5);
                }
            });
        }
    }
}

test('the waiting bar shows no empty plate', async ({ page }) => {
    await open(page, {});

    const pending = await page.evaluate(() => {
        const value = document.querySelector('.chess-eval__value');

        return { text: value.textContent, background: getComputedStyle(value).backgroundColor };
    });

    expect(pending.text).toBe('');
    expect(alphaOf(pending.background)).toBe(0);
});
