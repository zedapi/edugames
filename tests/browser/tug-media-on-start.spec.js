import { expect, test } from '@playwright/test';
import { STATE } from './support/guest-gate-markup.mjs';
import { QUIZ, openPage, openRound } from './support/tug-round.mjs';

const SETTINGS_KEY = 'edugames:tug-of-war:settings';
const CLIP = '**/assets/tug-of-war/main.*.mp4';
const FEEDBACK = ['false.mp3', 'true.mp3'];
const HELD_BACK = ['main.mp4', 'win_blue.mp4', 'win_red.mp4', 'audio.mp3', 'audio-1.mp3', ...FEEDBACK];

const trackMedia = (page) => {
    const seen = [];

    page.on('request', (request) => {
        const file = new URL(request.url()).pathname.split('/').pop().replace(/\.[0-9a-f]{8}(\.[a-z0-9]+)$/i, '$1');

        if (HELD_BACK.includes(file)) {
            seen.push(file);
        }
    });

    return seen;
};

const recordCalls = (page) => page.addInitScript(() => {
    window.__calls = [];

    for (const call of ['play', 'pause', 'load']) {
        const real = HTMLMediaElement.prototype[call];

        HTMLMediaElement.prototype[call] = function (...args) {
            window.__calls.push(`${this.id}:${call}`);

            return real.apply(this, args);
        };
    }
});

const calls = (page, call) => page.evaluate((name) => window.__calls.filter((entry) => entry === `ropeVideo:${name}`).length, call);

const rope = (page) => page.locator('#ropeVideo').evaluate((video) => ({
    shown: video.getClientRects().length > 0,
    paused: video.paused,
    sources: Number(video.hasAttribute('src')) + video.querySelectorAll('source').length,
}));

async function walkSetup(page) {
    for (let step = 0; step < 6 && await page.locator('#setupNextBtn').isVisible(); step += 1) {
        await page.locator('#setupNextBtn').tap();
        await page.waitForTimeout(120);
    }
}

async function winRound(page) {
    const right = page.locator('#leftQuizKeypad .quiz-btn', { hasText: QUIZ.uz[1][0] });

    await expect(async () => {
        if (! await page.locator('#winnerDisplay').isVisible()) {
            await right.tap({ timeout: 500 });
        }

        await expect(page.locator('#winnerDisplay')).toBeVisible({ timeout: 100 });
    }).toPass({ timeout: 20_000 });
    await page.waitForTimeout(700);
}

test.use({ viewport: { width: 1280, height: 800 }, hasTouch: true });

for (const mode of ['math', 'quiz']) {
    test(`the ${mode} setup window downloads no film and no sound`, async ({ page }) => {
        const requested = trackMedia(page);
        const stills = [];
        page.on('response', (response) => /\/main-still\.[0-9a-f]{8}\.webp$/.test(response.url()) && stills.push(response.status()));
        await openPage(page, { mode });

        await walkSetup(page);
        await page.locator('#setupBackBtn').tap();
        await walkSetup(page);
        await expect(page.locator('#startGameBtn')).toBeVisible();
        await page.waitForTimeout(2_000);

        expect(requested).toEqual([]);
        expect(stills).toEqual([200]);
        expect(await rope(page)).toEqual({ shown: true, paused: true, sources: 0 });
    });
}

test('Start plays the film once and prepares both sounds', async ({ page }) => {
    const requested = trackMedia(page);
    await openRound(page);

    await expect.poll(() => page.locator('#ropeVideo').evaluate((video) => video.currentTime)).toBeGreaterThan(0);
    expect(await rope(page)).toEqual({ shown: true, paused: false, sources: 1 });
    expect(requested.filter((file) => file === 'main.mp4')).toHaveLength(1);
    expect(requested.filter((file) => FEEDBACK.includes(file)).sort()).toEqual(FEEDBACK);
    expect(requested.indexOf('main.mp4')).toBeGreaterThan(Math.max(...FEEDBACK.map((file) => requested.indexOf(file))));
    expect(requested.filter((file) => file.startsWith('win_'))).toEqual([]);
});

const refusePlay = (page) => page.addInitScript(() => {
    const real = HTMLMediaElement.prototype.play;

    HTMLMediaElement.prototype.play = function (...args) {
        return this.id === 'ropeVideo' ? Promise.reject(new DOMException('refused', 'NotAllowedError')) : real.apply(this, args);
    };
});

for (const [name, spoil] of [
    ['fails', (page) => page.route(CLIP, (route) => route.abort())],
    ['never answers', (page) => page.route(CLIP, () => {})],
    ['may not play', refusePlay],
]) {
    test(`the round runs to its winner when the film ${name}`, async ({ page }) => {
        const requested = trackMedia(page);
        let results = 0;
        await spoil(page);
        await recordCalls(page);
        await openRound(page, { server: {
            start: () => ({ body: { round_token: 'r'.repeat(40) } }),
            results: () => {
                results += 1;

                return { body: { ok: true, counted: true } };
            },
        } });

        expect(requested).toContain('main.mp4');
        expect(await calls(page, 'play')).toBe(1);
        expect(await rope(page)).toMatchObject({ shown: true, sources: 1 });
        await expect(page.locator('#leftProblemText')).toHaveText(QUIZ.uz[0]);
        await expect(page.locator('#leftQuizKeypad .quiz-btn:not([disabled])')).toHaveCount(4);
        await expect(page.locator('#gameTimer')).not.toHaveText('01:00');

        await winRound(page);
        await expect.poll(() => results).toBe(1);
    });
}

test('the settings pause the film and later rounds reuse it', async ({ page }) => {
    const requested = trackMedia(page);
    await recordCalls(page);
    await openRound(page);
    const source = await page.locator('#ropeVideo').getAttribute('src');
    await winRound(page);

    await page.locator('#openSettingsBtn').tap();
    await expect(page.locator('#startScreen')).toBeVisible();
    await page.waitForTimeout(500);
    expect(await rope(page)).toEqual({ shown: true, paused: true, sources: 1 });

    await walkSetup(page);
    await page.locator('#startGameBtn').tap();
    await expect(page.locator('#startScreen')).toBeHidden();
    expect(await rope(page)).toEqual({ shown: true, paused: false, sources: 1 });

    await expect(page.locator('#countdown')).toBeHidden({ timeout: 8_000 });
    await winRound(page);
    await page.locator('#playAgainBtn').tap();
    await expect(page.locator('#winnerDisplay')).toBeHidden();
    expect(await rope(page)).toEqual({ shown: true, paused: false, sources: 1 });

    expect(await page.locator('#ropeVideo').getAttribute('src')).toBe(source);
    expect(requested.filter((file) => file === 'main.mp4')).toHaveLength(1);
    expect(await calls(page, 'load')).toBe(0);
    expect(await calls(page, 'play')).toBe(3);
});

test('a countdown that is called off leaves the film paused behind the setup window', async ({ page }) => {
    await recordCalls(page);
    await openPage(page, { server: {
        start: () => ({ status: 403, body: { code: 'guest_round_quota', guest_gate: STATE } }),
    } });
    await walkSetup(page);
    await page.locator('#startGameBtn').tap();

    await expect.poll(() => calls(page, 'play')).toBe(1);
    await expect(page.locator('#startScreen')).toBeVisible();
    await page.waitForTimeout(500);
    expect(await rope(page)).toEqual({ shown: true, paused: true, sources: 1 });
    expect(await calls(page, 'play')).toBe(1);
});

for (const [name, settings, soundOn] of [['muted', { isMuted: true }, '#audioToggleBtn'], ['at volume 0', { volumePercent: 0 }, '#volumeUpBtn']]) {
    test(`Start asks for neither sound while the game is ${name}`, async ({ page }) => {
        const requested = trackMedia(page);
        await page.addInitScript(([key, value]) => window.localStorage.setItem(key, value), [SETTINGS_KEY, JSON.stringify(settings)]);
        await openRound(page);
        await page.waitForTimeout(500);
        expect(requested).toContain('main.mp4');
        expect(requested.filter((file) => FEEDBACK.includes(file))).toEqual([]);

        await page.locator('#viewSettingsBtn').tap();
        await page.locator(soundOn).tap();
        await expect.poll(() => requested.filter((file) => FEEDBACK.includes(file)).sort()).toEqual(FEEDBACK);
    });
}

const changedShare = (page, shots) => page.evaluate(async (urls) => {
    const [before, after] = await Promise.all(urls.map(async (url) => {
        const image = await createImageBitmap(await (await fetch(url)).blob());
        const context = new OffscreenCanvas(image.width, image.height).getContext('2d');
        context.drawImage(image, 0, 0);

        return context.getImageData(0, 0, image.width, image.height).data;
    }));
    let changed = 0;

    for (let i = 0; i < before.length; i += 4) {
        changed += Math.max(...[0, 1, 2].map((channel) => Math.abs(before[i + channel] - after[i + channel]))) > 24 ? 1 : 0;
    }

    return changed / (before.length / 4);
}, shots.map((shot) => `data:image/png;base64,${shot.toString('base64')}`));

test('the still stays on screen when the browser drops the poster of a film that has not answered', async ({ page }) => {
    await page.route(CLIP, () => {});
    await openRound(page);

    const film = page.locator('#ropeVideo');
    const withPoster = await film.screenshot();
    // Safari drops the poster on play(), so the element's own background has to show the same still in the same place.
    await film.evaluate((video) => video.removeAttribute('poster'));
    await page.waitForTimeout(200);

    expect(await changedShare(page, [withPoster, await film.screenshot()])).toBeLessThan(0.03);
});

test('the film is neither read out nor a stop of the keyboard', async ({ page }) => {
    await openRound(page);

    await expect(page.locator('#ropeContainer')).toHaveAttribute('aria-hidden', 'true');
    // Firefox makes every video a Tab stop.
    await expect(page.locator('#ropeVideo')).toHaveAttribute('tabindex', '-1');
});

test('a film that failed is asked for again in the next round', async ({ page }) => {
    let answers = 0;
    await page.route(CLIP, (route) => {
        answers += 1;

        return answers === 1 ? route.abort() : route.fallback();
    });
    await openRound(page);
    await winRound(page);
    await page.locator('#playAgainBtn').tap();

    await expect.poll(() => page.locator('#ropeVideo').evaluate((video) => video.currentTime)).toBeGreaterThan(0);
    expect(answers).toBe(2);
});

test('the film takes the exact place of the still picture', async ({ page }) => {
    let release;
    const held = new Promise((resolve) => { release = resolve; });
    await page.route(CLIP, async (route) => {
        await held;
        await route.fallback();
    });
    const box = () => page.locator('#ropeVideo').evaluate((video) => {
        const { x, y, width, height } = video.getBoundingClientRect();

        return { x, y, width, height };
    });

    await openPage(page);
    const before = await box();
    expect(before.width).toBeGreaterThan(100);
    expect(before.height).toBeGreaterThan(50);

    await walkSetup(page);
    await page.locator('#startGameBtn').tap();
    await expect(page.locator('#countdown')).toBeHidden({ timeout: 10_000 });
    const waiting = await box();
    release();
    await expect.poll(() => page.locator('#ropeVideo').evaluate((video) => video.currentTime)).toBeGreaterThan(0);

    expect(waiting).toEqual(before);
    expect(await box()).toEqual(before);

    const ratios = await page.locator('#ropeVideo').evaluate(async (video) => {
        const still = new Image();
        still.src = video.poster;
        await still.decode();

        return { still: still.naturalWidth / still.naturalHeight, film: video.videoWidth / video.videoHeight };
    });
    expect(ratios.still).toBeCloseTo(ratios.film, 3);
});
