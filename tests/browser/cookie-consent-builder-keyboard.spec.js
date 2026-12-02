import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ORIGIN = 'https://cookie-consent-builder.test';
const CONSENT_KEY = 'edugames:cookie-consent';

const notice = () => readFileSync(path.resolve(HERE, '../../resources/views/partials/cookie-consent.blade.php'), 'utf8')
    .replace(/\{!![\s\S]*?!!\}/g, 'Notice text.')
    .replace(/@json\(\\App\\Support\\LegalDocuments[^;]*;/g, "'2026-01-01';")
    .replace(/\{\{[\s\S]*?\}\}/g, '')
    .replace(/<x-menu\.icon\s+name="[^"]*"([^>]*?)\s*\/>/g, '<svg viewBox="0 0 24 24"$1></svg>');

const page = () => `<!doctype html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>builder harness</title>
<style>body { margin: 0; font: 16px sans-serif; } main { padding: 16px 16px var(--app-cookie-consent-reserve, 0px); } input, textarea, [contenteditable] { display: block; width: 100%; margin-bottom: 16px; font-size: 16px; }</style>
</head><body>
${notice()}
<main>
    <form data-consent-yield>
        <input id="title" type="text" aria-label="Title">
        <textarea id="prompt" aria-label="Prompt"></textarea>
        <div id="rich" contenteditable="true" aria-label="Rich"></div>
        <input id="correct" type="checkbox" aria-label="Correct">
        <input id="locked" type="text" readonly aria-label="Locked">
    </form>
    <input id="search" type="search" aria-label="Search">
    <div style="height: 900px"></div>
</main>
</body></html>`;

test.beforeEach(async ({ page: tab }) => {
    await tab.route(`${ORIGIN}/**`, (route) => route.fulfill({ status: 200, contentType: 'text/html', body: page() }));
});

const reserve = (tab) => tab.evaluate(() => document.documentElement.style.getPropertyValue('--app-cookie-consent-reserve'));
const stored = (tab) => tab.evaluate((key) => window.localStorage.getItem(key), CONSENT_KEY);

test.describe('on a phone', () => {
    test.use({ viewport: { width: 360, height: 800 }, deviceScaleFactor: 3, isMobile: true, hasTouch: true });

    test('hides the notice while a builder field is focused with the keyboard open, and brings it back on blur and when the keyboard closes', async ({ page: tab }) => {
        await tab.goto(`${ORIGIN}/`);
        const banner = tab.locator('#cookieConsentBanner');
        await expect(banner).toBeVisible();
        const loadedReserve = await reserve(tab);
        expect(parseFloat(loadedReserve)).toBeGreaterThan(0);

        await tab.locator('#prompt').tap();
        await expect(tab.locator('#prompt')).toBeFocused();
        await expect(banner, 'a tall viewport keeps the notice').toBeVisible();

        await tab.setViewportSize({ width: 360, height: 420 });
        await expect(banner).toBeHidden();
        await expect(banner).toHaveCSS('visibility', 'hidden');
        expect(await reserve(tab), 'the reserve does not jump').toBe(loadedReserve);

        await tab.locator('#search').tap();
        await expect(banner, 'a field outside the builder keeps the notice').toBeVisible();

        for (const id of ['title', 'rich', 'prompt']) {
            await tab.locator(`#${id}`).tap();
            await expect(banner, id).toBeHidden();
        }

        for (const id of ['correct', 'locked']) {
            await tab.locator(`#${id}`).focus();
            await expect(banner, id).toBeVisible();
        }

        await tab.locator('#prompt').tap();
        await expect(banner).toBeHidden();
        await tab.evaluate(() => document.activeElement.blur());
        await expect(banner, 'blur brings the notice back').toBeVisible();

        await tab.locator('#prompt').tap();
        await expect(banner).toBeHidden();
        await tab.setViewportSize({ width: 360, height: 800 });
        await expect(tab.locator('#prompt')).toBeFocused();
        await expect(banner, 'closing the keyboard brings the notice back').toBeVisible();

        await tab.locator('[data-cookie-consent="accept"]').tap();
        await expect(banner).toBeHidden();
        expect(JSON.parse(await stored(tab)).analytics).toBe(true);
    });

    test('never writes a consent decision while the notice is hidden', async ({ page: tab }) => {
        await tab.goto(`${ORIGIN}/`);
        await tab.locator('#prompt').tap();
        await tab.setViewportSize({ width: 360, height: 420 });
        await expect(tab.locator('#cookieConsentBanner')).toBeHidden();
        await tab.keyboard.type('Question');
        await tab.evaluate(() => document.activeElement.blur());
        await expect(tab.locator('#cookieConsentBanner')).toBeVisible();

        expect(await stored(tab)).toBeNull();
        expect(await tab.evaluate(() => document.cookie)).toBe('');
    });
});

test.describe('with a mouse', () => {
    test.use({ viewport: { width: 1280, height: 500 }, deviceScaleFactor: 1, isMobile: false, hasTouch: false });

    test('keeps the notice while a builder field is focused in a short window', async ({ page: tab }) => {
        await tab.goto(`${ORIGIN}/`);
        await tab.locator('#prompt').click();
        await expect(tab.locator('#prompt')).toBeFocused();
        await expect(tab.locator('#cookieConsentBanner')).toBeVisible();
    });
});
