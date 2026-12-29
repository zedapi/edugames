import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const RESOURCES = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../resources');
const ORIGIN = 'https://true-false-day-harness.test';
const SERVED = /^\/(true-false|js\/lib|js\/game-background|css\/components)\/[\w.-]+\.(js|css)$/;
const DAY = '2026-12-25';
const NOTICE_MS = 2500;

const QUESTIONS = [1, 2, 3].map((id) => ({ id, type: 'text', content: `Statement number ${id}`, caption: null }));

const CLOSED = { status: 409, body: { code: 'statement_day_closed' } };
const EXPIRED = { status: 419, body: { message: 'CSRF token mismatch.' } };
const FAILED = { status: 500, body: {} };
const CORRECT = { status: 200, body: { data: { correct: true } } };

const harness = (statementDay, checkStale) => `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="harness-token">
<title>true false statement day harness</title>
<link rel="stylesheet" href="/true-false/style.css">
<script>window.__TRUE_FALSE__ = ${JSON.stringify({
    questions: QUESTIONS,
    statementDay,
    checkUrl: '/check',
    restartUrl: '/restart',
    i18n: { checkFailed: 'FAILED', checkStale },
})};</script>
<script type="module" src="/true-false/script.js"></script>
</head>
<body>
<div class="check-status" id="checkStatus" role="status" aria-live="polite" hidden>
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l9 18H3z"/></svg>
    <span data-check-status-text></span>
    <button type="button" class="check-status__reload" data-check-status-reload hidden>RELOAD</button>
</div>
<div class="zoom-wrapper"><main class="game-container"><div class="tf-board">
<div class="tf-hud">
    <div class="tf-disc tf-disc--time" id="timeDisc"><strong id="timerValue">00:00</strong></div>
    <div class="tf-disc tf-disc--round" id="roundDisc"><strong><span id="currentRound">1</span><span class="tf-disc__of">/</span><span id="totalRounds">1</span></strong></div>
    <div class="tf-disc tf-disc--score" id="scoreDisc"><strong id="scoreValueMini">0</strong></div>
</div>
<button class="answer-btn no-btn" id="noBtn" type="button" aria-label="Noto'g'ri"><span class="answer-btn__disc"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="M6 6l12 12M18 6L6 18"/></svg></span><span class="answer-btn__word">Noto'g'ri</span></button>
<div class="game-wrapper" id="cardStack" aria-live="polite"></div>
<button class="answer-btn yes-btn" id="yesBtn" type="button" aria-label="To'g'ri"><span class="answer-btn__disc"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="M5 12l5 5 9-10"/></svg></span><span class="answer-btn__word">To'g'ri</span></button>
</div></main></div>
</body></html>`;

async function openGame(page, answers, { statementDay = DAY, checkStale = 'STALE', renewedToken = '' } = {}) {
    const bodies = [];
    const tokens = [];
    const queue = [...answers];

    await page.route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/play') {
            return route.fulfill({ contentType: 'text/html', body: harness(statementDay, checkStale) });
        }

        if (pathname === '/check') {
            bodies.push(route.request().postDataJSON());
            tokens.push(route.request().headers()['x-csrf-token']);
            const { status, body, raw } = queue.shift() ?? CORRECT;

            return route.fulfill({
                status,
                contentType: raw === undefined ? 'application/json' : 'text/html',
                body: raw ?? JSON.stringify(body),
            });
        }

        if (pathname === '/session-token') {
            return route.fulfill(renewedToken
                ? { contentType: 'application/json', body: JSON.stringify({ token: renewedToken }) }
                : { status: 401, contentType: 'application/json', body: '{}' });
        }

        if (pathname.startsWith('/public/fonts/app-onest/')) {
            return route.fulfill({
                contentType: pathname.endsWith('.css') ? 'text/css' : 'font/woff2',
                path: path.join(RESOURCES, '..', pathname),
            });
        }

        if (SERVED.test(pathname)) {
            return route.fulfill({
                contentType: pathname.endsWith('.css') ? 'text/css' : 'text/javascript',
                path: path.join(RESOURCES, pathname),
            });
        }

        return route.fulfill({ status: 404, body: '' });
    });

    await page.goto(`${ORIGIN}/play`);
    await expect(page.locator('#questionCard')).toBeVisible();

    return { bodies, tokens };
}

const statement = (page) => page.locator('#questionCard .question-content');
const notice = (page) => page.locator('#checkStatus');
const reload = (page) => page.locator('[data-check-status-reload]');
const noticeText = (page) => page.locator('#checkStatus [data-check-status-text]');

async function expectBoardFree(page) {
    await expect(page.locator('#yesBtn')).toBeEnabled();
    await expect(page.locator('#noBtn')).toBeEnabled();
}

test.describe('True or false: the day the page was dealt', () => {
    for (const { name, statementDay, extra } of [
        { name: 'carries the day of the page', statementDay: DAY, extra: { statement_day: DAY } },
        { name: 'has no day when the page has none', statementDay: null, extra: {} },
    ]) {
        test(`the answer ${name}`, async ({ page }) => {
            const { bodies } = await openGame(page, [CORRECT], { statementDay });
            const shown = await statement(page).textContent();

            await page.locator('#yesBtn').click();
            await expect.poll(() => bodies.length).toBe(1);

            expect(bodies[0]).toStrictEqual({
                question_id: QUESTIONS.find((question) => question.content === shown).id,
                answer: true,
                ...extra,
            });
        });
    }

    for (const { name, refusal } of [
        { name: 'a closed statement day', refusal: CLOSED },
        { name: 'an expired session that cannot be renewed', refusal: EXPIRED },
    ]) {
        test(`${name} keeps the card and leaves the notice standing`, async ({ page }) => {
            const { bodies } = await openGame(page, [refusal, refusal]);
            const shown = await statement(page).textContent();

            await page.locator('#yesBtn').click();

            await expect(noticeText(page)).toHaveText('STALE');
            await expect(reload(page)).toBeVisible();
            await expect(statement(page)).toHaveText(shown);
            await expectBoardFree(page);

            await page.waitForTimeout(NOTICE_MS + 500);
            await expect(notice(page)).toBeVisible();
            await expect(noticeText(page)).toHaveText('STALE');

            await page.evaluate(() => {
                window.said = [];
                const text = document.querySelector('#checkStatus [data-check-status-text]');
                new MutationObserver(() => window.said.push(text.textContent)).observe(text, { childList: true });
            });
            await page.locator('#yesBtn').click();
            await expect.poll(() => bodies.length).toBe(2);
            await expect.poll(() => page.evaluate(() => window.said)).toEqual(['', 'STALE']);
            await expectBoardFree(page);
            await expect(statement(page)).toHaveText(shown);
        });
    }

    for (const { name, refusal } of [
        { name: 'a plain 409', refusal: { status: 409, body: { message: '' } } },
        { name: 'a 409 whose body is not JSON', refusal: { status: 409, raw: '<html>Conflict</html>' } },
    ]) {
        test(`${name} moves on without a notice`, async ({ page }) => {
            await openGame(page, [refusal]);
            const shown = await statement(page).textContent();

            await page.locator('#yesBtn').click();

            await expect(statement(page)).not.toHaveText(shown);
            await expectBoardFree(page);
            await expect(notice(page)).toBeHidden();
            await expect(noticeText(page)).toHaveText('');
        });
    }

    test('an expired session that can be renewed sends the answer again and plays on', async ({ page }) => {
        const { bodies, tokens } = await openGame(page, [EXPIRED, CORRECT], { renewedToken: 'renewed-token' });
        const shown = await statement(page).textContent();

        await page.locator('#yesBtn').click();

        await expect(statement(page)).not.toHaveText(shown);
        expect(tokens).toEqual(['harness-token', 'renewed-token']);
        expect(bodies[1]).toStrictEqual(bodies[0]);
        await expect(notice(page)).toBeHidden();
    });

    test('the standing notice leaves once an answer is graded', async ({ page }) => {
        await openGame(page, [EXPIRED, CORRECT]);
        const shown = await statement(page).textContent();

        await page.locator('#yesBtn').click();
        await expect(noticeText(page)).toHaveText('STALE');

        await page.locator('#yesBtn').click();
        await expect(statement(page)).not.toHaveText(shown);
        await expect(notice(page)).toBeHidden();
    });

    test('the standing notice reloads the page', async ({ page }) => {
        await openGame(page, [CLOSED]);

        await page.locator('#yesBtn').click();
        await page.evaluate(() => { window.beforeReload = true; });
        await reload(page).click();

        await expect.poll(() => page.evaluate(() => window.beforeReload)).toBeUndefined();
        await expect(page.locator('#questionCard')).toBeVisible();
        await expect(notice(page)).toBeHidden();
    });

    test('a server error shows the failure notice, which leaves', async ({ page }) => {
        await openGame(page, [CLOSED, FAILED]);
        const shown = await statement(page).textContent();

        await page.locator('#yesBtn').click();
        await expect(noticeText(page)).toHaveText('STALE');
        await page.locator('#yesBtn').click();

        await expect(noticeText(page)).toHaveText('FAILED');
        await expect(reload(page)).toBeHidden();
        await expect(notice(page)).toBeVisible();
        await expect(statement(page)).toHaveText(shown);
        await expectBoardFree(page);
        await expect(notice(page)).toBeHidden({ timeout: NOTICE_MS + 1500 });
        await expect(statement(page)).toHaveText(shown);
    });

    test('a closed day right after a failure is not hidden by the earlier timer', async ({ page }) => {
        await openGame(page, [FAILED, CLOSED]);

        await page.locator('#yesBtn').click();
        await expect(noticeText(page)).toHaveText('FAILED');

        await page.locator('#yesBtn').click();
        await expect(noticeText(page)).toHaveText('STALE', { timeout: 1000 });

        await page.waitForTimeout(NOTICE_MS + 500);
        await expect(notice(page)).toBeVisible();
        await expect(noticeText(page)).toHaveText('STALE');
    });

    test('the standing notice takes three lines at most on the narrowest phone', async ({ page }) => {
        await page.setViewportSize({ width: 320, height: 568 });
        await openGame(page, [CLOSED], { checkStale: 'Esta página ya no está al día. Vuelve a cargarla.' });

        await page.locator('#yesBtn').click();
        await expect(noticeText(page)).toHaveText(/Esta página/);

        const [box, lines] = await notice(page).evaluate((node) => {
            const text = node.querySelector('[data-check-status-text]');

            return [node.getBoundingClientRect().toJSON(), text.getBoundingClientRect().height / parseFloat(getComputedStyle(text).lineHeight)];
        });

        expect(Math.round(lines)).toBeLessThanOrEqual(3);
        expect(box.left).toBeGreaterThanOrEqual(8);
        expect(box.right).toBeLessThanOrEqual(312);
    });
});
