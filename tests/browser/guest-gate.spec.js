import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(HERE, '..', '..');
const ORIGIN = 'https://guest-gate-harness.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css' };

const read = (relative) => readFileSync(path.join(ROOT, relative), 'utf8');

const STATE = {
    variant: 'hard',
    limit: 3,
    used: 3,
    remaining: 0,
    blocked: true,
    show_modal: true,
    resets_at: '2026-12-07T00:00:00+05:00',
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
 * The shipped component, with its Blade expressions resolved the way the server resolves
 * them: the structure, the attributes and the classes under test are the committed ones.
 */
const gateMarkup = () => {
    const googleMark = read('resources/views/partials/auth/google-mark.blade.php');

    return read('resources/views/components/game/guest-gate.blade.php')
        .replace(/@props\([\s\S]*?\)\n/, '')
        .replace(/@if \([\s\S]*?\)\n/, '')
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
        .replace("@include('partials.auth.google-mark')", googleMark)
        .replace(/<x-menu\.icon\s+name="[^"]*"([^>]*?)\s*\/>/g, '<svg viewBox="0 0 24 24"$1></svg>');
};

const harnessHtml = () => `<!doctype html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>guest gate harness</title>
<link rel="stylesheet" href="/resources/css/guest-gate.css">
</head><body>
<button type="button" id="opener">opener</button>
<main data-guest-gate-seal id="board">
    <button type="button" id="play" data-guest-gate-play>Play</button>
</main>
${gateMarkup()}
<script>
    window.__boardKeys = 0;
    document.addEventListener('keydown', () => { window.__boardKeys += 1; });
</script>
<script type="module" src="/resources/js/lib/guest-gate.js"></script>
</body></html>`;

test.use({ viewport: { width: 360, height: 760 } });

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

test('the dialog prints its labels and no raw Blade', async ({ page }) => {
    const dialog = page.locator('[data-guest-gate-dialog]');

    await expect(dialog).not.toContainText('{{');
    await expect(dialog.locator('[data-guest-gate-google-label]')).toHaveText('Continue with Google');
    await expect(dialog.locator('[data-guest-gate-register-label]')).toHaveText('Create an account');
    await expect(dialog.locator('[data-guest-gate-login-label]')).toHaveText('I already have an account');
    await expect(dialog.locator('[data-guest-gate-dismiss-label]')).toHaveText('Keep playing as a guest');
});

test('the hard arm seals the board, the keyboard and the Escape key', async ({ page }) => {
    await expect(page.locator('#board')).toHaveAttribute('inert', '');
    await expect(page.locator('#play')).toHaveAttribute('aria-disabled', 'true');

    const before = await page.evaluate(() => window.__boardKeys);

    await page.keyboard.press('Space');
    await page.keyboard.press('ArrowLeft');

    expect(await page.evaluate(() => window.__boardKeys)).toBe(before);

    await page.keyboard.press('Escape');

    await expect(page.locator('[data-guest-gate-dialog]')).toBeVisible();
});

test('focus moves into the dialog and stays inside it', async ({ page }) => {
    await expect(page.locator('[data-guest-gate-google]')).toBeFocused();

    await page.keyboard.press('Tab');
    await page.keyboard.press('Tab');
    await page.keyboard.press('Tab');

    expect(await page.evaluate(() => document.querySelector('[data-guest-gate-dialog]').contains(document.activeElement))).toBe(true);
});

test('the dialog is announced, named and described by its own copy', async ({ page }) => {
    const dialog = page.locator('[data-guest-gate-dialog]');

    await expect(dialog).toHaveAttribute('role', 'dialog');
    await expect(dialog).toHaveAttribute('aria-modal', 'true');

    const labelledBy = await dialog.getAttribute('aria-labelledby');
    const describedBy = await dialog.getAttribute('aria-describedby');

    await expect(page.locator(`#${labelledBy}`)).toHaveText(COPY.hard.title);
    await expect(page.locator(`#${describedBy}`)).toHaveText(COPY.hard.body);
    await expect(page.locator('[data-guest-gate-resets]')).toContainText('Free games renew at');
    await expect(page.locator('[data-guest-gate-dismiss]')).toBeHidden();
});

test('the dialog fits a 360 px screen without a horizontal scroll', async ({ page }) => {
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

    expect(overflow).toBeLessThanOrEqual(0);

    const box = await page.locator('[data-guest-gate-dialog]').boundingBox();

    expect(box.width).toBeLessThanOrEqual(360);
    expect(box.height).toBeLessThanOrEqual(760);
});

test('every action carries the page path back to the game', async ({ page }) => {
    for (const action of ['google', 'register', 'login']) {
        await expect(page.locator(`[data-guest-gate-${action}]`)).toHaveAttribute('href', /\?path=%2F$/);
    }
});

test('the soft arm is dismissible, closes on Escape and gives focus back', async ({ page }) => {
    await page.evaluate(() => {
        window.__guestGate.apply({ variant: 'soft', blocked: false, show_modal: false, remaining: 1 });
        document.getElementById('opener').focus();
        window.__guestGate.apply({ variant: 'soft', blocked: false, show_modal: true, remaining: 1 });
    });

    await expect(page.locator('[data-guest-gate-dismiss]')).toBeVisible();
    await expect(page.locator('#board')).not.toHaveAttribute('inert', '');

    await page.keyboard.press('Escape');

    await expect(page.locator('[data-guest-gate-dialog]')).toBeHidden();
    await expect(page.locator('#opener')).toBeFocused();
});
