import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

const ORIGIN = 'https://home-sound.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2', '.mp3': 'audio/mpeg' };

const fixture = JSON.parse(readFileSync(path.join(ROOT, 'tests/browser/support/home-hero.fixture.json'), 'utf8'));
const VIEWPORT_META = /<meta name="viewport"[^>]*>/.exec(readFileSync(path.join(ROOT, 'resources/views/layouts/app.blade.php'), 'utf8'))[0];
const CONSENT_VERSION = /var consentVersion = "([^"]+)"/.exec(fixture.shell)[1];
const HTML = [
    '<!DOCTYPE html><html lang="uz"><head><meta charset="utf-8">',
    VIEWPORT_META,
    viteTags(fixture.entries),
    '</head>',
    fixture.shell.replace('{{hero}}', () => `${fixture.heroes.uz}<div style="height:2000px"></div>`),
    '</body></html>',
].join('\n');

async function open(page, context, { width = 390, height = 844, notice = false, isMissing = false, wait = null } = {}) {
    const sounds = [];

    await context.route('**/*', async (route) => {
        const url = new URL(route.request().url());

        if (url.origin !== ORIGIN) {
            return route.abort();
        }

        if (url.pathname === '/uz') {
            return route.fulfill({ contentType: 'text/html', body: HTML });
        }

        if (url.pathname.endsWith('.mp3')) {
            sounds.push(url.pathname);
            await wait;

            if (isMissing) {
                return route.fulfill({ status: 404, body: '' });
            }
        }

        const file = url.pathname.startsWith('/build/')
            ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
            : path.join(ROOT, 'public', url.pathname);

        if (!existsSync(file) || !statSync(file).isFile()) {
            return route.fulfill({ status: 404, body: '' });
        }

        return route.fulfill({ contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) });
    });

    await page.setViewportSize({ width, height });
    await page.addInitScript(([version, isShown]) => {
        if (!isShown) {
            localStorage.setItem('edugames:cookie-consent', JSON.stringify({ version, analytics: false }));
        }

        const Native = window.Audio;

        window.sounds = [];
        window.Audio = function Audio(source) {
            const audio = new Native(source);

            window.sounds.push(audio);

            return audio;
        };
    }, [CONSENT_VERSION, notice]);
    await page.goto(`${ORIGIN}/uz`, { waitUntil: 'load' });
    await expect(page.locator('body > .fixed.h-screen.w-screen')).toBeHidden();

    return sounds;
}

const button = (page) => page.locator('.home-sound__button');
const audio = (page) => page.evaluate(() => window.sounds.map(({ paused, currentTime, volume, loop }) => ({ paused, currentTime, volume, loop })));
const goesOn = (page) => expect.poll(async () => (await audio(page))[0].currentTime).toBeGreaterThan(0.3);
const hide = (page, isHidden) => page.evaluate((to) => {
    Object.defineProperty(document, 'hidden', { configurable: true, get: () => to });
    document.dispatchEvent(new Event('visibilitychange'));
}, isHidden);
const isOnTop = (page) => button(page).evaluate((node) => {
    const box = node.getBoundingClientRect();

    return node.contains(document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2));
});

test.describe('the sound button of the home page', () => {
    test('asks for nothing until it is pressed, then plays and stops', async ({ page, context }) => {
        const sounds = await open(page, context);

        await page.waitForLoadState('networkidle');
        await expect(button(page)).toHaveAttribute('aria-pressed', 'false');
        expect(sounds).toEqual([]);

        await button(page).click();
        await expect(button(page)).toHaveAttribute('data-state', 'on');
        await expect(button(page)).toHaveAttribute('aria-pressed', 'true');
        await goesOn(page);
        await expect.poll(async () => (await audio(page))[0].volume).toBe(1);
        expect(sounds).toHaveLength(1);
        expect((await audio(page))[0].loop).toBe(true);

        await button(page).press('Enter');
        await expect(button(page)).toHaveAttribute('aria-pressed', 'false');
        await expect.poll(async () => (await audio(page))[0].paused).toBe(true);
        const [{ currentTime: stoppedAt }] = await audio(page);

        await button(page).press('Space');
        await expect(button(page)).toHaveAttribute('data-state', 'on');
        expect((await audio(page))[0].currentTime).toBeGreaterThanOrEqual(stoppedAt);
        expect(await audio(page)).toHaveLength(1);
    });

    test('lets a second press cancel a sound that is still loading', async ({ page, context }) => {
        let release = null;
        const wait = new Promise((done) => {
            release = done;
        });

        await open(page, context, { wait });
        await button(page).click();
        await expect(button(page)).toHaveAttribute('aria-busy', 'true');
        await page.waitForTimeout(260);
        await button(page).click();
        await expect(button(page)).toHaveAttribute('data-state', 'off');
        release();
        await page.waitForTimeout(600);

        await expect(button(page)).toHaveAttribute('aria-pressed', 'false');
        expect((await audio(page))[0].paused).toBe(true);
    });

    test('goes back to off and says so when the file does not load', async ({ page, context }) => {
        const errors = [];

        page.on('pageerror', (error) => errors.push(error.message));
        await open(page, context, { isMissing: true });
        await button(page).click();

        await expect(page.getByRole('status').filter({ hasText: 'Die Musik ließ sich nicht starten' })).toBeVisible();
        await expect(button(page)).toHaveAttribute('aria-pressed', 'false');
        expect(errors).toEqual([]);
    });

    test('pauses in a hidden tab, goes on afterwards and is off after leaving', async ({ page, context }) => {
        await open(page, context);
        await button(page).click();
        await goesOn(page);

        await hide(page, true);
        expect((await audio(page))[0].paused).toBe(true);
        await hide(page, false);
        await expect.poll(async () => (await audio(page))[0].paused).toBe(false);

        await page.evaluate(() => {
            window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true }));
            window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));
        });
        await expect(button(page)).toHaveAttribute('aria-pressed', 'false');
        expect((await audio(page))[0].paused).toBe(true);
    });

    for (const [width, height] of [[390, 844], [320, 568], [1440, 900]]) {
        for (const notice of [false, true]) {
            test(`keeps its corner clear at ${width}x${height}, notice ${notice ? 'open' : 'closed'}`, async ({ page, context }) => {
                await open(page, context, { width, height });

                if (notice) {
                    await button(page).click();
                    await expect(button(page)).toHaveAttribute('data-state', 'on');
                    await page.evaluate(() => window.edugamesCookieConsent.reset());
                }

                const measure = () => page.evaluate(() => {
                    const rect = (selector) => document.querySelector(selector)?.getBoundingClientRect();
                    const own = rect('.home-sound__button');
                    const others = ['.mobile-bottom-nav', '.edugames-cookie-consent__card']
                        .map(rect)
                        .filter((box) => box && box.height > 0);

                    return {
                        size: [own.width, own.height],
                        right: document.documentElement.clientWidth - own.right,
                        gaps: others.map((box) => box.top - own.bottom),
                        floor: innerHeight - own.bottom,
                    };
                });

                if (notice) {
                    await expect(page.locator('.edugames-cookie-consent__card')).toBeVisible();
                }

                await page.waitForTimeout(400);
                const seen = await measure();

                expect(seen.size).toEqual([48, 48]);
                expect(seen.right).toBe(width < 640 ? 16 : 24);
                expect(seen.gaps).toHaveLength((width < 1280 ? 1 : 0) + (notice ? 1 : 0));
                expect(Math.round(Math.min(...seen.gaps, Infinity))).toBeGreaterThanOrEqual(12);

                if (seen.gaps.length === 0) {
                    expect(seen.floor).toBe(24);
                }

                expect(await isOnTop(page)).toBe(true);
            });
        }
    }

    test('waits below the computer width until the notice is answered, unless the music plays', async ({ page, context }) => {
        const card = page.locator('.edugames-cookie-consent__card');
        const askAgain = () => page.evaluate(() => window.edugamesCookieConsent.reset());

        await open(page, context, { notice: true });

        for (const [width, height] of [[320, 568], [375, 667], [390, 664], [768, 1024], [1023, 768]]) {
            await page.setViewportSize({ width, height });
            await expect(card).toBeVisible();
            await expect(button(page), `${width}`).toBeHidden();
            await page.locator('.edugames-cookie-consent__actions button').click();
            await expect(button(page), `${width}`).toBeVisible();
            await askAgain();
        }

        await page.setViewportSize({ width: 1024, height: 768 });
        await expect(button(page)).toBeVisible();
        await button(page).click();
        await expect(button(page)).toHaveAttribute('data-state', 'on');
        await page.setViewportSize({ width: 390, height: 844 });
        await expect(card).toBeVisible();
        await expect(button(page)).toBeVisible();
        await page.waitForTimeout(260);
        await button(page).click();
        await expect(button(page)).toBeHidden();
    });

    test('plays after a double press and through a held Enter', async ({ page, context }) => {
        await open(page, context);
        await button(page).dblclick();
        await goesOn(page);
        await expect(button(page)).toHaveAttribute('aria-pressed', 'true');

        await button(page).focus();

        for (let press = 0; press < 6; press += 1) {
            await page.keyboard.down('Enter');
            await page.waitForTimeout(270);
        }

        await page.keyboard.up('Enter');
        await expect(button(page)).toHaveAttribute('aria-pressed', 'false');
        await page.waitForTimeout(260);
        await page.keyboard.press('Space');
        await expect(button(page)).toHaveAttribute('aria-pressed', 'true');
    });

    test('covers nothing of the footer at the end of the page', async ({ page, context }) => {
        for (const [width, height] of [[320, 568], [390, 844], [768, 1024], [1024, 768], [1440, 900]]) {
            await open(page, context, { width, height });
            await page.locator('.app-shell-main').evaluate((node) => node.scrollTo({ top: node.scrollHeight, behavior: 'instant' }));
            await expect(page.locator('#footer')).toBeInViewport();

            const covered = await page.evaluate(() => {
                const own = document.querySelector('.home-sound__button').getBoundingClientRect();

                const words = document.createTreeWalker(document.querySelector('#footer'), NodeFilter.SHOW_TEXT);
                const under = [];

                while (words.nextNode()) {
                    const range = document.createRange();

                    range.selectNodeContents(words.currentNode);

                    if ([...range.getClientRects()].some((box) => box.right > own.left && box.left < own.right && box.bottom > own.top && box.top < own.bottom)) {
                        under.push(words.currentNode.textContent.trim());
                    }
                }

                return under.filter(Boolean);
            });

            expect(covered, `${width}x${height}`).toEqual([]);
            await context.unrouteAll();
        }
    });

    test('steps aside while a phone shows the answers of the search', async ({ page, context }) => {
        await open(page, context);
        await expect(button(page)).toBeVisible();
        await page.locator('#home-hero-search-input').click();
        await expect(button(page)).toBeHidden();
        await page.locator('#home-hero-search-input').blur();
        await expect(button(page)).toBeVisible();
    });

    test('stays under the open mobile sidebar', async ({ page, context }) => {
        await open(page, context);
        expect(await isOnTop(page)).toBe(true);

        await page.locator('.app-header button[aria-expanded]').filter({ visible: true }).first().click();
        await expect(page.locator('.app-sidebar-backdrop')).toBeVisible();

        await expect.poll(() => isOnTop(page)).toBe(false);
    });
});
