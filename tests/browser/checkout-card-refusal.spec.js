import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const PANEL_VIEW = path.resolve(HERE, '../../resources/views/pages/billing/partials/checkout-panel.blade.php');
const PANEL_SCRIPT = path.resolve(HERE, '../../resources/views/pages/billing/partials/checkout-panel-script.blade.php');
const MONEY_MODULE = path.resolve(HERE, '../../resources/js/lib/money.js');
const ALPINE_SCRIPT = path.resolve(HERE, '../../node_modules/alpinejs/dist/cdn.js');
const MANIFEST = path.resolve(HERE, '../../public/build/manifest.json');
const LANG_DIR = path.resolve(HERE, '../../lang');
const ORIGIN = 'https://checkout-card-refusal-harness.test';
const LOCALES = ['en', 'uz', 'ru', 'de', 'es'];
const WIDTHS = [320, 360, 375, 390];

/**
 * The refusal is a server string rendered by the panel, so the harness takes the copy from the
 * shipped locale file and the markup from the shipped blade: a restated sentence would measure a
 * length no buyer sees, and restated markup would measure bindings no release carries.
 */
const appCss = () => path.resolve(
    HERE,
    '../../public/build',
    JSON.parse(readFileSync(MANIFEST, 'utf8'))['resources/css/app.css'].file,
);

const langSource = (locale) => readFileSync(path.join(LANG_DIR, locale, 'billing.php'), 'utf8');

function phpBlock(source, name) {
    // Top level only: `refund_request` carries its own nested `errors` block, and a search that
    // ignored the indentation would read the card refusals out of the wrong one.
    const at = source.indexOf(`\n    '${name}' => [`);

    if (at < 0) {
        throw new Error(`billing.php: no top-level '${name}' block`);
    }

    let depth = 0;

    for (let i = source.indexOf('[', at); i < source.length; i += 1) {
        if (source[i] === '[') depth += 1;

        if (source[i] === ']') {
            depth -= 1;

            if (depth === 0) {
                return source.slice(at, i + 1);
            }
        }
    }

    throw new Error(`billing.php: '${name}' block is unterminated`);
}

function phpString(source, key) {
    const matches = [...source.matchAll(new RegExp(`'${key}' => (['"])([\\s\\S]*?)\\1,`, 'g'))];

    if (matches.length !== 1) {
        throw new Error(`billing.php: expected one '${key}', found ${matches.length}`);
    }

    return matches[0][2].replace(/\\(['"\\])/g, '$1');
}

function translator(locale) {
    const source = langSource(locale);
    const blocks = new Map();

    return (key) => {
        const parts = key.replace(/^billing\./, '').split('.');

        if (parts.length === 1) {
            return phpString(source, parts[0]);
        }

        if (!blocks.has(parts[0])) {
            blocks.set(parts[0], phpBlock(source, parts[0]));
        }

        return phpString(blocks.get(parts[0]), parts[1]);
    };
}

/**
 * `.checkout-card-form` and everything inside it, verbatim, down to the refusal line; only the
 * wrapper's own closing tag is supplied here, because the slice ends at that line.
 */
function cardFormMarkup(locale) {
    const view = readFileSync(PANEL_VIEW, 'utf8');
    const start = view.indexOf('<div x-show="showCardForm" x-cloak class="checkout-card-form">');
    const error = view.indexOf('<p id="checkout-card-error"', start);
    const end = view.indexOf('</p>', error);

    if (start < 0 || error < 0 || end < 0) {
        throw new Error('card form or its refusal line not found in checkout-panel.blade.php');
    }

    const __ = translator(locale);

    return `${view.slice(start, end + 4)}\n</div>`
        .replace(/<x-menu\.icon[^>]*\/>/g, '')
        .replace(/\{\{\s*__\('([^']+)'\)\s*\}\}/g, (match, key) => __(key))
        .replace(/\{\{[^}]*\}\}/g, '');
}

function componentSource() {
    const view = readFileSync(PANEL_SCRIPT, 'utf8');
    const start = view.indexOf('function billingCheckout(config) {');
    const end = view.indexOf('</script>', start);

    if (start < 0 || end < start) {
        throw new Error('billingCheckout component not found in checkout-panel-script.blade.php');
    }

    return view.slice(start, end);
}

function moneyModule() {
    return readFileSync(MONEY_MODULE, 'utf8')
        .replace(/export const /g, 'const ')
        .replace(/export function /g, 'function ');
}

const PLANS = [{
    code: 'premium',
    name: 'Premium',
    price_minor: 9600000,
    proration_credit_minor: 0,
    provider_markup_minor: { click_card: 0 },
    rail_prices: { click_card: { amount_minor: 9600000, currency: 'UZS', store_key: 'default', absolute: false } },
    currency: 'UZS',
    billing_period: 'quarterly',
    period_label: '3 oy',
    duration_months: 3,
    features: [],
}];

const PROVIDERS = [{ code: 'click_card', title: 'Click', description: '', renews: true, logoUrl: null }];

const SERVER_QUOTE = {
    key: 'premium|click_card',
    plan_code: 'premium',
    provider_code: 'click_card',
    base_amount_minor: 9600000,
    amount_before_minor: 9600000,
    provider_markup_amount_minor: 0,
    campaign_discount_minor: 0,
    campaign_percent: 0,
    campaign_price_minor: 9600000,
    campaign_hold_expires_at: null,
    campaign_lapsed: false,
    discount_amount_minor: 0,
    proration_credit_minor: 0,
    amount_after_minor: 9600000,
    promo_code: null,
    change_type: 'new',
    currency: 'UZS',
};

function harness(locale, theme) {
    const __ = translator(locale);
    const config = {
        plans: PLANS,
        providers: PROVIDERS,
        initialPlan: 'premium',
        initialProvider: 'click_card',
        serverQuote: SERVER_QUOTE,
        quoteUrl: `${ORIGIN}/${locale}/checkout/promo`,
        holdUrl: `${ORIGIN}/${locale}/checkout/hold`,
        holdRestartUrl: `${ORIGIN}/${locale}/checkout/hold/restart`,
        checkoutUrl: `${ORIGIN}/${locale}/checkout`,
        paymentsUrl: `${ORIGIN}/${locale}/payments`,
        viewedUrl: `${ORIGIN}/${locale}/checkout/viewed`,
        csrfToken: 'harness-token',
        currencyLabels: { UZS: "so'm", USD: 'USD' },
        recurringEnabled: true,
        providerSubscriptionRenewing: false,
        cardRequestUrl: `${ORIGIN}/${locale}/checkout/card/request`,
        cardVerifyUrl: `${ORIGIN}/${locale}/checkout/card/verify`,
        texts: {
            promoRequired: '', promoSuccess: '', genericError: 'generic', processing: __('billing.processing'),
            clickOpening: '', clickScriptMissing: '', clickCancelled: '', promoLength: '', oneTimeShort: '',
            autoRenewNotice: '', recurringNotice: '', payButton: 'Pay', payButtonAmount: ':amount',
            discount: '', prorationCredit: '', campaignBadge: '', campaignCountdown: '',
            campaignLapsed: '', campaignRestored: '', campaignPromoSuperseded: '', campaignUnavailable: 'unavailable',
            campaignAmountUnknown: '', perMonthSuffix: '', cardInvalidNumber: __('billing.card.invalid_number'),
            cardInvalidExpiry: __('billing.card.invalid_expiry'), renewalTermsRequired: '',
            providerSubscriptionActive: '',
        },
    };

    const template = [
        '<!doctype html>',
        `<html lang="${locale}"${theme === 'dark' ? ' class="dark"' : ''}><head><meta charset="utf-8">`,
        '<title>card refusal harness</title>',
        '<meta name="viewport" content="width=device-width, initial-scale=1">',
        '<link rel="stylesheet" href="/app.css">',
        '<script>__MONEY__',
        'window.edugamesMoney = { format: formatMoney, minorScale: MINOR_SCALE };</script>',
        '<script>__COMPONENT__</script>',
        '<script>__ALPINE__</script>',
        '<style>body{margin:0}#page{box-sizing:border-box;padding:0 16px}</style>',
        '</head><body class="bg-white text-gray-900 dark:bg-gray-900 dark:text-white">',
        '<div id="page"><div class="checkout-panel checkout-panel--modal" x-data=\'billingCheckout(__CONFIG__)\'>',
        '__CARD_FORM__',
        '</div></div></body></html>',
    ].join('\n');

    return template
        .replace('__MONEY__', () => moneyModule())
        .replace('__COMPONENT__', () => componentSource())
        .replace('__ALPINE__', () => readFileSync(ALPINE_SCRIPT, 'utf8'))
        .replace('__CARD_FORM__', () => cardFormMarkup(locale))
        .replace('__CONFIG__', () => JSON.stringify(config).replace(/'/g, '&#39;'));
}

async function open(page, { locale = 'uz', theme = 'light', width = 390, refusal = null } = {}) {
    await page.setViewportSize({ width, height: 760 });
    await page.route(`${ORIGIN}/**`, async (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === `/${locale}/checkout/card-refusal-harness`) {
            return route.fulfill({ status: 200, contentType: 'text/html', body: harness(locale, theme) });
        }

        if (pathname === '/app.css') {
            return route.fulfill({ contentType: 'text/css', path: appCss() });
        }

        if (pathname === `/${locale}/checkout/card/request` && refusal) {
            return route.fulfill({
                status: 422,
                contentType: 'application/json',
                body: JSON.stringify({ message: 'refused', errors: { [refusal.field]: [{ message: refusal.message }] } }),
            });
        }

        return route.fulfill({ status: 204, body: '' });
    });

    await page.goto(`${ORIGIN}/${locale}/checkout/card-refusal-harness`);
    await page.waitForSelector('#card-number', { state: 'visible' });
}

async function submitCard(page, { number = '8600 3333 3333 3333', expiry = '12/29' } = {}) {
    await page.fill('#card-number', number);
    await page.fill('#card-expiry', expiry);
    await page.click('.checkout-card-form button:not([disabled])');
    await page.waitForFunction(() => {
        const line = document.getElementById('checkout-card-error');

        return line !== null && line.offsetParent !== null && line.innerText.trim() !== '';
    });
}

const channel = (value) => {
    const c = value / 255;

    return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
};
const luminance = ([r, g, b]) => 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
const contrast = (a, b) => {
    const [high, low] = [luminance(a), luminance(b)].sort((x, y) => y - x);

    return (high + 0.05) / (low + 0.05);
};
const rgb = (value) => value.match(/\d+(\.\d+)?/g).slice(0, 3).map(Number);

test('the card-number refusal marks the field it names and leaves the others alone', async ({ page }) => {
    const message = phpString(phpBlock(langSource('uz'), 'errors'), 'card_limit_reached');

    await open(page, { locale: 'uz', refusal: { field: 'card_number', message } });
    await submitCard(page);

    expect(await page.locator('#checkout-card-error span').last().innerText()).toBe(message);
    await expect(page.locator('#card-number')).toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator('#card-number')).toHaveAttribute('aria-describedby', 'checkout-card-error');
    await expect(page.locator('#card-expiry')).toHaveAttribute('aria-invalid', 'false');
    expect(await page.locator('#card-expiry').getAttribute('aria-describedby')).toBeNull();
    expect(await page.locator('#card-otp').getAttribute('aria-describedby')).toBeNull();
});

test('a refusal naming the expiry marks the expiry, not the number', async ({ page }) => {
    const message = phpString(phpBlock(langSource('uz'), 'errors'), 'card_sms_unavailable');

    await open(page, { locale: 'uz', refusal: { field: 'expire_date', message } });
    await submitCard(page);

    await expect(page.locator('#card-expiry')).toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator('#card-expiry')).toHaveAttribute('aria-describedby', 'checkout-card-error');
    await expect(page.locator('#card-number')).toHaveAttribute('aria-invalid', 'false');
    expect(await page.locator('#card-number').getAttribute('aria-describedby')).toBeNull();
});

test('the local check on the number marks the number without asking the server', async ({ page }) => {
    let asked = 0;

    await open(page, { locale: 'uz', refusal: { field: 'card_number', message: 'unused' } });
    page.on('request', (request) => {
        if (request.url().endsWith('/card/request')) {
            asked += 1;
        }
    });
    await submitCard(page, { number: '8600 3333 3333' });

    await expect(page.locator('#card-number')).toHaveAttribute('aria-invalid', 'true');
    expect(asked).toBe(0);
});

test('the refusal line enters the accessibility tree carrying the message', async ({ page }) => {
    const message = phpString(phpBlock(langSource('uz'), 'errors'), 'card_limit_reached');
    const line = page.locator('#checkout-card-error');

    await open(page, { locale: 'uz', refusal: { field: 'card_number', message } });

    await expect(line).toHaveAttribute('aria-live', 'assertive');
    await expect(line).toBeHidden();

    await submitCard(page);

    await expect(line).toBeVisible();
    expect(await line.getAttribute('aria-hidden')).toBeNull();
    expect((await line.innerText()).trim()).toBe(message);
});

for (const locale of LOCALES) {
    for (const theme of ['light', 'dark']) {
        test(`the ${locale} refusal fits ${theme} phone widths without overflow`, async ({ page }) => {
            const message = phpString(phpBlock(langSource(locale), 'errors'), 'card_limit_reached');

            for (const width of WIDTHS) {
                await open(page, { locale, theme, width, refusal: { field: 'card_number', message } });
                await submitCard(page);

                const measured = await page.evaluate(() => {
                    const form = document.querySelector('.checkout-card-form');
                    const line = document.getElementById('checkout-card-error');
                    const box = line.getBoundingClientRect();
                    const style = getComputedStyle(line);

                    return {
                        formOverflow: form.scrollWidth - form.clientWidth,
                        documentOverflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                        right: box.right,
                        bottom: box.bottom,
                        viewport: window.innerWidth,
                        height: window.innerHeight,
                        color: style.color,
                        background: getComputedStyle(document.body).backgroundColor,
                    };
                });

                expect(measured.formOverflow, `${locale} ${theme} ${width}px form overflow`).toBeLessThanOrEqual(0);
                expect(measured.documentOverflow, `${locale} ${theme} ${width}px page overflow`).toBeLessThanOrEqual(0);
                expect(measured.right, `${locale} ${theme} ${width}px right edge`).toBeLessThanOrEqual(measured.viewport);
                expect(measured.bottom, `${locale} ${theme} ${width}px below the fold`).toBeLessThanOrEqual(measured.height);
                expect(
                    contrast(rgb(measured.color), rgb(measured.background)),
                    `${locale} ${theme} ${width}px contrast`,
                ).toBeGreaterThanOrEqual(4.5);
            }
        });
    }
}
