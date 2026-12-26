import { expect, test } from '@playwright/test';
import { amount, holdEnter, openerOver, openPage, openWindow, ORIGIN, panelConfig, panelMarkup, paymentHold, pressNow, shop, translator } from './support/checkout-window.mjs';

test.use({ viewport: { width: 360, height: 640 }, hasTouch: true, isMobile: true });

const __ = translator('uz');
const total = (page) => page.locator('.checkout-total__value > [x-show="totalKnown"]');
const cardError = (page) => page.locator('#checkout-card-error');
const notice = (page) => page.locator('[data-checkout-notice]');
const connect = (page) => page.getByRole('button', { name: __('billing.card.connect') });
const resend = (page) => page.getByRole('button', { name: 'Yangi kod yuborish' });
const pay = (page, minor) => page.getByRole('button', { name: `${amount(minor)} so'm to'lash` });
const look = (locator) => locator.evaluate((element) => {
    const style = getComputedStyle(element);

    return style.backgroundImage !== 'none' || style.backgroundColor !== 'rgba(0, 0, 0, 0)' ? 'filled' : 'outline';
});

async function typeCard(page, expiry = '1230') {
    await page.locator('#card-number').tap();
    await page.keyboard.type('8600000000000000');
    await page.locator('#card-expiry').tap();
    await page.keyboard.type(expiry);
}

async function reachCode(page) {
    await typeCard(page);
    await connect(page).tap();
    await expect(page.locator('#card-otp')).toBeFocused();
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

    await paymentHold(page);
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
    await paymentHold(page);
    await reachCode(page);

    server.promoTotal = 16004400;
    await pay(page, 16000000).tap();
    await expect(total(page)).toHaveText("160 044 so'm");
    expect(server.charges).toEqual([]);

    await paymentHold(page);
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

    await paymentHold(page);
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
    await paymentHold(page);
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

    await paymentHold(page);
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

        await expect(notice(page).getByText("Javob kelmadi, lekin to'lov o'tgan bo'lishi mumkin.")).toBeVisible();
        const history = notice(page).getByRole('link', { name: "To'lovlar tarixi" });
        await expect(history).toHaveAttribute('href', `${ORIGIN}/uz/payments`);
        await expect(history).toBeFocused();
        await expect(cardError(page)).toBeHidden();
        expect(server.count('checkout/card/verify')).toBe(1);
        await expect(pay(page, 25900000)).toBeHidden();
        await expect(page.locator('#card-number')).toHaveValue('');
        await expect(page.locator('#card-expiry')).toHaveValue('');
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
    await page.clock.install();
    const server = shop();
    server.answers['checkout/card/verify'] = (data, turn) => (turn === 1 ? server.refuse('sms_code', __('billing.errors.card_verify_failed')) : undefined);
    await openPage(page, server);
    await openWindow(page);
    await reachCode(page);
    await pay(page, 25900000).tap();
    await expect(cardError(page)).toHaveText("SMS kod noto'g'ri yoki muddati tugagan.");
    await expect(page.locator('#card-otp')).toBeFocused();

    await page.clock.fastForward(60000);
    await resend(page).tap();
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
    await page.clock.install();
    const server = shop();
    server.answers['checkout/card/request'] = (data, turn) => (turn === 2
        ? { status: 429, body: { message: 'limit', errors: { payment_method: ['Juda ko\'p urinish. 5 daqiqadan keyin'] } } }
        : undefined);
    await openPage(page, server);
    await openWindow(page);
    await reachCode(page);
    await page.clock.fastForward(60000);
    await resend(page).tap();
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
    const link = block.getByRole('link', { name: "Holatini ko'rish" });
    await expect.poll(() => look(link)).toBe('filled');
    await expect.poll(() => look(pay(page, 25900000))).toBe('outline');
    await link.tap();
    await page.waitForURL('**/payments/return/click?intent=7');
});

test('SEC-01 a page restored after a paid card asks for the card and a new code again', async ({ page }) => {
    for (const status of ['paid', 'pending']) {
        const server = shop();
        server.provider = (route) => route.fulfill({ status: 204, body: '' });
        server.answers['checkout/card/verify'] = () => ({ status: 200, body: { status, redirect_url: 'https://my.click.uz/result' } });
        await openPage(page, server);
        await openWindow(page);
        await reachCode(page);
        await pay(page, 25900000).tap();
        await expect.poll(() => page.evaluate(() => window.Alpine.$data(document.querySelector('.checkout-panel')).leaving)).toBe(true);
        await expect(page.locator('button[\\@click="requestCard()"]').first()).toBeDisabled();

        await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
        await expect(connect(page)).toBeEnabled();
        await expect(pay(page, 25900000)).toBeHidden();
        await expect(page.locator('#card-number')).toHaveValue('');
        await expect(page.locator('#card-expiry')).toHaveValue('');
        await expect(page.locator('#card-otp')).toHaveValue('');
        await connect(page).tap();
        await expect(page.locator('#card-number')).toBeFocused();
        expect(await page.evaluate(async () => {
            const panel = window.Alpine.$data(document.querySelector('.checkout-panel'));
            await panel.verifyCard();

            return panel.cardMethodId;
        })).toBeNull();
        expect(server.count('checkout/card/verify')).toBe(1);
        await page.context().unrouteAll({ behavior: 'ignoreErrors' });
    }
});

test('SEC-01 after a lost answer a second charge needs the card and a new code', async ({ page }) => {
    const server = shop();
    server.answers['checkout/card/verify'] = (data, turn) => (turn === 1 ? 'drop' : undefined);
    await openPage(page, server);
    await openWindow(page);
    await reachCode(page);
    await pay(page, 25900000).tap();
    await expect(notice(page)).toBeVisible();
    await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
    await expect(notice(page).getByText("Avval to'lovlar tarixini tekshiring.")).toBeVisible();
    await expect(pay(page, 25900000)).toBeHidden();
    await reachCode(page);
    await expect(page.locator('#card-otp')).toHaveValue('12345');
    expect(server.count('checkout/card/request')).toBe(2);
    expect(server.count('checkout/card/verify')).toBe(1);
});

for (const step of ['checkout/card/request', 'checkout/card/verify']) {
    test(`SEC-02 the card window of another account stops at ${step}`, async ({ page }) => {
        const server = shop();
        await openPage(page, server);
        await openWindow(page);
        step === 'checkout/card/verify' ? await reachCode(page) : await typeCard(page);
        await page.waitForTimeout(400);
        server.account = 'marker-of-b';
        server.token = 'token-of-b';
        await (step === 'checkout/card/verify' ? pay(page, 25900000) : connect(page)).tap();

        await expect(notice(page).getByText('Siz endi boshqa hisobdasiz. Oynani yangilang.')).toBeVisible();
        await expect(notice(page).getByRole('button', { name: 'Oynani yangilash' })).toBeFocused();
        await expect(connect(page)).toBeDisabled();
        await expect(page.locator('#card-number')).toHaveValue('');
        expect(server.refusedAccounts).toEqual([step]);
        expect(server.charges).toEqual([]);
        expect(server.posts.filter((post) => post.key === step).map((post) => post.token)).toEqual(['live-token', 'token-of-b']);
        expect(server.posts.every((post) => post.data.account_marker === 'marker-of-a')).toBe(true);
    });
}

test('SEC-06 a new code waits a minute and the wait survives Back', async ({ page }) => {
    await page.clock.install();
    const server = shop();
    await openPage(page, server);
    await openWindow(page);
    await reachCode(page);
    await expect(resend(page)).toBeDisabled();
    await expect(resend(page)).toContainText(/0:5\d|1:00/);

    await page.getByRole('button', { name: __('billing.card.back') }).tap();
    await page.clock.fastForward(20000);
    await connect(page).tap();
    await expect(page.locator('#card-otp')).toBeFocused();
    await expect(resend(page)).toBeDisabled();
    await expect(resend(page)).toContainText(/0:3\d|0:40/);
    expect(server.count('checkout/card/request')).toBe(1);

    await page.clock.fastForward(41000);
    await expect(resend(page)).toBeEnabled();
    await expect(resend(page).locator('span')).toBeHidden();
    await resend(page).tap();
    await expect(resend(page)).toBeDisabled();
    await expect(resend(page)).toContainText(/0:5\d|1:00/);
    expect(server.count('checkout/card/request')).toBe(2);

    await page.getByRole('button', { name: __('billing.card.back') }).tap();
    await page.locator('#card-number').fill('9860000000000000');
    await connect(page).tap();
    await expect(page.locator('#card-otp')).toBeVisible();
    expect(server.posts.filter((post) => post.key === 'checkout/card/request').at(-1).data.card_number).toBe('9860 0000 0000 0000');

    await page.evaluate(() => {
        const cleared = window.clearInterval;
        window.__cleared = [];
        window.clearInterval = (id) => { window.__cleared.push(id); cleared(id); };
        const root = document.querySelector('.checkout-panel');
        window.__timer = window.Alpine.$data(root).codeWaitTimer;
        window.Alpine.destroyTree(root);
    });
    expect(await page.evaluate(() => window.__timer !== null && window.__cleared.includes(window.__timer))).toBe(true);
});

test('N4 Enter connects the card and confirms the code, never orders', async ({ page }) => {
    const server = shop();
    await openPage(page, server);
    await openWindow(page);
    await page.locator('#card-number').tap();
    await page.keyboard.type('8600');
    await page.keyboard.press('Enter');
    await expect(cardError(page)).toHaveText(__('billing.card.invalid_number'));
    await expect(page.locator('#card-number')).toBeFocused();
    await page.keyboard.type('000000000000');
    await page.keyboard.press('Enter');
    await expect(cardError(page)).toHaveText(__('billing.card.invalid_expiry'));
    expect(server.count('checkout/card/request')).toBe(0);

    await expect(page.locator('#card-expiry')).toBeFocused();
    await page.keyboard.type('1230');
    await page.keyboard.press('Enter');
    await expect(page.locator('#card-otp')).toBeFocused();
    await page.keyboard.type('123');
    await page.keyboard.press('Enter');
    await page.waitForTimeout(200);
    expect(server.count('checkout/card/verify')).toBe(0);

    await page.keyboard.type('45');
    await page.keyboard.press('Enter');
    await expect.poll(() => server.charges).toEqual([25900000]);
    expect(server.count('checkout')).toBe(0);
    expect(server.count('checkout/card/request')).toBe(1);
});

test('N4 the hidden form of the card way is never sent as an order', async ({ page }) => {
    const server = shop();
    await openPage(page, server);
    await openWindow(page);
    await expect(connect(page)).toBeEnabled();
    await page.evaluate(() => document.querySelector('.checkout-order').requestSubmit());
    await page.waitForTimeout(300);
    expect(server.count('checkout')).toBe(0);
});

test('N5 the card cannot be edited while its code is asked for', async ({ page }) => {
    const server = shop();
    let release;
    server.answers['checkout/card/request'] = () => new Promise((resolve) => { release = resolve; });
    await openPage(page, server);
    await openWindow(page);
    await typeCard(page);
    await connect(page).tap();
    await expect.poll(() => server.count('checkout/card/request')).toBe(1);

    for (const [field, value] of [['#card-number', '8600 0000 0000 0000'], ['#card-expiry', '12/30']]) {
        await page.locator(field).focus();
        await page.keyboard.press('End');
        await page.keyboard.press('Backspace');
        await page.keyboard.type('9');
        await expect(page.locator(field)).toHaveValue(value);
    }

    release(server.refuse('card_number', 'x'));
    await expect(page.locator('#card-number')).toBeFocused();
    await expect(page.locator('#card-number')).toBeEditable();
    await expect(page.locator('#card-expiry')).toBeEditable();
});

const codeButton = (page) => page.locator('[x-ref=codeButton]');

test('UI-02 a card request without an answer gives the focus back to its button', async ({ page }) => {
    const server = shop();
    server.answers['checkout/card/request'] = () => 'drop';
    await openPage(page, server);
    await openWindow(page);
    await typeCard(page);
    await connect(page).tap();
    await expect(cardError(page)).toBeVisible();
    await expect(connect(page)).toBeEnabled();
    await expect(connect(page)).toBeFocused();
});

test('UI-02 a changed amount leaves the focus on the confirmation and Back leads to the card number', async ({ page }) => {
    const server = shop();
    await openPage(page, server);
    await openWindow(page);
    await reachCode(page);
    server.total = 18900000;
    await pay(page, 25900000).tap();
    await expect(pay(page, 18900000)).toBeEnabled();
    await expect(codeButton(page)).toBeFocused();
    expect(server.charges).toEqual([]);

    await page.getByRole('button', { name: __('billing.card.back'), exact: true }).tap();
    await expect(page.locator('#card-number')).toBeFocused();
});

test('UI-04 the payment history leads while a charge is unknown', async ({ page }) => {
    const server = shop();
    server.answers['checkout/card/verify'] = () => 'drop';
    await openPage(page, server);
    await openWindow(page);
    await expect.poll(() => look(connect(page))).toBe('filled');
    await reachCode(page);
    await codeButton(page).tap();
    const history = notice(page).getByRole('link', { name: __('billing.history_title') });
    await expect(history).toBeFocused();
    expect(await look(history)).toBe('filled');
    await expect.poll(() => look(connect(page))).toBe('outline');
});

for (const [where, focus] of Object.entries({ 'the confirm button': '[x-ref=codeButton]', 'the code field': '#card-otp' })) {
    test(`NEW-01 Enter held on ${where} never confirms an amount that changed meanwhile`, async ({ page }) => {
        const server = shop();
        await openPage(page, server);
        await openWindow(page);
        await reachCode(page);
        server.total = 18900000;
        await page.locator(focus).focus();
        await holdEnter(page);

        await expect(total(page)).toHaveText("189 000 so'm");
        expect(server.count('checkout/card/verify')).toBe(1);
        expect(server.charges).toEqual([]);

        await page.keyboard.press('Enter');
        await expect.poll(() => server.charges).toEqual([18900000]);
    });
}

test('NEW-01 a double click on confirm never pays an amount that changed between its clicks', async ({ page }) => {
    const server = shop();
    await openPage(page, server);
    await openWindow(page);
    await reachCode(page);
    server.total = 18900000;
    await codeButton(page).click();
    await expect(pay(page, 18900000)).toBeVisible();
    await expect(pay(page, 18900000)).toHaveAttribute('aria-disabled', 'true');
    await pressNow(codeButton(page));
    await page.waitForTimeout(200);
    expect(server.count('checkout/card/verify')).toBe(1);
    await expect(codeButton(page)).toBeFocused();

    await paymentHold(page);
    await codeButton(page).click();
    await page.waitForURL('**/payments/return/**');
    expect(server.charges).toEqual([18900000]);
});

test('NEW-01 a promo that changes the total holds the card request too', async ({ page }) => {
    const server = shop();
    await openPage(page, server);
    await openWindow(page);
    await typeCard(page);
    await typePromo(page);
    await page.locator('.checkout-promo__apply').tap();
    await expect(total(page)).toHaveText("181 300 so'm");
    await pressNow(connect(page));
    await page.waitForTimeout(200);
    expect(server.count('checkout/card/request')).toBe(0);

    await paymentHold(page);
    await connect(page).click();
    await expect.poll(() => server.count('checkout/card/request')).toBe(1);
});

test('NEW-01 a second Enter after restarting the price charges nothing', async ({ page }) => {
    const server = shop();
    server.terms = { campaign_lapsed: true };
    server.answers['checkout/hold/restart'] = () => {
        server.terms = {};
        server.total = 18900000;
    };
    await openPage(page, server);
    await openWindow(page);
    await reachCode(page);
    await page.locator('.checkout-campaign__restart').focus();
    await page.keyboard.press('Enter');
    await page.waitForTimeout(400);
    await expect(total(page)).toHaveText("189 000 so'm");
    await expect(page.locator('input[type=radio][value=click_card]')).toBeFocused();
    await page.keyboard.press('Enter');
    await paymentHold(page);
    await page.keyboard.press('Enter');
    await page.waitForTimeout(300);
    expect(server.count('checkout/card/verify')).toBe(0);
    expect(server.count('checkout')).toBe(0);
    expect(server.charges).toEqual([]);
});

test('NEW-03 a refused promo leaves the card number to the buyer who types it', async ({ page }) => {
    const server = shop();
    let release;
    server.answers['checkout/promo'] = () => new Promise((resolve) => { release = resolve; });
    await openPage(page, server);
    await openWindow(page);
    await typePromo(page, 'NOSUCH1');
    await page.locator('.checkout-promo__apply').tap();
    await expect.poll(() => server.count('checkout/promo')).toBe(1);
    await page.locator('#card-number').tap();
    await page.keyboard.type('86001234');
    release(server.refuse('promo_code', __('billing.errors.promo_invalid')));
    await expect(page.locator('#checkout-promo-msg')).toHaveText("Promokod noto'g'ri.");
    await page.waitForTimeout(100);
    await page.keyboard.type('56789012');
    await expect(page.locator('#card-number')).toHaveValue('8600 1234 5678 9012');
    await expect(page.locator('#checkout-promo')).toHaveValue('NOSUCH1');
});

test('NEW-03 a refused promo leads back to its field from its own button', async ({ page }) => {
    await openPage(page, shop());
    await openWindow(page);
    await typePromo(page, 'NOSUCH1');
    await page.locator('.checkout-promo__apply').tap();
    await expect(page.locator('#checkout-promo-msg')).toHaveText("Promokod noto'g'ri.");
    await expect(page.locator('#checkout-promo')).toBeFocused();
});

test('NEW-03 a promo that is too short leads back to its field', async ({ page }) => {
    await openPage(page, shop());
    await openWindow(page);
    await typePromo(page, 'ABC');
    await page.locator('.checkout-promo__apply').tap();
    await expect(page.locator('#checkout-promo-msg')).toHaveText(__('billing.errors.promo_length'));
    await expect(page.locator('#checkout-promo')).toBeFocused();
});

for (const [how, open] of Object.entries({
    click: (page, [x, y]) => page.mouse.click(x, y),
    tap: (page, [x, y]) => page.touchscreen.tap(x, y),
})) {
    for (const minor of [25900000, 18900000]) test(`REG-01 a double ${how} on the opener charges nothing with a typed code left behind: ${minor}`, async ({ page }) => {
        const server = shop();
        await page.setViewportSize({ width: 1280, height: 1600 });
        await openPage(page, server);
        await openWindow(page);
        await reachCode(page);
        const point = await openerOver(page, codeButton(page));
        await page.getByRole('dialog').getByRole('button', { name: 'close' }).tap();
        await expect(page.getByRole('dialog')).toBeHidden();

        server.total = minor;
        await open(page, point);
        await expect(pay(page, minor)).toBeVisible();
        await open(page, point);
        await page.waitForTimeout(200);
        expect(server.count('checkout/card/verify')).toBe(0);

        await paymentHold(page);
        await open(page, point);
        await expect.poll(() => server.charges).toEqual([minor]);
    });
}

for (const minor of [25900000, 18900000]) test(`REG-01 a second Enter after opening charges nothing with a typed code left behind: ${minor}`, async ({ page }) => {
    const server = shop();
    await openPage(page, server);
    await openWindow(page);
    await reachCode(page);
    await page.getByRole('dialog').getByRole('button', { name: 'close' }).tap();
    await expect(page.getByRole('dialog')).toBeHidden();
    server.total = minor;
    await page.locator('[data-pay]').focus();
    await page.keyboard.press('Enter');
    await expect(pay(page, minor)).toBeVisible();
    for (const place of ['#card-otp', '[x-ref=codeButton]']) {
        await page.locator(place).focus();
        await page.keyboard.press('Enter');
    }
    await page.waitForTimeout(200);
    expect(server.count('checkout/card/verify')).toBe(0);

    await paymentHold(page);
    await page.keyboard.press('Enter');
    await expect.poll(() => server.charges).toEqual([minor]);
});

const waits = (locator) => locator.evaluate((element) => {
    const style = getComputedStyle(element);
    const box = element.getBoundingClientRect();

    return { said: element.getAttribute('aria-disabled'), background: style.backgroundImage + style.backgroundColor, box: [box.width, box.height], text: element.innerText };
});

for (const [name, button, arrive] of [
    ['connect', connect, typeCard],
    ['confirm', codeButton, reachCode],
]) {
    test(`REG-03 the ${name} button shows and says that it waits and keeps the focus and its size`, async ({ page }) => {
        await openPage(page, shop());
        await openWindow(page);
        await arrive(page);
        await button(page).focus();
        await page.waitForTimeout(300);
        const ready = await waits(button(page));
        expect(ready.said).toBe(null);

        await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
        await page.waitForTimeout(300);
        const waiting = await waits(button(page));
        expect(waiting).toEqual({ ...ready, said: 'true', background: waiting.background });
        expect(waiting.background).not.toBe(ready.background);
        await expect(button(page)).toBeFocused();

        await paymentHold(page);
        await page.waitForTimeout(300);
        expect(await waits(button(page))).toEqual(ready);
        await expect(button(page)).toBeFocused();
    });
}

test('REG-01 a double press on Back stays at the card and asks for no code', async ({ page }) => {
    const server = shop();
    await openPage(page, server);
    await openWindow(page);
    await reachCode(page);
    const back = page.getByRole('button', { name: __('billing.card.back'), exact: true });
    await back.scrollIntoViewIfNeeded();
    const box = await back.boundingBox();
    const press = () => page.touchscreen.tap(box.x + box.width / 2, box.y + box.height / 2);
    await press();
    await expect(connect(page)).toBeVisible();
    expect(await page.evaluate(([x, y]) => document.elementFromPoint(x, y).closest('button')?.getAttribute('x-ref'), [box.x + box.width / 2, box.y + box.height / 2])).toBe('cardButton');
    await press();
    await page.waitForTimeout(200);
    await expect(page.locator('#card-otp')).toBeHidden();
    expect(server.count('checkout/card/request')).toBe(1);

    await paymentHold(page);
    await connect(page).tap();
    await expect(page.locator('#card-otp')).toBeFocused();
});

const painted = async (page, locator, dark) => {
    await page.evaluate((on) => document.documentElement.classList.toggle('dark', on), dark);

    return locator.evaluate((element) => {
        const style = getComputedStyle(element);

        return `${style.backgroundImage} ${style.backgroundColor} ${style.color}`;
    });
};

for (const [name, provider, openCharge, find] of [
    ['confirm', 'click_card', null, codeButton],
    ['send a new code', 'click_card', null, resend],
    ['pay', 'click', null, (page) => page.locator('.checkout-primary-button--pay')],
    ['pay under a notice', 'click', { summary: 'x', url: `${ORIGIN}/x` }, (page) => page.locator('.checkout-primary-button--pay')],
    ['connect under a notice', 'click_card', { summary: 'x', url: `${ORIGIN}/x` }, connect],
]) {
    test(`HOLD-05 ${name} looks waiting in light and dark, also under the pointer`, async ({ page }) => {
        const server = shop();
        await page.setViewportSize({ width: 1280, height: 1600 });
        await openPage(page, server, { panel: { config: panelConfig(provider), openCharge } });
        await openWindow(page);
        if (provider === 'click_card' && !openCharge) {
            await reachCode(page);
            await page.evaluate(() => {
                const panel = window.Alpine.$data(document.querySelector('.checkout-panel'));
                panel.stopCodeWait();
                panel.codeWaitSeconds = 0;
            });
        }
        await paymentHold(page);
        await page.addStyleTag({ content: '* { transition: none !important; }' });
        const button = find(page);
        await expect(button).toBeEnabled();
        const looks = {};
        for (const pointer of ['away', 'over']) {
            if (pointer === 'over') await button.hover();
            else await page.mouse.move(0, 0);
            for (const dark of [false, true]) looks[`ready ${pointer} ${dark}`] = await painted(page, button, dark);
            await page.evaluate(() => {
                const panel = window.Alpine.$data(document.querySelector('.checkout-panel'));
                panel.holdTurn += 1;
                panel.paymentHeld = true;
            });
            await expect(button).toHaveAttribute('aria-disabled', 'true');
            for (const dark of [false, true]) looks[`waiting ${pointer} ${dark}`] = await painted(page, button, dark);
            await page.evaluate(() => { window.Alpine.$data(document.querySelector('.checkout-panel')).paymentHeld = false; });
        }
        const grey = await page.evaluate(() => Object.fromEntries([false, true].map((dark) => {
            document.documentElement.classList.toggle('dark', dark);
            const sample = document.body.appendChild(document.createElement('button'));
            sample.className = 'checkout-primary-button';
            sample.disabled = true;
            sample.style.transition = 'none';
            const style = getComputedStyle(sample);
            const look = `${style.backgroundImage} ${style.backgroundColor} ${style.color}`;
            sample.remove();

            return [dark, look];
        })));
        expect(grey.true).not.toBe(grey.false);
        for (const dark of [false, true]) {
            for (const pointer of ['away', 'over']) {
                expect(looks[`waiting ${pointer} ${dark}`]).toBe(grey[dark]);
                expect(looks[`ready ${pointer} ${dark}`]).not.toBe(grey[dark]);
            }
        }
    });
}

test('HOLD-02 a clock put back never lengthens the wait for a new code', async ({ page }) => {
    await openPage(page, shop());
    await openWindow(page);
    await reachCode(page);
    await page.evaluate(() => {
        const real = Date.now.bind(Date);
        Date.now = () => real() - 86400000;
    });
    await page.waitForTimeout(2200);
    const left = await page.evaluate(() => window.Alpine.$data(document.querySelector('.checkout-panel')).codeWaitSeconds);
    expect(left).toBeGreaterThan(50);
    expect(left).toBeLessThan(60);
});
