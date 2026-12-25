import { expect, test } from '@playwright/test';
import { amount, openPage, openWindow, ORIGIN, panelConfig, panelMarkup, shop, translator } from './support/checkout-window.mjs';

test.use({ viewport: { width: 360, height: 640 }, hasTouch: true, isMobile: true });

const __ = translator('uz');
const total = (page) => page.locator('.checkout-total__value > [x-show="totalKnown"]');
const cardError = (page) => page.locator('#checkout-card-error');
const notice = (page) => page.locator('[data-checkout-notice]');
const connect = (page) => page.getByRole('button', { name: __('billing.card.connect') });
const pay = (page, minor) => page.getByRole('button', { name: `${amount(minor)} so'm to'lash` });

async function typeCard(page, expiry = '1230') {
    await page.locator('#card-number').tap();
    await page.keyboard.type('8600000000000000');
    await page.locator('#card-expiry').tap();
    await page.keyboard.type(expiry);
}

async function reachCode(page) {
    await typeCard(page);
    await connect(page).tap();
    await expect(page.locator('#card-otp')).toBeVisible();
    await page.keyboard.type('12345');
}

async function typePromo(page, code = 'PHONE30') {
    await page.locator('.checkout-promo__toggle').tap();
    await page.locator('#checkout-promo').tap();
    await page.keyboard.type(code);
}

test('F2 an upgrade buyer whose hour passed pays the new total on the next press', async ({ page }) => {
    const server = shop();
    server.total = 16829200;
    await openPage(page, server);
    await openWindow(page);
    await reachCode(page);
    await expect(total(page)).toHaveText("168 292 so'm");

    server.total = 16833600;
    await pay(page, 16829200).tap();

    await expect(cardError(page)).toContainText('Buyurtma summasi o\'zgardi. Yangi summa: 168 336');
    await expect(cardError(page)).toBeInViewport({ ratio: 1 });
    await expect(pay(page, 16833600)).toBeInViewport({ ratio: 1 });
    await expect(total(page)).toHaveText("168 336 so'm");
    expect(server.charges).toEqual([]);
    expect(server.count('checkout/card/request')).toBe(1);

    await pay(page, 16833600).tap();
    await page.waitForURL('**/payments/return/**');
    expect(server.charges).toEqual([16833600]);
    expect(server.count('checkout/card/request')).toBe(1);
});

test('F2 an applied promo is priced again when the hour passes', async ({ page }) => {
    const server = shop();
    server.promoTotal = 16000000;
    await openPage(page, server);
    await openWindow(page);
    await typePromo(page);
    await page.locator('.checkout-promo__apply').tap();
    await expect(total(page)).toHaveText("160 000 so'm");
    await reachCode(page);

    server.promoTotal = 16004400;
    await pay(page, 16000000).tap();
    await expect(total(page)).toHaveText("160 044 so'm");
    expect(server.charges).toEqual([]);

    await pay(page, 16004400).tap();
    await page.waitForURL('**/payments/return/**');
    expect(server.charges).toEqual([16004400]);
});

test('F2 a discount the server ended before the clock leaves the screen and the next press is taken', async ({ page }) => {
    const server = shop();
    server.total = 18900000;
    server.terms = { proration_credit_minor: 0, campaign_discount_minor: 7000000, campaign_percent: 27, campaign_hold_expires_at: new Date(Date.now() + 600000).toISOString() };
    await openPage(page, server);
    await openWindow(page);
    await reachCode(page);
    await expect(total(page)).toHaveText("189 000 so'm");

    server.total = 25900000;
    server.terms = { proration_credit_minor: 0, campaign_lapsed: true };
    await pay(page, 18900000).tap();
    await expect(total(page)).toHaveText("259 000 so'm");
    await expect(page.locator('.checkout-campaign__lapsed').first()).toBeVisible();
    expect(server.charges).toEqual([]);

    await pay(page, 25900000).tap();
    await page.waitForURL('**/payments/return/**');
    expect(server.charges).toEqual([25900000]);
});

test('F2 a promo typed on the card way is checked before the code is asked for', async ({ page }) => {
    const server = shop();
    await openPage(page, server);
    await openWindow(page);
    await typePromo(page);
    await reachCode(page);

    expect(server.posts.map((post) => post.key).filter((key) => /promo|card/.test(key))).toEqual(['checkout/promo', 'checkout/card/request']);
    await expect(total(page)).toHaveText("181 300 so'm");
    await pay(page, 18130000).tap();
    await page.waitForURL('**/payments/return/**');
    expect(server.charges).toEqual([18130000]);
});

test('F2 a promo typed in the code step changes the total without a charge', async ({ page }) => {
    const server = shop();
    await openPage(page, server);
    await openWindow(page);
    await reachCode(page);
    await typePromo(page);

    await pay(page, 25900000).tap();
    await expect(cardError(page)).toContainText("Yangi summa: 181 300 so'm");
    await expect(cardError(page)).toBeInViewport({ ratio: 1 });
    await expect(total(page)).toHaveText("181 300 so'm");
    expect(server.count('checkout/card/verify')).toBe(0);

    await pay(page, 18130000).tap();
    await page.waitForURL('**/payments/return/**');
    expect(server.charges).toEqual([18130000]);
});

test('F2 a refused promo stops the card request and says why', async ({ page }) => {
    const server = shop();
    await openPage(page, server);
    await openWindow(page);
    await typePromo(page, 'NOSUCH1');
    await typeCard(page);
    await connect(page).tap();

    await expect(page.locator('#checkout-promo-msg')).toHaveText("Promokod noto'g'ri.");
    await expect(page.locator('#checkout-promo')).toBeFocused();
    expect(server.count('checkout/card/request')).toBe(0);
    await expect(connect(page)).toBeEnabled();
});

test('F4 a confirmation without an answer points to the history before a second press', async ({ page }) => {
    for (const answer of ['drop', { status: 502, body: { message: 'Bad Gateway' } }]) {
        const server = shop();
        server.answers['checkout/card/verify'] = () => answer;
        await openPage(page, server);
        await openWindow(page);
        await reachCode(page);
        await pay(page, 25900000).tap();

        await expect(notice(page)).toContainText("Javob kelmadi, lekin to'lov o'tgan bo'lishi mumkin.");
        const history = notice(page).getByRole('link', { name: "To'lovlar tarixi" });
        await expect(history).toHaveAttribute('href', `${ORIGIN}/uz/payments`);
        await expect(history).toBeFocused();
        await expect(cardError(page)).toBeHidden();
        expect(server.count('checkout/card/verify')).toBe(1);
        await expect(pay(page, 25900000)).toBeEnabled();
        await page.context().unrouteAll({ behavior: 'ignoreErrors' });
    }
});

test('F4 a card request without an answer speaks the language of the page', async ({ page }) => {
    const server = shop({ locale: 'ru' });
    server.answers['checkout/card/request'] = () => 'drop';
    await openPage(page, server, { locale: 'ru' });
    await openWindow(page);
    await typeCard(page);
    await page.getByRole('button', { name: translator('ru')('billing.card.connect') }).tap();

    await expect(cardError(page)).toHaveText('Ответ не пришёл. Проверьте интернет и попробуйте снова.');
});

test('F6 a dead token is replaced and the card is confirmed once', async ({ page }) => {
    const server = shop();
    await openPage(page, server);
    await openWindow(page);
    await reachCode(page);

    server.token = 'fresh-token';
    await pay(page, 25900000).tap();
    await page.waitForURL('**/payments/return/**');
    expect(server.posts.filter((post) => post.key === 'checkout/card/verify').map((post) => post.token)).toEqual(['live-token', 'fresh-token']);
    expect(server.charges).toEqual([25900000]);
});

test('F6 a refusal that is not a dead token is never repeated', async ({ page }) => {
    const server = shop();
    server.answers['checkout/card/verify'] = () => server.refuse('payment_method', 'refused');
    await openPage(page, server);
    await openWindow(page);
    await reachCode(page);
    await pay(page, 25900000).tap();
    await expect(cardError(page)).toHaveText('refused');
    expect(server.count('checkout/card/verify')).toBe(1);
});

test('F13 a new code is asked for in the code step and the old one is cleared', async ({ page }) => {
    const server = shop();
    server.answers['checkout/card/verify'] = (data, turn) => (turn === 1 ? server.refuse('sms_code', __('billing.errors.card_verify_failed')) : undefined);
    await openPage(page, server);
    await openWindow(page);
    await reachCode(page);
    await pay(page, 25900000).tap();
    await expect(cardError(page)).toHaveText("SMS kod noto'g'ri yoki muddati tugagan.");
    await expect(page.locator('#card-otp')).toBeFocused();

    await page.getByRole('button', { name: 'Kodni qayta yuborish' }).tap();
    await expect(page.getByText('Yangi SMS kod yuborildi. Faqat yangi kodni kiriting.')).toBeVisible();
    await expect(page.locator('#card-otp')).toHaveValue('');
    await expect(page.locator('#card-otp')).toBeFocused();
    await expect(cardError(page)).toBeHidden();

    const asked = server.posts.filter((post) => post.key === 'checkout/card/request');
    expect(asked).toHaveLength(2);
    expect(asked[1].data).toEqual(asked[0].data);

    const second = server.posts.length;
    await page.keyboard.type('54321');
    await pay(page, 25900000).tap();
    await page.waitForURL('**/payments/return/**');
    expect(server.posts.at(-1).data.method_id).toBe(second);
});

test('F13 the server limit on new codes is shown and the code step stays', async ({ page }) => {
    const server = shop();
    server.answers['checkout/card/request'] = (data, turn) => (turn === 2
        ? { status: 429, body: { message: 'limit', errors: { payment_method: ['Juda ko\'p urinish. 5 daqiqadan keyin'] } } }
        : undefined);
    await openPage(page, server);
    await openWindow(page);
    await reachCode(page);
    await page.getByRole('button', { name: 'Kodni qayta yuborish' }).tap();
    await expect(cardError(page)).toHaveText("Juda ko'p urinish. 5 daqiqadan keyin");
    await expect(page.locator('#card-otp')).toBeVisible();
    await expect(page.locator('#card-otp')).toHaveValue('');
});

test('F13 Back clears the old code and the old error', async ({ page }) => {
    const server = shop();
    server.answers['checkout/card/verify'] = () => server.refuse('sms_code', __('billing.errors.card_verify_failed'));
    await openPage(page, server);
    await openWindow(page);
    await reachCode(page);
    await pay(page, 25900000).tap();
    await expect(cardError(page)).toBeVisible();

    await page.getByRole('button', { name: __('billing.card.back') }).tap();
    await expect(page.locator('#card-number')).toHaveValue('8600 0000 0000 0000');
    await expect(cardError(page)).toBeHidden();
    await connect(page).tap();
    await expect(page.locator('#card-otp')).toHaveValue('');
});

test('F21 focus follows the code field and the field a refusal names', async ({ page }) => {
    const server = shop();
    server.answers['checkout/card/request'] = (data, turn) => (turn === 1 ? server.refuse('expire_date', __('billing.card.expired')) : undefined);
    await openPage(page, server);
    await openWindow(page);

    await connect(page).tap();
    await expect(page.locator('#card-number')).toBeFocused();
    await typeCard(page, '12');
    await connect(page).tap();
    await expect(page.locator('#card-expiry')).toBeFocused();
    expect(server.count('checkout/card/request')).toBe(0);

    await page.keyboard.type('30');
    await connect(page).tap();
    await expect(cardError(page)).toContainText('Kartaning muddati tugagan.');
    await expect(page.locator('#card-expiry')).toBeFocused();

    await connect(page).tap();
    await expect(page.locator('#card-otp')).toBeFocused();
});

test('F24 a four-digit year is read as its last two digits', async ({ page }) => {
    const server = shop();
    await openPage(page, server);
    await openWindow(page);
    const expiry = page.locator('#card-expiry');

    for (const [typed, shown] of [['12/2030', '12/30'], ['122030', '12/30'], ['1230', '12/30'], ['12/305', '12/30'], ['12', '12']]) {
        await expiry.fill('');
        await expiry.tap();
        await page.keyboard.type(typed);
        await expect(expiry).toHaveValue(shown);
    }

    await expiry.evaluate((field) => {
        field.focus();
        field.select();
        document.execCommand('insertText', false, '12/2030');
    });
    await expect(expiry).toHaveValue('12/30');
});

test('a panel with the notice of an open charge keeps the pay button', async ({ page }) => {
    const server = shop();
    server.panel = () => panelMarkup({ config: panelConfig('click'), openCharge: { summary: "PREMIUM · 96 000 so'm · Click", url: `${ORIGIN}/uz/payments/return/click?intent=7` } });
    await openPage(page, server);
    await openWindow(page);

    const block = page.locator('.checkout-pending', { hasText: "To'lov tekshirilmoqda" });
    await expect(block).toContainText("PREMIUM · 96 000 so'm · Click");
    await expect(pay(page, 25900000)).toBeEnabled();
    await block.getByRole('link', { name: "Holatini ko'rish" }).tap();
    await page.waitForURL('**/payments/return/click?intent=7');
});
