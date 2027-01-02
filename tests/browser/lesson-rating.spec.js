import { readFileSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { ROOT, read } from './support/play-page.mjs';

const ORIGIN = 'https://lesson-rating-harness.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css' };
const LESSON = '00000000-0000-4000-8000-000000000001';
const FAILED = "Baho yuborilmadi. Yozganingiz saqlanib turibdi, yana bir bor urinib ko'ring.";
const THANKS = 'Rahmat, bahoyingiz saqlandi.';

const html = (inside) => `<!doctype html><html lang="uz"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="old-token">
<link rel="stylesheet" href="/resources/css/lessons-rating.css"><link rel="stylesheet" href="/resources/css/lessons/scenes.css">
<style>body{margin:0;background:#0a0d14}main{min-height:100vh;color:#fff}button{font:inherit}</style>
</head><body>
<main tabindex="-1" data-lesson-event="/uz/lessons/sinov-darsi/event"><a href="#before">Chiqish</a>
<button type="button" id="full">To'liq ekran</button><button type="button" id="next">Tugatish</button>${inside ? read('tests/browser/support/lesson-rating.fixture.html') : ''}</main>
${inside ? '' : read('tests/browser/support/lesson-rating.fixture.html')}
<script type="module">
import { offerRating } from '/resources/js/lessons/rating.js';
import { count } from '/resources/js/lessons/counters.js';
window.count = count;
window.ends = [];
window.underneath = [];
const deck = document.querySelector('main');
const finish = () => offerRating(document).then((opened) => window.ends.push(opened));
document.querySelector('#next').addEventListener('click', finish);
document.querySelector('#full').addEventListener('click', () => deck.requestFullscreen());
deck.addEventListener('click', () => window.underneath.push('click'));
document.addEventListener('keydown', (event) => {
    window.underneath.push(event.key);
    if ([' ', 'ArrowRight'].includes(event.key) && event.target === deck && !event.repeat) { event.preventDefault(); finish(); }
});
window.ready = true;
</script></body></html>`;

const pageErrors = [];

test.beforeEach(({ page }) => {
    pageErrors.length = 0;
    page.on('pageerror', (error) => pageErrors.push(error.message));
});

test.afterEach(() => {
    expect(pageErrors).toEqual([]);
});

async function open(page, { answers = [], events = [], inside = true, token = 'new-token', size = [1366, 768] } = {}) {
    const calls = [];
    await page.setViewportSize({ width: size[0], height: size[1] });
    await page.context().route('**/*', async (route) => {
        const request = route.request();
        const url = new URL(request.url());

        if (url.origin !== ORIGIN) {
            return route.abort();
        }

        if (url.pathname === '/') {
            return route.fulfill({ contentType: 'text/html', body: html(inside) });
        }

        if (url.pathname === '/session-token') {
            return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ token }) });
        }

        if (request.method() === 'POST') {
            calls.push({ path: url.pathname, body: request.postDataJSON(), token: request.headers()['x-csrf-token'] });
            const answer = (url.pathname.endsWith('/event') ? events : answers).shift() ?? { status: 200 };

            if (answer.held) {
                await answer.held;
            }

            return answer.status === 0
                ? route.abort()
                : route.fulfill({ status: answer.status, contentType: 'application/json', body: JSON.stringify(answer.body ?? {}) });
        }

        return url.pathname.startsWith('/resources/')
            ? route.fulfill({ contentType: TYPES[path.extname(url.pathname)], body: readFileSync(path.join(ROOT, url.pathname)) })
            : route.fulfill({ status: 404, body: '' });
    });
    await page.goto(`${ORIGIN}/`);
    await page.waitForFunction(() => window.ready);

    return calls;
}

const shell = (page) => page.locator('[data-lesson-rating]');
const dialog = (page) => page.getByRole('dialog', { name: "Dars sizga ma'qul bo'ldimi?" });
const star = (page, number) => page.getByRole('button', { name: `${number} yulduz` });
const send = (page) => page.getByRole('button', { name: 'Baho berish' });
const word = (page) => page.locator('[data-rating-word]');
const lit = (page) => page.locator('.lesson-rating__stars .is-on').count();
const settle = (page) => page.waitForTimeout(300);
const ends = (page) => page.evaluate(() => window.ends);

async function finish(page) {
    await page.locator('#next').click();
    await expect(dialog(page)).toBeVisible();
    await settle(page);
}

test('a press on a star and a comment are sent once, and the thanks close the window', async ({ page }) => {
    const calls = await open(page);
    await finish(page);
    await expect(send(page)).toBeHidden();
    await expect(page.getByLabel('Izoh')).toBeHidden();
    await star(page, 4).click();
    expect(await lit(page)).toBe(4);
    await expect(word(page)).toHaveText('Yaxshi');
    await expect(star(page, 4)).toHaveAttribute('aria-pressed', 'true');
    await star(page, 2).click();
    expect(await lit(page)).toBe(2);
    await expect(word(page)).toHaveText('Unchalik emas');
    await expect(star(page, 4)).toHaveAttribute('aria-pressed', 'false');
    await page.getByLabel('Izoh').fill('Bolalarga yoqdi <b>');
    await page.screenshot({ path: test.info().outputPath('rating-1366.png') });
    await send(page).dblclick();

    await expect(page.getByRole('status')).toHaveText(THANKS);
    await expect(page.getByRole('button', { name: 'Yopish' })).toBeFocused();
    await expect(send(page)).toBeHidden();
    await expect(page.locator('[data-rating-cross]')).toBeHidden();
    expect(await lit(page)).toBe(2);
    expect(calls).toEqual([{ path: '/uz/lessons/sinov-darsi/rating', body: { stars: 2, comment: 'Bolalarga yoqdi <b>' }, token: 'old-token' }]);
    expect(await ends(page)).toEqual([]);

    await settle(page);
    await page.getByRole('button', { name: 'Yopish' }).click();
    await expect(shell(page)).toBeHidden();
    await expect(page.locator('#next')).toBeFocused();
    expect(await ends(page)).toEqual([true]);
    expect(await page.evaluate(() => window.underneath)).toEqual(['click']);
});

test('the keyboard alone chooses, writes and sends, and never leaves the window', async ({ page }) => {
    const calls = await open(page);
    await page.locator('#next').focus();
    await page.keyboard.press('Enter');
    await expect(star(page, 1)).toBeFocused();
    await settle(page);

    await page.keyboard.press('Shift+Tab');
    await expect(page.getByRole('button', { name: 'Yopish' })).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(star(page, 1)).toBeFocused();
    await page.keyboard.press('Tab');
    await page.keyboard.press('Tab');
    await page.keyboard.press('Space');
    expect(await lit(page)).toBe(3);
    await page.keyboard.press('Tab');
    await page.keyboard.press('Tab');
    await page.keyboard.press('Tab');
    await expect(page.getByLabel('Izoh')).toBeFocused();
    await page.keyboard.type('Juda foydali');
    await page.keyboard.press('ArrowRight');
    await page.keyboard.press('Tab');
    await expect(send(page)).toBeFocused();
    await page.keyboard.press('Enter');

    await expect(page.getByRole('status')).toHaveText(THANKS);
    expect(calls.map((call) => call.body)).toEqual([{ stars: 3, comment: 'Juda foydali' }]);
    expect(await page.evaluate(() => window.underneath)).toEqual(['Enter', 'click']);
});

test('a held key and a second press of the same hand choose nothing', async ({ page }) => {
    await open(page);
    await page.locator('#next').focus();
    await page.keyboard.down('Enter');
    await expect(star(page, 1)).toBeFocused();
    await settle(page);
    await page.keyboard.down('Enter');
    await page.keyboard.down('Enter');
    await page.keyboard.up('Enter');
    expect(await lit(page)).toBe(0);

    await page.evaluate(() => localStorage.clear());
    await page.reload();
    await page.waitForFunction(() => window.ready);
    await page.locator('main').focus();
    await page.keyboard.down('Space');
    await expect(star(page, 1)).toBeFocused();
    await settle(page);
    await page.keyboard.down('Space');
    await page.keyboard.up('Space');
    expect(await lit(page)).toBe(0);

    await page.evaluate(() => localStorage.clear());
    await page.reload();
    await page.waitForFunction(() => window.ready);
    await page.evaluate(() => {
        document.querySelector('#next').click();
        document.querySelector('[data-star="5"]').click();
    });
    expect(await lit(page)).toBe(0);
});

for (const [name, answer, message] of [
    ['a server error', { status: 500, body: { message: 'Server Error' } }, FAILED],
    ['a lost connection', { status: 0 }, FAILED],
    ['too many votes', { status: 429, body: { code: 'too_many_attempts', message: 'Birozdan keyin urinib ko\'ring.' } }, "Birozdan keyin urinib ko'ring."],
]) {
    test(`${name} keeps the stars and the text, and the next press sends them`, async ({ page }) => {
        const calls = await open(page, { answers: [answer] });
        await finish(page);
        await star(page, 5).click();
        await page.getByLabel('Izoh').fill('Yozgan matnim');
        await send(page).click();

        await expect(page.getByRole('status')).toHaveText(message);
        await expect(page.getByLabel('Izoh')).toHaveValue('Yozgan matnim');
        expect(await lit(page)).toBe(5);
        await expect(send(page)).toBeFocused();

        await send(page).click();
        await expect(page.getByRole('status')).toHaveText(THANKS);
        expect(calls.map((call) => call.body)).toEqual(Array(2).fill({ stars: 5, comment: 'Yozgan matnim' }));
    });
}

test('a session that ended gets a new token and the same vote', async ({ page }) => {
    const calls = await open(page, { answers: [{ status: 419 }] });
    await finish(page);
    await star(page, 3).click();
    await send(page).click();

    await expect(page.getByRole('status')).toHaveText(THANKS);
    expect(calls.map((call) => [call.body.stars, call.token])).toEqual([[3, 'old-token'], [3, 'new-token']]);
});

for (const way of ['Escape', 'Yopish']) {
    test(`${way} closes the window and it does not return in this browser`, async ({ page }) => {
        const calls = await open(page);
        await finish(page);
        await (way === 'Escape' ? page.keyboard.press('Escape') : page.getByRole('button', { name: way }).click());
        await expect(shell(page)).toBeHidden();
        await expect(page.locator('#next')).toBeFocused();
        await page.locator('#next').click();
        await expect.poll(() => ends(page)).toEqual([true, false]);
        await expect(shell(page)).toBeHidden();

        await page.reload();
        await page.waitForFunction(() => window.ready);
        await page.locator('#next').click();
        await expect.poll(() => ends(page)).toEqual([false]);
        await expect(shell(page)).toBeHidden();
        expect(calls).toEqual([]);

        await page.evaluate((lesson) => document.querySelector('[data-lesson-rating]').setAttribute('data-lesson-rating', `${lesson}-other`), LESSON);
        await page.locator('#next').click();
        await expect(shell(page)).toBeVisible();
    });
}

test('a browser that refuses storage still shows the window once on a page', async ({ page }) => {
    await page.addInitScript(() => Object.defineProperty(window, 'localStorage', { get() { throw new DOMException('no', 'SecurityError'); } }));
    await open(page);
    await finish(page);
    await page.keyboard.press('Escape');
    await page.locator('#next').click();
    await expect.poll(() => ends(page)).toEqual([true, false]);
});

test('the sheet rises from the lower edge, grows upwards and sinks back', async ({ page }) => {
    await open(page);
    const box = () => page.locator('.lesson-rating__panel').evaluate((panel) => {
        const { top, bottom, left, right } = panel.getBoundingClientRect();

        return { top: Math.round(top), bottom: Math.round(bottom), middle: Math.round((left + right) / 2) };
    });
    await page.evaluate(() => {
        window.seen = [];
        const look = () => {
            const panel = document.querySelector('.lesson-rating__panel');
            window.seen.push(panel.closest('[hidden]') ? null : Math.round(panel.getBoundingClientRect().top));
            window.requestAnimationFrame(look);
        };
        look();
    });
    await finish(page);
    await page.waitForTimeout(400);
    const risen = await box();
    expect(risen.bottom).toBe(768);
    expect(risen.middle).toBe(683);
    expect(risen.top).toBeGreaterThan(768 * 0.6);
    const way = (await page.evaluate(() => window.seen)).filter((top) => top !== null);
    expect(way[0]).toBeGreaterThan(risen.top + 60);
    expect(way.every((top, index) => index === 0 || top <= way[index - 1])).toBe(true);

    await star(page, 5).click();
    await page.waitForTimeout(400);
    const grown = await box();
    expect(grown.bottom).toBe(768);
    expect(grown.top).toBeLessThan(risen.top - 100);

    await page.evaluate(() => { window.seen = []; });
    await page.keyboard.press('Escape');
    await expect(shell(page)).toBeHidden();
    expect(Math.max(...(await page.evaluate(() => window.seen)))).toBeGreaterThan(grown.top + 60);
});

test('with less motion the sheet stands and goes at once', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await open(page);
    await page.locator('#next').click();
    expect(await page.locator('.lesson-rating__panel').evaluate((panel) => Math.round(panel.getBoundingClientRect().bottom))).toBe(768);
    expect(await page.evaluate(() => document.getAnimations().length)).toBe(0);
    await settle(page);
    await star(page, 5).click();
    await send(page).click();
    await expect(page.getByRole('status')).toHaveText(THANKS);
    await expect(page.locator('.ls-burst')).toHaveCount(0);
});

for (const [size, left] of [[[360, 740], 440], [[740, 360], 190]]) {
    test(`the sheet stands on the keyboard of a phone, ${size.join('x')}`, async ({ page }) => {
        await page.addInitScript((height) => {
            Object.defineProperty(window, 'visualViewport', { value: Object.assign(new EventTarget(), { scale: 1, offsetTop: 0, height }) });
        }, size[1]);
        await open(page, { size, answers: [{ status: 500 }] });
        await finish(page);
        await star(page, 4).click();
        await expect.poll(() => page.evaluate(() => document.getAnimations().length)).toBe(0);
        await page.getByLabel('Izoh').focus();
        const seen = (height) => page.evaluate((next) => {
            window.visualViewport.height = next;
            window.visualViewport.dispatchEvent(new Event('resize'));

            return [document.querySelector('[data-rating-comment]').getBoundingClientRect().top, document.querySelector('[data-rating-send]').getBoundingClientRect().bottom];
        }, height);

        const [top, bottom] = await seen(left);
        expect(top).toBeGreaterThanOrEqual(0);
        expect(bottom).toBeLessThan(left + 1);
        expect((await seen(size[1]))[1]).toBeGreaterThan(left);

        await seen(left);
        await send(page).click();
        await expect(page.getByRole('status')).toHaveText(FAILED);
        expect(await page.getByRole('status').evaluate((node) => node.getBoundingClientRect().bottom)).toBeLessThan(left + 1);
    });
}

test('a second call while the window stands waits for the same end', async ({ page }) => {
    await open(page);
    await finish(page);
    await page.evaluate(() => document.querySelector('#next').click());
    await page.waitForTimeout(100);
    expect(await ends(page)).toEqual([]);
    await page.keyboard.press('Escape');
    await expect.poll(() => ends(page)).toEqual([true, true]);
});

test('what is being sent cannot be changed, and the vote outlives the page', async ({ page }) => {
    let answer;
    const calls = await open(page, { answers: [{ status: 200, held: new Promise((resolve) => { answer = resolve; }) }] });
    await page.evaluate(() => {
        const real = window.fetch;
        window.fetch = (url, options) => {
            window.kept = options.keepalive;

            return real(url, options);
        };
    });
    await finish(page);
    await star(page, 2).click();
    await send(page).click();
    await expect(page.getByRole('status')).toHaveText('Yuborilmoqda');
    await star(page, 5).click();
    expect(await lit(page)).toBe(2);
    await expect(page.getByLabel('Izoh')).not.toBeEditable();
    answer();
    await expect(page.getByRole('status')).toHaveText(THANKS);
    expect(await lit(page)).toBe(2);
    expect(calls.map(({ body }) => body)).toEqual([{ stars: 2, comment: '' }]);
    expect(await page.evaluate(() => window.kept)).toBe(true);
});

test('focus stays in the thanks, and both live regions are there before they speak', async ({ page }) => {
    await open(page);
    await finish(page);
    expect(await page.locator('[data-rating-said]').evaluate((node) => getComputedStyle(node).display)).not.toBe('none');
    expect(await word(page).evaluate((node) => getComputedStyle(node).display)).not.toBe('none');
    await star(page, 3).click();
    await send(page).click();
    await expect(page.locator('[data-rating-done]')).toBeFocused();
    await page.keyboard.press('Shift+Tab');
    await expect(page.locator('[data-rating-done]')).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(page.locator('[data-rating-done]')).toBeFocused();
});

test('closing while the vote is on its way leaves the page alone', async ({ page }) => {
    let answer;
    await open(page, { answers: [{ status: 200, held: new Promise((resolve) => { answer = resolve; }) }] });
    await finish(page);
    await star(page, 5).click();
    await send(page).click();
    await expect(page.getByRole('status')).toHaveText('Yuborilmoqda');
    await page.keyboard.press('Escape');
    await expect(page.locator('#next')).toBeFocused();
    const answered = page.waitForResponse('**/rating');
    answer();
    await answered;
    await page.waitForTimeout(100);
    await expect(page.locator('#next')).toBeFocused();
    await expect.poll(() => ends(page)).toEqual([true]);
    await expect(shell(page)).toBeHidden();
});

test('the window is seen over a full screen deck, also when it stands outside of it', async ({ page }) => {
    await open(page, { inside: false });
    await page.locator('#full').click();
    await page.waitForFunction(() => document.fullscreenElement !== null);
    await finish(page);
    expect(await star(page, 3).evaluate((node) => {
        const box = node.getBoundingClientRect();

        return node.contains(document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2));
    })).toBe(true);
});

for (const [name, size] of [['a phone of 360 px', [360, 740]], ['a phone on its side', [740, 360]], ['a small phone on its side', [568, 320]]]) {
    test(`${name} reaches every control without a sideways scroll`, async ({ browser }) => {
        const context = await browser.newContext({ hasTouch: true, isMobile: true, viewport: { width: size[0], height: size[1] } });
        const page = await context.newPage();
        const calls = await open(page, { size });
        await page.locator('#next').tap();
        await expect(dialog(page)).toBeVisible();
        await settle(page);

        expect(await page.evaluate(() => {
            const window_ = document.querySelector('[data-lesson-rating]');

            return [document.documentElement.scrollWidth <= innerWidth, window_.scrollWidth <= window_.clientWidth];
        })).toEqual([true, true]);
        await star(page, 5).tap();
        await settle(page);
        for (const button of await page.locator('.lesson-rating__panel button:visible').all()) {
            const box = await button.boundingBox();
            expect(Math.min(box.width, box.height)).toBeGreaterThanOrEqual(44);
            expect(box.x).toBeGreaterThanOrEqual(0);
            expect(box.x + box.width).toBeLessThanOrEqual(size[0]);
            expect(box.y).toBeGreaterThanOrEqual(0);
            expect(box.y + box.height).toBeLessThanOrEqual(size[1]);
        }

        expect(await lit(page)).toBe(5);
        await page.screenshot({ path: test.info().outputPath(`rating-${size[0]}.png`) });
        await send(page).tap();
        await expect(page.getByRole('status')).toHaveText(THANKS);
        const stars = await page.locator('.lesson-rating__stars').boundingBox();
        expect(Math.abs(stars.x + stars.width / 2 - size[0] / 2)).toBeLessThan(3);
        expect(calls).toHaveLength(1);
        await context.close();
    });
}

test('the counters go out once a page for the three that say so, and a failure is silent', async ({ page }) => {
    const calls = await open(page, { events: [{ status: 500 }, { status: 0 }] });
    await page.evaluate(async () => {
        for (const metric of ['present', 'present', 'lock', 'lock', 'finish', 'finish', 'unlock', 'unlock', 'game', 'game', 'print', 'print', 'open']) {
            await window.count(metric);
        }
    });
    expect(calls.map((call) => call.body.metric)).toEqual(['present', 'lock', 'finish', 'unlock', 'unlock', 'game', 'game', 'print', 'print']);
    expect(new Set(calls.map((call) => call.path))).toEqual(new Set(['/uz/lessons/sinov-darsi/event']));

    await page.evaluate(() => document.querySelector('[data-lesson-event]').removeAttribute('data-lesson-event'));
    await page.evaluate(() => window.count('print'));
    expect(calls).toHaveLength(9);
});
