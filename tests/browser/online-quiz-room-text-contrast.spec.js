import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ROOM_STYLESHEET = path.resolve(HERE, '../../resources/online-quiz/style.css');

const ORIGIN = 'https://oq-room-harness.test';
const PRESETS = ['yellow', 'spring', 'ocean', 'berry', 'midnight'];

// A solid cover stands in for a photo: a light one is the worst ground for white ink, a dark one the
// worst for dark ink, so between them every preset's forced ink meets its failing case.
const COVERS = {
    light: '#f2f2f4',
    dark: '#121318',
};

const HARNESS_HTML = `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><title>oq room harness</title>
<link rel="stylesheet" href="/online-quiz.css">
<style>html,body{margin:0}</style>
</head>
<body>
<main class="oq-host-page-main">
  <div class="oq-host-page-wrap">
    <div class="space-y-6 online-quiz-app is-room-active" id="oqAppShell">
      <section class="oq-room" id="oqRoom">
        <div class="oq-room-body" id="oqRoomBody">
          <div class="oq-stage" id="oqStage">
            <div class="oq-question-card" id="oqQuestionCard">
              <h3 id="oqQuestionText">Yer sayyorasining eng baland cho'qqisi qaysi?</h3>
            </div>
          </div>
        </div>
      </section>
    </div>
  </div>
</main>
</body></html>`;

function channel(value) {
    const c = value / 255;
    return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
}

function luminance([r, g, b]) {
    return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
}

function contrast(front, back) {
    const a = luminance(front);
    const b = luminance(back);
    const ratio = (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
    return Math.round(ratio * 100) / 100;
}

// Chromium serialises a `color-mix()` result as `color(srgb r g b / a)` with 0-1 channels, so a
// reader that assumes 0-255 turns white into black and reports a failure the page does not have.
function parseColor(value) {
    const text = String(value).trim();
    if (text === '' || text === 'none' || text === 'transparent') return { rgb: [0, 0, 0], alpha: 0 };

    const parts = text.match(/[\d.]+/g);
    if (!parts) throw new Error(`unreadable colour ${value}`);

    const numbers = parts.map(Number);
    const unit = text.startsWith('color(') ? 255 : 1;
    const [r, g, b] = numbers.slice(0, 3).map((c) => c * unit);
    const alpha = numbers.length > 3 ? numbers[3] : 1;

    return { rgb: [r, g, b], alpha };
}

function over(front, frontAlpha, back) {
    return front.map((c, i) => Math.round(c * frontAlpha + back[i] * (1 - frontAlpha)));
}

function hexToRgb(hex) {
    return [1, 3, 5].map((at) => parseInt(hex.slice(at, at + 2), 16));
}

async function openRoom(page, { preset, cover, mode }) {
    await page.emulateMedia({ colorScheme: mode });
    await page.setViewportSize({ width: 1280, height: 860 });
    await page.goto(`${ORIGIN}/room`);
    await page.evaluate(
        ({ preset: themePreset, coverColor }) => {
            document.body.classList.add('oq-live-room-active', 'oq-live-host-room');
            const shell = document.getElementById('oqAppShell');
            shell.setAttribute('data-room-theme', themePreset);
            shell.setAttribute('data-room-status', 'question');
            shell.setAttribute('data-room-cover', coverColor ? 'on' : 'off');
            if (coverColor) {
                shell.style.setProperty('--oq-room-theme-image', `linear-gradient(${coverColor}, ${coverColor})`);
            }
        },
        { preset, coverColor: cover ? COVERS[cover] : null },
    );
}

// The ground under the heading: its own background when it has one, otherwise the cover the
// `[data-room-cover="on"]` layers paint, composited through the scrim that sits over them.
async function readGround(page, coverHex) {
    const read = await page.evaluate(() => {
        const text = document.getElementById('oqQuestionText');
        const shell = document.getElementById('oqAppShell');
        const style = getComputedStyle(text);
        const scrim = getComputedStyle(shell, '::after');
        return {
            color: style.color,
            background: style.backgroundColor,
            shadow: style.textShadow,
            scrim: scrim.background || scrim.backgroundColor,
        };
    });

    const ink = parseColor(read.color);
    const own = parseColor(read.background);

    if (own.alpha > 0.9) {
        return { ink, ground: own.rgb, plated: true, shadow: read.shadow };
    }

    const scrim = parseColor(read.scrim);
    const ground = over(scrim.rgb, scrim.alpha, hexToRgb(coverHex));
    return { ink, ground, plated: false, shadow: read.shadow };
}

test.beforeEach(async ({ context }) => {
    await context.route(`${ORIGIN}/room`, (route) =>
        route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: HARNESS_HTML }),
    );
    await context.route(`${ORIGIN}/online-quiz.css`, (route) =>
        route.fulfill({ status: 200, contentType: 'text/css; charset=utf-8', body: fs.readFileSync(ROOM_STYLESHEET, 'utf8') }),
    );
});

for (const mode of ['light', 'dark']) {
    for (const coverName of Object.keys(COVERS)) {
        for (const preset of PRESETS) {
            test(`the room question clears 4.5:1 on ${preset} over a ${coverName} cover in ${mode} mode`, async ({ page }) => {
                await openRoom(page, { preset, cover: coverName, mode });
                const { ink, ground, plated } = await readGround(page, COVERS[coverName]);

                const ratio = contrast(ink.rgb, ground);

                expect(
                    ratio,
                    `${preset}/${coverName}/${mode}: ink rgb(${ink.rgb}) on rgb(${ground}), plated=${plated}`,
                ).toBeGreaterThanOrEqual(4.5);
            });
        }
    }
}

test('the heading keeps its own ground, so the cover cannot decide its contrast', async ({ page }) => {
    await openRoom(page, { preset: 'ocean', cover: 'light', mode: 'light' });
    const light = await readGround(page, COVERS.light);

    await openRoom(page, { preset: 'ocean', cover: 'dark', mode: 'light' });
    const dark = await readGround(page, COVERS.dark);

    expect(light.plated, 'the heading has no ground of its own over a light cover').toBe(true);
    expect(dark.plated, 'the heading has no ground of its own over a dark cover').toBe(true);
    expect(dark.ground, 'the heading ground followed the cover').toEqual(light.ground);
});
