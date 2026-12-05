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
const ORIGIN = 'https://checkout-currency-harness.test';

/**
 * The page assembles its own total in Alpine, so the server quote alone proves nothing
 * about what the buyer reads. This harness runs the component the blade defines, with the
 * payload the controller sends, and reads the rendered strings.
 */
function componentSource() {
    const view = readFileSync(CHECKOUT_SCRIPT, 'utf8');
    const start = view.indexOf('function billingCheckout(config) {');

    if (start < 0) {
        throw new Error('billingCheckout component not found in checkout-panel-script.blade.php');
    }

    const end = view.indexOf('</script>', start);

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
        provider_markup_minor: { paynet: 0, lemon_squeezy: 2700000 },
        rail_prices: {
            paynet: { amount_minor: 9600000, currency: 'UZS', store_key: 'default', absolute: false },
            lemon_squeezy: { amount_minor: 1199, currency: 'USD', store_key: 'usd', absolute: true },
        },
        currency: 'UZS',
        billing_period: 'quarterly',
        period_label: '3 oy',
        duration_months: 3,
        features: [],
    },
    {
        code: 'vip',
        name: 'VIP',
        price_minor: 25900000,
        proration_credit_minor: 0,
        provider_markup_minor: { paynet: 0, lemon_squeezy: 9700000 },
        rail_prices: {
            paynet: { amount_minor: 25900000, currency: 'UZS', store_key: 'default', absolute: false },
            lemon_squeezy: { amount_minor: 3999, currency: 'USD', store_key: 'usd', absolute: true },
        },
        currency: 'UZS',
        billing_period: 'yearly',
        period_label: '12 oy',
        duration_months: 12,
        features: [],
    },
];

const PROVIDERS = [
    { code: 'paynet', title: 'Paynet', description: '', renews: false, logoUrl: null },
    { code: 'lemon_squeezy', title: 'Lemon Squeezy', description: '', renews: true, logoUrl: null },
];

function harness() {
    const config = {
        plans: PLANS,
        providers: PROVIDERS,
        initialPlan: 'premium',
        initialProvider: 'paynet',
        quoteUrl: `${ORIGIN}/uz/checkout/promo`,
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
            clickScriptMissing: '', clickCancelled: '', promoLength: '', securityCompact: '',
            oneTime: '', autoRenewNotice: '', recurringNotice: ':amount · :months', payButton: 'Pay',
            discount: '', prorationCredit: '', perMonthSuffix: ' / month', cardInvalidNumber: '',
            cardInvalidExpiry: '', renewalTermsRequired: '', providerSubscriptionActive: '',
        },
    };

    const template = [
        '<!doctype html>',
        '<html><head><meta charset="utf-8"><title>checkout harness</title>',
        '<script>__MONEY__',
        'window.edugamesMoney = { format: formatMoney, minorScale: MINOR_SCALE };</script>',
        '<script>__COMPONENT__</script>',
        '<script>__ALPINE__</script>',
        '</head><body>',
        '<div x-data=\'billingCheckout(__CONFIG__)\'>',
        '<button type="button" data-plan="premium" @click="selectedPlan = \'premium\'">premium</button>',
        '<button type="button" data-plan="vip" @click="selectedPlan = \'vip\'">vip</button>',
        '<button type="button" data-rail="paynet" @click="selectedProvider = \'paynet\'">local</button>',
        '<button type="button" data-rail="lemon_squeezy" @click="selectedProvider = \'lemon_squeezy\'">international</button>',
        '<p data-total><span x-text="formatMoney(totalAmount)"></span> <span x-text="currencyLabel"></span></p>',
        '<p data-base><span x-text="formatMoney(planBaseAmount)"></span> <span x-text="currencyLabel"></span></p>',
        '<p data-markup><span x-text="formatMoney(providerMarkupAmount)"></span> <span x-text="currencyLabel"></span></p>',
        '<p data-monthly><span x-text="formatMoney(effectiveMonthly)"></span> <span x-text="currencyLabel"></span></p>',
        '</div></body></html>',
    ].join('\n');

    // Plain substitution, never interpolation: the component source carries template
    // literals of its own, and a harness that interpolated them would evaluate them here.
    // A replacer function, because the sources carry `$` sequences that a replacement
    // string would read as capture references.
    return template
        .replace('__MONEY__', () => moneyModule())
        .replace('__COMPONENT__', () => componentSource())
        .replace('__ALPINE__', () => readFileSync(ALPINE_SCRIPT, 'utf8'))
        // The payload carries apostrophes (so'm), which would close the attribute.
        .replace('__CONFIG__', () => JSON.stringify(config).replace(/'/g, '&#39;'));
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

test('states the local total in soum and the international total in dollars', async ({ page }) => {
    await expect(page.locator('[data-total]')).toHaveText("96 000 so'm");
    await expect(page.locator('[data-base]')).toHaveText("96 000 so'm");

    await page.locator('[data-rail="lemon_squeezy"]').click();

    await expect(page.locator('[data-total]')).toHaveText('11.99 USD');
    // The breakdown states the amount the rail charges: a soum base under a dollar label
    // would read as "48 000 USD" above an "11.99 USD" total.
    await expect(page.locator('[data-base]')).toHaveText('11.99 USD');
    await expect(page.locator('[data-markup]')).toHaveText('0.00 USD');
});

test('reads the annual plan as 3.33 a month on the international rail', async ({ page }) => {
    await page.locator('[data-plan="vip"]').click();
    await page.locator('[data-rail="lemon_squeezy"]').click();

    await expect(page.locator('[data-total]')).toHaveText('39.99 USD');
    await expect(page.locator('[data-monthly]')).toHaveText('3.33 USD');

    await page.locator('[data-rail="paynet"]').click();

    await expect(page.locator('[data-total]')).toHaveText("259 000 so'm");
    // Soum keeps whole-unit rounding: this line must read a whole soum figure, never
    // "21 583.33".
    await expect(page.locator('[data-monthly]')).toHaveText("21 583 so'm");
});
