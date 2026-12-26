import { readFileSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import { openPage, openWindow, ORIGIN, panelConfig, paymentHold, shop, translator } from './support/checkout-window.mjs';
import { read, viteTags } from './support/play-page.mjs';

test.use({ viewport: { width: 360, height: 640 }, hasTouch: true, isMobile: true });

const PAGES = JSON.parse(readFileSync(new URL('./support/payment-pages.fixture.json', import.meta.url), 'utf8'));
const SIZES = [[320, 568], [360, 640], [390, 844]];
const LOCALES = ['uz', 'de'];
const PHONES = SIZES.flatMap(([width, height]) => LOCALES.map((locale) => ({ width, height, locale })));
const RAILS = ['paynet', 'click', 'click_card', 'lemon_squeezy'];

const brief = (page) => page.locator('.checkout-brief__total [x-show="totalKnown"]');
const total = (page) => page.locator('.checkout-total__value > [x-show="totalKnown"]');
const payButton = (page) => page.locator('.checkout-primary-button--pay');

const rails = (locale) => {
    const __ = translator(locale);

    return RAILS.map((code) => ({
        code,
        title: __(`billing.providers.${code}.checkout_title`),
        description: __(`billing.providers.${code}.checkout_description`),
        renews: false,
        logoUrl: null,
    }));
};

async function open(page, { width, height, locale }, { provider = 'click', config = {}, arrange = () => {}, ...panel } = {}) {
    const server = shop({ locale });
    arrange(server);
    await page.setViewportSize({ width, height });
    await openPage(page, server, { locale, panel: { ...panel, config: panelConfig(provider, { providers: rails(locale), ...config }) } });

    return server;
}

async function openShippedPage(page, name, { width, height }) {
    const locale = name.split('-').at(-1);
    const view = read('resources/views/pages/billing/history.blade.php');
    const script = view.slice(view.indexOf('window.paymentRefundRequest ='), view.indexOf("        document.addEventListener('click'"));
    await page.setViewportSize({ width, height });
    await openPage(page, shop({ locale }), { locale });
    await page.context().route(`${ORIGIN}/shipped`, (route) => route.fulfill({
        contentType: 'text/html',
        body: `<!doctype html><html lang="${locale}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>payment page</title>
<script>${script}</script>${viteTags(['resources/css/app.css', 'resources/js/app.js', 'resources/js/pages/team-checkout.js'])}</head><body>${PAGES[name]}</body></html>`,
    }));
    await page.goto(`${ORIGIN}/shipped`);
    await page.waitForFunction(() => window.Alpine && [...document.querySelectorAll('[x-data]')].every((element) => element._x_dataStack));
}

const sideways = (page) => page.evaluate(() => {
    const root = document.querySelector('.checkout-modal-dialog') ?? document.body;
    const [left, right] = root === document.body ? [0, innerWidth] : [root.getBoundingClientRect().left, root.getBoundingClientRect().right];
    const loose = [...root.querySelectorAll('*')].filter((element) => {
        const box = element.getBoundingClientRect();

        return box.width > 1 && !element.closest('svg, .sr-only') && (box.right > right + 0.5 || box.left < left - 0.5);
    });

    return {
        page: document.scrollingElement.scrollWidth - innerWidth,
        loose: loose.map((element) => `${element.tagName}.${element.className}`),
    };
});

const still = { page: 0, loose: [] };

const brokenAmounts = (page) => page.evaluate(() => {
    const amount = /\d{1,3}(?:[ \u00a0]\d{3})+(?:\.\d\d)?[\s\u00a0]*(?:so'm|UZS)/g;
    const holds = (element) => (element.textContent.match(amount) ?? []).length > 0;
    const owners = [...document.querySelectorAll('body *')].filter((element) => element.getClientRects().length
        && !element.closest('script, style') && holds(element) && ![...element.children].some(holds));
    const breaks = (owner, text) => {
        const narrow = document.createElement('span');
        narrow.textContent = text;
        narrow.style.cssText = 'position:absolute;display:block;width:1px;overflow-wrap:normal';
        owner.append(narrow);
        const range = document.createRange();
        range.selectNodeContents(narrow);
        const count = new Set([...range.getClientRects()].map((box) => Math.round(box.bottom))).size;
        narrow.remove();

        return count > 1;
    };
    let seen = 0;
    const broken = [];

    for (const owner of owners) {
        const walker = document.createTreeWalker(owner, NodeFilter.SHOW_TEXT);
        const spots = [];
        while (walker.nextNode()) for (let at = 0; at < walker.currentNode.data.length; at += 1) spots.push([walker.currentNode, at]);

        for (const match of owner.textContent.matchAll(amount)) {
            const lines = new Set(spots.slice(match.index, match.index + match[0].length).flatMap(([node, at]) => {
                const range = document.createRange();
                range.setStart(node, at);
                range.setEnd(node, at + 1);
                const box = range.getBoundingClientRect();

                return box.width > 0 ? [Math.round(box.bottom)] : [];
            }));
            if (lines.size > 0) seen += 1;
            if (lines.size > 1 || (lines.size === 1 && breaks(owner, match[0]))) broken.push(match[0]);
        }
    }

    return { seen, broken };
});

const textInside = (locator) => locator.evaluateAll((elements) => elements.map((element) => {
    const range = document.createRange();
    range.selectNodeContents(element);
    const text = range.getBoundingClientRect();
    const box = element.getBoundingClientRect();

    return text.left >= box.left - 0.5 && text.right <= box.right + 0.5 && text.top >= box.top - 0.5 && text.bottom <= box.bottom + 0.5;
}));

for (const phone of PHONES) {
    const name = `${phone.width}x${phone.height} ${phone.locale}`;

    test(`F10 the first view names the plan and the total of the order: ${name}`, async ({ page }) => {
        let release;
        const server = await open(page, phone, {
            arrange: (shopkeeper) => { shopkeeper.answers['checkout/hold'] = (data) => new Promise((done) => { release = () => done({ status: 200, body: shopkeeper.price(data) }); }); },
        });
        await page.locator('[data-pay]').tap();
        await expect(page.locator('.checkout-brief__total')).toContainText('—');
        await expect(page.locator('.checkout-total__value')).toContainText('—');
        await expect(brief(page)).toBeHidden();
        release();
        await expect(brief(page)).toBeVisible();

        const box = await page.locator('.checkout-brief').boundingBox();
        const rail = await page.locator('.checkout-method').first().boundingBox();
        expect(box.y).toBeGreaterThanOrEqual(0);
        expect(box.y + box.height).toBeLessThanOrEqual(Math.min(phone.height, rail.y));
        await expect(page.locator('.checkout-brief__plan')).toHaveText('VIP');
        expect(await brief(page).innerText()).toMatch(/^259\u00a0000\u00a0(so'm|UZS)$/);
        await expect(total(page)).toHaveText(await brief(page).innerText());
        expect(await sideways(page)).toEqual(still);

        await page.evaluate(() => {
            window.__pairs = new Set();
            const words = (selector) => document.querySelector(selector).innerText.replace(/\s+/g, ' ').trim();
            const watch = () => {
                window.__pairs.add(`${words('.checkout-brief__total strong')}|${words('.checkout-total__value')}`);
                requestAnimationFrame(watch);
            };
            watch();
        });
        delete server.answers['checkout/hold'];
        server.total = 16833600;
        await payButton(page).tap();
        await expect(brief(page)).toContainText('168');
        await page.waitForTimeout(100);
        const pairs = (await page.evaluate(() => [...window.__pairs])).map((pair) => pair.split('|'));
        expect(pairs.length).toBeGreaterThanOrEqual(2);
        for (const [above, below] of pairs) expect(above).toBe(below);
        await paymentHold(page);
        await payButton(page).tap();
        await expect.poll(() => server.orders).toEqual([16833600]);
    });

    test(`F11 F12 the card form keeps the text size and shows the whole number: ${name}`, async ({ page }) => {
        await open(page, phone, { provider: 'click_card' });
        await openWindow(page);
        await page.locator('#card-number').tap();
        await page.keyboard.type('8600000000000000');
        await page.locator('#card-expiry').tap();
        await page.keyboard.type('1230');

        const fields = await page.evaluate(() => ['#card-number', '#card-expiry', '#card-otp', '#checkout-promo'].map((selector) => {
            const field = document.querySelector(selector);

            return { selector, size: parseFloat(getComputedStyle(field).fontSize), value: field.value, cut: field.scrollWidth - field.clientWidth };
        }));
        for (const field of fields) expect(field.size, field.selector).toBeGreaterThanOrEqual(16);
        expect(fields[0].value).toBe('8600 0000 0000 0000');
        expect(fields[0].cut).toBeLessThanOrEqual(0);

        const number = await page.locator('#card-number').boundingBox();
        const expiry = await page.locator('#card-expiry').boundingBox();
        expect(expiry.y).toBeGreaterThanOrEqual(number.y + number.height);
        expect(await sideways(page)).toEqual(still);
    });

    test(`F11 a promo code of fifteen characters stays readable: ${name}`, async ({ page }) => {
        await open(page, phone);
        await openWindow(page);
        await page.locator('.checkout-promo__toggle').tap();
        await page.locator('#checkout-promo').tap();
        await page.keyboard.type('SUMMER2026TEACH');

        const field = await page.locator('#checkout-promo').evaluate((element) => ({ value: element.value, cut: element.scrollWidth - element.clientWidth }));
        expect(field.value).toHaveLength(15);
        expect(field.cut).toBeLessThanOrEqual(0);
    });

    test(`F14 the whole total stands inside the order: ${name}`, async ({ page }) => {
        await open(page, phone);
        await openWindow(page);

        const [card, amount] = await Promise.all([page.locator('.checkout-order').boundingBox(), total(page).boundingBox()]);
        expect(amount.x).toBeGreaterThanOrEqual(card.x);
        expect(amount.x + amount.width).toBeLessThanOrEqual(card.x + card.width + 0.5);
        expect(await sideways(page)).toEqual(still);
    });

    test(`F17 no amount of the window is broken between lines: ${name}`, async ({ page }) => {
        const pending = {
            public_id: '1', plan_name: 'PREMIUM', provider_title: rails(phone.locale)[1].title,
            amount_minor: 125900000, currency: 'UZS', expires_at: new Date(Date.now() + 1800000).toISOString(),
        };
        const server = await open(page, phone, { config: { pending } });
        await openWindow(page);
        server.total = 125900000;
        await payButton(page).tap();
        await expect(brief(page)).toContainText('1');
        await expect(page.locator('.checkout-order [role=alert]:visible')).toContainText('1\u00a0259\u00a0000');
        await page.locator('.checkout-promo__toggle').tap();
        await page.locator('#checkout-promo').tap();
        await page.keyboard.type('PHONE30');
        await page.locator('.checkout-promo__apply').tap();
        await expect(page.locator('#checkout-promo-msg')).toContainText('77\u00a0700');

        await expect.poll(async () => (await brokenAmounts(page)).seen).toBeGreaterThanOrEqual(7);
        expect((await brokenAmounts(page)).broken).toEqual([]);
        expect(await sideways(page)).toEqual(still);
    });

    test(`F17 F25 no amount and no payment number is broken or cut on the result page: ${name}`, async ({ page }) => {
        await openShippedPage(page, `result-${phone.locale}`, phone);

        const number = page.locator('dd', { hasText: 'PAY-20261225-MWMWMWMW' });
        await expect(number).toBeVisible();
        expect(await number.evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(0);
        expect(await textInside(number)).toEqual([true]);
        expect(await textInside(page.locator('dl dd'))).not.toContain(false);
        expect(await brokenAmounts(page)).toEqual({ seen: 1, broken: [] });
        expect(await sideways(page)).toEqual(still);
    });

    test(`F11 F17 the team form keeps the text size and whole amounts: ${name}`, async ({ page }) => {
        await openShippedPage(page, `team-${phone.locale}`, phone);

        const small = await page.locator('input:not([type=hidden], [type=checkbox], [type=radio]), select').evaluateAll((fields) => ({
            count: fields.length,
            small: fields.filter((field) => parseFloat(getComputedStyle(field).fontSize) < 16).map((field) => field.id),
        }));
        expect(small.count).toBeGreaterThanOrEqual(18);
        expect(small.small).toEqual([]);
        expect(await brokenAmounts(page)).toEqual({ seen: 5, broken: [] });
        expect(await sideways(page)).toEqual(still);
    });

    test(`F17 F18 the history has whole amounts and presses of 44 pixels: ${name}`, async ({ page }) => {
        await openShippedPage(page, `history-${phone.locale}`, phone);
        const presses = page.locator('.dashboard-page [role=tabpanel] :is(button, a):visible');
        const heights = () => presses.evaluateAll((controls) => controls.map((control) => Math.round(control.getBoundingClientRect().height)));

        await page.locator('[data-payment-row] button[aria-controls]').tap();
        await expect(presses).toHaveCount(4);
        for (const height of await heights()) expect(height).toBeGreaterThanOrEqual(44);
        await expect(page.locator('[data-partial-refund-note]')).toBeVisible();
        expect(await brokenAmounts(page)).toEqual({ seen: 2, broken: [] });

        await page.getByRole('tab').nth(1).tap();
        await expect(presses).toHaveCount(2);
        for (const height of await heights()) expect(height).toBeGreaterThanOrEqual(44);
        expect(await sideways(page)).toEqual(still);
    });

    test(`F18 the help mark and the renewal of a provider are pressed at 44 pixels: ${name}`, async ({ page }) => {
        await openShippedPage(page, `renewing-${phone.locale}`, phone);
        const mark = page.locator('button[aria-controls=new-payment-hint]');
        const box = await mark.boundingBox();
        expect(Math.min(box.width, box.height)).toBeGreaterThanOrEqual(44);
        await mark.tap();
        await expect(page.locator('#new-payment-hint')).toBeVisible();
        expect(await sideways(page)).toEqual(still);

        await page.getByRole('tab').nth(1).tap();
        const presses = page.locator('#payments-panel-auto :is(button, a):visible');
        await expect(presses).not.toHaveCount(0);
        for (const height of await presses.evaluateAll((controls) => controls.map((control) => Math.round(control.getBoundingClientRect().height)))) expect(height).toBeGreaterThanOrEqual(44);
    });
}

for (const locale of LOCALES) {
    test(`F12 the number is whole on the widest phones and sits beside the date on a large screen: ${locale}`, async ({ page }) => {
        await open(page, { width: 412, height: 915, locale }, { provider: 'click_card' });
        await openWindow(page);
        await page.locator('#card-number').tap();
        await page.keyboard.type('8600000000000000');
        const measure = () => page.evaluate(() => {
            const [number, expiry] = ['#card-number', '#card-expiry'].map((selector) => document.querySelector(selector));

            return {
                cut: number.scrollWidth - number.clientWidth,
                beside: number.getBoundingClientRect().top === expiry.getBoundingClientRect().top,
                size: getComputedStyle(number).fontSize,
            };
        });
        expect(await measure()).toEqual({ cut: 0, beside: false, size: '16px' });
        for (const width of [425, 430, 440, 480]) {
            await page.setViewportSize({ width, height: 932 });
            expect(await measure()).toMatchObject({ cut: 0, size: '16px' });
        }
        await page.setViewportSize({ width: 1280, height: 800 });
        expect(await measure()).toEqual({ cut: 0, beside: true, size: '14px' });
        await expect(page.locator('.checkout-brief')).toBeHidden();
    });

    test(`F22 the ways to pay and the card button stay readable at double text size: ${locale}`, async ({ page }) => {
        await open(page, { width: 360, height: 640, locale }, { provider: 'click_card' });
        await openWindow(page);
        const rows = () => page.locator('.checkout-method').evaluateAll((methods) => methods.map((method) => {
            const box = (selector) => method.querySelector(selector).getBoundingClientRect();
            const [frame, media, copy, radio] = ['.checkout-method__inner', '.checkout-method__media', '.checkout-method__copy', '.checkout-method__radio'].map(box);
            const words = [...method.querySelectorAll('.checkout-method__title, .checkout-method__desc')].map((element) => {
                const range = document.createRange();
                range.selectNodeContents(element);

                return range.getBoundingClientRect();
            });

            return {
                beside: radio.top < media.bottom && radio.bottom > media.top,
                oneRow: radio.left >= copy.right && radio.top < copy.bottom && radio.bottom > copy.top,
                clear: words.every((word) => word.right <= frame.right && word.left >= frame.left && word.bottom <= frame.bottom
                    && (word.right <= radio.left || word.top >= radio.bottom || word.bottom <= radio.top)),
                radio: radio.width > 0 && radio.right <= frame.right,
            };
        }));
        const button = page.locator('.checkout-card-form .checkout-primary-button').first();
        const plain = (await button.boundingBox()).height;
        expect(await rows()).toEqual(RAILS.map(() => ({ beside: true, oneRow: true, clear: true, radio: true })));

        await page.addStyleTag({ content: 'html { font-size: 200% !important; }' });
        await expect.poll(rows).toEqual(RAILS.map(() => ({ beside: true, oneRow: false, clear: true, radio: true })));
        const label = await button.locator('span').first().evaluate((element) => {
            const range = document.createRange();
            range.selectNodeContents(element);
            const [text, box] = [range.getBoundingClientRect(), element.closest('button').getBoundingClientRect()];

            return text.left >= box.left && text.right <= box.right && text.top >= box.top && text.bottom <= box.bottom;
        });
        expect(label).toBe(true);
        expect((await button.boundingBox()).height).toBeGreaterThanOrEqual(plain * 2);
        expect(await sideways(page)).toEqual(still);
    });

    test(`F19 a card is removed and a renewal stopped only after the question: ${locale}`, async ({ page }) => {
        const __ = translator(locale);
        await openShippedPage(page, `history-${locale}`, { width: 360, height: 640 });
        const sent = [];
        await page.context().route(/\/payments\/(cards|subscriptions)\//, (route) => {
            sent.push(Object.fromEntries(new URLSearchParams(route.request().postData())));

            return route.fulfill({ status: 204, body: '' });
        });
        await page.getByRole('tab').nth(1).tap();

        for (const [press, title, confirm, body] of [
            ['billing.cards.disable', 'billing.subscription.cancel_confirm_title', 'billing.subscription.cancel', { _token: 'token', _method: 'PATCH', auto_renew: '0' }],
            ['billing.cards.remove', 'billing.cards.remove_confirm_title', 'billing.cards.remove', { _token: 'token', _method: 'DELETE' }],
        ]) {
            const question = page.locator('[aria-modal=true]', { hasText: __(title) });
            await page.locator('#payments-panel-auto').getByRole('button', { name: __(press), exact: true }).tap();
            await expect(question).toBeVisible();
            await question.getByRole('button', { name: __('profile.cancel'), exact: true }).tap();
            await expect(question).toBeHidden();
            const before = sent.length;

            await page.locator('#payments-panel-auto').getByRole('button', { name: __(press), exact: true }).tap();
            await expect(question.getByRole('button', { name: __(confirm), exact: true })).toHaveAttribute('aria-disabled', 'true');
            await question.getByRole('button', { name: __(confirm), exact: true }).click({ force: true });
            await page.waitForTimeout(100);
            expect(sent).toHaveLength(before);
            await question.getByRole('button', { name: __(confirm), exact: true }).tap();
            await expect.poll(() => sent.at(-1)).toEqual(body);
            expect(sent).toHaveLength(before + 1);
            await question.getByRole('button', { name: __('profile.cancel'), exact: true }).tap();
        }
    });
}

const spilled = (page) => page.evaluate(() => {
    const dialog = document.querySelector('.checkout-modal-dialog').getBoundingClientRect();
    const read = (element) => {
        const range = document.createRange();
        range.selectNodeContents(element);

        return range.getBoundingClientRect();
    };
    const parts = [...document.querySelectorAll('.checkout-ghost-button, .checkout-card-form button, .checkout-card-form p, .checkout-pending__title, [data-checkout-notice] > *')]
        .filter((element) => element.offsetParent && read(element).width);

    return {
        seen: parts.length,
        loose: parts.filter((element) => {
            const [text, box] = [read(element), element.getBoundingClientRect()];

            return box.right > dialog.right || text.left < box.left - 0.5 || text.right > box.right + 0.5 || text.bottom > box.bottom + 0.5;
        }).map((element) => element.innerText),
    };
});

for (const locale of ['uz', 'ru', 'de']) {
    test(`UI-01 nothing leaves the card window at double text size: ${locale}`, async ({ page }) => {
        const pending = {
            public_id: '1', plan_name: 'PREMIUM', provider_title: 'Click', amount_minor: 9600000, currency: 'UZS',
            expires_at: new Date(Date.now() + 1800000).toISOString(),
        };
        const server = await open(page, { width: 390, height: 844, locale }, { provider: 'click_card', config: { pending } });
        await openWindow(page);
        await page.addStyleTag({ content: 'html { font-size: 200% !important; }' });
        await page.locator('#card-number').fill('8600000000000000');
        await page.locator('#card-expiry').fill('1230');
        expect(await page.locator('#card-number').evaluate((field) => [field.value, field.scrollWidth - field.clientWidth])).toEqual(['8600 0000 0000 0000', 0]);
        expect((await spilled(page)).loose).toEqual([]);

        await page.locator('[x-ref=cardButton]').tap();
        await expect(page.locator('#card-otp')).toBeFocused();
        const code = await spilled(page);
        expect(code.seen).toBeGreaterThanOrEqual(6);
        expect(code.loose).toEqual([]);

        server.answers['checkout/card/verify'] = () => 'drop';
        await page.locator('#card-otp').fill('12345');
        await page.locator('[x-ref=codeButton]').tap();
        await expect(page.locator('[data-checkout-notice]')).toBeVisible();
        expect((await spilled(page)).loose).toEqual([]);
        expect((await sideways(page)).loose).toEqual([]);
    });
}

test('UI-03 a phone held sideways keeps fields of sixteen pixels and a large screen does not', async ({ page }) => {
    const sizes = (selector) => page.locator(selector).evaluateAll((fields) => [...new Set(fields.map((field) => getComputedStyle(field).fontSize))]);
    const team = 'input:not([type=hidden], [type=checkbox], [type=radio]), select';
    await open(page, { width: 844, height: 390, locale: 'uz' }, { provider: 'click_card' });
    await openWindow(page);
    expect(await sizes('#card-number, #card-expiry, #checkout-promo')).toEqual(['16px']);
    await page.setViewportSize({ width: 1280, height: 800 });
    expect(await sizes('#card-number, #card-expiry, #checkout-promo')).toEqual(['14px']);

    await page.context().unrouteAll();
    await openShippedPage(page, 'team-uz', { width: 844, height: 390 });
    expect(await sizes(team)).toEqual(['16px']);
    await page.setViewportSize({ width: 1280, height: 800 });
    expect(await sizes(team)).toEqual(['14px']);
});

test('the notice of a paid order fits a phone and keeps the pay button', async ({ page }) => {
    const server = await open(page, { width: 320, height: 568, locale: 'uz' }, { lastPayment: "PREMIUM · 96\u00a0000\u00a0so'm · 25-dekabr 2026, 14:05" });
    await openWindow(page);
    await expect(page.locator('.checkout-pending:visible')).toContainText("Oxirgi to'lovingiz qabul qilindi");
    await expect(page.locator('.checkout-pending:visible').getByRole('link')).toHaveAttribute('href', `${ORIGIN}/uz/payments`);
    expect((await brokenAmounts(page)).broken).toEqual([]);
    expect(await sideways(page)).toEqual(still);
    await payButton(page).tap();
    await expect.poll(() => server.orders).toEqual([25900000]);
});

test('HOLD-05 a question opened again within its second waits a whole second again', async ({ page }) => {
    const __ = translator('uz');
    await openShippedPage(page, 'history-uz', { width: 360, height: 640 });
    const sent = [];
    await page.context().route(/\/payments\/(cards|subscriptions)\//, (route) => {
        sent.push(route.request().url());

        return route.fulfill({ status: 204, body: '' });
    });
    await page.getByRole('tab').nth(1).tap();
    const open = page.locator('#payments-panel-auto').getByRole('button', { name: __('billing.cards.remove'), exact: true });
    const question = page.locator('[aria-modal=true]', { hasText: __('billing.cards.remove_confirm_title') });
    const confirm = question.getByRole('button', { name: __('billing.cards.remove'), exact: true });
    await open.evaluate(async (button) => {
        const cancel = [...document.querySelectorAll('[aria-modal=true]')].find((dialog) => dialog.querySelector('input[value=DELETE]')).querySelector('[data-modal-cancel]');
        const wait = (ms) => new Promise((done) => { window.setTimeout(done, ms); });
        button.click();
        await wait(300);
        cancel.click();
        await wait(400);
        button.click();
        await wait(500);
    });
    await expect(confirm).toHaveAttribute('aria-disabled', 'true', { timeout: 1 });
    await confirm.click({ force: true });
    await page.waitForTimeout(100);
    expect(sent).toEqual([]);
    await expect(confirm).not.toHaveAttribute('aria-disabled', /./);
    await confirm.tap();
    await expect.poll(() => sent.length).toBe(1);
});
