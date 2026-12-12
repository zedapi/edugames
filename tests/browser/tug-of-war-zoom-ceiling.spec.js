import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, playPage, read } from './support/play-page.mjs';

const ORIGIN = 'https://tug-zoom-harness.test';
const CONSENT_KEY = 'edugames:cookie-consent';
const SETTINGS_KEY = 'edugames:tug-of-war:settings';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.mp3': 'audio/mpeg', '.woff2': 'font/woff2' };

const tugI18n = () => {
    const entries = {};

    for (const [, key, value] of read('lang/en/tug_of_war.php').matchAll(/'([a-zA-Z0-9_]+)'\s*=>\s*'((?:\\'|[^'])*)'/g)) {
        entries[key] = value.replace(/\\'/g, "'");
    }

    return entries;
};

const boot = () => `
window.__EDUGAMES_SECURITY__ = { enabled: false, threshold: 160 };
window.__GAME_CONFIG__ = ${JSON.stringify({
    questionsUrl: `${ORIGIN}/questions`,
    homeUrl: `${ORIGIN}/`,
    playToken: null,
    playTokenUrl: null,
    startRoundUrl: null,
    submitResultUrl: null,
    roundTtlSeconds: 600,
    resultViewer: null,
    previousResultViewers: [],
    securityEnabled: false,
    mode: 'quiz',
    demoSlug: null,
    feedbackSounds: { correct: `${ORIGIN}/true.mp3`, wrong: `${ORIGIN}/false.mp3` },
})};
window.__TUG_AUDIO_PANEL__ = { tracks: [] };
window.__TUG_I18N__ = ${JSON.stringify({ en: tugI18n() })};
`;

const serve = (route) => {
    const url = new URL(route.request().url());

    if (url.pathname === '/') {
        return route.fulfill({ status: 200, contentType: 'text/html', body: playPage('tug-of-war', boot()) });
    }

    if (url.pathname === '/questions') {
        return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, questions: [] }) });
    }

    const file = url.pathname.startsWith('/build/')
        ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
        : path.join(ROOT, 'public', url.pathname);

    if (existsSync(file) && statSync(file).isFile()) {
        return route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) });
    }

    return route.fulfill({ status: 404, body: '' });
};

async function open(page, storedPercent) {
    await page.context().route('**/*', serve);
    await page.addInitScript(({ consentKey, settingsKey, percent }) => {
        window.localStorage.setItem(consentKey, JSON.stringify({ version: '9999-12-31', analytics: true, decidedAt: new Date(0).toISOString() }));
        window.localStorage.setItem(settingsKey, JSON.stringify({ boardZoomPercent: percent }));
    }, { consentKey: CONSENT_KEY, settingsKey: SETTINGS_KEY, percent: storedPercent });

    await page.goto(`${ORIGIN}/`);
    await expect(page.locator('#gameBoard')).toBeVisible();
    await page.waitForTimeout(600);
    await openViewControls(page);
}

// The cluster ships collapsed and swallows the pointer, so the zoom controls are
// reached through its own toggle rather than by waiting for them to appear.
async function openViewControls(page) {
    if (await page.locator('#viewControls.is-collapsed').count() === 0) return;

    await page.locator('#viewSettingsBtn').click();
    await expect(page.locator('#viewControls')).not.toHaveClass(/is-collapsed/);
}

// `.game-shell` clips, and `.game-stage` is `transform: scale`, so layout size
// never grows: the rendered box is read with getBoundingClientRect and compared
// against the shell's own content box.
const zoomState = (settingsKey) => {
    const shell = document.querySelector('.game-shell');
    const board = document.getElementById('gameBoard');
    const stage = document.getElementById('gameStage');
    const cs = window.getComputedStyle(shell);
    const shellRect = shell.getBoundingClientRect();
    const boardRect = board.getBoundingClientRect();
    let stored;

    try {
        stored = JSON.parse(window.localStorage.getItem(settingsKey) || '{}').boardZoomPercent;
    } catch (_) {
        stored = undefined;
    }

    return {
        label: document.getElementById('zoomLabel').textContent,
        stored,
        zoomInDisabled: document.getElementById('zoomInBtn').disabled,
        zoomInLabel: document.getElementById('zoomInBtn').getAttribute('aria-label'),
        gameScale: parseFloat(stage.style.getPropertyValue('--game-scale') || ''),
        overflowX: boardRect.width - (shellRect.width - parseFloat(cs.paddingLeft || '0') - parseFloat(cs.paddingRight || '0')),
        overflowY: boardRect.height - (shellRect.height - parseFloat(cs.paddingTop || '0') - parseFloat(cs.paddingBottom || '0')),
        outsideLeft: (shellRect.left + parseFloat(cs.paddingLeft || '0')) - boardRect.left,
        outsideRight: boardRect.right - (shellRect.right - parseFloat(cs.paddingRight || '0')),
        outsideTop: (shellRect.top + parseFloat(cs.paddingTop || '0')) - boardRect.top,
        outsideBottom: boardRect.bottom - (shellRect.bottom - parseFloat(cs.paddingBottom || '0')),
    };
};

const VIEWPORTS = [
    { width: 1280, height: 720 },
    { width: 1920, height: 1080 },
    { width: 390, height: 844 },
];

for (const viewport of VIEWPORTS) {
    test.describe(`${viewport.width}x${viewport.height}`, () => {
        test.use({ viewport });

        test('stops zooming in where the board still fits, and zooming out still changes the rendered scale', async ({ page }) => {
            await open(page, 100);

            const start = await page.evaluate(zoomState, SETTINGS_KEY);

            expect(start.overflowX, 'the board starts inside the shell').toBeLessThanOrEqual(1);
            expect(start.overflowY, 'the board starts inside the shell').toBeLessThanOrEqual(1);

            for (let press = 0; press < 8; press++) {
                if ((await page.evaluate(zoomState, SETTINGS_KEY)).zoomInDisabled) break;

                await page.locator('#zoomInBtn').click();
                await page.waitForTimeout(250);
            }

            const ceiling = await page.evaluate(zoomState, SETTINGS_KEY);

            expect(ceiling.zoomInDisabled, 'zoom in ends disabled at the ceiling').toBe(true);
            expect(ceiling.overflowX, 'the board never paints outside the shell').toBeLessThanOrEqual(1);
            expect(ceiling.overflowY, 'the board never paints outside the shell').toBeLessThanOrEqual(1);

            // Size alone would still pass a board drawn off-centre, so each
            // edge is compared against the shell's own padding edge.
            for (const edge of ['outsideLeft', 'outsideRight', 'outsideTop', 'outsideBottom']) {
                expect(ceiling[edge], edge).toBeLessThanOrEqual(1);
            }

            await page.locator('#zoomOutBtn').click();
            await page.waitForTimeout(300);

            const stepped = await page.evaluate(zoomState, SETTINGS_KEY);

            expect(stepped.gameScale, 'zooming out changes what is rendered').toBeLessThan(ceiling.gameScale);
        });
    });
}

test.describe('a stored 140 under a narrow ceiling', () => {
    test.use({ viewport: { width: 1280, height: 720 } });

    test('is rendered at the ceiling and is never rewritten by the fit', async ({ page }) => {
        await open(page, 140);

        const wide = await page.evaluate(zoomState, SETTINGS_KEY);

        expect(wide.stored, 'the fit does not rewrite the stored choice').toBe(140);
        expect(wide.overflowX).toBeLessThanOrEqual(1);
        expect(wide.overflowY).toBeLessThanOrEqual(1);

        await page.setViewportSize({ width: 390, height: 844 });
        await page.waitForTimeout(900);

        const narrow = await page.evaluate(zoomState, SETTINGS_KEY);

        expect(narrow.stored, 'a narrow visit keeps the stored 140').toBe(140);
        expect(narrow.overflowX, 'the board stays inside the shell').toBeLessThanOrEqual(1);
        expect(narrow.overflowY, 'the board stays inside the shell').toBeLessThanOrEqual(1);

        // The readout is the rendered percent, never the stored one: a label
        // taken from state.zoomPercent would read 140% over a board painted at
        // the ceiling.
        expect(narrow.label, 'the readout is the rendered percent').not.toBe('140%');
        expect(Number(narrow.label.replace('%', '')), 'the readout is the ceiling').toBeLessThanOrEqual(140);

        // While the ceiling holds, a step down moves the stored choice one step
        // at a time and leaves the pixels where they are. Stepping from the
        // rendered percent instead would collapse 140 to 90 on the first press.
        await page.locator('#zoomOutBtn').click();
        await page.waitForTimeout(300);

        const firstStepDown = await page.evaluate(zoomState, SETTINGS_KEY);

        expect(firstStepDown.stored, 'one step down from the stored choice').toBe(130);
        expect(firstStepDown.gameScale, 'the ceiling still holds the render').toBeCloseTo(narrow.gameScale, 4);

        await page.locator('#zoomOutBtn').click();
        await page.waitForTimeout(300);

        expect((await page.evaluate(zoomState, SETTINGS_KEY)).stored, 'and another').toBe(120);

        await page.setViewportSize({ width: 1280, height: 720 });
        await page.waitForTimeout(900);

        expect((await page.evaluate(zoomState, SETTINGS_KEY)).stored, 'the wide viewport reads what was stepped').toBe(120);
    });
});
