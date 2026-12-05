import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const DIALOG_VIEW = path.resolve(HERE, '../../resources/views/components/billing/checkout-modal.blade.php');
const ALPINE_SCRIPT = path.resolve(HERE, '../../node_modules/alpinejs/dist/cdn.js');
const ORIGIN = 'https://checkout-dialog-harness.test';
const PANEL_PATH = '/uz/checkout/panel';

/**
 * The dialog fetches its body and inserts it as HTML, and markup inserted that way is inert
 * until Alpine walks it: a panel that never initializes renders its own `x-text` as nothing and
 * reads as a dialog with no amounts. This harness runs the component the blade defines against
 * a stubbed panel body and asserts the inserted subtree is live.
 */
function dialogSource() {
    const view = readFileSync(DIALOG_VIEW, 'utf8');
    const start = view.indexOf("document.addEventListener('alpine:init'");

    if (start < 0) {
        throw new Error('checkoutDialog component not found in checkout-modal.blade.php');
    }

    const end = view.indexOf('</script>', start);

    if (end < start || !view.slice(start, end).includes("Alpine.data('checkoutDialog'")) {
        throw new Error('checkoutDialog registration not found in checkout-modal.blade.php');
    }

    return view.slice(start, end);
}

function harness() {
    const template = [
        '<!doctype html>',
        '<html><head><meta charset="utf-8"><title>dialog harness</title>',
        '<script>__DIALOG__</script>',
        '<script>__ALPINE__</script>',
        '</head><body>',
        `<div x-data='checkoutDialog(${JSON.stringify({ url: `${ORIGIN}${PANEL_PATH}`, plan: null, autoOpen: false })})'`,
        ' x-on:checkout:open.window="load($event.detail?.plan)">',
        '<div id="checkout-dialog-body"><p x-show="loading" data-loading>loading</p></div>',
        '</div>',
        '<button type="button" data-open x-data x-on:click="$dispatch(\'checkout:open\', { plan: \'vip\' })">pay</button>',
        '</body></html>',
    ].join('\n');

    return template
        .replace('__DIALOG__', () => dialogSource())
        .replace('__ALPINE__', () => readFileSync(ALPINE_SCRIPT, 'utf8'));
}

test.beforeEach(async ({ page }) => {
    await page.route(`${ORIGIN}/**`, async (route) => {
        const url = route.request().url();

        if (url.endsWith('/uz/checkout/dialog-harness')) {
            await route.fulfill({ status: 200, contentType: 'text/html', body: harness() });

            return;
        }

        if (url.includes(PANEL_PATH)) {
            const plan = new URL(url).searchParams.get('plan') ?? '';

            await route.fulfill({
                status: 200,
                contentType: 'text/html',
                body: `<div class="checkout-panel checkout-panel--modal" x-data="{ plan: '${plan}', init() { window.__panelInits = (window.__panelInits || 0) + 1; } }"><p data-panel-plan x-text="plan"></p></div>`,
            });

            return;
        }

        await route.fulfill({ status: 204, body: '' });
    });

    await page.goto(`${ORIGIN}/uz/checkout/dialog-harness`);
});

test('fetches the panel on the first open and makes the inserted subtree live', async ({ page }) => {
    await expect(page.locator('[data-panel-plan]')).toHaveCount(0);

    await page.locator('[data-open]').click();

    // The text is rendered by Alpine inside the fetched markup, so it proves initTree ran.
    await expect(page.locator('[data-panel-plan]')).toHaveText('vip');
});

/**
 * A buyer holding an offer is served a panel narrowed to that offer's plan. Picking another plan
 * must reach the server, which decides whether the offer follows or stands down — the dialog may
 * not refuse the plan and may not keep showing the previous one.
 */
test('fetches again when another plan is asked for', async ({ page }) => {
    await page.locator('[data-open]').click();
    await expect(page.locator('[data-panel-plan]')).toHaveText('vip');

    await page.evaluate(() => window.dispatchEvent(new CustomEvent('checkout:open', { detail: { plan: 'plus' } })));

    await expect(page.locator('[data-panel-plan]')).toHaveText('plus');
    expect(await page.evaluate(() => window.__panelInits)).toBe(2);
});

test('fetches the body once, however many times the dialog is opened', async ({ page }) => {
    let fetches = 0;
    page.on('request', (request) => {
        if (request.url().includes(PANEL_PATH)) {
            fetches += 1;
        }
    });

    await page.locator('[data-open]').click();
    await expect(page.locator('[data-panel-plan]')).toHaveText('vip');

    await page.locator('[data-open]').click();
    await page.locator('[data-open]').click();
    await expect(page.locator('[data-panel-plan]')).toHaveCount(1);

    // Same plan every time: the body it already holds is the body it needs.
    expect(fetches).toBe(1);
});

test('says the payment cannot be shown when the panel refuses', async ({ page }) => {
    await page.route(`${ORIGIN}${PANEL_PATH}*`, async (route) => {
        await route.fulfill({ status: 500, contentType: 'text/html', body: 'no' });
    });

    await page.locator('[data-open]').click();

    await expect(page.locator('[data-panel-plan]')).toHaveCount(0);
    await page.waitForFunction(() => {
        const root = document.querySelector('[x-data^="checkoutDialog"]');

        return root && window.Alpine.$data(root).failed === true;
    });
});

/**
 * Alpine walks nodes added to the document on its own, so a body that is also initialized by
 * hand would run the panel's init twice — two holds, two campaign windows, one buyer.
 */
test('initializes the fetched panel exactly once', async ({ page }) => {
    await page.locator('[data-open]').click();
    await expect(page.locator('[data-panel-plan]')).toHaveText('vip');

    expect(await page.evaluate(() => window.__panelInits)).toBe(1);
});
