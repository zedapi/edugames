import { expect, test } from '@playwright/test';

// WCAG 2.2 SC 2.5.8: 24 x 24 CSS px. .game-stage is transform-scaled, so the
// rendered size is what counts, and boundingBox() is already post-transform.
// .view-controls is excluded: it is fixed outside the stage and never scales.

const MIN_TARGET_PX = 24;

const VIEWPORTS = [
    { width: 320, height: 568 },
    { width: 360, height: 640 },
    { width: 390, height: 844 },
    { width: 844, height: 390 },
];

const MODES = [
    { name: 'quiz', slug: 'chemistry', selector: '.quiz-btn' },
    { name: 'math', slug: 'math', selector: '.key-btn' },
    { name: 'compare', slug: 'math', selector: '.compare-btn' },
];

async function openDemo(page, slug) {
    await page.goto(`/uz/games/tug-of-war/${slug}`, { waitUntil: 'domcontentloaded' });
    await page.locator('#startScreen').waitFor();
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
    await page.waitForFunction(
        () => (document.getElementById('leftProblemText')?.textContent || '').trim() !== 'Savol...'
            || document.querySelectorAll('.quiz-btn').length > 0,
        null,
        { timeout: 60_000 },
    );
    await page.waitForTimeout(500);
}

// The keypad a question does not use is hidden, so a mode is forced the same
// way showInputMode() does it rather than by waiting for a matching prompt.
async function forceMode(page, mode) {
    await page.evaluate((active) => {
        const show = (id, on) => {
            const el = document.getElementById(id);
            if (el) el.hidden = !on;
        };

        ['left', 'right'].forEach((side) => {
            show(`${side}QuizKeypad`, active === 'quiz');
            show(`${side}MathAnswerDisplay`, active === 'math');
            show(`${side}MathKeypad`, active === 'math');
            show(`${side}CompareKeypad`, active === 'compare');
        });
    }, mode);
    await page.waitForTimeout(350);
}

const unreachableTargets = (selector) => {
    const missed = [];

    for (const target of document.querySelectorAll(`.game-stage ${selector}`)) {
        if (target.offsetParent === null) continue;

        target.scrollIntoView({ block: 'nearest', inline: 'nearest' });

        const box = target.getBoundingClientRect();
        const at = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);

        if (!at || !(at === target || target.contains(at))) {
            missed.push(`${(target.textContent || target.className).trim().slice(0, 12)} -> ${at ? at.className || at.tagName : 'outside the viewport'}`);
        }
    }

    return missed;
};

const measureTargets = (selector) => {
    const nodes = [...document.querySelectorAll(`.game-stage ${selector}`)]
        .filter((el) => el.offsetParent !== null);

    const sizes = nodes.map((el) => {
        const rect = el.getBoundingClientRect();

        return { width: rect.width, height: rect.height };
    });

    return {
        count: sizes.length,
        zoomLabel: document.getElementById('zoomLabel')?.textContent || '',
        zoomOutDisabled: document.getElementById('zoomOutBtn')?.disabled ?? null,
        narrowest: sizes.reduce(
            (worst, size) => (Math.min(size.width, size.height) < Math.min(worst.width, worst.height) ? size : worst),
            sizes[0] || { width: 0, height: 0 },
        ),
    };
};

async function zoomToUiMinimum(page) {
    const settings = page.locator('#viewSettingsBtn');

    if (await settings.isVisible().catch(() => false)) {
        if ((await settings.getAttribute('aria-expanded')) !== 'true') {
            await settings.click();
            await page.waitForTimeout(250);
        }
    }

    let reachedFloor = false;

    for (let step = 0; step < 40; step++) {
        const button = page.locator('#zoomOutBtn');

        if (await button.isDisabled().catch(() => true)) {
            reachedFloor = true;
            break;
        }

        await button.click();
        await page.waitForTimeout(80);
    }

    // The panel this opened is a fixed overlay over the board, so it has to go
    // before anything is hit-tested; a teacher closes it the same way.
    if (await settings.isVisible().catch(() => false)
        && (await settings.getAttribute('aria-expanded')) === 'true') {
        await settings.click();
        await page.waitForTimeout(250);
    }

    expect(reachedFloor, 'the zoom-out button never disabled itself').toBe(true);
}

for (const viewport of VIEWPORTS) {
    for (const mode of MODES) {
        const label = `${mode.name} at ${viewport.width}x${viewport.height}`;

        test(`keeps every ${label} target tappable`, async ({ page }) => {
            await page.setViewportSize(viewport);
            await openDemo(page, mode.slug);
            await startRound(page);
            await forceMode(page, mode.name);

            const atDefault = await page.evaluate(measureTargets, mode.selector);

            expect(atDefault.count, label).toBeGreaterThan(0);
            expect(atDefault.zoomLabel).toBe('100%');
            expect(
                Math.min(atDefault.narrowest.width, atDefault.narrowest.height),
                `${label} at 100%: ${JSON.stringify(atDefault.narrowest)}`,
            ).toBeGreaterThanOrEqual(MIN_TARGET_PX);

            expect(
                await page.evaluate(unreachableTargets, mode.selector),
                `${label} at 100%: targets no pointer can reach`,
            ).toEqual([]);

            await zoomToUiMinimum(page);
            await forceMode(page, mode.name);

            const atMinimum = await page.evaluate(measureTargets, mode.selector);

            expect(atMinimum.zoomOutDisabled).toBe(true);
            expect(
                Math.min(atMinimum.narrowest.width, atMinimum.narrowest.height),
                `${label} at ${atMinimum.zoomLabel}: ${JSON.stringify(atMinimum.narrowest)}`,
            ).toBeGreaterThanOrEqual(MIN_TARGET_PX);

            expect(
                await page.evaluate(unreachableTargets, mode.selector),
                `${label} at ${atMinimum.zoomLabel}: targets no pointer can reach`,
            ).toEqual([]);
        });
    }
}

