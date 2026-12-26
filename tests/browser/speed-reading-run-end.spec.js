import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

/**
 * A read-aloud reading from the start button to its result, on the shipped markup and
 * scripts with the browser's own test microphone. Only the two servers are replaced: the
 * site's answers and the recognizer's socket.
 */
const ORIGIN = 'https://run-end-harness.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2', '.woff': 'font/woff', '.mp3': 'audio/mpeg' };
const FIXTURE = JSON.parse(readFileSync(new URL('./support/speed-reading-board.fixture.json', import.meta.url), 'utf8'));
const WORDS = ['Kuz', 'keldi', "Bog'da", 'olmalar', 'pishdi', 'Barglar', "sarg'ayib", 'yerga', 'tushmoqda', 'Anvar', 'va', 'Malika', 'buvisiga', 'yordam', 'berishadi'];
const RESULT = { wcpm: 50, accuracy: 72, words_read: 15, correct_count: 11, errors_count: 4, elapsed_seconds: 40, time_is_limit: false, saved: true, probe_id: 'probe', reader_name: null };

test.use({
    launchOptions: { args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream'] },
    permissions: ['microphone'],
});

const html = (dark) => `<!doctype html><html lang="uz" class="h-full${dark ? ' dark' : ''}"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="harness">
<title>run end harness</title>
${viteTags(FIXTURE.entries)}
</head><body class="h-full">${FIXTURE.consents.uz}${FIXTURE.boards.uz_read_aloud.replace(/http:(?:\\+\/){2}localhost/g, '')}</body></html>`;

const pageErrors = [];

test.beforeEach(({ page }) => {
    pageErrors.length = 0;
    page.on('pageerror', (error) => pageErrors.push(error.message));
});

test.afterEach(() => {
    expect(pageErrors).toEqual([]);
});

async function openBoard(page, { dark = false, probes = () => ({ status: 200, body: { data: RESULT } }) } = {}) {
    const calls = [];
    const recognizer = { socket: null, onEnd: () => recognizer.say({ type: 'final', words: [] }) };
    recognizer.say = (event) => recognizer.socket.send(JSON.stringify(event));
    recognizer.commit = (count) => recognizer.say({ type: 'commit', words: WORDS.slice(0, count).map((text) => ({ text })) });
    const json = (status, body) => ({ status, contentType: 'application/json', body: JSON.stringify(body) });

    await page.routeWebSocket(/speech\/v1\/stt\/live/, (socket) => {
        recognizer.socket = socket;
        socket.onMessage((message) => {
            if (typeof message === 'string' && JSON.parse(message).type === 'end') {
                recognizer.onEnd();
            }
        });
    });
    await page.addInitScript((theme) => window.localStorage.setItem('edugames:theme', theme), dark ? 'dark' : 'light');
    // Playwright does not see the request of a worklet, so the page fetches the shipped file itself.
    await page.addInitScript(() => {
        const addModule = AudioWorklet.prototype.addModule;

        AudioWorklet.prototype.addModule = async function (url) {
            const source = await (await fetch(url)).text();

            return addModule.call(this, URL.createObjectURL(new Blob([source], { type: 'text/javascript' })));
        };
    });
    await page.context().route('**/*', (route) => {
        const request = route.request();
        const url = new URL(request.url());

        if (url.origin !== ORIGIN) {
            return route.abort();
        }

        if (request.method() !== 'GET') {
            const name = url.pathname.split('/').at(-1);
            calls.push({ name, method: request.method(), body: request.postDataJSON() });

            if (name === 'start') {
                return route.fulfill(json(200, { data: { play_token: 'a'.repeat(40) } }));
            }

            if (name === 'token') {
                return route.fulfill(json(200, { data: { token: 'speech-token' } }));
            }

            if (name === 'clock') {
                return route.fulfill({ status: 204, body: '' });
            }

            if (url.pathname.includes('/probes')) {
                const { status, body } = probes(request.method(), calls.filter((call) => call.name === name).length, request.postDataJSON());

                return route.fulfill(json(status, body));
            }

            return route.fulfill(json(200, { data: {} }));
        }

        if (url.pathname === '/') {
            return route.fulfill({ status: 200, contentType: 'text/html', body: html(dark) });
        }

        const file = url.pathname.startsWith('/build/')
            ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
            : path.join(ROOT, 'public', url.pathname);

        return existsSync(file) && statSync(file).isFile()
            ? route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) })
            : route.fulfill({ status: 404, body: '' });
    });
    await page.goto(`${ORIGIN}/`);
    await page.waitForFunction(() => Boolean(document.querySelector('.sread-board')?._x_dataStack));

    return { calls, recognizer };
}

async function readAloud(page, recognizer) {
    await page.locator('.game-setup__option', { hasText: 'Ovoz bilan' }).click();
    await page.locator('.game-setup__start').click();
    await expect(page.locator('.sread-countdown--listening')).toBeVisible({ timeout: 8_000 });
    await expect.poll(() => recognizer.socket !== null).toBe(true);
    recognizer.say({ type: 'ready' });
    await expect(page.locator('.sread-countdown--listening')).toBeHidden();
}

const dialog = (page) => page.locator('#speedReadingResult');
const steady = (page) => page.waitForFunction(() => {
    const root = document.querySelector('#speedReadingResult');

    return ! root.hidden && root.querySelector('.game-result__window').getAnimations().every((move) => move.playState === 'finished');
});
const inside = (page, locator) => locator.evaluate((node) => {
    const box = node.getBoundingClientRect();
    const hit = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);

    return box.top >= 0 && box.bottom <= window.innerHeight && box.left >= 0 && box.right <= window.innerWidth && node.contains(hit);
});

for (const viewport of [{ width: 390, height: 844 }, { width: 740, height: 360 }]) {
    for (const dark of [false, true]) {
        test.describe(`${viewport.width}x${viewport.height} ${dark ? 'dark' : 'light'}`, () => {
            test.use({ viewport });

            test('the result opens by itself after the last word', async ({ page }) => {
                const { calls, recognizer } = await openBoard(page, { dark });
                await readAloud(page, recognizer);

                recognizer.commit(WORDS.length);

                await expect(dialog(page).locator('[data-result-score]')).toHaveText('50', { timeout: 4_000 });
                await steady(page);
                expect(await inside(page, dialog(page).locator('[data-result-score]'))).toBe(true);
                for (const button of await dialog(page).locator('.game-result__action:visible').all()) {
                    expect(await inside(page, button)).toBe(true);
                }

                const grounds = await dialog(page).locator('.game-result__action:visible').evaluateAll((nodes) => nodes.map((node) => getComputedStyle(node).backgroundColor));
                expect(grounds).toHaveLength(3);
                expect(grounds[0]).not.toBe(grounds[1]);
                expect(grounds[2]).toBe(grounds[1]);
                expect(await dialog(page).evaluate((node) => [...node.querySelectorAll('*')].filter((child) => child.scrollWidth > child.clientWidth + 1 && getComputedStyle(child).display !== 'inline').map((child) => child.className))).toEqual([]);
                expect(calls.map((call) => call.name)).toEqual(['start', 'token', 'clock', 'clock', 'release', 'probes']);
                expect(calls.filter((call) => call.name === 'clock').map((call) => call.body.event)).toEqual(['begin', 'end']);
            });

            test('two silent seconds end a reading whose last word was not heard', async ({ page }) => {
                const { calls, recognizer } = await openBoard(page, { dark });
                await readAloud(page, recognizer);

                recognizer.commit(WORDS.length - 1);

                await expect(dialog(page).locator('[data-result-score]')).toBeVisible({ timeout: 4_000 });
                expect(calls.at(-1).body.marks).toHaveLength(WORDS.length - 1);
            });

            test('a reading nobody heard says so, and gives no number', async ({ page }) => {
                const { calls, recognizer } = await openBoard(page, { dark });
                await readAloud(page, recognizer);

                await page.getByRole('button', { name: "O'qishni tugatish" }).click();

                await expect(dialog(page).getByText("Birorta so'z eshitilmadi")).toBeVisible();
                await expect(dialog(page).locator('[data-result-score]')).toBeHidden();
                await steady(page);
                expect(await inside(page, dialog(page).getByRole('button', { name: 'Qaytadan' }))).toBe(true);
                expect(calls.some((call) => call.name === 'probes')).toBe(false);
            });
        });
    }
}

test.describe('the smallest phone', () => {
    test.use({ viewport: { width: 320, height: 568 } });

    test('the number and every action stand on the screen, with every notice showing', async ({ page }) => {
        const { recognizer } = await openBoard(page, { probes: () => ({ status: 200, body: { data: { ...RESULT, time_is_limit: true } } }) });
        await readAloud(page, recognizer);
        recognizer.commit(WORDS.length);

        const value = dialog(page).locator('[data-result-score]');
        await expect(value).toHaveText('50', { timeout: 4_000 });
        await expect(dialog(page).locator('[data-sread-line="limit"]')).toBeVisible();
        await steady(page);
        expect(await inside(page, value)).toBe(true);

        for (const button of await dialog(page).locator('.game-result__action:visible').all()) {
            expect(await inside(page, button)).toBe(true);
        }
    });
});

test.describe('after the reading', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    test('a wrong mark is corrected and saved, and a cancelled correction changes nothing', async ({ page }) => {
        const { calls, recognizer } = await openBoard(page, {
            probes: (method) => ({ status: 200, body: { data: method === 'PATCH' ? { ...RESULT, wcpm: 60 } : RESULT } }),
        });
        await readAloud(page, recognizer);
        recognizer.commit(WORDS.length);
        await expect(dialog(page).locator('[data-result-score]')).toHaveText('50', { timeout: 4_000 });

        const third = page.locator('.sread-word').nth(2);
        const correct = await third.evaluate((node) => getComputedStyle(node).backgroundColor);

        for (const end of ['Bekor qilish', 'Saqlash']) {
            await dialog(page).getByRole('button', { name: 'Belgilarni tekshirish' }).click({ delay: 300 });
            await expect(dialog(page)).toBeHidden();
            await page.locator('.sread-review').getByRole('button', { name: 'Xato' }).click();
            await third.click();
            expect(await third.evaluate((node) => getComputedStyle(node).backgroundColor)).not.toBe(correct);
            await page.locator('.sread-controls').getByRole('button', { name: end }).click();
            await expect(dialog(page).locator('[data-result-score]')).toHaveText(end === 'Saqlash' ? '60' : '50');
        }

        const saved = calls.filter((call) => call.method === 'PATCH');
        expect(saved).toHaveLength(1);
        expect(saved[0].body.marks.filter((mark) => mark.state === 'error').map((mark) => mark.index)).toEqual([2]);
    });

    test('a result that did not reach the server is sent again from the dialog', async ({ page }) => {
        const { calls, recognizer } = await openBoard(page, {
            probes: (method, attempt) => (attempt === 1 ? { status: 503, body: { message: 'Raw server text' } } : { status: 200, body: { data: RESULT } }),
        });
        await readAloud(page, recognizer);
        recognizer.commit(WORDS.length);

        const resend = dialog(page).getByRole('button', { name: 'Qayta yuborish' });
        await expect(resend).toBeVisible({ timeout: 4_000 });
        await expect(resend).toBeFocused();
        await resend.click({ delay: 300 });

        await expect(dialog(page).locator('[data-result-score]')).toHaveText('50');
        expect(calls.filter((call) => call.name === 'clock')).toHaveLength(2);
    });

    test('a reading goes on by tapping when nobody listens', async ({ page }) => {
        const { calls, recognizer } = await openBoard(page);
        await page.locator('.game-setup__option', { hasText: 'Ovoz bilan' }).click();
        await page.locator('.game-setup__start').click();
        await expect.poll(() => recognizer.socket !== null, { timeout: 8_000 }).toBe(true);

        await expect(page.locator('.sread-countdown--listening')).toBeHidden({ timeout: 7_000 });
        await expect(page.locator('.sread-board')).toHaveAttribute('data-speech-refusal', 'speech_unavailable');
        await page.locator('.sread-word').first().click();
        await expect(page.locator('.sread-word').first()).toHaveClass(/sread-word--correct/);
        expect(calls.filter((call) => call.name === 'clock').map((call) => call.body.event)).toEqual(['begin']);
    });
});

test.describe('a key or a press that was meant for something else', () => {
    test.use({ viewport: { width: 1366, height: 768 } });

    test('Escape closes the result once, and the focus goes to the button that opens it again', async ({ page }) => {
        const { recognizer } = await openBoard(page);
        await readAloud(page, recognizer);
        recognizer.commit(WORDS.length);
        await expect(dialog(page)).toBeVisible({ timeout: 4_000 });

        await page.keyboard.press('Escape');
        await expect(dialog(page)).toBeHidden();
        await expect(page.getByRole('button', { name: 'Natija', exact: true })).toBeFocused();
        await page.keyboard.press('Escape');
        await page.waitForTimeout(300);
        await expect(dialog(page)).toBeHidden();
    });

    test('Escape on the exit question leaves the reading and its microphone running', async ({ page }) => {
        const { calls, recognizer } = await openBoard(page);
        await readAloud(page, recognizer);
        recognizer.commit(3);
        await page.locator('[x-on\\:click="requestExit()"]').click();
        await expect(page.locator('#speed-reading-exit-modal-title')).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(page.locator('#speed-reading-exit-modal-title')).toBeHidden();

        recognizer.say({ type: 'commit', words: WORDS.slice(3).map((text) => ({ text })) });
        await expect(dialog(page)).toBeVisible({ timeout: 4_000 });
        expect(calls.at(-1).body.marks).toHaveLength(WORDS.length);
        expect(calls.at(-1).body.transcript).toContain(WORDS[4]);
    });

    test('the result waits for the answer to the exit question', async ({ page }) => {
        const { recognizer } = await openBoard(page);
        await readAloud(page, recognizer);
        await page.locator('[x-on\\:click="requestExit()"]').click();
        recognizer.commit(WORDS.length);

        await expect(page.locator('.sread-word--correct')).toHaveCount(WORDS.length);
        await page.waitForTimeout(700);
        await expect(dialog(page)).toBeHidden();
        await expect(page.getByText('belgilar saqlanmaydi')).toBeHidden();
        await page.locator('[role="alertdialog"]:visible [data-modal-cancel]').click();
        await expect(dialog(page).locator('[data-result-score]')).toHaveText('50');
        await page.waitForTimeout(150);
        await expect(dialog(page).locator('[data-result-main]')).toBeFocused();
        await dialog(page).locator('[data-result-close]').click({ delay: 300 });
        await expect(dialog(page)).toBeHidden();
        expect(await page.evaluate(() => document.body.style.overflow)).toBe('');
    });

    test('a key pressed as the result opens does not throw the reading away', async ({ page }) => {
        const { recognizer } = await openBoard(page);
        await readAloud(page, recognizer);
        await page.evaluate(() => {
            new MutationObserver((list, observer) => {
                const primary = document.querySelector('#speedReadingResult [data-result-main]');

                if (document.activeElement === primary) {
                    observer.disconnect();
                    window.pressedAtOpening = true;
                    primary.click();
                }
            }).observe(document.body, { subtree: true, childList: true, attributes: true });
        });
        await page.keyboard.down('Space');
        recognizer.commit(WORDS.length);
        await expect(dialog(page)).toBeVisible({ timeout: 4_000 });
        await page.keyboard.down('Space');
        await page.keyboard.up('Space');
        await expect(dialog(page)).toBeVisible();
        await page.waitForTimeout(350);
        await expect(dialog(page).locator('[data-result-score]')).toHaveText('50');

        await page.keyboard.press('Enter');
        await expect(dialog(page)).toBeHidden();
        await expect(page.locator('.game-setup__start')).toBeVisible();
    });

    test('Escape closes only the window on top', async ({ page }) => {
        await openBoard(page);
        await page.locator('.game-setup__cancel').click();
        const state = (name) => page.evaluate((key) => window.Alpine.$data(document.querySelector('.sread-board'))[key], name);
        await page.evaluate(() => {
            window.Alpine.$data(document.querySelector('.sread-board')).restartOpen = true;
        });
        await expect(page.locator('#speed-reading-restart-modal-title')).toBeVisible();
        await page.evaluate(() => {
            window.Alpine.$data(document.querySelector('.sread-board')).exitOpen = true;
        });
        await expect(page.locator('#speed-reading-exit-modal-title')).toBeVisible();

        await page.keyboard.press('Escape');
        expect([await state('exitOpen'), await state('restartOpen')]).toEqual([false, true]);
        await page.keyboard.press('Escape');
        expect(await state('restartOpen')).toBe(false);

        // By now the key is over: a dialog that is not open is refused for that reason alone.
        await page.waitForTimeout(100);
        expect(await page.evaluate(() => {
            const seen = [];
            const modal = window.uiModal({ close() { seen.push(this.modalActive); } });
            modal.requestClose();
            modal.modalActive = true;
            modal.requestClose();

            return seen;
        })).toEqual([true]);
    });
});

test('a correction that was not saved says so beside its button', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const { recognizer } = await openBoard(page, {
        probes: (method) => (method === 'PATCH' ? { status: 500, body: { message: 'Server Error' } } : { status: 200, body: { data: RESULT } }),
    });
    await readAloud(page, recognizer);
    recognizer.commit(WORDS.length);
    await dialog(page).getByRole('button', { name: 'Belgilarni tekshirish' }).click({ delay: 300, timeout: 4_000 });
    await expect(page.locator('.sread-review [aria-pressed="true"]')).toBeFocused();
    await page.locator('.sread-controls').getByRole('button', { name: 'Saqlash' }).click();

    const note = page.locator('.sread-controls [role="status"]:visible');
    await expect(note).toBeVisible();
    await expect(note).not.toContainText('Server Error');
    expect(await inside(page, note)).toBe(true);
    await expect(page.locator('[data-sread-save]')).toBeFocused();
});

test('the text follows the reader', async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 420 });
    const { recognizer } = await openBoard(page);
    await page.addStyleTag({ content: '.sread-text { font-size: 44px; line-height: 2 }' });
    await readAloud(page, recognizer);
    const current = page.locator('.sread-word--current');

    for (let count = 1; count <= 11; count += 1) {
        recognizer.commit(count);
        await expect(page.locator('.sread-word--correct')).toHaveCount(count);
    }

    await expect.poll(() => current.evaluate((node) => {
        const box = node.getBoundingClientRect();

        return box.top > 0 && box.bottom < window.innerHeight;
    })).toBe(true);
});

for (const [width, height] of [[568, 320], [592, 304]]) {
    test(`the number and the actions stand on a phone held sideways at ${width}x${height}`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        const { recognizer } = await openBoard(page);
        await readAloud(page, recognizer);
        recognizer.commit(WORDS.length);

        const value = dialog(page).locator('[data-result-score]');
        await expect(value).toHaveText('50', { timeout: 4_000 });
        await steady(page);
        expect(await inside(page, value)).toBe(true);
        for (const button of await dialog(page).locator('.game-result__action:visible').all()) {
            expect(await inside(page, button)).toBe(true);
            expect(await button.evaluate((node) => node.scrollWidth <= node.clientWidth + 1)).toBe(true);
        }
    });
}

test('a tapped reading shows its own numbers, and starting again leaves nothing of it', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const { calls } = await openBoard(page, {
        probes: (method, attempt, { marks }) => {
            const wrong = marks.filter((mark) => mark.state === 'error').length;

            return { status: 200, body: { data: { ...RESULT, words_read: marks.length, correct_count: marks.length - wrong, errors_count: wrong, elapsed_seconds: 65, probe_id: null } } };
        },
    });
    await page.locator('.game-setup__start').click();
    const words = page.locator('.sread-word');
    await expect(words.first()).toBeEnabled({ timeout: 8_000 });
    await words.first().click();
    expect(await words.first().evaluate((node) => node.getAnimations().some((move) => move.effect.getKeyframes().some((frame) => frame.scale === '0.93')))).toBe(true);
    await page.locator('.sread-controls .sread-button--error').click();

    for (let index = 2; index < WORDS.length; index += 1) {
        await words.nth(index).click();
    }

    await expect(dialog(page)).toHaveAttribute('data-tone', 'won');
    await expect(dialog(page).locator('[data-result-main]')).toBeFocused();
    const fact = (name) => dialog(page).locator(`[data-result-fact="${name}"]`);
    expect(await Promise.all(['words', 'correct', 'errors', 'time'].map((name) => fact(name).textContent()))).toEqual(['15 / 15', '14', '1', '1:05 / 0:30']);
    await expect(dialog(page).locator('[data-result-detail]')).toBeHidden();
    expect(calls.map((call) => call.name)).toEqual(['start', 'clock', 'probes']);

    await dialog(page).locator('[data-result-main]').click({ delay: 300 });
    await expect(dialog(page)).toBeHidden();
    await expect(page.locator('.sread-word--correct, .sread-word--error')).toHaveCount(0);
    await page.locator('.game-setup__cancel').click();
    await expect(page.locator('.game-setup__start')).toBeHidden();
    expect(await page.evaluate(() => document.body.style.overflow)).toBe('');
});

test('the keyboard walks a tapped reading word by word', async ({ page }) => {
    await openBoard(page);
    await page.locator('.game-setup__option', { hasText: 'Ovoz bilan' }).waitFor();
    await page.evaluate(() => window.Alpine.$data(document.querySelector('.sread-board')).chooseMode('tap'));
    await page.locator('.game-setup__start').click();
    const board = () => page.evaluate(() => window.Alpine.$data(document.querySelector('.sread-board')).phase);
    await expect.poll(board, { timeout: 8_000 }).toBe('running');
    await page.locator('[data-sread-index="0"]').click();

    for (let index = 1; index <= 3; index += 1) {
        await expect(page.locator(`[data-sread-index="${index}"]`)).toBeFocused();
        await page.keyboard.press('Enter');
    }

    await expect(page.locator('.sread-word--correct')).toHaveCount(4);
    await expect(page.locator('[data-sread-index="4"]')).toBeFocused();
    await page.keyboard.down('Enter');
    await expect(page.locator('[data-sread-index="5"]')).toBeFocused();
    await page.keyboard.down('Enter');
    await page.keyboard.up('Enter');
    expect(await page.locator('.sread-word--correct').count()).toBe(5);
});

test('an error is told from a right word without its colour', async ({ page }) => {
    const { recognizer } = await openBoard(page);
    await readAloud(page, recognizer);
    recognizer.commit(WORDS.length);
    await dialog(page).getByRole('button', { name: 'Belgilarni tekshirish' }).click({ delay: 300, timeout: 4_000 });
    await page.locator('.sread-review').getByRole('button', { name: 'Xato' }).click();
    await page.locator('.sread-word').nth(2).click();

    const line = (selector) => page.locator(selector).first().evaluate((node) => getComputedStyle(node).textDecorationLine);
    expect([await line('.sread-word--error'), await line('.sread-word--correct')]).toEqual(['underline', 'none']);
});

test('the cookie notice leaves no empty strip under the board', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await openBoard(page);
    const reserve = await page.evaluate(() => {
        const read = (name) => getComputedStyle(document.documentElement).getPropertyValue(name).trim();

        return { nav: read('--app-bottom-nav-height'), notice: document.querySelector('.edugames-cookie-consent__card').getBoundingClientRect() };
    });
    expect(reserve.nav).toBe('0px');
    expect(844 - reserve.notice.bottom).toBeLessThan(24);
});

test('a dialog taken from the page while open keeps nothing from the one beneath', async ({ page }) => {
    await openBoard(page);
    const beneath = await page.evaluate(async () => {
        const make = (log) => {
            const modal = window.uiModal({ close() { log.push('closed'); this.sync(false); } });
            Object.assign(modal, { $refs: { dialog: document.createElement('div') }, $nextTick: () => {}, focusInitialElement() {} });

            return modal;
        };
        const log = [];
        const lower = make(log);
        const upper = make([]);
        lower.sync(true);
        upper.sync(true);
        upper.destroy();
        upper.sync(true);

        document.addEventListener('keydown', () => lower.requestClose(), { once: true });
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));

        return log;
    });
    expect(beneath).toEqual(['closed']);
});
