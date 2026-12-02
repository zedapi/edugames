import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const PARTIAL = readFileSync(path.resolve(HERE, '../../resources/views/partials/cookie-consent.blade.php'), 'utf8');
const ORIGIN = 'https://cookie-consent-harness.test';

const consentScript = () => {
    const match = PARTIAL.match(/<script nonce="\{\{ \$cspNonce \}\}">([\s\S]*?)<\/script>/);

    if (!match) {
        throw new Error('cookie consent script block not found');
    }

    return match[1].replace(/@json\(.*\);/, "'2026-01-01';");
};

const BANNER = `<div id="cookieConsentBanner" hidden role="region" aria-label="Cookies">
    <p>We use cookies. <a href="/cookies">Policy</a></p>
    <button type="button" data-cookie-consent="accept">Got it</button>
</div>`;

const harness = (content) => `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>cookie consent harness</title></head>
<body>
<a href="#main-content">Skip</a>
${BANNER}
<nav><a href="/menu">Menu</a></nav>
${content}
<script>${consentScript()}</script>
</body></html>`;

const PAGES = {
    '/app': harness('<div style="height:3000px"></div><div id="main-content" tabindex="-1"><a href="/first">First</a></div>'),
    '/game': harness('<main class="game-shell"><a href="/play">Play</a></main>'),
};

test.beforeEach(async ({ page }) => {
    await page.route(`${ORIGIN}/**`, (route) => {
        const html = PAGES[new URL(route.request().url()).pathname];

        return html
            ? route.fulfill({ status: 200, contentType: 'text/html', body: html })
            : route.fulfill({ status: 404, body: '' });
    });
});

const dismissWithKeyboard = async (page) => {
    await expect(page.locator('#cookieConsentBanner')).toBeVisible();
    await page.locator('#cookieConsentBanner a').focus();
    await page.keyboard.press('Tab');
    await expect(page.locator('[data-cookie-consent]')).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page.locator('#cookieConsentBanner')).toBeHidden();
};

test('moves keyboard focus to the skip-link target, without scrolling, once the notice is dismissed', async ({ page }) => {
    await page.goto(`${ORIGIN}/app`);
    await dismissWithKeyboard(page);

    await expect(page.locator('#main-content')).toBeFocused();
    expect(await page.evaluate(() => window.scrollY)).toBe(0);

    await page.keyboard.press('Tab');
    await expect(page.getByRole('link', { name: 'First' })).toBeFocused();
});

test('falls back to the main landmark on a page without the skip-link target', async ({ page }) => {
    await page.goto(`${ORIGIN}/game`);
    await dismissWithKeyboard(page);

    await expect(page.locator('main')).toBeFocused();
    await expect(page.locator('main')).toHaveAttribute('tabindex', '-1');
});

test('leaves focus alone when the notice is accepted while focus is elsewhere', async ({ page }) => {
    await page.goto(`${ORIGIN}/app`);
    await expect(page.locator('#cookieConsentBanner')).toBeVisible();
    await page.getByRole('link', { name: 'Menu' }).focus();
    await page.evaluate(() => document.querySelector('[data-cookie-consent]').dispatchEvent(new MouseEvent('click', { bubbles: true })));

    await expect(page.locator('#cookieConsentBanner')).toBeHidden();
    await expect(page.getByRole('link', { name: 'Menu' })).toBeFocused();
});
