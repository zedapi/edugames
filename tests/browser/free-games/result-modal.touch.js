import { writeFile } from 'node:fs/promises';
import { expect, test } from '@playwright/test';

const LOCALE = process.env.FREE_GAMES_LOCALE || 'uz';
const PLAYER_NAME = 'QA Touch';
const PLAYER_NAME_STORAGE_KEY = 'edugames:free-games:player-name';
const COOKIE_MODES = (process.env.FREE_GAMES_COOKIE_MODES || 'accept,keep').split(',');
const CONTROL_TAP_TIMEOUT = 5_000;

const GAMES = {
    colors: { modal: '#resultWindow', restart: '#result-restart-btn', home: '#result-games-link', play: playColors },
    memory: { modal: '#resultWindow', restart: '#result-restart-btn', home: '#result-games-link', play: playMemory },
    flags: { modal: '#resultWindow', restart: '#result-restart-btn', home: '#result-games-link', play: playFlags },
    'mental-arithmetic': { modal: '#resultWindow', restart: '#ma-again-btn', home: '#ma-to-settings-btn', play: playMentalArithmetic },
};

async function openGame(page, game, cookieMode) {
    await page.addInitScript(({ key, name }) => {
        window.localStorage.setItem(key, name);
    }, { key: PLAYER_NAME_STORAGE_KEY, name: PLAYER_NAME });

    await page.goto(`/${LOCALE}/games/${game}`, { waitUntil: 'domcontentloaded' });
    await page.locator('[data-free-game-page]').waitFor();

    const banner = page.locator('#cookieConsentBanner');
    if (cookieMode === 'accept' && (await banner.count())) {
        await banner.locator('[data-cookie-consent="accept"]').tap();
        await expect(banner).toBeHidden();
    }
}

async function tapControl(page, selector, { center = false } = {}) {
    const locator = page.locator(selector).first();

    try {
        if (center) {
            await locator.evaluate(
                (element) => element.scrollIntoView({ block: 'center', inline: 'center' }),
                undefined,
                { timeout: CONTROL_TAP_TIMEOUT },
            );
        }
        await locator.tap({ timeout: CONTROL_TAP_TIMEOUT });
        return true;
    } catch {
        return false;
    }
}

async function playColors(page) {
    await tapControl(page, '#ready-btn', { center: true });
    await expect(page.locator('#color-board .color-tile').first()).toBeVisible();

    await driveUntilResult(page, 'colors', async () => {
        const majorityIndex = await page.evaluate(() => {
            const nodes = Array.from(document.querySelectorAll('#color-board .color-tile'));
            const buckets = new Map();
            nodes.forEach((node, index) => {
                const key = node.style.getPropertyValue('--tile-color');
                if (!buckets.has(key)) buckets.set(key, []);
                buckets.get(key).push(index);
            });
            let largest = [];
            buckets.forEach((indexes) => {
                if (indexes.length > largest.length) largest = indexes;
            });
            return largest[0] ?? 0;
        });

        await tapControl(page, `#color-board .color-tile >> nth=${majorityIndex}`);
    });
}

async function playMemory(page) {
    await tapControl(page, '#ready-btn', { center: true });

    const grid = page.locator('#grid');
    await expect(grid.locator('.card').first()).toBeVisible();
    await expect(grid).toHaveAttribute('aria-disabled', 'false', { timeout: 40_000 });

    await driveUntilResult(page, 'memory', async () => {
        await tapControl(page, '#grid .card[data-val="0"]', { center: true });
    });
}

async function playFlags(page) {
    await tapControl(page, '.question-count-btn', { center: true });
    await expect(page.locator('#flag-options .flag-option').first()).toBeVisible();

    await driveUntilResult(page, 'flags', async () => {
        await tapControl(page, '#flag-options .flag-option:not([disabled])');
    });
}

async function playMentalArithmetic(page) {
    await tapControl(page, '[data-setup-next]', { center: true });
    await tapControl(page, '.setup-option:has([name="ma-exercise"][value="custom"])', { center: true });
    await tapControl(page, '[data-setup-next]', { center: true });
    await tapControl(page, '[data-setup-next]', { center: true });
    await tapControl(page, '.setup-option:has([name="ma-numbers"][value="2"])', { center: true });
    await tapControl(page, '[data-setup-next]', { center: true });
    await tapControl(page, '.setup-option:has([name="ma-examples"][value="5"])', { center: true });
    await tapControl(page, '.setup-option:has([name="ma-pause"][value="500"])', { center: true });
    await tapControl(page, '#ma-start-btn', { center: true });

    const answerScreen = page.locator('#ma-answer');
    const wrongScreen = page.locator('#ma-feedback-next');
    await driveUntilResult(page, 'mental-arithmetic', async () => {
        if (await answerScreen.isVisible()) {
            await tapControl(page, '#ma-keypad .ma-key[data-key="1"]');
            await tapControl(page, '#ma-keypad .ma-key[data-key="ok"]');
        } else if (await wrongScreen.isVisible()) {
            await tapControl(page, '#ma-feedback-next');
        }
    });
}

async function driveUntilResult(page, game, step, budgetMs = 120_000) {
    const deadline = Date.now() + budgetMs;

    while (Date.now() < deadline) {
        if (await isModalOpen(page)) {
            return;
        }

        await step();
        await page.waitForTimeout(400);
    }

    throw new Error(`${game}: the result modal never opened through the real controls`);
}

async function isModalOpen(page) {
    return page.evaluate(() => {
        const result = document.querySelector('#resultWindow');

        return result ? !result.hidden : Boolean(document.querySelector('#modal.is-open'));
    });
}

async function waitForResultModal(page) {
    await expect.poll(() => isModalOpen(page), { timeout: 30_000 }).toBe(true);
}

async function probe(page, modalSelector, actionSelectors) {
    return page.evaluate(({ modalSelector: root, selectors }) => {
        const modal = document.querySelector(root);
        const modalStyle = getComputedStyle(modal);
        const box = (element) => {
            const rect = element.getBoundingClientRect();
            return {
                x: Math.round(rect.x),
                y: Math.round(rect.y),
                width: Math.round(rect.width),
                height: Math.round(rect.height),
            };
        };
        const describe = (node) => (node
            ? {
                tag: node.tagName.toLowerCase(),
                id: node.id || null,
                className: typeof node.className === 'string' ? node.className : null,
            }
            : null);

        const banner = document.getElementById('cookieConsentBanner');
        const bannerVisible = banner && getComputedStyle(banner).display !== 'none';
        const nav = document.querySelector('.mobile-bottom-nav');
        const navVisible = nav && getComputedStyle(nav).display !== 'none';

        return {
            viewport: { width: window.innerWidth, height: window.innerHeight },
            fullscreen: Boolean(document.fullscreenElement),
            bodyScrollLocked: document.body.classList.contains('overflow-hidden'),
            modal: {
                inert: modal.hasAttribute('inert'),
                ariaHidden: modal.getAttribute('aria-hidden'),
                display: modalStyle.display,
                position: modalStyle.position,
                zIndex: modalStyle.zIndex,
                pointerEvents: modalStyle.pointerEvents,
                rect: box(modal),
            },
            cookieBanner: bannerVisible
                ? { zIndex: getComputedStyle(banner).zIndex, rect: box(banner) }
                : null,
            bottomNav: navVisible
                ? { zIndex: getComputedStyle(nav).zIndex, rect: box(nav) }
                : null,
            actions: selectors.map((selector) => {
                const element = document.querySelector(selector);
                if (!element) {
                    return { selector, found: false };
                }

                const rect = element.getBoundingClientRect();
                const centre = { x: rect.left + rect.width / 2, y: rect.top + rect.height / 2 };
                const hit = document.elementFromPoint(centre.x, centre.y);

                return {
                    selector,
                    found: true,
                    rect: box(element),
                    centre: { x: Math.round(centre.x), y: Math.round(centre.y) },
                    insideViewport: rect.top >= 0
                        && rect.left >= 0
                        && rect.bottom <= window.innerHeight
                        && rect.right <= window.innerWidth,
                    hitTarget: describe(hit),
                    hitIsTarget: Boolean(hit) && (hit === element || element.contains(hit)),
                };
            }),
        };
    }, { modalSelector, selectors: actionSelectors });
}

for (const cookieMode of COOKIE_MODES) {
    test.describe(`free-game result modal (cookie banner: ${cookieMode})`, () => {
        for (const [game, config] of Object.entries(GAMES)) {
            test(`${game} — result actions accept a real tap`, async ({ page }, testInfo) => {
                const pageErrors = [];
                page.on('pageerror', (error) => pageErrors.push(String(error)));

                await openGame(page, game, cookieMode);
                await config.play(page);
                await waitForResultModal(page);

                const homeSelector = config.home;
                const diagnostics = await probe(page, config.modal ?? '#modal', [config.restart, homeSelector]);
                const diagnosticsPath = testInfo.outputPath(`${game}-${cookieMode}-modal-state.json`);
                await writeFile(diagnosticsPath, JSON.stringify(diagnostics, null, 2), 'utf8');
                await testInfo.attach(`${game}-${cookieMode}-modal-state.json`, {
                    path: diagnosticsPath,
                    contentType: 'application/json',
                });

                expect(diagnostics.modal.inert, 'the result modal must not be inert').toBe(false);
                expect(diagnostics.modal.display).toBe('flex');
                expect(diagnostics.modal.position, 'every game resolves the same overlay position').toBe('fixed');
                expect(diagnostics.modal.zIndex, 'every game resolves the same overlay z-index').toBe('100120');

                for (const action of diagnostics.actions) {
                    expect(action.found, `${action.selector} must exist`).toBe(true);
                    expect(
                        action.insideViewport,
                        `${action.selector} renders outside the viewport at ${JSON.stringify(action.rect)}`,
                    ).toBe(true);
                    expect(
                        action.hitIsTarget,
                        `${action.selector} centre is covered by ${JSON.stringify(action.hitTarget)}`,
                    ).toBe(true);
                }

                await page.locator(homeSelector).tap({ trial: true });
                await page.locator(config.restart).tap();
                await expect.poll(() => isModalOpen(page)).toBe(false);

                expect(pageErrors, 'no uncaught page errors').toEqual([]);
            });
        }
    });
}
