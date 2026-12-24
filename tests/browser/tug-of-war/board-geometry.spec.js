import { expect, test } from '@playwright/test';

// Two measurement rules hold for every assertion here: a token is never read
// with getComputedStyle().getPropertyValue(), because an unregistered custom
// property hands back its token stream rather than a length, and boundingBox()
// is already post-transform, so it is never multiplied by --game-scale.

const DEMO_URL = '/uz/games/tug-of-war/chemistry';
const QUESTIONS_URL = `${DEMO_URL}/questions`;

const DESKTOP_VIEWPORTS = [
    { width: 1366, height: 768 },
    { width: 1600, height: 900 },
    { width: 1920, height: 1080 },
    { width: 2560, height: 1440 },
    { width: 3840, height: 2160 },
];

const STACKED_VIEWPORTS = [
    { width: 390, height: 844 },
    { width: 1600, height: 1200 },
];

const CONTENT_ROWS = 414;
const FRAME_WIDTH = 1280;

async function openDemo(page) {
    await page.goto(DEMO_URL, { waitUntil: 'domcontentloaded' });
    await page.locator('#startScreen').waitFor();
}

// The setup overlay sits above the consent banner, so a pointer click cannot
// reach the accept button; the DOM click runs the same handler.
async function dismissConsent(page) {
    await page.evaluate(() => {
        document.querySelector('[data-cookie-consent="accept"]')?.click();
    });
    await expect(page.locator('#cookieConsentBanner')).toBeHidden();
}

async function startRound(page) {
    for (let step = 0; step < 6; step++) {
        const next = page.locator('#setupNextBtn');
        if (!(await next.isVisible().catch(() => false))) break;
        await next.click();
        await page.waitForTimeout(150);
    }

    await page.locator('#startGameBtn').click();
    await expect(page.locator('#startScreen')).toBeHidden();
    await page.locator('#leftQuizKeypad .quiz-btn').first().waitFor({ timeout: 60_000 });
    await page.waitForTimeout(600);
}

const questionsOf = (page) => page.waitForResponse((response) => new URL(response.url()).pathname === QUESTIONS_URL);

const key = (text) => (text || '').toLowerCase().replace(/[^a-z0-9]+/g, '');

// The payload carries each question's correct-answer hash and every rendered
// option carries its own, so the correct option is known without guessing.
// An option of one question is often an option of another, so the hash has to
// be taken from the question on screen, not from the whole set.
async function answerKeyByQuestion(received) {
    const response = await received;
    expect(response.ok()).toBe(true);

    const rows = await response.json();

    return Object.fromEntries(rows.filter((row) => row.h).map((row) => [key(row.question), row.h]));
}

async function answerLeftCorrectly(page, answerKey) {
    const clicked = await page.evaluate(({ map }) => {
        const normalise = (text) => (text || '').toLowerCase().replace(/[^a-z0-9]+/g, '');
        const hash = map[normalise(document.getElementById('leftProblemText')?.textContent)];

        if (!hash) return 'question not in the payload';

        const target = [...document.querySelectorAll('#leftQuizKeypad .quiz-btn:not([disabled])')]
            .find((btn) => btn.dataset.answerHash === hash);

        if (!target) return 'correct option not on screen';

        target.click();

        return '';
    }, { map: answerKey });

    expect(clicked, 'the correct option had to be clickable').toBe('');
    await page.waitForTimeout(900);
}

const geometry = () => {
    const px = (value) => parseFloat(value) || 0;

    // The label element stretches across its grid track whether or not it
    // grows, so its border box has always ended beside the score. What sat
    // ~670px away was the text inside that box, which is what a teacher reads.
    const ink = () => {
        const glyphs = (id) => {
            const range = document.createRange();
            range.selectNodeContents(document.getElementById(id));

            return range.getBoundingClientRect();
        };

        const width = (id) => document.getElementById(id).clientWidth;

        return {
            left: document.getElementById('leftScore').getBoundingClientRect().left - glyphs('leftTeamHeader').right,
            right: glyphs('rightTeamHeader').left - document.getElementById('rightScore').getBoundingClientRect().right,
            leftBoxWidth: width('leftTeamHeader'),
            rightBoxWidth: width('rightTeamHeader'),
            leftFitsItsText: width('leftTeamHeader') >= document.getElementById('leftTeamHeader').scrollWidth,
            rightFitsItsText: width('rightTeamHeader') >= document.getElementById('rightTeamHeader').scrollWidth,
        };
    };
    const shell = document.querySelector('.game-shell');
    const board = document.getElementById('gameBoard');
    const arena = document.querySelector('.arena');
    const video = document.getElementById('ropeVideo');
    const ropeContainer = document.getElementById('ropeContainer');
    const centerLine = document.querySelector('.center-line');
    const panelLeft = document.querySelector('.panel-left');
    const arenaContainer = document.querySelector('.arena-container');
    const topbar = document.querySelector('.game-play-topbar');

    const shellStyle = getComputedStyle(shell);
    const availW = shell.clientWidth - px(shellStyle.paddingLeft) - px(shellStyle.paddingRight);
    const availH = shell.clientHeight - px(shellStyle.paddingTop) - px(shellStyle.paddingBottom);

    const boardRect = board.getBoundingClientRect();
    const scale = board.offsetWidth ? boardRect.width / board.offsetWidth : 1;

    const arenaStyle = getComputedStyle(arena);
    const arenaRect = arena.getBoundingClientRect();
    const arenaContent = {
        left: arenaRect.left + (px(arenaStyle.paddingLeft) + px(arenaStyle.borderLeftWidth)) * scale,
        right: arenaRect.right - (px(arenaStyle.paddingRight) + px(arenaStyle.borderRightWidth)) * scale,
        top: arenaRect.top + (px(arenaStyle.paddingTop) + px(arenaStyle.borderTopWidth)) * scale,
        bottom: arenaRect.bottom - (px(arenaStyle.paddingBottom) + px(arenaStyle.borderBottomWidth)) * scale,
    };

    const videoRect = video.getBoundingClientRect();
    const frameW = video.videoWidth || 1280;
    const frameH = video.videoHeight || 848;
    const drawnWidth = Math.min(videoRect.width, videoRect.height * (frameW / frameH));
    const drawnHeight = drawnWidth * (frameH / frameW);
    const drawnLeft = videoRect.left + (videoRect.width - drawnWidth) / 2;
    const drawnTop = videoRect.top + (videoRect.height - drawnHeight) / 2;

    // The browser reserialises calc(-50% + -26px) as calc(-50% - 26px).
    const offsetMatch = /-50%\s*([+-])\s*([\d.]+)px/.exec(ropeContainer.style.transform || '');

    return {
        scale,
        availW,
        availH,
        topbarHeight: topbar.getBoundingClientRect().height,
        boardWidth: boardRect.width,
        boardHeight: boardRect.height,
        zoomLabel: document.getElementById('zoomLabel')?.textContent || '',
        arenaContent,
        arenaContentWidth: arenaContent.right - arenaContent.left,
        videoRect: videoRect.toJSON(),
        drawnRect: {
            left: drawnLeft,
            right: drawnLeft + drawnWidth,
            top: drawnTop,
            bottom: drawnTop + drawnHeight,
        },
        ropeRect: ropeContainer.getBoundingClientRect().toJSON(),
        // From the rendered boxes, not offsetWidth/clientWidth: those round to
        // whole pixels, which is a quarter-pixel of slop on a reserve the
        // assertion below pins to a tenth.
        ropeSlackDesign: (arenaRect.width - ropeContainer.getBoundingClientRect().width) / scale / 2,
        ropeOffsetDesign: offsetMatch ? Math.abs(parseFloat(offsetMatch[2])) : 0,
        // clientWidth, in design px, is what updateRopePosition() reads, so the
        // travel it derives is reproducible here without reading the token.
        arenaClientWidth: arena.clientWidth,
        drawnWidth,
        drawnLeft,
        markerLeft: drawnLeft + 0.482 * drawnWidth,
        centerLineLeft: centerLine.getBoundingClientRect().left,
        cardGap: arenaContainer.getBoundingClientRect().left - panelLeft.getBoundingClientRect().right,
        labelTextGaps: ink(),
        chipsHidden: document.getElementById('leftResultChip').hidden
            && document.getElementById('rightResultChip').hidden,
    };
};

// slopX is the rendered overhang the pull is allowed to produce on the
// horizontal axis: the travel is wider than the reserve beside the video, so
// a deep pull slides the video past the card edge on purpose and .arena clips
// it. Nothing may hang out further than the travel accounts for.
function expectInsideArena(label, box, arenaContent, axes = 'both', slopX = 0) {
    expect(box.left, `${label} left`).toBeGreaterThanOrEqual(arenaContent.left - slopX - 0.5);
    expect(box.right, `${label} right`).toBeLessThanOrEqual(arenaContent.right + slopX + 0.5);

    if (axes === 'horizontal') return;

    expect(box.top, `${label} top`).toBeGreaterThanOrEqual(arenaContent.top - 0.5);
    expect(box.bottom, `${label} bottom`).toBeLessThanOrEqual(arenaContent.bottom + 0.5);
}

// Only the video element is exempt on the vertical axis: --arena-video-shift
// lifts it past the arena's top on a phone, and what that clips is the frame's
// blank padding, not the figures. Its container and the drawn content box -
// the object-fit: contain area - are asserted on both axes.
function expectVideoInsideArena(label, state, slopX = 0) {
    expectInsideArena(`${label} rope container`, state.ropeRect, state.arenaContent, 'both', slopX);
    expectInsideArena(`${label} video element`, state.videoRect, state.arenaContent, 'horizontal', slopX);
    expectInsideArena(`${label} drawn figures`, state.drawnRect, state.arenaContent, 'both', slopX);
}

// Mirrors updateRopePosition() in script.js. The two are independent of the
// stylesheet's --arena-pull-travel on purpose; see the comment there.
const scriptTravel = (arenaClientWidth) => Math.min(130, Math.max(22, arenaClientWidth * 0.136));

const FIGURE_SHARE_RANGE = [19, 24];

for (const viewport of [...DESKTOP_VIEWPORTS, ...STACKED_VIEWPORTS]) {
    const name = `${viewport.width}x${viewport.height}`;
    const isDesktopRow = DESKTOP_VIEWPORTS.includes(viewport);

    test.describe(`at ${name}`, () => {
        test.use({ viewport });

        test('keeps the rope video inside the arena, at rest and at the deepest pull', async ({ page }) => {
            const received = questionsOf(page);

            await openDemo(page);
            await dismissConsent(page);
            await startRound(page);

            const resting = await page.evaluate(geometry);

            expect(resting.chipsHidden).toBe(true);
            expectVideoInsideArena('at rest', resting);
            expect(resting.ropeSlackDesign).toBeGreaterThan(0);
            expect(resting.ropeOffsetDesign).toBe(0);

            const answerKey = await answerKeyByQuestion(received);
            const slack = resting.ropeSlackDesign;
            const travel = scriptTravel(resting.arenaClientWidth);

            // The step a teacher reads is travel / 6 of a step, not the slack:
            // if these ever came back together the step would silently shrink
            // by a third and every case below would still pass.
            expect(travel, `${name}: the travel has to exceed the reserve`).toBeGreaterThan(slack);

            // Five of the six steps a round allows, and the deepest state the
            // rules reach: since the wrong-answer penalty was abolished on
            // 2026-10-31 nothing but a correct answer moves the rope, and the
            // sixth step ends the round.
            for (let pull = 1; pull <= 5; pull++) {
                await answerLeftCorrectly(page, answerKey);

                const state = await page.evaluate(geometry);
                const overhang = Math.max(0, travel * pull / 6 - slack) * state.scale;

                expectVideoInsideArena(`after ${pull} answers`, state, overhang);
                expect(state.ropeOffsetDesign).toBeLessThanOrEqual(travel + 0.5);
            }

            // Pinned, not bracketed: five of six steps must put the rope at
            // exactly five sixths of the script's travel, so a drift of a
            // fraction of a pixel in either direction fails here rather than
            // turning up as a step nobody can see from the back of the room.
            expect((await page.evaluate(geometry)).ropeOffsetDesign).toBeCloseTo(travel * 5 / 6, 1);
        });

        if (!isDesktopRow) return;

        test('holds the figures, the board fill and the zoom at one proportion', async ({ page }) => {
            await openDemo(page);
            await dismissConsent(page);
            await startRound(page);

            const state = await page.evaluate(geometry);
            const share = state.drawnWidth * (CONTENT_ROWS / FRAME_WIDTH) / viewport.height * 100;

            expect(share, `${name}: figures at ${share.toFixed(1)}% of the viewport`)
                .toBeGreaterThanOrEqual(FIGURE_SHARE_RANGE[0]);
            expect(share, `${name}: figures at ${share.toFixed(1)}% of the viewport`)
                .toBeLessThanOrEqual(FIGURE_SHARE_RANGE[1]);

            expect(state.zoomLabel, name).toBe('100%');

            if (viewport.width >= 1920) {
                expect(state.boardWidth / state.availW, name).toBeGreaterThanOrEqual(0.95);
            }

            const drift = (state.markerLeft - state.centerLineLeft) / state.scale;

            expect(Math.abs(drift), `${name}: marker ${drift.toFixed(2)} design px off the centre line`)
                .toBeLessThanOrEqual(4);

            if (viewport.width === 1920) {
                expect(state.cardGap).toBeGreaterThanOrEqual(20);
                expect(state.cardGap).toBeLessThanOrEqual(23);
            }
        });
    });
}

test.describe('top bar and team labels', () => {
    test.use({ viewport: { width: 1920, height: 1080 } });

    test('sizes the top bar from the viewport', async ({ page }) => {
        await openDemo(page);
        await dismissConsent(page);

        const wide = await page.evaluate(geometry);

        expect(wide.topbarHeight).toBeGreaterThanOrEqual(82);
        expect(wide.topbarHeight).toBeLessThanOrEqual(84);

        await page.setViewportSize({ width: 1366, height: 768 });
        await page.waitForTimeout(300);

        expect((await page.evaluate(geometry)).topbarHeight).toBeCloseTo(68, 1);
    });

    test('keeps each team label next to its own score', async ({ page }) => {
        await openDemo(page);
        await dismissConsent(page);

        const state = await page.evaluate(geometry);

        expect(state.chipsHidden).toBe(true);

        // Both bounds matter: the glyph box overflows a zero-width label, so a
        // label collapsed by inline-size containment would pass an upper bound
        // alone - the exact failure the brief's own review names.
        for (const side of ['left', 'right']) {
            expect(state.labelTextGaps[`${side}BoxWidth`], `${side} label width`).toBeGreaterThan(0);
            expect(state.labelTextGaps[`${side}FitsItsText`], `${side} label holds its text`).toBe(true);
            expect(state.labelTextGaps[side], `${side} label to its score`).toBeLessThanOrEqual(24);
            expect(state.labelTextGaps[side], `${side} label to its score`).toBeGreaterThanOrEqual(0);
        }
    });
});

const contrastRatios = (page) => page.evaluate(() => {
    const channel = (value) => {
        const c = value / 255;

        return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
    };
    const luminance = (color) => {
        const [r, g, b] = color.match(/[\d.]+/g).slice(0, 3).map(Number);

        return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
    };
    const surface = luminance(getComputedStyle(document.querySelector('.game-play-topbar')).backgroundColor);

    return ['leftTeamHeader', 'rightTeamHeader'].map((id) => {
        const label = luminance(getComputedStyle(document.getElementById(id)).color);

        return (Math.max(label, surface) + 0.05) / (Math.min(label, surface) + 0.05);
    });
});

for (const viewport of [{ width: 1920, height: 1080 }, { width: 1024, height: 768 }]) {
    test.describe(`contrast at ${viewport.width}x${viewport.height}`, () => {
        test.use({ viewport });

        test('reaches AA contrast on the team labels', async ({ page }) => {
            await openDemo(page);
            await dismissConsent(page);

            for (const ratio of await contrastRatios(page)) {
                expect(ratio, `${viewport.width}px wide`).toBeGreaterThanOrEqual(4.5);
            }
        });
    });
}

// 1920x1080, not a phone: on the stacked branch the board's layout height
// equals the space available, so the fit is width-bound there and dismissing
// the banner moves the layout alone - the scale, which only the script sets,
// never has to change and the observer would go unproven.
test.describe('cookie consent', () => {
    test.use({ viewport: { width: 1920, height: 1080 } });

    test('refits the board when the consent banner is dismissed', async ({ page }) => {
        const errors = [];
        page.on('pageerror', (error) => errors.push(error.message));
        page.on('console', (message) => {
            if (message.type() === 'error') errors.push(message.text());
        });

        await openDemo(page);
        await startRound(page);

        const before = await page.evaluate(geometry);

        expect(before.scale, 'the banner has to hold the fit below its ceiling').toBeLessThan(1.3);

        await page.evaluate(() => {
            document.querySelector('[data-cookie-consent="accept"]')?.click();
        });

        await page.waitForFunction(
            (width) => Math.abs(document.getElementById('gameBoard').getBoundingClientRect().width - width) > 1,
            before.boardWidth,
            { timeout: 300, polling: 16 },
        );

        await expect
            .poll(async () => (await page.evaluate(geometry)).scale, { timeout: 2000 })
            .toBeGreaterThan(before.scale + 0.05);

        await expect(page.locator('#cookieConsentBanner')).toBeHidden();
        expect(errors).toEqual([]);
    });
});

// CS-13's guard takes the travel from the mirror above, so an edit that keeps
// script.js, the mirror and --arena-pull-travel in sync - which the mirror's
// contract invites - shrinks the step a teacher reads with every case green.
// This one reads the step off the rendered box instead.
test.describe('the rendered pull step', () => {
    test.use({ viewport: { width: 1920, height: 1080 } });

    test('moves the rope 19-21 rendered px at 1920x1080', async ({ page }) => {
        const received = questionsOf(page);

        await openDemo(page);
        await dismissConsent(page);
        await startRound(page);

        const answerKey = await answerKeyByQuestion(received);
        const resting = await page.evaluate(geometry);

        await answerLeftCorrectly(page, answerKey);

        const pulled = await page.evaluate(geometry);
        const step = Math.abs(pulled.ropeRect.left - resting.ropeRect.left);
        const label = `the first answer moved the rope ${step.toFixed(2)} rendered px`;

        expect(step, label).toBeGreaterThanOrEqual(19);
        expect(step, label).toBeLessThanOrEqual(21);
    });
});

const SETTINGS_KEY = 'edugames:tug-of-war:settings';

test.describe('saved zoom', () => {
    test.use({ viewport: { width: 1920, height: 1080 } });

    test('ignores a zoom saved under the old semantics exactly once', async ({ page }) => {
        // Seeded once: an unconditional init script would re-seed on the reload
        // below and wipe the very field this case is checking.
        await page.addInitScript((key) => {
            try {
                if (window.localStorage.getItem(key) === null) {
                    window.localStorage.setItem(key, JSON.stringify({ zoomPercent: 135, volumePercent: 40 }));
                }
            } catch (_) {}
        }, SETTINGS_KEY);

        await openDemo(page);
        await dismissConsent(page);

        expect((await page.evaluate(geometry)).zoomLabel, 'a 135 saved under the old meaning is not reused').toBe('100%');

        await page.locator('#viewSettingsBtn').click();
        await page.locator('#zoomOutBtn').click();
        await page.waitForTimeout(250);

        const stored = await page.evaluate((key) => JSON.parse(window.localStorage.getItem(key) || '{}'), SETTINGS_KEY);

        expect(stored.boardZoomPercent, 'the new field carries the change').toBe(90);
        expect(stored.zoomPercent, 'the old field survives one release for a rollback').toBe(135);
        expect(stored.volumePercent, 'an unrelated setting is not dropped').toBe(40);

        await page.reload({ waitUntil: 'domcontentloaded' });
        await page.locator('#startScreen').waitFor();

        expect((await page.evaluate(geometry)).zoomLabel).toBe('90%');
    });
});
