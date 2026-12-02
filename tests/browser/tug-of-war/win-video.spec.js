import { expect, test } from '@playwright/test';

const DEMO_URL = '/uz/games/tug-of-war/chemistry';
const WIN_VIDEO = /^win_(blue|red)\.mp4$/;
const BACKGROUND_MUSIC = /^audio(-1)?\.mp3$/;
const SETTINGS_KEY = 'edugames:tug-of-war:settings';

// The content hash in a media filename is cache-busting, not identity: these
// cases are about which clip was fetched, not which revision of it.
function trackMediaRequests(page) {
    const seen = [];
    page.on('request', (request) => {
        const file = request.url()
            .split('/')
            .pop()
            .split('?')[0]
            .replace(/\.[0-9a-f]{8}(\.[a-z0-9]+)$/i, '$1');

        if (/\.(mp4|mp3)$/.test(file)) seen.push(file);
    });

    return seen;
}

async function sampleArenaFrames(page) {
    await page.addInitScript(() => {
        window.__arenaFrames = [];

        const read = (id) => {
            const el = document.getElementById(id);

            return el ? { display: el.style.display || 'block', readyState: el.readyState } : null;
        };

        const sample = () => {
            const rope = read('ropeVideo');
            const blue = read('blueWinVideo');
            const red = read('redWinVideo');

            if (rope && blue && red) {
                const row = [rope.display, blue.display, blue.readyState, red.display, red.readyState].join('|');
                const last = window.__arenaFrames[window.__arenaFrames.length - 1];
                if (!last || last !== row) window.__arenaFrames.push(row);
            }

            requestAnimationFrame(sample);
        };

        requestAnimationFrame(sample);
    });
}

async function openDemo(page) {
    await page.goto(DEMO_URL, { waitUntil: 'domcontentloaded' });
    await page.locator('#startScreen').waitFor();
}

async function startRound(page) {
    for (let step = 0; step < 6; step++) {
        const next = page.locator('#setupNextBtn');
        if (!(await next.isVisible().catch(() => false))) break;
        await next.click();
        await page.waitForTimeout(200);
    }

    await page.locator('#startGameBtn').click();
    await expect(page.locator('#startScreen')).toBeHidden();
}

async function playUntilGameOver(page, budgetMs) {
    const deadline = Date.now() + budgetMs;
    const isOver = () => page.evaluate(() => document.body.classList.contains('is-tug-game-over'));

    while (Date.now() < deadline && !(await isOver())) {
        const options = page.locator('#leftQuizKeypad .quiz-btn:not([disabled])');
        const count = await options.count();

        if (count === 0) {
            await page.waitForTimeout(300);
            continue;
        }

        // The correct option is only known to the page, so every option is tried;
        // a wrong answer still moves the rope, so the round always terminates.
        await options.nth(Math.floor(Math.random() * count)).click({ timeout: 1500 }).catch(() => {});
        await page.waitForTimeout(700);
    }

    return isOver();
}

function readWinnerClip(page) {
    return page.evaluate(() => {
        if (document.getElementById('blueWinVideo')?.style.display === 'block') return 'win_blue.mp4';
        if (document.getElementById('redWinVideo')?.style.display === 'block') return 'win_red.mp4';

        return '';
    });
}

test('does not download the win videos before the round starts', async ({ page }) => {
    const requested = trackMediaRequests(page);

    await openDemo(page);
    await page.waitForTimeout(2000);

    expect(requested.filter((file) => WIN_VIDEO.test(file))).toEqual([]);

    const state = await page.evaluate(() => ['blueWinVideo', 'redWinVideo'].map((id) => {
        const video = document.getElementById(id);

        return { id, preload: video.preload, autoplay: video.autoplay, readyState: video.readyState };
    }));

    for (const video of state) {
        expect(video.preload, video.id).toBe('none');
        expect(video.autoplay, video.id).toBe(false);
        expect(video.readyState, video.id).toBe(0);
    }
});

test('fetches only the winner clip, and only once the round is decided', async ({ page }) => {
    const requested = trackMediaRequests(page);

    await openDemo(page);
    await page.waitForTimeout(1500);

    expect(requested.filter((file) => BACKGROUND_MUSIC.test(file))).toEqual([]);

    await startRound(page);
    await page.waitForTimeout(6000);

    expect(requested.filter((file) => BACKGROUND_MUSIC.test(file)).length).toBeGreaterThan(0);
    expect(requested.filter((file) => WIN_VIDEO.test(file))).toEqual([]);

    expect(await playUntilGameOver(page, 150_000)).toBe(true);

    await expect
        .poll(() => readWinnerClip(page), { timeout: 20_000, message: 'the winner clip never became visible' })
        .toMatch(WIN_VIDEO);

    const winner = await readWinnerClip(page);
    const loser = winner === 'win_blue.mp4' ? 'redWinVideo' : 'blueWinVideo';

    expect(requested.filter((file) => WIN_VIDEO.test(file))).toEqual([winner]);

    const loserState = await page.evaluate((id) => {
        const video = document.getElementById(id);

        return { preload: video.preload, readyState: video.readyState };
    }, loser);

    expect(loserState.preload, loser).toBe('none');
    expect(loserState.readyState, loser).toBe(0);
});

test('keeps the background music cold when the stored preference is muted', async ({ page }) => {
    await page.addInitScript((key) => {
        try {
            window.localStorage.setItem(key, JSON.stringify({ isMuted: true }));
        } catch (_) {}
    }, SETTINGS_KEY);

    const requested = trackMediaRequests(page);

    await openDemo(page);
    await startRound(page);
    await page.waitForTimeout(8000);

    expect(requested.filter((file) => BACKGROUND_MUSIC.test(file))).toEqual([]);

    const music = await page.evaluate(() => {
        const el = document.getElementById('backgroundMusic');

        return el ? { preload: el.preload, readyState: el.readyState } : null;
    });

    expect(music).not.toBeNull();
    expect(music.preload).toBe('none');
    expect(music.readyState).toBe(0);
});

test('keeps the rope on screen while a slow win video is still loading', async ({ page }) => {
    // Held past the end of the round: without the readiness gate the rope is
    // swapped out for a video that cannot paint, and the arena turns white.
    await page.route('**/win_*.mp4', async (route) => {
        await new Promise((resolve) => setTimeout(resolve, 150_000));
        await route.continue();
    });

    await sampleArenaFrames(page);
    await openDemo(page);
    await startRound(page);

    expect(await playUntilGameOver(page, 150_000)).toBe(true);
    await page.waitForTimeout(2000);

    const blankFrames = await page.evaluate(() => window.__arenaFrames.filter((row) => {
        const [rope, blueDisplay, blueReady, redDisplay, redReady] = row.split('|');
        if (rope !== 'none') return false;

        return !(blueDisplay === 'block' && Number(blueReady) >= 2)
            && !(redDisplay === 'block' && Number(redReady) >= 2);
    }));

    expect(blankFrames).toEqual([]);
});

test('keeps the winner clip inside the arena card', async ({ page }) => {
    await openDemo(page);
    await startRound(page);

    expect(await playUntilGameOver(page, 150_000)).toBe(true);

    await expect
        .poll(() => readWinnerClip(page), { timeout: 20_000, message: 'the winner clip never became visible' })
        .toMatch(WIN_VIDEO);

    const boxes = await page.evaluate(() => {
        const px = (value) => parseFloat(value) || 0;
        const board = document.getElementById('gameBoard');
        const scale = board.offsetWidth ? board.getBoundingClientRect().width / board.offsetWidth : 1;
        const arena = document.querySelector('.arena');
        const style = getComputedStyle(arena);
        const rect = arena.getBoundingClientRect();
        const visible = (id) => {
            const el = document.getElementById(id);

            return el && el.style.display === 'block' ? el.getBoundingClientRect().toJSON() : null;
        };

        return {
            arena: {
                left: rect.left + (px(style.paddingLeft) + px(style.borderLeftWidth)) * scale,
                right: rect.right - (px(style.paddingRight) + px(style.borderRightWidth)) * scale,
                top: rect.top + (px(style.paddingTop) + px(style.borderTopWidth)) * scale,
                bottom: rect.bottom - (px(style.paddingBottom) + px(style.borderBottomWidth)) * scale,
            },
            wrap: document.getElementById('win-video')?.getBoundingClientRect().toJSON() || null,
            blue: visible('blueWinVideo'),
            red: visible('redWinVideo'),
        };
    });

    for (const [label, box] of Object.entries(boxes)) {
        if (label === 'arena' || !box) continue;

        expect(box.left, `${label} left`).toBeGreaterThanOrEqual(boxes.arena.left - 0.5);
        expect(box.right, `${label} right`).toBeLessThanOrEqual(boxes.arena.right + 0.5);
        expect(box.top, `${label} top`).toBeGreaterThanOrEqual(boxes.arena.top - 0.5);
        expect(box.bottom, `${label} bottom`).toBeLessThanOrEqual(boxes.arena.bottom + 0.5);
    }
});
