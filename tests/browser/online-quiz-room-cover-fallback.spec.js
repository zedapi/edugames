import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ROOM_SCRIPT = readFileSync(path.resolve(HERE, '../../resources/online-quiz/script.js'), 'utf8');

// The room script is one IIFE with no exports, so the theme applier and its cover probe are taken
// from the shipped source and run as they are, the way the other room specs take their slices.
const THEME_START = ROOM_SCRIPT.indexOf('  function applyRoomTheme(theme) {');
const THEME_END = ROOM_SCRIPT.indexOf('  function themePresets() {');
const THEME_SOURCE = ROOM_SCRIPT.slice(THEME_START, THEME_END);

if (THEME_START < 0 || THEME_END < 0 || !THEME_SOURCE.includes('data-room-cover')) {
    throw new Error('applyRoomTheme was not found in resources/online-quiz/script.js');
}

const ORIGIN = 'https://oq-cover-fallback-harness.test';
const GOOD_COVER = `${ORIGIN}/uz/images/good-cover`;
const DENIED_COVER = `${ORIGIN}/uz/images/denied-cover`;
const SECOND_COVER = `${ORIGIN}/uz/images/second-cover`;

// A 1x1 gif, so a cover that is allowed really decodes rather than merely answering 200
const PIXEL = Buffer.from('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', 'base64');

const HARNESS_HTML = `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><title>oq cover harness</title></head>
<body><div id="oqAppShell"></div>
<script>
  var el = { appShell: document.getElementById('oqAppShell') };
  function roomBarTone() { return 'light'; }
  function roomLogoTone() { return 'light'; }
${THEME_SOURCE}
  window.applyRoomTheme = applyRoomTheme;
</script>
</body></html>`;

function theme(coverImageUrl) {
    return {
        preset: 'ocean',
        backgroundColor: '#123456',
        textColor: '#ffffff',
        useCoverImage: true,
        coverImageUrl,
    };
}

async function coverState(page) {
    return page.evaluate(() => ({
        attribute: document.getElementById('oqAppShell').getAttribute('data-room-cover'),
        image: document.getElementById('oqAppShell').style.getPropertyValue('--oq-room-theme-image').trim(),
    }));
}

test.beforeEach(async ({ context }) => {
    await context.route(`${ORIGIN}/room`, (route) =>
        route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: HARNESS_HTML }),
    );
    await context.route(GOOD_COVER, (route) => route.fulfill({ status: 200, contentType: 'image/gif', body: PIXEL }));
    await context.route(SECOND_COVER, (route) => route.fulfill({ status: 200, contentType: 'image/gif', body: PIXEL }));
    // What a player of a private subject actually gets from MediaImageController
    await context.route(DENIED_COVER, (route) => route.fulfill({ status: 404, contentType: 'text/plain', body: 'Not Found' }));
});

test('a cover the viewer may fetch stays on', async ({ page }) => {
    await page.goto(`${ORIGIN}/room`);
    await page.evaluate((t) => window.applyRoomTheme(t), theme(GOOD_COVER));

    await expect.poll(async () => (await coverState(page)).attribute).toBe('on');
    expect((await coverState(page)).image).toContain('good-cover');
});

test('a cover the viewer may not fetch gives the room back its own ground', async ({ page }) => {
    await page.goto(`${ORIGIN}/room`);
    await page.evaluate((t) => window.applyRoomTheme(t), theme(DENIED_COVER));

    await expect.poll(async () => (await coverState(page)).attribute).toBe('off');
    expect((await coverState(page)).image).toBe('none');
});

test('a refused cover cannot turn off the cover that replaced it', async ({ page }) => {
    await page.goto(`${ORIGIN}/room`);
    await page.evaluate(
        ([refused, replacement]) => {
            window.applyRoomTheme(refused);
            window.applyRoomTheme(replacement);
        },
        [theme(DENIED_COVER), theme(SECOND_COVER)],
    );

    await page.waitForTimeout(250);

    const state = await coverState(page);
    expect(state.attribute, 'the stale probe turned the new cover off').toBe('on');
    expect(state.image).toContain('second-cover');
});
