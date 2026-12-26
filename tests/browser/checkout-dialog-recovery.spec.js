import { expect, test } from '@playwright/test';
import { amount, holdEnter, openerOver, openPage, openWindow, ORIGIN, pageMarkup, panelConfig, panelMarkup, paymentHold, pressNow, shop, translator } from './support/checkout-window.mjs';

test.use({ viewport: { width: 360, height: 640 }, hasTouch: true, isMobile: true });

const __ = translator('uz');
const hosted = { config: panelConfig('click') };
const total = (page) => page.locator('.checkout-total__value > [x-show="totalKnown"]');
const notice = (page) => page.locator('[data-checkout-notice]');
const payButton = (page) => page.locator('.checkout-primary-button--pay');
const dialog = (page) => page.getByRole('dialog');
const close = (page) => dialog(page).getByRole('button', { name: 'close' }).tap();
const leaving = (page) => expect.poll(() => page.evaluate(() => window.Alpine.$data(document.querySelector('.checkout-panel')).leaving)).toBe(true);
const never = () => new Promise(() => {});
const stay = (route) => route.fulfill({ status: 204, body: '' });

async function typePromo(page, code) {
    await page.locator('.checkout-promo__toggle').tap();
    await page.locator('#checkout-promo').tap();
    if (code) await page.keyboard.type(code);
}

test('F4 an order request without an answer shows our own words', async ({ page }) => {
    const server = shop({ locale: 'de' });
    server.answers.checkout = () => 'drop';
    await openPage(page, server, { locale: 'de', panel: hosted });
    await openWindow(page);
    await payButton(page).tap();

    await expect(page.locator('.checkout-order')).toContainText('Es kam keine Antwort. Prüfen Sie Ihre Internetverbindung');
    await expect(payButton(page)).toBeEnabled();
    await expect(page.locator('body')).not.toContainText('Failed to fetch');
});

test('F5 the button stays locked while the provider page is loading', async ({ page }) => {
    const server = shop();
    server.provider = stay;
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    await payButton(page).tap();
    await expect.poll(() => server.orders.length).toBe(1);
    await page.waitForTimeout(300);

    await expect(payButton(page)).toBeDisabled();
    await payButton(page).tap({ force: true });
    await page.waitForTimeout(200);
    expect(server.orders).toEqual([25900000]);
});

for (const [name, wake] of [
    ['restored from memory', () => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }))],
]) {
    test(`F5 the button is free again on a page ${name}`, async ({ page }) => {
        const server = shop();
        server.provider = stay;
        await openPage(page, server, { panel: hosted });
        await openWindow(page);
        await payButton(page).tap();
        await expect.poll(() => server.orders.length).toBe(1);
        await page.waitForTimeout(300);
        await expect(payButton(page)).toBeDisabled();

        await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: false })));
        await expect(payButton(page)).toBeDisabled();
        await page.evaluate(wake);
        await expect(payButton(page)).toBeEnabled();
    });
}

test('F5 looking away never frees a button whose request is still running', async ({ page }) => {
    const server = shop();
    server.answers.checkout = never;
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    await payButton(page).tap();
    await expect(payButton(page)).toBeDisabled();
    await page.evaluate(() => {
        document.dispatchEvent(new Event('visibilitychange'));
        window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));
    });
    await page.waitForTimeout(200);
    await expect(payButton(page)).toBeDisabled();
});

test('F6 a dead token is replaced once and the window stays', async ({ page }) => {
    const server = shop();
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    await page.evaluate(() => { window.__same = true; });
    server.token = 'fresh-token';
    server.provider = stay;
    await payButton(page).tap();

    await expect.poll(() => server.orders).toEqual([25900000]);
    expect(server.posts.filter((post) => post.key === 'checkout').map((post) => post.token)).toEqual(['live-token', 'fresh-token']);
    expect(await page.evaluate(() => window.__same)).toBe(true);
});

for (const [name, arrange] of [
    ['401', (server) => { server.answers.checkout = () => ({ status: 401, body: { message: 'Avval tizimga kiring.' } }); }],
    ['419 without a way to a fresh token', (server) => { server.token = 'other'; server.sessionToken = () => ({ status: 401, json: {} }); }],
]) {
    test(`F6 a signed-out buyer gets a way back to the chosen plan: ${name}`, async ({ page }) => {
        const server = shop({ locale: 'ru' });
        await openPage(page, server, { locale: 'ru', panel: hosted });
        await openWindow(page);
        arrange(server);
        await payButton(page).tap();

        await expect(notice(page).getByText('Вы вышли из аккаунта. Чтобы оплатить, войдите снова.')).toBeVisible();
        const link = notice(page).getByRole('link', { name: 'Войти' });
        await expect(link).toBeFocused();
        await expect(link).toHaveAttribute('href', `${ORIGIN}/ru/checkout?plan=vip`);
        await expect(dialog(page)).not.toContainText('Avval tizimga kiring');
        await expect(dialog(page)).not.toContainText('CSRF');
        expect(server.count('checkout')).toBe(1);
    });
}

test('F6 a price request of a signed-out buyer says so', async ({ page }) => {
    const server = shop();
    server.answers['checkout/hold'] = () => ({ status: 401, body: { message: 'x' } });
    await openPage(page, server, { panel: hosted });
    await page.locator('[data-pay]').tap();
    await expect(notice(page).getByText('Hisobingizdan chiqib qolgansiz.')).toBeVisible();
    await expect(page.getByText(__('billing.campaign.unavailable'))).toBeHidden();
});

test('F6 a signed-out buyer who opens the window is sent to sign in', async ({ page }) => {
    const server = shop();
    server.panel = () => ({ status: 401, json: { message: 'x' } });
    await openPage(page, server);
    await page.locator('[data-pay]').tap();
    await expect(dialog(page).getByText("Hisobingizdan chiqib qolgansiz. To'lash uchun qaytadan kiring.")).toBeVisible();
    await expect(dialog(page).getByRole('link', { name: 'Kirish' })).toHaveAttribute('href', `${ORIGIN}/uz/checkout?plan=vip`);
    await expect(dialog(page).getByRole('button', { name: 'Qayta urinish' })).toBeHidden();
    const words = await dialog(page).getByText('Hisobingizdan chiqib qolgansiz.').boundingBox();
    const cross = await dialog(page).getByRole('button', { name: 'close' }).boundingBox();
    expect(words.y).toBeGreaterThanOrEqual(cross.y + cross.height);
});

test('F8 F9 a silent panel request ends after fifteen seconds and can be tried again', async ({ page }) => {
    const server = shop();
    server.panel = (url, turn) => (turn === 1 ? never() : panelMarkup(hosted));
    await page.clock.install();
    await openPage(page, server);
    await page.locator('[data-pay]').tap();
    await page.clock.runFor(500);
    await expect(page.getByText('Yuklanmoqda…')).toBeVisible();
    await page.clock.runFor(13500);
    await expect(page.getByText('Yuklanmoqda…')).toBeVisible();
    await page.clock.runFor(1500);
    await expect(dialog(page).getByText("To'lovni hozir amalga oshirib bo'lmadi.")).toBeVisible();
    await expect(page.getByText('Yuklanmoqda…')).toBeHidden();

    await dialog(page).getByRole('button', { name: 'Qayta urinish' }).tap();
    await page.clock.runFor(500);
    await expect(total(page)).toHaveText("259 000 so'm");
    expect(server.panels).toBe(2);
});

test('F8 a reopened window asks again and a late old answer does not replace the new one', async ({ page }) => {
    const server = shop();
    let releaseOld;
    server.panel = (url, turn) => (turn === 1
        ? new Promise((done) => { releaseOld = () => done('<p data-old>old</p>'); })
        : panelMarkup(hosted));
    await openPage(page, server);
    await page.locator('[data-pay]').tap();
    await expect.poll(() => server.panels).toBe(1);
    await close(page);
    await openWindow(page);
    expect(server.panels).toBe(2);

    releaseOld();
    await page.waitForTimeout(300);
    await expect(page.locator('[data-old]')).toHaveCount(0);
    await expect(total(page)).toHaveText("259 000 so'm");
});

test('F8 a failure for another plan is said although an earlier panel was loaded', async ({ page }) => {
    const server = shop();
    server.panel = (url) => (url.searchParams.get('plan') === 'premium' ? 'drop' : panelMarkup(hosted));
    await openPage(page, server);
    await openWindow(page);
    await close(page);
    await page.locator('[data-pay-other]').tap();
    await expect(dialog(page).getByRole('button', { name: 'Qayta urinish' })).toBeVisible();
    await close(page);
    await openWindow(page);
    await expect(total(page)).toHaveText("259 000 so'm");
    expect(server.panels).toBe(2);
});

test('F15 an open empty promo box does not hold the payment', async ({ page }) => {
    const server = shop();
    server.provider = stay;
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    await typePromo(page);
    await payButton(page).tap();
    await expect.poll(() => server.orders).toEqual([25900000]);
    expect(server.count('checkout/promo')).toBe(0);
});

test('F15 the press checks a typed promo and a refused one says why', async ({ page }) => {
    const server = shop();
    server.provider = stay;
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    await typePromo(page, 'NOSUCH1');
    await payButton(page).tap();
    await expect(page.locator('#checkout-promo-msg')).toHaveText("Promokod noto'g'ri.");
    await expect(page.locator('#checkout-promo')).toBeFocused();
    expect(server.count('checkout')).toBe(0);

    await page.locator('#checkout-promo').fill('PHONE30');
    await payButton(page).tap();
    await expect.poll(() => server.orders).toEqual([18130000]);
    await expect(total(page)).toHaveText("181 300 so'm");
});

test('F15 a check that raises the total stops before an order', async ({ page }) => {
    const server = shop();
    server.total = 17000000;
    server.provider = stay;
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    await typePromo(page, 'PHONE30');
    await payButton(page).tap();
    await expect(page.locator('.checkout-order')).toContainText("Yangi summa: 181 300 so'm");
    expect(server.count('checkout')).toBe(0);
    await paymentHold(page);
    await payButton(page).tap();
    await expect.poll(() => server.orders).toEqual([18130000]);
});

test('F15 a promo taken out of the box takes its discount with it', async ({ page }) => {
    const server = shop();
    server.provider = stay;
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    await typePromo(page, 'PHONE30');
    await page.locator('.checkout-promo__apply').tap();
    await expect(total(page)).toHaveText("181 300 so'm");
    await page.locator('#checkout-promo').fill('');
    await expect(total(page)).toHaveText("259 000 so'm");
    await paymentHold(page);
    await payButton(page).tap();
    await expect.poll(() => server.orders).toEqual([25900000]);
    expect(server.count('checkout')).toBe(1);
});

test('F2 a hosted order refused for its amount is priced again with its promo', async ({ page }) => {
    const server = shop();
    server.provider = stay;
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    await typePromo(page, 'PHONE30');
    await page.locator('.checkout-promo__apply').tap();
    await expect(total(page)).toHaveText("181 300 so'm");
    server.promoTotal = 18134400;
    await paymentHold(page);
    await payButton(page).tap();
    await expect(payButton(page)).toContainText(amount(18134400));
    expect(server.orders).toEqual([]);
    await paymentHold(page);
    await payButton(page).tap();
    await expect.poll(() => server.orders).toEqual([18134400]);
});

test('F2 a buyer with an offer gets a price for the rail they switch to', async ({ page }) => {
    const server = shop();
    server.total = 13930000;
    await openPage(page, server, { panel: { config: panelConfig('click', { offerBound: true, startsHoldOnLoad: false, serverQuote: server.price({ plan_code: 'vip', payment_method: 'click' }) }) } });
    await openWindow(page);
    await page.locator('label.checkout-method:has(input[value=click_card])').tap();
    await expect(total(page)).toHaveText("139 300 so'm");
});

test('F16 Back closes the window, keeps the page and keeps what was typed', async ({ page }) => {
    const server = shop();
    await openPage(page, server);
    await openWindow(page);
    await page.locator('#card-number').tap();
    await page.keyboard.type('8600');
    const closed = await page.evaluate(() => {
        const watcher = window.Alpine.$data(document.querySelector('.modal')).closeWatcher;
        watcher?.requestClose();

        return Boolean(watcher);
    });
    expect(closed).toBe(true);
    await expect(dialog(page)).toBeHidden();
    expect(page.url()).toBe(`${ORIGIN}/uz/window`);
    await openWindow(page);
    await expect(page.locator('#card-number')).toHaveValue('8600');
});

test('SEC-04 a look at the page frees the button only ten seconds after leaving', async ({ page }) => {
    await page.clock.install();
    const server = shop();
    server.provider = stay;
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    const look = () => page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));

    await payButton(page).tap();
    await leaving(page);
    await page.clock.fastForward(8000);
    await look();
    await expect(payButton(page)).toBeDisabled();
    await page.clock.fastForward(3000);
    await expect(payButton(page)).toBeEnabled();

    await payButton(page).tap();
    await leaving(page);
    await page.clock.fastForward(15000);
    await expect(payButton(page)).toBeDisabled();
    await look();
    await expect(payButton(page)).toBeEnabled();
});

const unfinished = { public_id: 'order-1', plan_name: 'VIP', amount_minor: 25900000, currency: 'UZS', provider_title: 'Click' };
const resume = (page) => page.locator('.checkout-pending__continue');

test('SEC-04 while one way out is loading no other one starts', async ({ page }) => {
    const server = shop();
    server.provider = stay;
    server.answers['checkout/resume'] = () => ({ status: 200, body: { checkout: { url: 'https://my.click.uz/services/pay' } } });
    const pending = { ...unfinished, expires_at: new Date(Date.now() + 600000).toISOString() };
    await openPage(page, server, { panel: { config: panelConfig('click', { pending }) } });
    await openWindow(page);
    await resume(page).tap();
    await leaving(page);

    await expect(payButton(page)).toBeDisabled();
    await expect(page.locator('input[value=click_card]')).toBeDisabled();
    const before = server.posts.length;
    await page.evaluate(async () => {
        const panel = window.Alpine.$data(document.querySelector('.checkout-panel'));
        panel.cardNumber = '8600 0000 0000 0000';
        panel.cardExpiry = '12/30';
        panel.smsCode = '12345';
        await Promise.all([panel.submit(), panel.resumePending(), panel.requestCard(), panel.verifyCard(), panel.restartCampaign()]);
        panel.promoEnabled = true;
        panel.promoCode = 'PHONE30';
        await panel.checkPromo();
        window.dispatchEvent(new CustomEvent('checkout:open', { detail: { plan: 'vip' } }));
        panel.selectedProvider = 'click_card';
    });
    await page.waitForTimeout(200);
    expect(server.posts.slice(before).map((post) => post.key)).toEqual([]);

    await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
    await expect(total(page)).toHaveText("259 000 so'm");
});

test('SEC-04 a card charge in flight holds the other ways to pay', async ({ page }) => {
    const server = shop();
    server.answers['checkout/card/verify'] = never;
    const pending = { ...unfinished, expires_at: new Date(Date.now() + 600000).toISOString() };
    await openPage(page, server, { panel: { config: panelConfig('click_card', { pending }) } });
    await openWindow(page);
    await page.locator('#card-number').fill('8600000000000000');
    await page.locator('#card-expiry').fill('1230');
    await page.getByRole('button', { name: __('billing.card.connect') }).tap();
    await page.locator('#card-otp').fill('12345');
    await page.locator('button[\\@click="verifyCard()"]').tap();
    await expect.poll(() => server.count('checkout/card/verify')).toBe(1);

    await expect(resume(page)).toBeDisabled();
    await expect(page.locator('input[value=click]')).toBeDisabled();
    const before = server.posts.length;
    await page.evaluate(async () => {
        const panel = window.Alpine.$data(document.querySelector('.checkout-panel'));
        await Promise.all([panel.submit(), panel.resumePending()]);
        window.dispatchEvent(new CustomEvent('checkout:open', { detail: { plan: 'premium' } }));
        panel.selectedProvider = 'click';
    });
    await page.waitForTimeout(200);
    expect(server.posts.slice(before).map((post) => post.key)).toEqual([]);
});

test('SEC-01 a widget that took the payment locks the window at once', async ({ page }) => {
    const server = shop();
    server.provider = stay;
    server.answers.checkout = () => ({ status: 200, body: { checkout: { type: 'widget', url: 'https://my.click.uz/x', payload: {} } } });
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    await page.evaluate(() => { window.createPaymentRequest = (payload, done) => { window.__done = done; }; });
    await payButton(page).tap();
    await expect(payButton(page)).toBeEnabled();
    await page.evaluate(() => window.__done({ status: 2 }));
    await expect(payButton(page)).toBeDisabled({ timeout: 500 });
});

test('SEC-02 every price, order and resume request names the account of the window', async ({ page }) => {
    const server = shop();
    server.provider = stay;
    server.answers['checkout/resume'] = () => server.refuse('intent', 'x');
    server.total = 18900000;
    server.terms = { proration_credit_minor: 0, campaign_lapsed: true };
    const pending = { ...unfinished, expires_at: new Date(Date.now() + 600000).toISOString() };
    await openPage(page, server, { panel: { config: panelConfig('click', { pending }) } });
    await openWindow(page);
    await page.locator('.checkout-campaign__restart').tap();
    await expect.poll(() => server.count('checkout/hold/restart')).toBe(1);
    await resume(page).tap();
    await expect.poll(() => server.count('checkout/resume')).toBe(1);
    await typePromo(page, 'PHONE30');
    await payButton(page).tap();
    await expect.poll(() => server.orders.length).toBe(1);

    const named = Object.fromEntries(server.posts.map((post) => [post.key, post.data.account_marker]));
    expect(named).toEqual(Object.fromEntries(['checkout/hold', 'checkout/hold/restart', 'checkout/resume', 'checkout/promo', 'checkout'].map((key) => [key, 'marker-of-a'])));
});

test('SEC-02 an order of another account is not sent again and a window without a page account is loaded afresh', async ({ page }) => {
    const server = shop({ locale: 'ru' });
    server.provider = stay;
    server.panel = (url, turn) => panelMarkup({ locale: 'ru', token: turn === 1 ? 'live-token' : 'token-of-b', config: panelConfig('click', { accountMarker: turn === 1 ? 'marker-of-a' : 'marker-of-b' }) });
    await openPage(page, server, { locale: 'ru', marker: null });
    await openWindow(page);
    await page.waitForTimeout(400);
    const sent = server.posts.length;
    server.account = 'marker-of-b';
    server.token = 'token-of-b';
    await payButton(page).tap();

    await expect(notice(page).getByText('Вы вошли в другой аккаунт. Обновите окно.')).toBeVisible();
    await expect(payButton(page)).toBeDisabled();
    await expect(dialog(page)).not.toContainText('server words');
    expect(server.posts.slice(sent).map((post) => `${post.key} ${post.token}`)).toEqual(['checkout live-token', 'checkout token-of-b']);
    expect(server.refusedAccounts).toEqual(['checkout']);
    expect(server.orders).toEqual([]);

    await notice(page).getByRole('button', { name: 'Обновить окно' }).tap();
    await expect(notice(page)).toBeHidden();
    await expect(total(page)).toContainText('259 000');
    expect(server.panels).toBe(2);
    expect(server.orders).toEqual([]);
    await payButton(page).tap();
    await expect.poll(() => server.orders).toEqual([25900000]);
});

test('SEC-02 closing and opening a window without a page account loads it afresh', async ({ page }) => {
    const server = shop();
    server.panel = (url, turn) => panelMarkup({ config: panelConfig('click', { accountMarker: turn === 1 ? 'marker-of-a' : 'marker-of-b' }) });
    await openPage(page, server, { marker: null });
    await openWindow(page);
    await close(page);
    server.account = 'marker-of-b';
    await page.locator('[data-pay]').tap();
    await expect(notice(page).getByText('Siz endi boshqa hisobdasiz.')).toBeVisible();
    await close(page);
    await page.locator('[data-pay]').tap();
    await expect(total(page)).toHaveText("259 000 so'm");
    await expect(notice(page)).toBeHidden();
    expect(server.panels).toBe(2);
});

test('SEC-03 a promo answer for another plan stops the order and the price is fetched again', async ({ page }) => {
    const server = shop();
    server.provider = stay;
    server.answers['checkout/promo'] = (data, turn) => (turn === 1 ? { status: 200, body: server.price({ ...data, plan_code: 'premium' }) } : undefined);
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    await typePromo(page, 'PHONE30');
    const holds = server.count('checkout/hold');
    server.total = 25500000;
    await payButton(page).tap();

    await expect(page.locator('#checkout-promo-msg')).toHaveText(__('billing.promo_required'));
    await expect(total(page)).toHaveText("255 000 so'm");
    expect(server.count('checkout/hold')).toBeGreaterThan(holds);
    expect(server.count('checkout')).toBe(0);
});

test('SEC-03 a window whose price keeps answering for another plan cannot be paid', async ({ page }) => {
    const server = shop();
    server.answers['checkout/promo'] = (data) => ({ status: 200, body: server.price({ ...data, plan_code: 'premium' }) });
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    await typePromo(page, 'PHONE30');
    server.answers['checkout/hold'] = (data) => ({ status: 200, body: server.price({ ...data, plan_code: 'premium', promo_code: '' }) });
    await payButton(page).tap();
    await expect(page.locator('.checkout-campaign__lapsed', { hasText: __('billing.campaign.unavailable') })).toBeVisible();
    await expect(payButton(page)).toBeDisabled();
    expect(server.count('checkout')).toBe(0);
});

const planOf = (url) => url.searchParams.get('plan') || 'vip';
const panelFor = (server, extra = {}) => (url) => panelMarkup({ config: panelConfig('click', { initialPlan: planOf(url), accountMarker: server.account, ...extra }) });
const planName = (page) => page.locator('.checkout-plan-card__name');
const payOther = (page) => page.locator('[data-pay-other]');
const shell = (page) => page.locator('.checkout-modal-shell__status[role=alert]');
const changed = 'Siz endi boshqa hisobdasiz. Oynani yangilang.';

function twoAccounts() {
    const server = shop();
    server.provider = stay;
    server.panel = panelFor(server);
    server.freshPage = (url) => pageMarkup({ marker: server.account, opens: planOf(url) });

    return server;
}

async function continueAsNext(page, server, button, plan, name, minor) {
    await button.tap();
    await expect(page).toHaveURL(`${ORIGIN}/uz/checkout?plan=${plan}`);
    await expect(planName(page)).toHaveText(name);
    await expect(shell(page)).toBeHidden();
    await expect(notice(page)).toBeHidden();
    await payButton(page).tap();
    await expect.poll(() => server.orders).toEqual([minor]);
    expect(server.posts.at(-1).data).toMatchObject({ plan_code: plan, account_marker: 'marker-of-b' });
}

test('N1 the first window on a page of another account says so and leads to a window of the new one', async ({ page }) => {
    const server = twoAccounts();
    await openPage(page, server);
    server.account = 'marker-of-b';
    await page.locator('[data-pay]').tap();

    await expect(shell(page).getByText(changed)).toBeVisible();
    await expect(shell(page).getByText(__('billing.errors.payment_unavailable'))).toBeHidden();
    await expect(page.locator('.checkout-panel')).toHaveCount(0);
    expect(server.panelMarkers).toEqual(['marker-of-a']);
    expect(server.posts).toEqual([]);

    await continueAsNext(page, server, shell(page).getByRole('link', { name: 'Oynani yangilash' }), 'vip', 'VIP', 25900000);
});

test('N1 another plan on a page of another account keeps saying so until the page is new', async ({ page }) => {
    const server = twoAccounts();
    await openPage(page, server);
    await openWindow(page);
    await close(page);
    server.account = 'marker-of-b';
    const sent = server.posts.length;

    for (const button of [payOther(page), page.locator('[data-pay]'), payOther(page)]) {
        await button.tap();
        await expect(shell(page).getByText(changed)).toBeVisible();
        await expect(page.locator('.checkout-panel')).toHaveCount(0);
        await close(page);
    }

    expect(server.panelMarkers).toEqual(Array(4).fill('marker-of-a'));
    expect(server.posts.slice(sent).filter((post) => post.key !== 'checkout/hold')).toEqual([]);
    await payOther(page).tap();
    await continueAsNext(page, server, shell(page).getByRole('link', { name: 'Oynani yangilash' }), 'premium', 'PREMIUM', 25900000);
});

test('N1 the button inside a refused window ends in a window of the new account', async ({ page }) => {
    const server = twoAccounts();
    await openPage(page, server);
    await openWindow(page);
    await page.waitForTimeout(400);
    server.account = 'marker-of-b';
    await payButton(page).tap();
    await expect(notice(page).getByText(changed)).toBeVisible();
    expect(server.refusedAccounts).toEqual(['checkout']);

    await continueAsNext(page, server, notice(page).getByRole('button', { name: 'Oynani yangilash' }), 'vip', 'VIP', 25900000);
    expect(server.panels).toBe(2);
});

test('N1 the first account coming back finds its window working', async ({ page }) => {
    const server = twoAccounts();
    await openPage(page, server);
    server.account = 'marker-of-b';
    await page.locator('[data-pay]').tap();
    await expect(shell(page).getByText(changed)).toBeVisible();
    await close(page);
    server.account = 'marker-of-a';
    await page.locator('[data-pay]').tap();
    await expect(total(page)).toHaveText("259 000 so'm");
    await expect(shell(page)).toBeHidden();
});

test('N1 a page without an account asks for its window as before', async ({ page }) => {
    const server = twoAccounts();
    server.account = 'marker-of-b';
    await openPage(page, server, { marker: null });
    await openWindow(page);
    expect(server.panelMarkers).toEqual([null]);
    await payButton(page).tap();
    await expect.poll(() => server.orders).toEqual([25900000]);
});

function held() {
    let release;
    const answer = new Promise((resolve) => { release = resolve; });

    return { answer: () => answer, release };
}

test('N2 an unfinished payment cannot be continued while a pressed order checks its promo', async ({ page }) => {
    const server = shop();
    server.provider = stay;
    const promo = held();
    server.answers['checkout/promo'] = promo.answer;
    const pending = { ...unfinished, expires_at: new Date(Date.now() + 600000).toISOString() };
    await openPage(page, server, { panel: { config: panelConfig('click', { pending }) } });
    await openWindow(page);
    await typePromo(page, 'PHONE30');
    await payButton(page).tap();
    await expect.poll(() => server.count('checkout/promo')).toBe(1);
    await expect(resume(page)).toBeDisabled();
    await page.evaluate(() => window.Alpine.$data(document.querySelector('.checkout-panel')).resumePending());
    promo.release(undefined);

    await expect.poll(() => server.count('checkout')).toBe(1);
    expect(server.count('checkout/resume')).toBe(0);
});

test('N2 a payment the widget took stops the order whose promo is being checked', async ({ page }) => {
    const server = shop();
    server.provider = stay;
    const promo = held();
    server.answers['checkout/promo'] = promo.answer;
    server.answers.checkout = () => ({ status: 200, body: { checkout: { type: 'widget', url: 'https://my.click.uz/x', payload: {} } } });
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    await page.evaluate(() => { window.createPaymentRequest = (payload, done) => { window.__done = done; }; });
    await payButton(page).tap();
    await expect(payButton(page)).toBeEnabled();
    await typePromo(page, 'PHONE30');
    await payButton(page).tap();
    await expect.poll(() => server.count('checkout/promo')).toBe(1);
    await page.route('**/uz/payments', stay);
    await page.evaluate(() => window.__done({ status: 2 }));
    promo.release({ status: 200, body: server.price({ plan_code: 'vip', payment_method: 'click', promo_code: 'PHONE30' }) });
    await page.waitForTimeout(400);

    expect(server.count('checkout')).toBe(1);
});

const ways = {
    order: { key: 'checkout', press: (page) => payButton(page).tap() },
    'order whose promo is checked': { key: 'checkout/promo', press: async (page) => { await typePromo(page, 'PHONE30'); await payButton(page).tap(); } },
    'unfinished payment': { key: 'checkout/resume', press: (page) => resume(page).tap() },
};

for (const [name, way] of Object.entries(ways)) {
    test(`N3 another plan waits for a running ${name} and is loaded when it fails`, async ({ page }) => {
        const server = shop();
        const running = held();
        server.answers[way.key] = running.answer;
        const pending = { ...unfinished, expires_at: new Date(Date.now() + 600000).toISOString() };
        server.panel = panelFor(server, { pending });
        await openPage(page, server);
        await openWindow(page);
        await way.press(page);
        await expect.poll(() => server.count(way.key)).toBe(1);
        await close(page);
        await payOther(page).tap();
        await page.waitForTimeout(300);

        expect(server.panels).toBe(1);
        await expect(planName(page)).toHaveText('VIP');
        await expect(payButton(page)).toBeDisabled();

        running.release({ status: 422, body: { message: 'x', errors: { payment: [{ message: 'x' }] } } });
        await expect(planName(page)).toHaveText('PREMIUM');
        await expect(payButton(page)).toBeEnabled();
        expect(server.panels).toBe(2);
        expect(server.count('checkout')).toBe(way.key === 'checkout' ? 1 : 0);
    });
}

test('N3 the provider page that opens is the one of the plan on the screen', async ({ page }) => {
    const server = shop();
    const running = held();
    server.answers.checkout = running.answer;
    server.panel = panelFor(server);
    await openPage(page, server);
    await openWindow(page);
    await payButton(page).tap();
    await expect.poll(() => server.count('checkout')).toBe(1);
    await close(page);
    await payOther(page).tap();
    await page.waitForTimeout(300);
    await expect(planName(page)).toHaveText('VIP');
    running.release(undefined);
    await expect(page).toHaveURL('https://my.click.uz/services/pay');
    expect(server.panels).toBe(1);
});

test('N3 the same plan opened again during a request keeps its window and its answer', async ({ page }) => {
    const server = shop();
    const running = held();
    server.answers.checkout = running.answer;
    server.panel = panelFor(server);
    await openPage(page, server);
    await openWindow(page);
    await payButton(page).tap();
    await expect.poll(() => server.count('checkout')).toBe(1);
    await close(page);
    await payOther(page).tap();
    await close(page);
    await page.locator('[data-pay]').tap();
    running.release({ status: 422, body: { message: 'x', errors: { payment: [{ message: 'bank says no' }] } } });
    await expect(dialog(page).getByText('bank says no').first()).toBeVisible();
    await page.waitForTimeout(200);
    await expect(planName(page)).toHaveText('VIP');
    expect(server.panels).toBe(1);
});

test('N3 a charge without an answer stays on the screen before another plan', async ({ page }) => {
    const server = shop();
    const running = held();
    server.answers['checkout/card/verify'] = running.answer;
    server.panel = (url) => panelMarkup({ config: panelConfig('click_card', { initialPlan: planOf(url) }) });
    await openPage(page, server);
    await openWindow(page);
    await page.locator('#card-number').fill('8600000000000000');
    await page.locator('#card-expiry').fill('1230');
    await page.getByRole('button', { name: __('billing.card.connect') }).tap();
    await page.locator('#card-otp').fill('12345');
    await page.locator('button[\\@click="verifyCard()"]').tap();
    await expect.poll(() => server.count('checkout/card/verify')).toBe(1);
    await close(page);
    await payOther(page).tap();
    running.release('drop');
    await expect(notice(page).getByText(__('billing.errors.charge_unknown'))).toBeVisible();
    await page.waitForTimeout(200);
    expect(server.panels).toBe(1);

    await close(page);
    await payOther(page).tap();
    await expect(planName(page)).toHaveText('PREMIUM');
});

test('N4 Enter in the promo field checks the code and does not order', async ({ page }) => {
    const server = shop();
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    await typePromo(page, 'PHONE30');
    await page.keyboard.press('Enter');
    await expect(total(page)).toHaveText("181 300 so'm");
    await page.keyboard.press('Enter');
    await page.waitForTimeout(300);
    expect(server.count('checkout/promo')).toBeGreaterThan(0);
    expect(server.count('checkout')).toBe(0);
});

const method = (page, code = 'click') => page.locator(`input[type=radio][value=${code}]`);
const fails = (server) => server.refuse('payment', 'x');

test('UI-02 a refused order or one without an answer gives the focus back to the pay button', async ({ page }) => {
    const server = shop();
    server.answers.checkout = (data, turn) => (turn === 1 ? 'drop' : turn === 2 ? fails(server) : undefined);
    await openPage(page, server, { panel: hosted });
    await openWindow(page);

    for (const turn of [1, 2, 3]) {
        if (turn === 3) server.total = 18900000;
        await payButton(page).tap();
        await expect.poll(() => server.count('checkout')).toBe(turn);
        await expect(payButton(page)).toBeEnabled();
        await expect(payButton(page)).toBeFocused();
    }
    await expect(total(page)).toHaveText("189 000 so'm");
});

test('UI-02 the focus never leaves a field the buyer went to meanwhile', async ({ page }) => {
    const server = shop();
    const running = held();
    server.answers.checkout = running.answer;
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    await payButton(page).tap();
    await expect.poll(() => server.count('checkout')).toBe(1);
    await typePromo(page, 'PHONE');
    running.release(fails(server));
    await expect(payButton(page)).toBeEnabled();
    await page.waitForTimeout(100);
    await expect(page.locator('#checkout-promo')).toBeFocused();
});

test('UI-02 an accepted promo keeps the focus on its button', async ({ page }) => {
    await openPage(page, shop(), { panel: hosted });
    await openWindow(page);
    await typePromo(page, 'PHONE30');
    await page.locator('.checkout-promo__apply').tap();
    await expect(total(page)).toHaveText("181 300 so'm");
    await expect(page.locator('.checkout-promo__apply')).toBeFocused();
});

test('UI-02 a price asked for again leads to the chosen way to pay', async ({ page }) => {
    const server = shop();
    server.answers['checkout/hold'] = (data, turn) => (turn === 1 ? { status: 500, body: {} } : undefined);
    await openPage(page, server, { panel: hosted });
    await page.locator('[data-pay]').tap();
    await page.getByRole('button', { name: __('billing.campaign.retry') }).tap();
    await expect(total(page)).toHaveText("259 000 so'm");
    await expect(method(page)).toBeFocused();
});

test('UI-02 a price window opened again leads to the chosen way to pay', async ({ page }) => {
    const server = shop();
    server.terms = { campaign_lapsed: true };
    server.answers['checkout/hold/restart'] = () => { server.terms = {}; };
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    await page.locator('.checkout-campaign__restart').tap();
    await expect(page.locator('.checkout-campaign__restart')).toBeHidden();
    await expect(method(page)).toBeFocused();
});

for (const [name, press] of Object.entries({
    'put aside': (page) => page.locator('.checkout-pending').getByRole('button', { name: __('billing.pending_payment_dismiss') }).tap(),
    'that cannot be continued': (page) => resume(page).tap(),
})) {
    test(`UI-02 an unfinished payment ${name} leads to the chosen way to pay`, async ({ page }) => {
        const server = shop();
        server.answers['checkout/resume'] = () => fails(server);
        const pending = { ...unfinished, expires_at: new Date(Date.now() + 600000).toISOString() };
        await openPage(page, server, { panel: { config: panelConfig('click', { pending }) } });
        await openWindow(page);
        await press(page);
        await expect(page.locator('.checkout-pending')).toBeHidden();
        await expect(method(page)).toBeFocused();
    });
}

test('UI-02 a continue press without an answer stays on its button', async ({ page }) => {
    const server = shop();
    server.answers['checkout/resume'] = () => 'drop';
    const pending = { ...unfinished, expires_at: new Date(Date.now() + 600000).toISOString() };
    await openPage(page, server, { panel: { config: panelConfig('click', { pending }) } });
    await openWindow(page);
    await resume(page).tap();
    await expect.poll(() => server.count('checkout/resume')).toBe(1);
    await expect(resume(page)).toBeEnabled();
    await expect(resume(page)).toBeFocused();
});

test('UI-02 a window loaded again starts at the chosen way to pay', async ({ page }) => {
    const server = shop();
    server.panel = panelFor(server);
    await openPage(page, server, { marker: null });
    await openWindow(page);
    await page.waitForTimeout(400);
    server.account = 'marker-of-b';
    await payButton(page).tap();
    await notice(page).getByRole('button', { name: 'Oynani yangilash' }).tap();
    await expect(notice(page)).toBeHidden();
    await expect(method(page)).toBeFocused();
});

const look = (locator) => locator.evaluate((element) => {
    const style = getComputedStyle(element);

    return style.backgroundImage !== 'none' || style.backgroundColor !== 'rgba(0, 0, 0, 0)' ? 'filled' : 'outline';
});

test('UI-04 the way back in leads while the buyer is signed out', async ({ page }) => {
    const server = shop();
    server.answers.checkout = (data, turn) => (turn === 1 ? { status: 401, body: {} } : undefined);
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    expect(await look(payButton(page))).toBe('filled');
    await payButton(page).tap();
    const signIn = notice(page).getByRole('link', { name: __('auth.sign_in') });
    await expect(signIn).toBeFocused();
    expect(await look(signIn)).toBe('filled');
    await expect(payButton(page)).toBeEnabled();
    await expect.poll(() => look(payButton(page))).toBe('outline');
});

test('NEW-01 Enter held on the pay button makes one order when the bank window opens over the page', async ({ page }) => {
    const server = shop();
    server.answers.checkout = (data) => {
        server.orders.push(data.expected_amount_minor);

        return { status: 200, body: { checkout: { type: 'widget', payload: {}, url: 'https://my.click.uz/services/pay' } } };
    };
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    await page.evaluate(() => { window.createPaymentRequest = () => {}; });
    await payButton(page).focus();
    await holdEnter(page);
    expect(server.orders).toEqual([25900000]);
});

test('NEW-01 Enter held on the pay button asks once when no answer comes', async ({ page }) => {
    const server = shop();
    server.answers.checkout = () => 'drop';
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    await payButton(page).focus();
    await holdEnter(page);
    expect(server.count('checkout')).toBe(1);
});

test('NEW-01 an order waits a second after its amount changed', async ({ page }) => {
    const server = shop();
    server.provider = stay;
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    server.total = 18900000;
    await payButton(page).click();
    await expect(total(page)).toHaveText("189 000 so'm");
    await expect(payButton(page)).toHaveAttribute('aria-disabled', 'true');
    await pressNow(payButton(page));
    await page.waitForTimeout(200);
    expect(server.count('checkout')).toBe(1);

    await paymentHold(page);
    await payButton(page).click();
    await expect.poll(() => server.orders).toEqual([18900000]);
});

test('NEW-01 a price that came on the second try is not ordered in its first second', async ({ page }) => {
    const server = shop();
    server.answers['checkout/hold'] = (data, turn) => (turn === 1 ? { status: 500, body: {} } : undefined);
    server.provider = stay;
    await openPage(page, server, { panel: hosted });
    await page.locator('[data-pay]').tap();
    await page.getByRole('button', { name: __('billing.campaign.retry') }).tap();
    await priced(page);
    await pressNow(payButton(page));
    await page.waitForTimeout(200);
    expect(server.count('checkout')).toBe(0);

    await paymentHold(page);
    await payButton(page).click();
    await expect.poll(() => server.orders).toEqual([25900000]);
});

test('NEW-01 a price that came on the second try waits also when it is the amount shown before', async ({ page }) => {
    const server = shop();
    server.answers['checkout/hold'] = (data, turn) => (turn === 2 ? { status: 500, body: {} } : undefined);
    await openPage(page, server);
    await openWindow(page);
    await method(page).locator('..').tap();
    await page.getByRole('button', { name: __('billing.campaign.retry') }).tap();
    await priced(page);
    await pressNow(payButton(page));
    await page.waitForTimeout(200);
    expect(server.count('checkout')).toBe(0);
});

test('NEW-01 the price the window came with is held as well when the first answer changes it', async ({ page }) => {
    const server = shop();
    const serverQuote = server.price({ plan_code: 'vip', payment_method: 'click' });
    const running = held();
    server.answers['checkout/hold'] = running.answer;
    server.total = 18900000;
    await openPage(page, server, { panel: { config: panelConfig('click', { serverQuote }) } });
    await openWindow(page);
    await expect(total(page)).toHaveText("259 000 so'm");
    running.release({ status: 200, body: server.price({ plan_code: 'vip', payment_method: 'click' }) });
    await expect(total(page)).toHaveText("189 000 so'm");
    await pressNow(payButton(page));
    await page.waitForTimeout(200);
    expect(server.count('checkout')).toBe(0);
});

const priced = (page, words = "259 000 so'm") => page.waitForFunction((expected) => document.querySelector('.checkout-total__value > [x-show="totalKnown"]')?.innerText === expected
    && document.querySelector('.checkout-primary-button--pay').offsetWidth > 0
    && document.querySelector('.checkout-primary-button--pay').disabled === false, words, { polling: 'raf' });

const quoted = (server) => (url) => panelFor(server, { serverQuote: server.price({ plan_code: planOf(url), payment_method: 'click' }) })(url);

for (const [how, press] of Object.entries({
    click: (page, [x, y]) => page.mouse.click(x, y),
    tap: (page, [x, y]) => page.touchscreen.tap(x, y),
})) {
    for (const again of [false, true]) {
        test(`REG-01 a double ${how} on the opener orders nothing when the window opens ${again ? 'again' : 'for the first time'}`, async ({ page }) => {
            const server = shop();
            server.provider = stay;
            await page.setViewportSize({ width: 1280, height: 1600 });
            server.panel = quoted(server);
            await openPage(page, server);
            await openWindow(page);
            const point = await openerOver(page, payButton(page));
            if (again) {
                await close(page);
                await expect(dialog(page)).toBeHidden();
            } else {
                await page.goto(`${ORIGIN}/uz/window`);
                await page.waitForFunction(() => window.Alpine && document.querySelector('[data-pay]')?._x_dataStack);
                await page.evaluate(([x, y]) => {
                    document.querySelector('[data-pay]').style.cssText = `position:fixed;left:${x - 20}px;top:${y - 10}px;width:40px;height:20px`;
                }, point);
            }

            await press(page, point);
            await priced(page);
            await press(page, point);
            await page.waitForTimeout(200);
            expect(server.count('checkout')).toBe(0);

            await paymentHold(page);
            await press(page, point);
            await expect.poll(() => server.orders).toEqual([25900000]);
        });
    }
}

const again = async (page) => {
    await close(page);
    await expect(dialog(page)).toBeHidden();
    await page.locator('[data-pay]').tap();
};

for (const [name, appear] of Object.entries({
    'opened again': again,
    'loaded again in its place': async (page) => {
        await page.evaluate(() => {
            document.querySelector('.checkout-panel').dataset.old = '1';
            window.dispatchEvent(new CustomEvent('checkout:reload', { detail: { plan: 'vip' } }));
        });
        await page.locator('.checkout-panel:not([data-old])').waitFor();
    },
    'opened for another plan': async (page) => {
        await close(page);
        await payOther(page).tap();
        await expect(planName(page)).toHaveText('PREMIUM');
    },
    'given back from the page memory': (page) => page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }))),
    'given back from the page memory after leaving': async (page) => {
        await page.evaluate(() => {
            window.Alpine.$data(document.querySelector('.checkout-panel')).startLeaving();
            window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));
        });
    },
})) {
    test(`REG-01 a window ${name} takes no order in its first second and one after it`, async ({ page }) => {
        const server = shop();
        server.provider = stay;
        server.panel = quoted(server);
        await openPage(page, server);
        await openWindow(page);
        await appear(page);
        await priced(page);
        await expect(payButton(page)).toHaveAttribute('aria-disabled', 'true', { timeout: 1 });
        await pressNow(payButton(page));
        await page.waitForTimeout(200);
        expect(server.count('checkout')).toBe(0);

        await paymentHold(page);
        await page.waitForTimeout(100);
        expect(server.count('checkout')).toBe(0);
        await pressNow(payButton(page));
        await expect.poll(() => server.orders).toEqual([25900000]);
    });
}

test('REG-01 the second runs from the moment a late panel is drawn', async ({ page }) => {
    const server = shop();
    const running = held();
    const ready = quoted(server)(new URL(`${ORIGIN}/uz/checkout/panel?plan=vip`));
    server.panel = running.answer;
    await openPage(page, server);
    await page.locator('[data-pay]').tap();
    await page.waitForTimeout(1300);
    running.release(ready);
    await priced(page);
    await page.waitForTimeout(700);
    await pressNow(payButton(page));
    await page.waitForTimeout(100);
    expect(server.count('checkout')).toBe(0);
    await paymentHold(page);
    await pressNow(payButton(page));
    await expect.poll(() => server.count('checkout')).toBe(1);
});

test('REG-01 an unfinished payment is not continued by the press that opened the window', async ({ page }) => {
    const server = shop();
    server.provider = stay;
    server.answers['checkout/resume'] = () => ({ status: 200, body: { checkout: { url: 'https://my.click.uz/services/pay' } } });
    const pending = { ...unfinished, expires_at: new Date(Date.now() + 600000).toISOString() };
    await openPage(page, server, { panel: { config: panelConfig('click', { pending }) } });
    await page.locator('[data-pay]').tap();
    await resume(page).waitFor();
    await expect(resume(page)).toHaveAttribute('aria-disabled', 'true');
    await pressNow(resume(page));
    await page.waitForTimeout(200);
    expect(server.count('checkout/resume')).toBe(0);
    await paymentHold(page);
    await pressNow(resume(page));
    await expect.poll(() => server.count('checkout/resume')).toBe(1);
});

for (const [what, change] of Object.entries({
    method: (page) => page.locator('label.checkout-method:has(input[value=click])').tap(),
    plan: (page) => page.evaluate(() => { window.Alpine.$data(document.querySelector('.checkout-panel')).selectedPlan = 'premium'; }),
})) {
    for (const [dearer, words] of [[true, "270 000 so'm"], [false, "259 000 so'm"]]) {
        test(`REG-02 another ${what} with ${dearer ? 'another amount waits a second' : 'the same amount does not wait'}`, async ({ page }) => {
            const server = shop();
            server.provider = stay;
            server.answers['checkout/hold'] = (data) => {
                server.total = dearer && (data.plan_code === 'premium' || (what === 'method' && data.payment_method === 'click')) ? 27000000 : 25900000;
            };
            await openPage(page, server, { panel: what === 'method' ? {} : hosted });
            await openWindow(page);
            const asked = server.count('checkout/hold');
            await change(page);
            await expect.poll(() => server.count('checkout/hold')).toBeGreaterThan(asked);
            await priced(page, words);
            await pressNow(payButton(page));
            await page.waitForTimeout(200);
            expect(server.count('checkout')).toBe(dearer ? 0 : 1);
            if (!dearer) return;

            await paymentHold(page);
            await pressNow(payButton(page));
            await expect.poll(() => server.orders).toEqual([27000000]);
        });
    }
}

test('REG-03 the pay button goes from waiting to ready once and never moves', async ({ page }) => {
    await openPage(page, shop(), { panel: hosted });
    await openWindow(page);
    await close(page);
    await expect(dialog(page)).toBeHidden();
    await page.evaluate(() => {
        window.__looks = [];
        const watch = () => {
            const button = document.querySelector('.checkout-primary-button--pay');
            if (button.offsetWidth > 0) {
                const look = [button.disabled || button.getAttribute('aria-disabled') === 'true' ? 'waiting' : 'ready', getComputedStyle(button).backgroundImage === 'none' ? 'grey' : 'blue', button.offsetWidth, button.offsetHeight].join(' ');
                if (window.__looks.at(-1) !== look) window.__looks.push(look);
            }
            requestAnimationFrame(watch);
        };
        watch();
    });
    await page.locator('[data-pay]').tap();
    await page.locator('.checkout-total').waitFor();
    await paymentHold(page);
    await page.waitForTimeout(300);
    const looks = await page.evaluate(() => window.__looks);
    const size = looks[0].split(' ').slice(2).join(' ');
    expect(looks).toEqual([`waiting grey ${size}`, `ready blue ${size}`]);
});

test('REG-03 an applied promo is one calm wait and keeps the focus', async ({ page }) => {
    const server = shop();
    server.provider = stay;
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await openPage(page, server, { panel: hosted });
    await openWindow(page);
    expect(await payButton(page).evaluate((button) => getComputedStyle(button).transitionDuration)).toBe('0s');
    await typePromo(page, 'PHONE30');
    await page.evaluate(() => {
        window.__looks = [];
        const watch = () => {
            const look = getComputedStyle(document.querySelector('.checkout-primary-button--pay')).backgroundImage === 'none' ? 'grey' : 'blue';
            if (window.__looks.at(-1) !== look) window.__looks.push(look);
            requestAnimationFrame(watch);
        };
        watch();
    });
    await page.locator('.checkout-promo__apply').tap();
    await expect(total(page)).toHaveText("181 300 so'm");
    await payButton(page).focus();
    await page.keyboard.press('Enter');
    await paymentHold(page);
    await page.waitForTimeout(100);
    await expect(payButton(page)).toBeFocused();
    expect(await page.evaluate(() => window.__looks)).toEqual(['blue', 'grey', 'blue']);
    expect(server.count('checkout')).toBe(0);
    await page.keyboard.press('Enter');
    await expect.poll(() => server.orders).toEqual([18130000]);
});

test('REG-03 a wait begun while the page draws nothing ends after it draws again', async ({ page }) => {
    await openPage(page, shop(), { panel: hosted });
    await openWindow(page);
    await page.evaluate(() => {
        const real = window.requestAnimationFrame;
        const kept = [];
        window.requestAnimationFrame = (step) => kept.push(step);
        window.__draw = () => {
            window.requestAnimationFrame = real;
            kept.forEach((step) => real(step));
        };
        window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));
    });
    await page.waitForTimeout(1300);
    await expect(payButton(page)).toHaveAttribute('aria-disabled', 'true');
    await page.evaluate(() => window.__draw());
    await page.waitForTimeout(700);
    await expect(payButton(page)).toHaveAttribute('aria-disabled', 'true');
    await expect(payButton(page)).not.toHaveAttribute('aria-disabled', /./, { timeout: 1500 });
});

test('REG-03 a press on the waiting button does not call for the renewal terms', async ({ page }) => {
    const providers = [{ code: 'click', title: 'Click', description: '', renews: true, logoUrl: null }];
    await openPage(page, shop(), { panel: { config: panelConfig('click', { providers }) } });
    await page.locator('[data-pay]').tap();
    await expect(total(page)).toHaveText("259 000 so'm");
    const refused = () => page.evaluate(() => window.Alpine.$data(document.querySelector('.checkout-panel')).renewalTermsRefused);
    await page.locator('.checkout-action').dispatchEvent('click');
    expect(await refused()).toBe(false);
    await paymentHold(page);
    await page.locator('.checkout-action').dispatchEvent('click');
    expect(await refused()).toBe(true);
});
