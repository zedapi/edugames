import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';
import { expandPlayTopbar } from './support/play-topbar.mjs';
import { expandSettingsCard } from './support/settings-card.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(HERE, '../..');
const ORIGIN = 'https://baraban-gate.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css' };
const read = (relative) => readFileSync(path.join(ROOT, relative), 'utf8');

const STATE = {
    variant: 'hard',
    limit: 3,
    used: 3,
    remaining: 0,
    blocked: true,
    show_modal: true,
    resets_at: '2026-12-08T00:00:00+05:00',
    google_url: `${ORIGIN}/uz/games/continue/google`,
    register_url: `${ORIGIN}/uz/games/continue/register`,
    login_url: `${ORIGIN}/uz/games/continue/login`,
};

const COPY = {
    soft: { title: 'Soft title', body: 'Soft body' },
    hard: { title: 'Hard title', body: 'Hard body' },
    resets: 'Free games renew at :time.',
};

/**
 * The shipped component with its Blade resolved the way the server resolves it for this
 * page: baraban passes no `theme`, so the inline conditional contributes nothing. Leaving
 * that conditional in the markup would paint the dark palette on a light page.
 */
const gateMarkup = () => read('resources/views/components/game/guest-gate.blade.php')
    .replace(/@props\([\s\S]*?\)\n/, '')
    .replace(/@if \([\s\S]*?\)\n/, '')
    .replace(/@if \(\$theme === 'dark'\)[\s\S]*?@endif/, '')
    .replace(/@php[\s\S]*?@endphp\n/, '')
    .replace(/@endif\s*$/, '')
    .replace("{{ json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}", JSON.stringify(STATE).replace(/"/g, '&quot;'))
    .replace("{{ json_encode($gateCopy, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}", JSON.stringify(COPY).replace(/"/g, '&quot;'))
    .replace("{{ $gateCopy['hard']['title'] }}", COPY.hard.title)
    .replace("{{ $gateCopy['hard']['body'] }}", COPY.hard.body)
    .replace("{{ $state['google_url'] ?? '#' }}", STATE.google_url)
    .replace("{{ $state['register_url'] ?? '#' }}", STATE.register_url)
    .replace("{{ $state['login_url'] ?? '#' }}", STATE.login_url)
    .replace(/\{\{ \$gateId \}\}/g, 'gate')
    .replace("{{ $gateActions['google'] }}", 'Continue with Google')
    .replace("{{ $gateActions['register'] }}", 'Create an account')
    .replace("{{ $gateActions['login'] }}", 'I already have an account')
    .replace("{{ $gateCopy['actions']['dismiss'] }}", 'Keep playing as a guest')
    .replace("@include('partials.auth.google-mark')", read('resources/views/partials/auth/google-mark.blade.php'))
    .replace(/<x-menu\.icon\s+name="[^"]*"([^>]*?)\s*\/>/g, '<svg viewBox="0 0 24 24"$1></svg>');

const pageBody = () => {
    const blade = read('resources/views/pages/games/baraban.blade.php');
    const body = blade.slice(blade.indexOf('<body>') + '<body>'.length, blade.indexOf('</body>'));

    return expandSettingsCard(expandPlayTopbar(body))
        .replace(/\{!![\s\S]*?!!\}/g, '')
        .replace(/@json\(\\App\\Support\\LegalDocuments[^;]*;/g, "'2026-01-01';")
        .replace(/\{\{\s*__\('([^']+)'[^}]*\}\}/g, '$1')
        .replace(/\{\{[\s\S]*?\}\}/g, '')
        .replace(/^\s*@(foreach|endforeach|auth|endauth)\b.*$/gm, '')
        .replace(/<x-menu\.icon\s+name="[^"]*"([^>]*?)\s*\/>/g, '<svg viewBox="0 0 24 24"$1></svg>')
        .replace(/<x-game\.guest-gate[\s\S]*?\/>/, gateMarkup())
        .replace(/^\s*@include\(.*$/gm, '');
};

// baraban carries its own stylesheet and loads no Tailwind, so the dialog's sheet has to
// reach this page through the entry's own import. The page-level assertion lives in
// `BarabanGuestCountingTest`; this one proves the stylesheet the link points at actually
// lays the dialog out, which a harness serving an empty stub cannot.
const harnessHtml = () => `<!doctype html>
<html lang="uz"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>baraban guest gate</title>
<link rel="stylesheet" href="/resources/css/baraban.css">
<link rel="stylesheet" href="/resources/css/guest-gate.css">
</head><body>${pageBody()}
<script type="module" src="/resources/js/lib/guest-gate.js"></script>
</body></html>`;

test.use({ viewport: { width: 360, height: 800 } });

test.beforeEach(async ({ page }) => {
    await page.route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/') {
            return route.fulfill({ status: 200, contentType: 'text/html', body: harnessHtml() });
        }

        if (pathname.startsWith('/resources/')) {
            const file = path.join(ROOT, pathname);

            return route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'text/plain', body: readFileSync(file) });
        }

        return route.fulfill({ status: 404, body: '' });
    });

    await page.goto(`${ORIGIN}/`);
    await expect(page.locator('[data-guest-gate-dialog]')).toBeVisible();
});

test('the gate stylesheet lays the dialog over the baraban board', async ({ page }) => {
    const gate = page.locator('[data-guest-gate]');
    const dialog = page.locator('[data-guest-gate-dialog]');

    await expect(gate).toHaveCSS('position', 'fixed');

    const surface = await dialog.evaluate((node) => getComputedStyle(node).backgroundColor);
    const radius = await dialog.evaluate((node) => getComputedStyle(node).borderTopLeftRadius);

    // An unstyled dialog is transparent and square: both come from the sheet under test.
    expect(surface).toBe('rgb(255, 255, 255)');
    expect(radius).not.toBe('0px');

    const box = await dialog.boundingBox();

    expect(box.width).toBeGreaterThan(240);
    expect(box.width).toBeLessThanOrEqual(360);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
});

test('the dialog prints its labels and no raw Blade', async ({ page }) => {
    const dialog = page.locator('[data-guest-gate-dialog]');

    await expect(dialog).not.toContainText('{{');
    await expect(dialog.locator('[data-guest-gate-google-label]')).toHaveText('Continue with Google');
    await expect(dialog.locator('[data-guest-gate-register-label]')).toHaveText('Create an account');
    await expect(dialog.locator('[data-guest-gate-login-label]')).toHaveText('I already have an account');
    await expect(dialog.locator('[data-guest-gate-dismiss-label]')).toHaveText('Keep playing as a guest');
});

test('the hard arm seals the baraban board behind the dialog', async ({ page }) => {
    await expect(page.locator('#barabanApp')).toHaveAttribute('inert', '');
    await expect(page.locator('[data-guest-gate-dismiss]')).toBeHidden();
});
