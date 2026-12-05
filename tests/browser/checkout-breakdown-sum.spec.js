import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const CHECKOUT_VIEW = path.resolve(HERE, '../../resources/views/pages/billing/partials/checkout-panel.blade.php');
// The panel's behaviour is pushed by the page that carries the dialog, so it lives beside the
// markup rather than inside it.
const CHECKOUT_SCRIPT = path.resolve(HERE, '../../resources/views/pages/billing/partials/checkout-panel-script.blade.php');
const MONEY_MODULE = path.resolve(HERE, '../../resources/js/lib/money.js');
const ALPINE_SCRIPT = path.resolve(HERE, '../../node_modules/alpinejs/dist/cdn.js');
const ORIGIN = 'https://checkout-breakdown-harness.test';

/**
 * The order's own rows, as the blade writes them. A harness that restated the rows would
 * prove the getters and nothing about which getter each row reads, and the defect this
 * guards is exactly a row reading the wrong one.
 */
function breakdownMarkup() {
    const view = readFileSync(CHECKOUT_VIEW, 'utf8');
    const start = view.indexOf('<div class="checkout-lines">');
    const end = view.indexOf('<label x-show="selectedProviderRenews"');

    if (start < 0 || end < 0 || end < start) {
        throw new Error('checkout breakdown not found in checkout-panel.blade.php');
    }

    return view.slice(start, end)
        .replace(/<x-menu\.icon[^>]*\/>/g, '')
        .replace(/@js\(__\('([^']+)'\)\)/g, "'$1'")
        .replace(/\{\{\s*__\('([^']+)'\)\s*\}\}/g, '$1')
        .replace(/\{\{[^}]*\}\}/g, '');
}

function componentSource() {
    const view = readFileSync(CHECKOUT_SCRIPT, 'utf8');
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

const PLANS = [
    {
        code: 'premium',
        name: 'Premium',
        price_minor: 9600000,
        proration_credit_minor: 0,
        provider_markup_minor: { click: 0 },
        rail_prices: { click: { amount_minor: 9600000, currency: 'UZS', store_key: 'default', absolute: false } },
        currency: 'UZS',
        billing_period: 'quarterly',
        period_label: '3 oy',
        duration_months: 3,
        features: [],
    },
];

const PROVIDERS = [{ code: 'click', title: 'Click', description: '', renews: false, logoUrl: null }];

// A live campaign on a rail that charges a markup: `amount_before_minor` already carries the
// markup, so a row rendering it beside the markup row states the fee twice.
const SERVER_QUOTE = {
    key: 'premium|click',
    plan_code: 'premium',
    provider_code: 'click',
    base_amount_minor: 9600000,
    amount_before_minor: 12300000,
    provider_markup_amount_minor: 2700000,
    campaign_discount_minor: 2700000,
    campaign_percent: 22,
    campaign_price_minor: 9600000,
    campaign_hold_expires_at: new Date(Date.now() + 600000).toISOString(),
    campaign_lapsed: false,
    discount_amount_minor: 0,
    proration_credit_minor: 0,
    amount_after_minor: 9600000,
    promo_code: null,
    change_type: 'new',
    currency: 'UZS',
};

function harness() {
    const config = {
        plans: PLANS,
        providers: PROVIDERS,
        initialPlan: 'premium',
        initialProvider: 'click',
        serverQuote: SERVER_QUOTE,
        quoteUrl: `${ORIGIN}/uz/checkout/promo`,
        holdUrl: `${ORIGIN}/uz/checkout/hold`,
        holdRestartUrl: `${ORIGIN}/uz/checkout/hold/restart`,
        checkoutUrl: `${ORIGIN}/uz/checkout`,
        paymentsUrl: `${ORIGIN}/uz/payments`,
        csrfToken: 'harness-token',
        currencyLabels: { UZS: "so'm", USD: 'USD' },
        recurringEnabled: false,
        providerSubscriptionRenewing: false,
        cardRequestUrl: `${ORIGIN}/uz/checkout/card/request`,
        cardVerifyUrl: `${ORIGIN}/uz/checkout/card/verify`,
        texts: {
            promoRequired: '', promoSuccess: '', genericError: '', processing: '', clickOpening: '',
            clickScriptMissing: '', clickCancelled: '', promoLength: '', oneTimeShort: '',
            autoRenewNotice: '', recurringNotice: '', payButton: 'Pay', payButtonAmount: ':amount',
            discount: 'Discount', prorationCredit: '', campaignBadge: ':percent%', campaignCountdown: ':time',
            campaignLapsed: '', campaignRestored: '', campaignPromoSuperseded: '', campaignUnavailable: '',
            campaignAmountUnknown: '', perMonthSuffix: '', cardInvalidNumber: '', cardInvalidExpiry: '',
            renewalTermsRequired: '', providerSubscriptionActive: '',
        },
    };

    const template = [
        '<!doctype html>',
        '<html><head><meta charset="utf-8"><title>breakdown harness</title>',
        '<script>__MONEY__',
        'window.edugamesMoney = { format: formatMoney, minorScale: MINOR_SCALE };</script>',
        '<script>__COMPONENT__</script>',
        '<script>__ALPINE__</script>',
        '</head><body>',
        '<div class="checkout-panel" x-data=\'billingCheckout(__CONFIG__)\'>',
        '__BREAKDOWN__',
        '<p data-total><span x-text="formatMoney(totalAmount)"></span> <span x-text="currencyLabel"></span></p>',
        '</div></body></html>',
    ].join('\n');

    return template
        .replace('__MONEY__', () => moneyModule())
        .replace('__COMPONENT__', () => componentSource())
        .replace('__ALPINE__', () => readFileSync(ALPINE_SCRIPT, 'utf8'))
        .replace('__BREAKDOWN__', () => breakdownMarkup())
        .replace('__CONFIG__', () => JSON.stringify(config).replace(/'/g, '&#39;'));
}

function toMinor(text) {
    const digits = text.replace(/[^\d]/g, '');

    return digits === '' ? 0 : Number(digits) * 100;
}

test.beforeEach(async ({ page }) => {
    await page.route(`${ORIGIN}/**`, async (route) => {
        if (route.request().url().endsWith('/uz/checkout/harness')) {
            await route.fulfill({ status: 200, contentType: 'text/html', body: harness() });

            return;
        }

        await route.fulfill({ status: 204, body: '' });
    });

    await page.goto(`${ORIGIN}/uz/checkout/harness`);
    await page.waitForFunction(() => document.querySelector('[data-total] span')?.textContent?.length > 0);
});

test('states a breakdown whose rows add up to the total it charges', async ({ page }) => {
    const rows = await page.$$eval('.checkout-lines .checkout-line', (els) => els
        .filter((el) => el.offsetParent !== null)
        .map((el) => ({
            label: el.querySelector('.checkout-line__label')?.textContent?.trim() ?? '',
            value: el.querySelector('.checkout-line__value')?.textContent?.trim() ?? '',
        })));

    expect(rows.map((row) => row.label)).toEqual(['billing.plan', 'billing.provider_service_fee', 'billing.discount']);

    const sum = rows.reduce((carry, row) => carry + (row.value.includes('−') ? -toMinor(row.value) : toMinor(row.value)), 0);
    const total = toMinor((await page.locator('[data-total]').innerText()));

    expect(sum).toBe(SERVER_QUOTE.amount_after_minor);
    expect(total).toBe(SERVER_QUOTE.amount_after_minor);
});
