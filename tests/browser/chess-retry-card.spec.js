import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

/**
 * The chess bot page's engine-failure card, built by the shipped modules
 * (resources/chess/bot.js, engine.js) against the shipped stylesheet and the real
 * five-locale strings. What it guards: the retry button stayed live after it had
 * recovered, so a second press analysed the player's own position and applied the
 * answer as the computer's move; the opponent seat kept reading "Thinking…" beside a
 * card saying the computer had failed; and the failure was never announced.
 */
const ORIGIN = 'https://chess-retry.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.woff2': 'font/woff2', '.woff': 'font/woff', '.svg': 'image/svg+xml', '.png': 'image/png' };
const LOCALES = ['en', 'uz', 'ru', 'de', 'es'];
const THEMES = ['light', 'dark'];
const WIDTHS = [390, 1280];
const ENGINE_PATH = '/assets/chess/engine/19.0.1/stockfish-19-lite-single.js';

// The locale strings come from the application itself, so the card is rated against
// the five files it ships rather than a copy of them. A php -r run can print an
// interpreter warning first, so the payload starts at its own first brace.
const dumped = execFileSync('php', ['-r', `
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
$out = [];
foreach (${JSON.stringify(LOCALES)} as $locale) {
    app()->setLocale($locale);
    $out[$locale] = ['online' => __('chess'), 'learning' => __('chess_learning')];
}
echo json_encode($out, JSON_UNESCAPED_UNICODE);
`], { cwd: ROOT, maxBuffer: 32 * 1024 * 1024 }).toString();

const STRINGS = JSON.parse(dumped.slice(dumped.indexOf('{"')));

const ICONS = readFileSync(path.join(ROOT, 'resources/views/components/menu/icon.blade.php'), 'utf8');

const iconNames = ['arrow-left', 'chevron-left', 'chevron-right', 'check', 'x', 'refresh', 'sparkles', 'info', 'warning', 'play-circle', 'ranking-star', 'trophy', 'book-open', 'eye', 'dots-horizontal', 'fullscreen-enter', 'fullscreen-exit', 'pawn', 'lightbulb', 'undo', 'flag', 'shuffle', 'volume-high', 'volume-off'];

const iconTemplate = () => iconNames
    .map((name) => {
        const match = ICONS.match(new RegExp(`@case\\('${name}'\\)([\\s\\S]*?)@break`));
        const body = match ? match[1].replace(/\{\{[\s\S]*?\}\}/g, '').trim() : '';
        return body.startsWith('<svg') ? body.replace('<svg', `<svg data-icon="${name}"`) : `<svg data-icon="${name}" viewBox="0 0 24 24" width="24" height="24"></svg>`;
    })
    .join('');

const harness = (locale, theme) => `<!doctype html><html lang="${locale}" class="h-full${theme === 'dark' ? ' dark' : ''}"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>chess retry card harness</title>
<script type="application/json" id="chess-boot">{"urls":{"hub":"/${locale}/games/chess"}}</script>
<script type="application/json" id="chess-strings">${JSON.stringify(STRINGS[locale]).replace(/</g, '\\u003c')}</script>
${viteTags(['resources/chess/bot.js'])}
</head><body class="h-full"><template id="chess-icons">${iconTemplate()}</template><div data-chess-page="bot"></div></body></html>`;

const DEAD_WORKER = 'throw new Error("worker script refused to start");';

const FAIL_ONCE_WORKER = `
let goes = 0;
let owed = null;
const REPLIES = ['e2e4', 'g1f3', 'b1c3', 'd2d4'];
self.onmessage = (event) => {
    const command = typeof event.data === 'string' ? event.data : '';
    if (command === 'uci') { self.postMessage('uciok'); return; }
    if (command === 'isready') { self.postMessage('readyok'); return; }
    if (command === 'stop') {
        if (owed) { self.postMessage('bestmove ' + owed); owed = null; }
        return;
    }
    if (command.indexOf('go') === 0) {
        goes += 1;
        if (goes === 1) { owed = 'a7a6'; return; }
        if (owed) { self.postMessage('bestmove ' + owed); owed = null; }
        const move = REPLIES[(goes - 2) % REPLIES.length];
        self.postMessage('info depth 5 seldepth 7 multipv 1 score cp 12 nodes 900 pv ' + move);
        self.postMessage('bestmove ' + move);
    }
};`;

const serve = (locale, theme, workerScript) => (route) => {
    const url = new URL(route.request().url());

    if (url.origin !== ORIGIN) {
        return route.abort();
    }

    if (url.pathname === ENGINE_PATH) {
        return route.fulfill({ status: 200, contentType: 'text/javascript', body: workerScript });
    }

    if (url.pathname === '/' || url.pathname === '/bot') {
        return route.fulfill({ status: 200, contentType: 'text/html', body: harness(locale, theme) });
    }

    if (url.pathname.startsWith('/build/')) {
        const file = path.join(BUILD_DIR, url.pathname.slice('/build/'.length));

        return existsSync(file)
            ? route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] ?? 'application/octet-stream', body: readFileSync(file) })
            : route.fulfill({ status: 404, body: '' });
    }

    return route.fulfill({ status: 404, body: '' });
};

async function openCard(page, locale, theme, workerScript) {
    await page.route('**/*', serve(locale, theme, workerScript));
    await page.goto(`${ORIGIN}/bot?level=2&color=black`, { waitUntil: 'domcontentloaded' });

    return page.locator('.chess-coach--warn');
}

test.describe('the engine-failure card', () => {
    for (const locale of LOCALES) {
        for (const theme of THEMES) {
            test(`states the failure and fits its box in ${locale} ${theme}`, async ({ page }) => {
                const errors = [];
                page.on('pageerror', (error) => errors.push(error.message));

                const card = await openCard(page, locale, theme, DEAD_WORKER);
                await expect(card).toBeVisible({ timeout: 20_000 });

                const expected = STRINGS[locale].learning.bot;
                await expect(card.locator('.chess-coach__title')).toHaveText(expected.engine_failed_title);
                await expect(card.locator('.chess-coach__text')).toHaveText(expected.engine_failed_text);

                // UI-04: the failure is announced, so a non-sighted player is not left waiting.
                await expect(page.locator('.chess-play > .chess-sr')).toContainText(expected.engine_failed_title, { timeout: 5_000 });

                // UI-03: the opponent seat must not still read "Thinking…" beside this card.
                const metas = await page.locator('.chess-strip__meta').allTextContents();
                expect(metas.join(' | ')).not.toContain(expected.thinking);

                for (const width of WIDTHS) {
                    await page.setViewportSize({ width, height: 844 });
                    await page.waitForTimeout(120);
                    const overflow = await card.evaluate((node) => [node, ...node.querySelectorAll('*')]
                        .filter((element) => element.scrollWidth > element.clientWidth + 1)
                        .map((element) => `${element.className} ${element.scrollWidth}>${element.clientWidth}`));
                    expect(overflow, `${locale} ${theme} at ${width}`).toEqual([]);
                }

                expect(errors).toEqual([]);
            });
        }
    }

    test('a recovered retry clears the card and refuses a second press', async ({ page }) => {
        test.setTimeout(120_000);
        const errors = [];
        page.on('pageerror', (error) => errors.push(error.message));

        const card = await openCard(page, 'en', 'light', FAIL_ONCE_WORKER);
        await expect(card).toBeVisible({ timeout: 40_000 });

        const retry = await card.locator('.chess-coach__buttons button').first().elementHandle();
        await retry.evaluate((node) => node.click());

        // UI-01 and UI-02: the card goes with the press, and the computer's move lands.
        await expect(page.locator('.chess-moves__m')).toHaveCount(1, { timeout: 30_000 });
        await expect(page.locator('.chess-coach--warn')).toHaveCount(0);

        const movesAfterRecovery = await page.locator('.chess-moves__m').allTextContents();

        // UI-01: the detached button still answers, and the refusal is what stops it.
        await retry.evaluate((node) => node.click());
        await page.waitForTimeout(2_000);

        expect(await page.locator('.chess-moves__m').allTextContents()).toEqual(movesAfterRecovery);
        expect(errors).toEqual([]);
    });
});
