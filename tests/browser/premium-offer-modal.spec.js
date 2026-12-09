import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const MODULE_SCRIPT = path.resolve(HERE, '../../resources/js/components/premium-offer-modal.js');
const FOCUS_LIB = path.resolve(HERE, '../../resources/js/lib/modal-focus.js');
const ALPINE_SCRIPT = path.resolve(HERE, '../../node_modules/alpinejs/dist/cdn.min.js');

const ORIGIN = 'https://premium-offer-harness.test';
const SELECT_PATH = '/uz/checkout/select';
const DISMISS_PATH = '/uz/premium-offer/dismiss';

// The attribute set is the one `resources/views/partials/premium-offer-modal.blade.php` renders.
// Escape and Tab are not bound here: the shared dialog trap owns both, which is why a key pressed
// outside the dialog still reaches it.
const HARNESS_HTML = `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><title>premium offer harness</title></head>
<body>
<div class="app-shell" data-app-shell><button type="button" id="behind">behind</button></div>
<button type="button" id="outside">outside the shell</button>
<div class="po-modal" data-animate="on"
    x-data="premiumOfferModal({ dismissUrl: '${DISMISS_PATH}', csrfToken: 'harness-token', offerId: 'abc123' })"
    x-show="open" x-cloak
    style="display: none;">
    <!-- The harness answers the stylesheet import with an empty module, so the utility classes
         carry no geometry here; the inline rule is what gives the backdrop something to hit. -->
    <div class="fixed inset-0 bg-gray-950/55 backdrop-blur-sm" style="position:fixed;inset:0" aria-hidden="true" id="backdrop"></div>
    <div x-ref="dialog" role="dialog" aria-modal="true" aria-labelledby="premium-offer-title" aria-describedby="premium-offer-body" tabindex="-1" class="po-modal__panel" style="position:relative;z-index:1">
        <h2 id="premium-offer-title">A small gift from us</h2>
        <p id="premium-offer-body">One year of VIP at a special price.</p>
        <button type="button" id="close" x-on:click="dismiss()" aria-label="close">close</button>
        <form id="cta-form" method="POST" action="${SELECT_PATH}" x-on:submit.prevent="openCheckout($event.target)">
            <input type="hidden" name="plan_code" value="vip">
            <input type="hidden" name="offer" value="abc123">
            <button type="submit" data-po-initial id="cta">buy</button>
        </form>
        <p x-show="failed" x-cloak role="alert" id="failed">failed</p>
    </div>
</div>
<script type="module" src="/js/components/premium-offer-modal.js"></script>
<script defer src="/alpine.js"></script>
</body></html>`;

const serve = async (page, dismissStatus = 200) => {
    const dismissals = [];

    await page.route(`${ORIGIN}/`, (route) => route.fulfill({ contentType: 'text/html; charset=utf-8', body: HARNESS_HTML }));
    await page.route(`${ORIGIN}/js/components/premium-offer-modal.js`, (route) => route.fulfill({
        contentType: 'text/javascript',
        body: fs.readFileSync(MODULE_SCRIPT, 'utf8'),
    }));
    await page.route(`${ORIGIN}/js/lib/modal-focus.js`, (route) => route.fulfill({
        contentType: 'text/javascript',
        body: fs.readFileSync(FOCUS_LIB, 'utf8'),
    }));
    // The module imports its stylesheet. The harness answers that import with an empty module:
    // these cases assert focus and keys, and `x-show` hides the panel with an inline style.
    await page.route(`${ORIGIN}/css/components/premium-offer-modal.css`, (route) => route.fulfill({ contentType: 'text/javascript', body: 'export default null;' }));
    await page.route(`${ORIGIN}/alpine.js`, (route) => route.fulfill({ contentType: 'text/javascript', body: fs.readFileSync(ALPINE_SCRIPT, 'utf8') }));
    await page.route(`${ORIGIN}${DISMISS_PATH}`, (route) => {
        dismissals.push(route.request().method());

        return route.fulfill({ status: dismissStatus, contentType: 'application/json', body: '{"ok":true}' });
    });

    await page.goto(`${ORIGIN}/`);
    await page.locator('.po-modal__panel').waitFor({ state: 'visible' });

    return dismissals;
};

test('it moves focus onto the primary action when the dialog opens', async ({ page }) => {
    await serve(page);

    await expect.poll(() => page.evaluate(() => document.activeElement?.id)).toBe('cta');
});

test('it dismisses on escape while focus has not entered the dialog', async ({ page }) => {
    const dismissals = await serve(page);

    await expect.poll(() => page.evaluate(() => document.activeElement?.id)).toBe('cta');
    await page.evaluate(() => document.activeElement?.blur());
    expect(await page.evaluate(() => document.activeElement?.tagName)).toBe('BODY');

    await page.keyboard.press('Escape');

    await expect(page.locator('.po-modal__panel')).toBeHidden();
    expect(dismissals).toEqual(['POST']);
});

test('it dismisses once on escape from inside the dialog', async ({ page }) => {
    const dismissals = await serve(page);

    await expect.poll(() => page.evaluate(() => document.activeElement?.id)).toBe('cta');
    await page.keyboard.press('Escape');

    await expect(page.locator('.po-modal__panel')).toBeHidden();
    expect(dismissals).toEqual(['POST']);
});

test('it keeps every other key pressed outside the dialog away from a document handler', async ({ page }) => {
    await serve(page);

    // The capture-phase handler this case asserts on is installed by the same step that moves
    // focus onto the primary action, so a key pressed before focus lands reaches the document
    // listener and the case fails on scheduling, not on behaviour.
    await expect.poll(() => page.evaluate(() => document.activeElement?.id)).toBe('cta');

    await page.evaluate(() => {
        window.__seen = 0;
        document.addEventListener('keydown', () => { window.__seen += 1; });
        document.activeElement?.blur();
    });

    await page.keyboard.press('ArrowRight');
    await page.keyboard.press('g');

    expect(await page.evaluate(() => window.__seen)).toBe(0);
    await expect(page.locator('.po-modal__panel')).toBeVisible();
});

test('it stays open and reports the failure when the dismissal is refused', async ({ page }) => {
    await serve(page, 500);

    await expect.poll(() => page.evaluate(() => document.activeElement?.id)).toBe('cta');
    await page.keyboard.press('Escape');

    await expect(page.locator('#failed')).toBeVisible();
    await expect(page.locator('.po-modal__panel')).toBeVisible();
    expect(await page.evaluate(() => document.querySelector('[data-app-shell]').hasAttribute('inert'))).toBe(true);
});

test('it seals the page behind the dialog and releases it on dismissal', async ({ page }) => {
    await serve(page);

    // The seal lands in two steps: `inert` with the show, the scroll lock when the shared trap
    // takes it on the next rendered frame.
    await expect.poll(() => page.evaluate(() => document.body.style.overflow)).toBe('hidden');
    expect(await page.evaluate(() => document.querySelector('[data-app-shell]').hasAttribute('inert'))).toBe(true);

    await page.locator('#close').click();

    await expect(page.locator('.po-modal__panel')).toBeHidden();
    expect(await page.evaluate(() => ({
        inert: document.querySelector('[data-app-shell]').hasAttribute('inert'),
        overflow: document.body.style.overflow,
    }))).toEqual({ inert: false, overflow: '' });
});

test('it stays open and posts nothing when the page behind the panel is clicked', async ({ page }) => {
    const dismissals = await serve(page);

    await page.locator('#backdrop').click({ position: { x: 5, y: 5 } });
    await page.locator('#backdrop').click({ position: { x: 5, y: 5 } });

    await expect(page.locator('.po-modal__panel')).toBeVisible();
    expect(dismissals).toEqual([]);
    expect(await page.evaluate(() => document.querySelector('[data-app-shell]').hasAttribute('inert'))).toBe(true);
});

test('it takes the shared body lock once and gives it back on close', async ({ page }) => {
    await serve(page);

    await expect.poll(() => page.evaluate(() => document.activeElement?.id)).toBe('cta');
    expect(await page.evaluate(() => document.body.style.overflow)).toBe('hidden');

    // A second seal must not take a second count on the shared lock: the release that follows
    // the dismissal is single, so the page would stay locked behind a dialog that is gone.
    await page.evaluate(() => {
        const data = document.querySelector('.po-modal')._x_dataStack[0];
        data.sealBackground(true);
        data.openTrap();
    });

    await page.locator('#close').click();
    await expect(page.locator('.po-modal__panel')).toBeHidden();

    expect(await page.evaluate(() => document.body.style.overflow)).toBe('');
});

test('it pulls Tab back into the dialog from a control outside the sealed shell', async ({ page }) => {
    await serve(page);

    await expect.poll(() => page.evaluate(() => document.activeElement?.id)).toBe('cta');

    await page.evaluate(() => document.getElementById('outside').focus());
    expect(await page.evaluate(() => document.activeElement?.id)).toBe('outside');

    await page.keyboard.press('Tab');

    expect(await page.evaluate(() => document.querySelector('[role="dialog"]').contains(document.activeElement))).toBe(true);
});

test('it cycles Tab and Shift+Tab inside the dialog', async ({ page }) => {
    await serve(page);

    await expect.poll(() => page.evaluate(() => document.activeElement?.id)).toBe('cta');

    const forward = [];

    for (let i = 0; i < 4; i++) {
        await page.keyboard.press('Tab');
        forward.push(await page.evaluate(() => document.activeElement?.id));
    }

    // The order is the assertion, not the membership: a trap pinned to one control satisfies
    // membership while leaving the other unreachable.
    expect(forward).toEqual(['close', 'cta', 'close', 'cta']);

    const backward = [];

    for (let i = 0; i < 2; i++) {
        await page.keyboard.down('Shift');
        await page.keyboard.press('Tab');
        await page.keyboard.up('Shift');
        backward.push(await page.evaluate(() => document.activeElement?.id));
    }

    expect(backward).toEqual(['close', 'cta']);
});

test('it lets the buyer out after a refused dismissal without asking again', async ({ page }) => {
    const dismissals = await serve(page, 500);

    await expect.poll(() => page.evaluate(() => document.activeElement?.id)).toBe('cta');
    await page.keyboard.press('Escape');

    await expect(page.locator('#failed')).toBeVisible();
    await expect(page.locator('.po-modal__panel')).toBeVisible();

    await page.locator('#close').click();

    await expect(page.locator('.po-modal__panel')).toBeHidden();
    expect(dismissals).toEqual(['POST']);
    expect(await page.evaluate(() => ({
        inert: document.querySelector('[data-app-shell]').hasAttribute('inert'),
        overflow: document.body.style.overflow,
    }))).toEqual({ inert: false, overflow: '' });
});

test('it leaves focus outside the closed dialog', async ({ page }) => {
    await serve(page);

    await expect.poll(() => page.evaluate(() => document.activeElement?.id)).toBe('cta');
    await page.locator('#close').click();

    await expect(page.locator('.po-modal__panel')).toBeHidden();
    expect(await page.evaluate(() => document.querySelector('[role="dialog"]').contains(document.activeElement))).toBe(false);
});

test('it opens the payment dialog in place of the page, after the seal is released', async ({ page }) => {
    const posts = [];

    await page.route(`${ORIGIN}${SELECT_PATH}`, (route) => {
        posts.push(route.request().postData());
        route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ plan: 'vip' }) });
    });

    await serve(page);

    await page.evaluate(() => {
        window.__opened = null;
        window.addEventListener('checkout:open', (event) => {
            // The seal has to be gone by the time the payment dialog is told to open, or it
            // renders inside an inert shell and nothing in it can be used.
            window.__opened = {
                plan: event.detail?.plan,
                inert: document.querySelector('[data-app-shell]').hasAttribute('inert'),
                panelVisible: document.querySelector('.po-modal__panel')?.checkVisibility?.() ?? true,
            };
        });
    });

    await page.locator('#cta').click();

    await expect(page.locator('.po-modal__panel')).toBeHidden();
    await expect.poll(() => page.evaluate(() => window.__opened?.plan)).toBe('vip');

    expect(await page.evaluate(() => window.__opened.inert)).toBe(false);
    expect(posts).toHaveLength(1);
    expect(posts[0]).toContain('plan_code');
    expect(await page.evaluate(() => document.body.style.overflow)).toBe('');
});
