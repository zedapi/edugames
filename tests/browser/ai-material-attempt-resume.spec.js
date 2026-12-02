import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const MATERIALS_DIR = path.resolve(HERE, '../../resources/js/materials');

const ORIGIN = 'https://attempt-harness.test';
const POLL_URL = '/api/v1/materials/attempts/01JXRESUMEATTEMPT00000001';
const STORAGE_KEY = 'materials.ai.attempt';

const HARNESS_HTML = `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><meta name="csrf-token" content="harness-token"><title>attempt harness</title></head>
<body><script type="module" src="/boot.js"></script></body></html>`;

const BOOT_SCRIPT = `
import { awaitAttempt, pendingAttempt } from '/attempt.js';
window.__attempt = { awaitAttempt, pendingAttempt, waitingSeen: [] };
`;

const ACCEPTED = {
    success: true,
    status: 'queued',
    attempt_id: '01JXRESUMEATTEMPT00000001',
    channel: 'materials.attempt.01JXRESUMEATTEMPT00000001',
    poll_url: POLL_URL,
    poll_interval_ms: 1000,
    max_wait_ms: 20000,
    timeout_message: 'Generatsiya juda uzoq davom etdi.',
    message: 'Tayyorlanmoqda...',
};

const COMPLETED = {
    success: true,
    status: 'completed',
    attempt_id: '01JXRESUMEATTEMPT00000001',
    message: 'Material tayyorlandi.',
    data: { metadata: { topic: 'Tabiat' } },
    view_url: '/uz/materials/saved/abc',
};

async function setupHarness(page, state) {
    await page.context().route(`${ORIGIN}/**`, async (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/generate-page') {
            return route.fulfill({ contentType: 'text/html', body: HARNESS_HTML });
        }

        if (pathname === '/boot.js') {
            return route.fulfill({ contentType: 'text/javascript', body: BOOT_SCRIPT });
        }

        if (pathname === '/attempt.js' || pathname === '/utils.js') {
            return route.fulfill({
                contentType: 'text/javascript',
                body: fs.readFileSync(path.join(MATERIALS_DIR, pathname.slice(1)), 'utf8')
                    .replace("from './utils'", "from '/utils.js'"),
            });
        }

        if (pathname === POLL_URL) {
            state.polls.push(route.request().headers()['x-requested-with'] || '');

            const scripted = state.script.shift();

            if (scripted === 'boom') {
                return route.fulfill({ status: 500, contentType: 'application/json', body: '{}' });
            }

            if (scripted === 'gone') {
                return route.fulfill({ status: 404, contentType: 'application/json', body: JSON.stringify({ message: 'Resource not found.' }) });
            }

            return route.fulfill({
                contentType: 'application/json',
                body: JSON.stringify(scripted === 'queued' ? { ...ACCEPTED, status: 'queued' } : COMPLETED),
            });
        }

        return route.fulfill({ status: 404, contentType: 'application/json', body: '{}' });
    });
}

test('the attempt module stores a pending attempt and resumes it from storage after a reload', async ({ page }) => {
    const state = { polls: [], script: ['queued', 'queued'] };
    await setupHarness(page, state);

    await page.goto(`${ORIGIN}/generate-page`);
    await page.waitForFunction(() => Boolean(window.__attempt));

    // Enter the waiting state, then leave the page mid-flight.
    await page.evaluate((accepted) => {
        window.__attempt.resolved = null;
        window.__attempt.awaitAttempt(accepted, {
            kind: 'crossword',
            onWaiting: (message) => window.__attempt.waitingSeen.push(message),
        }).then((payload) => { window.__attempt.resolved = payload; });
    }, ACCEPTED);

    await expect.poll(() => page.evaluate(() => window.__attempt.waitingSeen)).toEqual([ACCEPTED.message]);
    await expect.poll(() => page.evaluate((key) => window.sessionStorage.getItem(key), STORAGE_KEY)).not.toBeNull();

    await page.reload();
    await page.waitForFunction(() => Boolean(window.__attempt));

    const pending = await page.evaluate(() => window.__attempt.pendingAttempt('crossword'));
    expect(pending.attempt_id).toBe(ACCEPTED.attempt_id);
    expect(pending.poll_url).toBe(POLL_URL);

    // Nothing of another kind is resumed by accident.
    expect(await page.evaluate(() => window.__attempt.pendingAttempt('topic'))).toBeNull();

    const resumed = await page.evaluate(async () => {
        const entry = window.__attempt.pendingAttempt('crossword');

        return window.__attempt.awaitAttempt({ ...entry, poll_interval_ms: 1000, message: 'resumed' }, {
            kind: 'crossword',
            onWaiting: (message) => window.__attempt.waitingSeen.push(message),
        });
    });

    expect(resumed.status).toBe('completed');
    expect(resumed.view_url).toBe(COMPLETED.view_url);

    // The poll carries the trusted-browser header, or the endpoint answers 403.
    expect(state.polls.length).toBeGreaterThanOrEqual(2);
    expect(state.polls.every((header) => header.toLowerCase() === 'xmlhttprequest')).toBe(true);

    // A finished attempt is not resumed again after a second reload.
    await page.reload();
    await page.waitForFunction(() => Boolean(window.__attempt));
    expect(await page.evaluate(() => window.__attempt.pendingAttempt('crossword'))).toBeNull();
});

test('a transient poll failure does not report a running generation as failed', async ({ page }) => {
    // One 500 and one dropped-shaped response between two queued polls: the generation is
    // already paid for and will be saved, so the wait must poll through them.
    const state = { polls: [], script: ['queued', 'boom', 'boom', 'queued'] };
    await setupHarness(page, state);

    await page.goto(`${ORIGIN}/generate-page`);
    await page.waitForFunction(() => Boolean(window.__attempt));

    const resolved = await page.evaluate((accepted) => window.__attempt.awaitAttempt(
        { ...accepted, poll_interval_ms: 200 },
        { kind: 'crossword', onWaiting: () => {} },
    ), ACCEPTED);

    expect(resolved.status).toBe('completed');
    expect(state.polls.length).toBe(5);
});

test('a pruned attempt ends the wait, clears the stored entry and names a timeout', async ({ page }) => {
    const state = { polls: [], script: ['gone'] };
    await setupHarness(page, state);

    await page.goto(`${ORIGIN}/generate-page`);
    await page.waitForFunction(() => Boolean(window.__attempt));

    const outcome = await page.evaluate(async (accepted) => {
        try {
            await window.__attempt.awaitAttempt({ ...accepted, poll_interval_ms: 200 }, {
                kind: 'crossword',
                onWaiting: () => {},
            });

            return { message: null };
        } catch (error) {
            return { message: error.message };
        }
    }, ACCEPTED);

    // Not the framework's "Resource not found." on a materials screen.
    expect(outcome.message).toBe(ACCEPTED.timeout_message);
    expect(await page.evaluate(() => window.__attempt.pendingAttempt('crossword'))).toBeNull();
});

test('a stored attempt belongs to the teacher who started it, and to no other', async ({ page }) => {
    const state = { polls: [], script: ['queued'] };
    await setupHarness(page, state);

    await page.goto(`${ORIGIN}/generate-page`);
    await page.waitForFunction(() => Boolean(window.__attempt));

    await page.evaluate((accepted) => {
        window.__attempt.awaitAttempt(accepted, { kind: 'crossword', owner: '7' });
    }, { ...ACCEPTED, poll_interval_ms: 60000 })

    await expect.poll(() => page.evaluate((key) => window.sessionStorage.getItem(key), STORAGE_KEY)).not.toBeNull();

    // The entry the previous teacher left in this tab is not hers to resume: the poll would
    // answer 404 and the card would promise her a material and a refund that cannot happen.
    expect(await page.evaluate(() => window.__attempt.pendingAttempt('crossword', '9'))).toBeNull();
    expect(await page.evaluate(() => window.__attempt.pendingAttempt('crossword', ''))).toBeNull();
    expect(await page.evaluate(() => window.__attempt.pendingAttempt('crossword'))).toBeNull();

    const own = await page.evaluate(() => window.__attempt.pendingAttempt('crossword', '7'));
    expect(own.attempt_id).toBe(ACCEPTED.attempt_id);
    expect(own.owner).toBe('7');
});

test('the sentence that ends the wait is the page\'s own, not the one frozen at admission', async ({ page }) => {
    const state = { polls: [], script: ['gone'] };
    await setupHarness(page, state);

    await page.goto(`${ORIGIN}/generate-page`);
    await page.waitForFunction(() => Boolean(window.__attempt));

    const outcome = await page.evaluate(async (accepted) => {
        try {
            await window.__attempt.awaitAttempt(accepted, {
                kind: 'crossword',
                owner: '7',
                timeoutMessage: 'the page says it in her language',
            });

            return { message: null };
        } catch (error) {
            return { message: error.message };
        }
    }, { ...ACCEPTED, poll_interval_ms: 300 });

    // The admission froze a sentence in the locale of the request that started it; the page
    // she is reading now owns the words.
    expect(outcome.message).toBe('the page says it in her language');
    expect(outcome.message).not.toBe(ACCEPTED.timeout_message);
    expect(await page.evaluate((key) => JSON.parse(window.sessionStorage.getItem(key) || 'null'), STORAGE_KEY)).toBeNull();
});
