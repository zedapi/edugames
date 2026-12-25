import { expect, test } from '@playwright/test';
import { amount, openPage, openWindow, ORIGIN, panelConfig, panelMarkup, shop, translator } from './support/checkout-window.mjs';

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
    await payButton(page).tap();
    await expect(payButton(page)).toContainText(amount(18134400));
    expect(server.orders).toEqual([]);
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

test('SEC-02 an order of another account is not sent again and the window is loaded afresh', async ({ page }) => {
    const server = shop({ locale: 'ru' });
    server.provider = stay;
    server.panel = (url, turn) => panelMarkup({ locale: 'ru', token: turn === 1 ? 'live-token' : 'token-of-b', config: panelConfig('click', { accountMarker: turn === 1 ? 'marker-of-a' : 'marker-of-b' }) });
    await openPage(page, server, { locale: 'ru' });
    await openWindow(page);
    await page.waitForTimeout(400);
    const sent = server.posts.length;
    server.account = 'marker-of-b';
    server.token = 'token-of-b';
    await payButton(page).tap();

    await expect(notice(page).getByText('Вы вошли в другой аккаунт. Откройте окно заново.')).toBeVisible();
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

test('SEC-02 closing and opening the window of another account loads it afresh', async ({ page }) => {
    const server = shop();
    server.panel = (url, turn) => panelMarkup({ config: panelConfig('click', { accountMarker: turn === 1 ? 'marker-of-a' : 'marker-of-b' }) });
    await openPage(page, server);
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
