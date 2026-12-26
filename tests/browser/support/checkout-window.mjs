import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { BUILD_DIR, read, ROOT, viteTags } from './play-page.mjs';

export const ORIGIN = 'https://checkout-window-harness.test';
const VIEWS = 'resources/views';
const PANEL = `${VIEWS}/pages/billing/partials/checkout-panel.blade.php`;
const SCRIPT = `${VIEWS}/pages/billing/partials/checkout-panel-script.blade.php`;
const BODY = `${VIEWS}/pages/billing/partials/checkout-modal-body.blade.php`;
const DIALOG = `${VIEWS}/components/billing/checkout-modal.blade.php`;
const MODAL = `${VIEWS}/components/ui/modal.blade.php`;
const TYPES = { '.css': 'text/css', '.js': 'text/javascript', '.woff2': 'font/woff2' };

const materialsStyle = () => {
    const entry = JSON.parse(readFileSync(path.join(BUILD_DIR, 'manifest.json'), 'utf8'))['resources/css/materials.css'];

    return [entry.file, ...(entry.css ?? [])]
        .filter((file) => file.endsWith('.css'))
        .map((file) => `<link rel="stylesheet" href="/build/${file}">`)
        .join('');
};

const escapeHtml = (value) => String(value)
    .replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

export function translator(locale) {
    const cache = new Map();

    return (key) => {
        const [group, ...segments] = key.split('.');
        cache.has(group) || cache.set(group, read(`lang/${locale}/${group}.php`));
        let source = cache.get(group);

        segments.slice(0, -1).forEach((name, depth) => {
            const indent = ' '.repeat(4 * (depth + 1));
            const start = source.indexOf(`\n${indent}'${name}' => [`);
            const end = source.indexOf(`\n${indent}],`, start);

            if (start < 0 || end < 0) throw new Error(`lang/${locale}: no block for ${key}`);
            source = source.slice(start, end + 1);
        });

        const indent = ' '.repeat(4 * segments.length);
        const line = source.match(new RegExp(`\\n${indent}'${segments.at(-1)}' => (['"])((?:\\\\.|(?!\\1).)*)\\1,`));

        if (!line) throw new Error(`lang/${locale}: no line for ${key}`);

        return line[2].replace(/\\(['"\\])/g, '$1');
    };
}

const ROUTES = {
    'checkout.panel': 'checkout/panel',
    'checkout.index': 'checkout',
    'checkout.store': 'checkout',
    'checkout.promo': 'checkout/promo',
    'checkout.hold': 'checkout/hold',
    'checkout.hold.restart': 'checkout/hold/restart',
    'checkout.viewed': 'checkout/viewed',
    'checkout.resume': 'checkout/resume',
    'checkout.card.request': 'checkout/card/request',
    'checkout.card.verify': 'checkout/card/verify',
};

const between = (source, from, to) => {
    const start = source.indexOf(from);
    const end = source.indexOf(to, start);

    if (start < 0 || end < 0) throw new Error(`"${from}" not found in the shipped view`);

    return [source.slice(0, start), source.slice(start, end), source.slice(end + to.length)];
};

const words = (source, __, values = {}) => source
    .replace(/\{\{--[\s\S]*?--\}\}/g, '')
    .replace(/<x-menu\.icon name="[^"]*"([^>]*)\/>/g, '<svg viewBox="0 0 24 24"$1></svg>')
    .replace(/@js\(__\('([^']+)'\)\)/g, (_, key) => escapeHtml(JSON.stringify(__(key))))
    .replace(/\{\{\s*__\('([^']+)'\)\s*\}\}/g, (_, key) => escapeHtml(__(key)))
    .replace(/\{\{\s*(\$[^}]+?)\s*\}\}/g, (_, name) => escapeHtml(values[name] ?? ''))
    .replace(/\{\{[^}]*\}\}/g, '')
    .replace(/\{!![\s\S]*?!!\}/g, '');

export function panelMarkup({ locale = 'uz', token = 'live-token', openCharge = null, lastPayment = null, config = {} } = {}) {
    const __ = translator(locale);
    const view = read(PANEL);
    const [, , rest] = between(view, '@php', '@endphp');
    const [head, declared, body] = between(rest, 'x-data="billingCheckout({', '})"');
    const url = (name) => `${ORIGIN}/${locale}/${ROUTES[name]}`;
    const routes = Object.fromEntries([...declared.matchAll(/(\w+): @js\(route\('([\w.]+)'/g)].map(([, key, name]) => [key, url(name)]));
    const texts = Object.fromEntries([...declared.matchAll(/(\w+): @js\(__\('([^']+)'\)\)/g)].map(([, key, name]) => [key, __(name)]));
    const merged = {
        providerSubscriptionRenewing: false,
        offerBound: false,
        serverTime: Date.now(),
        serverQuote: null,
        startsHoldOnLoad: true,
        recurringEnabled: true,
        pending: null,
        openCharge: Boolean(openCharge),
        ...routes,
        paymentsUrl: `${ORIGIN}/${locale}/payments`,
        csrfToken: token,
        accountMarker: 'marker-of-a',
        currencyLabels: { UZS: __('pricing.currency_label'), USD: 'USD' },
        texts,
        ...config,
    };
    const markup = body
        .replace(/@error\([\s\S]*?@enderror/g, '')
        .replace(/@if \(\$plans->isEmpty\(\)\)[\s\S]*?@endif/g, '')
        .replace(/@if \(\$openCharge \?\? null\)([\s\S]*?)@endif/g, (_, block) => (openCharge ? block : ''))
        .replace(/@if \(\$lastPayment \?\? null\)([\s\S]*?)@endif/g, (_, block) => (lastPayment ? block : ''))
        .replace('@csrf', `<input type="hidden" name="_token" value="${token}">`);

    const panel = `${head}x-data="billingCheckout(${escapeHtml(JSON.stringify(merged))})"${words(markup, __, {
        '$paymentsUrl': merged.paymentsUrl,
        "$openCharge['summary']": openCharge?.summary,
        "$openCharge['url']": openCharge?.url,
        '$lastPayment': lastPayment,
    })}`;

    return words(read(BODY), __).replace(/@include\('pages\.billing\.partials\.checkout-panel'[^\n]*\)/, () => panel);
}

function modalMarkup(attributes, slot, __) {
    const [, , markup] = between(read(MODAL), '@props([', '])');
    const watched = /:close-watcher="true"/.test(attributes);

    return words(markup
        .replace(/<!--[\s\S]*?-->/g, '')
        .replace('@js($isOpen)', 'false')
        .replace('@js($initialFocus)', "'[data-checkout-focus]'")
        .replace("{{ $closeWatcher ? 'closeWatcher: true, ' : '' }}", watched ? 'closeWatcher: true, ' : '')
        .replace("{{ $attributes->except('class') }}", 'x-on:checkout:open.window="open = true"')
        .replace("{{ $attributes->get('class') }}", 'checkout-modal-dialog')
        .replace(/@if \(\$titleId\)([\s\S]*?)@endif/g, 'aria-labelledby="checkout-modal-title"')
        .replace(/@if \(\$descriptionId\)([\s\S]*?)@endif/g, '')
        .replace(/@if \(\$showCloseButton\)([\s\S]*?)@endif/g, '$1')
        .replace('{{ $closeLabel }}', 'close')
        .replace('{{ $slot }}', '<slot-of-window>'), __)
        .replace('<slot-of-window>', () => slot);
}

export function pageMarkup({ locale = 'uz', token = 'live-token', plan = 'vip', marker = 'marker-of-a', opens = null } = {}) {
    const __ = translator(locale);
    const view = read(DIALOG);
    const [, , pushed] = between(view, "@push('modals')", '\n');
    const [dialog] = between(pushed, '@endpush', '\n');
    const [before, opening, inner] = between(dialog, '<x-ui.modal', '\n    >');
    const [slot, , after] = between(inner, '</x-ui.modal>', '\n');
    const script = view.slice(view.indexOf("document.addEventListener('alpine:init'"), view.lastIndexOf('</script>'));
    const component = read(SCRIPT);
    const behaviour = component.slice(component.indexOf('function billingCheckout(config) {'), component.lastIndexOf('</script>'));
    const wrapper = words(before
        .replace(/@js\(route\('([\w.]+)'[^\n]*\)\)/g, (_, name) => `'${ORIGIN}/${locale}/${ROUTES[name]}'`)
        .replace('@js($plan)', opens === null ? 'null' : `'${opens}'`)
        .replace('@js((bool) $autoOpen)', String(opens !== null))
        .replace(/accountMarker: @js\([^\n]*\),/, `accountMarker: ${marker === null ? 'null' : `'${marker}'`},`), __);

    if (!wrapper.includes('accountMarker: ')) throw new Error('the window no longer names the account of its page');

    return `<!doctype html><html lang="${locale}"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="csrf-token" content="${token}">
<title>checkout window harness</title>
<script>${script}</script><script>${behaviour}</script>
${viteTags(['resources/css/app.css', 'resources/js/app.js'])}
${materialsStyle()}
</head><body class="bg-white dark:bg-gray-900">
<button type="button" data-pay x-data x-on:click="$dispatch('checkout:open', { plan: '${plan}' })">pay</button>
<button type="button" data-pay-other x-data x-on:click="$dispatch('checkout:open', { plan: 'premium' })">pay other</button>
${wrapper}${modalMarkup(opening, words(slot, __), __)}${after}</body></html>`;
}

const plan = (code, name, price) => ({
    code,
    name,
    price_minor: price,
    proration_credit_minor: 0,
    provider_markup_minor: { click: 0, click_card: 0 },
    rail_prices: {},
    currency: 'UZS',
    billing_period: 'yearly',
    period_label: name,
    duration_months: 12,
    features: [],
});

export const quote = (code, provider, total, extra = {}) => ({
    key: `${code}|${provider}`,
    plan_code: code,
    provider_code: provider,
    base_amount_minor: 25900000,
    amount_before_minor: 25900000,
    provider_markup_amount_minor: 0,
    campaign_discount_minor: 0,
    campaign_percent: 0,
    campaign_price_minor: 25900000,
    campaign_hold_expires_at: null,
    campaign_lapsed: false,
    discount_amount_minor: 0,
    proration_credit_minor: 0,
    amount_after_minor: total,
    promo_code: null,
    change_type: 'new',
    currency: 'UZS',
    ...extra,
});

export const panelConfig = (provider = 'click_card', extra = {}) => ({
    plans: [plan('vip', 'VIP', 25900000), plan('premium', 'PREMIUM', 9600000)],
    providers: [
        { code: 'click', title: 'Click', description: '', renews: false, logoUrl: null },
        { code: 'click_card', title: 'UzCard / Humo', description: '', renews: false, logoUrl: null },
    ],
    initialPlan: 'vip',
    initialProvider: provider,
    ...extra,
});

export const amount = (minor) => String(minor / 100).replace(/\B(?=(\d{3})+$)/g, ' ');

/**
 * Answers the way the application does: a charge is taken only for the price the server holds at
 * that moment, so "accepted" in a spec means the amount on the screen was the server's own.
 */
export function shop({ locale = 'uz' } = {}) {
    const __ = translator(locale);

    return {
        total: 25900000,
        terms: {},
        promoTotal: 18130000,
        token: 'live-token',
        account: 'marker-of-a',
        posts: [],
        charges: [],
        refusedAccounts: [],
        orders: [],
        answers: {},
        price(data) {
            const promo = data.promo_code === 'PHONE30';
            const total = promo ? this.promoTotal : this.total;

            return quote(data.plan_code, data.payment_method ?? 'click_card', total, promo
                ? { discount_amount_minor: 25900000 - total, promo_code: 'PHONE30' }
                : { proration_credit_minor: 25900000 - total, ...this.terms });
        },
        refuse(field, message) {
            return { status: 422, body: { message, errors: { [field]: [{ message }] } } };
        },
        refusedAmount(data) {
            const due = this.price(data).amount_after_minor;

            return data.expected_amount_minor === due
                ? null
                : this.refuse('amount', __('billing.errors.amount_changed').replace(':amount', `${amount(due)} ${__('pricing.currency_label')}`.replace(/ /g, '\u00A0')));
        },
        answer(key, data) {
            if (key === 'checkout/hold' || key === 'checkout/hold/restart') return { status: 200, body: this.price({ ...data, promo_code: '' }) };

            if (key === 'checkout/promo') {
                return data.promo_code === 'PHONE30'
                    ? { status: 200, body: this.price(data) }
                    : this.refuse('promo_code', __('billing.errors.promo_invalid'));
            }

            if (key === 'checkout/card/request') return { status: 200, body: { method_id: this.posts.length, card_masked: '860000******0000' } };

            if (key === 'checkout/card/verify') {
                const refused = this.refusedAmount(data);
                if (refused) return refused;
                this.charges.push(data.expected_amount_minor);

                return { status: 200, body: { status: 'paid', redirect_url: `${ORIGIN}/${locale}/payments/return/click_card?intent=1` } };
            }

            if (key === 'checkout') {
                const refused = this.refusedAmount(data);
                if (refused) return refused;
                this.orders.push(data.expected_amount_minor);

                return { status: 200, body: { checkout: { type: 'redirect', url: 'https://my.click.uz/services/pay' } } };
            }

            return { status: 204, body: null };
        },
        count(key) {
            return this.posts.filter((post) => post.key === key).length;
        },
    };
}

export async function openPage(page, server, { locale = 'uz', panel = {}, plan: opened = 'vip', marker = 'marker-of-a' } = {}) {
    server.panel ??= () => panelMarkup({ locale, config: panelConfig(), ...panel });
    server.panels = 0;
    server.panelMarkers = [];

    await page.context().route('**/*', async (route) => {
        const request = route.request();
        const url = new URL(request.url());

        if (url.hostname === 'my.click.uz') return server.provider ? server.provider(route) : route.fulfill({ contentType: 'text/html', body: '<h1>provider</h1>' });
        if (url.origin !== ORIGIN) return route.abort();

        const file = path.join(ROOT, 'public', decodeURIComponent(url.pathname));
        if (url.pathname.startsWith('/build/') && existsSync(file) && statSync(file).isFile()) {
            return route.fulfill({ contentType: TYPES[path.extname(file)] ?? 'application/octet-stream', body: readFileSync(file) });
        }

        if (url.pathname === '/session-token') {
            return server.sessionToken ? route.fulfill(server.sessionToken()) : route.fulfill({ json: { token: server.token } });
        }

        if (url.pathname === `/${locale}/checkout/panel`) {
            server.panels += 1;
            const asked = url.searchParams.get('account_marker');
            server.panelMarkers.push(asked);
            if (asked !== null && asked !== server.account) {
                return route.fulfill({ status: 409, json: { success: false, code: 'checkout_account_changed', message: 'server words' } });
            }

            const body = await server.panel(url, server.panels);
            if (body === 'drop') return route.abort('connectionreset');

            return route.fulfill(typeof body === 'string' ? { contentType: 'text/html', body } : body).catch(() => {});
        }

        if (request.method() === 'POST') {
            const key = url.pathname.replace(`/${locale}/`, '');
            const data = request.postDataJSON() ?? {};
            const token = request.headers()['x-csrf-token'];
            server.posts.push({ key, data, token });
            if (token !== server.token) return route.fulfill({ status: 419, json: { message: 'CSRF token mismatch.' } });

            if (data.account_marker !== undefined && data.account_marker !== server.account) {
                server.refusedAccounts.push(key);

                return route.fulfill({ status: 409, json: { success: false, code: 'checkout_account_changed', message: 'server words' } });
            }

            const answer = (await server.answers[key]?.(data, server.count(key))) ?? server.answer(key, data);
            if (answer === 'drop') return route.abort('connectionreset');

            return route.fulfill({ status: answer.status, contentType: 'application/json', body: answer.body === null ? '' : JSON.stringify(answer.body) }).catch(() => {});
        }

        if (url.pathname === `/${locale}/start`) return route.fulfill({ contentType: 'text/html', body: '<h1>start</h1>' });
        if (url.pathname === `/${locale}/window`) return route.fulfill({ contentType: 'text/html', body: pageMarkup({ locale, plan: opened, marker }) });
        if (url.pathname === `/${locale}/checkout` && server.freshPage) return route.fulfill({ contentType: 'text/html', body: server.freshPage(url) });

        return route.fulfill({ contentType: 'text/html', body: `<h1>${url.pathname}</h1>` });
    });

    await page.goto(`${ORIGIN}/${locale}/start`);
    await page.goto(`${ORIGIN}/${locale}/window`);
    await page.waitForFunction(() => window.Alpine && window.edugamesRequestJson && document.querySelector('[data-pay]')?._x_dataStack);
}

export async function openWindow(page) {
    await page.locator('[data-pay]').tap();
    await page.locator('.checkout-total').waitFor({ state: 'visible' });
    await page.waitForFunction(() => /\d/.test(document.querySelector('.checkout-total__value')?.innerText ?? ''));
    await paymentHold(page);
}

export async function holdEnter(page, ms = 2200) {
    const end = Date.now() + ms;

    await page.keyboard.down('Enter');
    await page.waitForTimeout(400);
    while (Date.now() < end) {
        await page.keyboard.down('Enter');
        await page.waitForTimeout(33);
    }
    await page.keyboard.up('Enter');
}

export const paymentHold = (page) => page.waitForFunction(() => !window.Alpine.$data(document.querySelector('.checkout-panel')).paymentHeld);

export const pressNow = (locator) => locator.click({ force: true });

export async function openerOver(page, target) {
    const box = await target.boundingBox();
    const point = [box.x + box.width / 2, box.y + box.height / 2];

    await page.evaluate(([x, y]) => {
        document.querySelector('[data-pay]').style.cssText = `position:fixed;left:${x - 20}px;top:${y - 10}px;width:40px;height:20px`;
    }, point);

    return point;
}
