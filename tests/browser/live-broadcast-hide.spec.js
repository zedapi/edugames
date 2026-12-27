import { execFileSync, spawn } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { ROOT } from './support/play-page.mjs';

const ORIGIN = 'http://127.0.0.1:8162';
const CONTROL_PORT = 8163;
const PAGE = `${ORIGIN}/admin/live-broadcast`;
const UPDATES = '**/livewire*/update';
const SECRET = 'live-test-live-test-live-test-live-test';
const LOGIN = 'live-browser-spec';
const PASSWORD = 'browser-spec-password';
const STREAM_KEY = 'browser-spec-key';
const HIDE = "O'yinni yashirish";
const SHOW = "O'yinni ko'rsatish";
const END = 'Efirni tugatish';
const UNCERTAIN = `"${HIDE}" bajarilmagan bo'lishi mumkin.`;
const NO_CONNECTION = "Sayt bilan aloqa yo'q";
const SITE_ERROR = 'Sayt xato javob qaytardi';
const OUTDATED = "Sahifadagi ma'lumot eskirgan bo'lishi mumkin.";
const NOT_CARRIED_OUT = `"${HIDE}" bajarilmadi.`;
const GAPS_MS = [200, 500, 1000];
const TAP_EVERY_MS = 500;

let home;
let application;
let control;
let signedIn;
let commands = [];
let commandAt = null;

const settings = () => ({
    ...process.env,
    PHP_CLI_SERVER_WORKERS: '4',
    APP_ENV: 'local',
    APP_DEBUG: 'false',
    APP_URL: ORIGIN,
    LARAVEL_STORAGE_PATH: path.join(home, 'storage'),
    DB_CONNECTION: 'sqlite',
    DB_URL: '',
    DB_DATABASE: path.join(home, 'database.sqlite'),
    CACHE_STORE: 'file',
    CACHE_LIMITER_STORE: 'file',
    SESSION_DRIVER: 'file',
    QUEUE_CONNECTION: 'sync',
    BROADCAST_CONNECTION: 'null',
    MAIL_MAILER: 'array',
    LOG_CHANNEL: 'single',
    REDIS_CLIENT: 'phpredis',
    REDIS_HOST: path.join(home, 'redis.sock'),
    REDIS_PORT: '0',
    REDIS_PASSWORD: '',
    TELEGRAM_BOT_TOKEN: '',
    ADMIN_PATH: 'admin',
    ADMIN_DOMAIN: '',
    ADMIN_EMAIL_SECOND_FACTOR_ENABLED: 'false',
    LIVE_BROADCAST_ENABLED: 'true',
    LIVE_BROADCAST_SECRET: SECRET,
    LIVE_INTERNAL_ALLOWLIST: '',
    LIVE_CONTROL_URL: `http://127.0.0.1:${CONTROL_PORT}`,
});

async function supervisor(route, body) {
    const response = await fetch(`${ORIGIN}/api/live/internal/${route}`, {
        method: body ? 'POST' : 'GET',
        headers: { 'X-Live-Secret': SECRET, 'Content-Type': 'application/json', Accept: 'application/json' },
        body: body && JSON.stringify(body),
    });

    expect(response.ok, `${route} answered ${response.status}`).toBe(true);

    return response.json();
}

const stored = async () => (await supervisor('desired')).session;

function startControl() {
    control = createServer(async (request, response) => {
        if (request.url !== '/control') return response.writeHead(404).end();

        const command = JSON.parse(Buffer.concat(await request.toArray()).toString());

        commands.push(command.desired === 'off' ? 'stop' : command.hidden ? 'hide' : 'resume');
        commandAt = Date.now();
        response.writeHead(200, { 'Content-Type': 'application/json' });
        response.end(JSON.stringify({ applied: true, shown: command.hidden ? 'card' : 'game', applied_at: Date.now() }));
    });

    return new Promise((resolve, reject) => control.once('error', reject).listen(CONTROL_PORT, '127.0.0.1', resolve));
}

async function signIn(browser) {
    const context = await browser.newContext({ locale: 'uz' });
    const page = await context.newPage();

    await page.goto(PAGE);
    await page.locator('input[id$="login"]').fill(LOGIN);
    await page.locator('input[type="password"]').fill(PASSWORD);
    await page.locator('button[type="submit"]').click();
    await page.waitForURL(PAGE);
    signedIn = await context.storageState();
    await context.close();
}

function watchPresses(page) {
    const open = new Set();

    page.on('request', (request) => {
        if (/Action/.test(request.postData() ?? '') && request.url().endsWith('/update')) open.add(request);
    });
    page.on('requestfinished', (request) => open.delete(request));
    page.on('requestfailed', (request) => open.delete(request));

    return () => open.size;
}

async function middleOf(button) {
    const { x, y, width, height } = await button.boundingBox();

    return [x + width / 2, y + height / 2];
}

async function tapUntilCarriedOut(page, { name, command, answersAfter }) {
    const place = await middleOf(page.getByRole('button', { name }));

    await page.route(UPDATES, async (route) => {
        if (/"mountAction"/.test(route.request().postData() ?? '')) await page.waitForTimeout(answersAfter);
        await route.continue();
    });
    await page.evaluate(() => {
        window.dialogAt = new Promise((resolve) => document.addEventListener('x-modal-opened', () => resolve(Date.now()), { once: true }));
    });

    const tapping = Date.now();
    let isUnder = false;

    while (!commands.includes(command) && Date.now() - tapping < 12_000) {
        await page.touchscreen.tap(...place);
        await page.waitForTimeout(TAP_EVERY_MS);

        isUnder ||= await page.evaluate(([x, y]) => {
            const button = document.querySelector('.fi-modal.fi-modal-open [data-live-lock]:disabled');
            const { left, right, top, bottom } = button?.getBoundingClientRect() ?? {};

            return left < x && x < right && top < y && y < bottom;
        }, place);
    }

    expect(isUnder, 'the disabled confirm button must lie under the taps').toBe(true);

    const dialogAt = await page.evaluate(() => window.dialogAt);
    expect(dialogAt - tapping).toBeGreaterThanOrEqual(answersAfter);

    return commandAt - dialogAt;
}

async function openPage(page, button) {
    await page.goto(PAGE);
    await expect(page.getByRole('button', { name: button })).toBeVisible();
    await page.waitForFunction(() => window.Alpine?.store('liveConnection'));
}

async function showTheGame(page) {
    const confirm = page.locator('.fi-modal').getByRole('button', { name: SHOW });

    await openPage(page, SHOW);
    await page.getByRole('button', { name: SHOW }).click();
    await confirm.click();
    await expect(page.getByRole('button', { name: HIDE })).toBeVisible();
    await expect(confirm).toBeHidden();
}

test.beforeEach(() => {
    commands = [];
});

test.use({ locale: 'uz', storageState: async ({}, use) => use(signedIn) });

test.beforeAll(async ({ browser }) => {
    expect(existsSync(path.join(ROOT, 'bootstrap/cache/config.php')), 'a cached configuration would replace the settings of this spec').toBe(false);
    if (await fetch(ORIGIN).then(() => true, () => false)) throw new Error(`${ORIGIN} is taken`);

    home = mkdtempSync(path.join(existsSync('/dev/shm') ? '/dev/shm' : tmpdir(), 'live-broadcast-'));
    for (const directory of ['app/public', 'logs', 'framework/cache/data', 'framework/sessions', 'framework/views']) {
        mkdirSync(path.join(home, 'storage', directory), { recursive: true });
    }

    const env = settings();

    writeFileSync(env.DB_DATABASE, '');
    execFileSync('php', ['-d', 'variables_order=EGPCS', path.join(ROOT, 'tests/browser/support/live-broadcast-setup.php'), env.DB_DATABASE, LOGIN, PASSWORD, STREAM_KEY], { cwd: ROOT, env, stdio: 'ignore' });
    await startControl();

    application = spawn('php', ['-d', 'variables_order=EGPCS', '-S', new URL(ORIGIN).host, path.join(ROOT, 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')], {
        cwd: path.join(ROOT, 'public'), env, stdio: 'ignore', detached: true,
    });
    await expect.poll(() => fetch(`${ORIGIN}/admin/login`).then(({ status }) => status, () => 0), { timeout: 15_000 }).toBe(200);
    expect(readdirSync(path.join(home, 'storage/framework/sessions')), 'the application does not run on the settings of this spec').not.toEqual([]);

    const session = await stored();
    await supervisor('report', {
        session_id: session.id,
        revision: session.revision,
        phase: 'live',
        reason: null,
        shown: 'game',
        first_frame_at: Date.now(),
        encoder: { fps: 30, speed: 1, dropped: 0, kbps: 6000 },
        restarts: 0,
        supervisor_started_at: Date.now(),
    });
    await signIn(browser);
});

test.afterAll(async () => {
    control?.close();
    control?.closeAllConnections();

    if (application && application.exitCode === null && application.signalCode === null) {
        await new Promise((resolve) => {
            application.once('exit', resolve);
            process.kill(-application.pid, 'SIGTERM');
        });
    }

    if (home) rmSync(home, { recursive: true, force: true });
});

for (const { width, height, hasTouch } of [{ width: 360, height: 740, hasTouch: true }, { width: 1280, height: 900, hasTouch: false }]) {
    test.describe(`at ${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch, isMobile: hasTouch });

        test('taps repeated at the place of Hide never bring the game back, a confirmed press does', async ({ page }) => {
            test.setTimeout(90_000);

            const openPresses = watchPresses(page);
            let shows = 0;

            await openPage(page, HIDE);

            for (const taps of [2, 3]) {
                for (const gap of GAPS_MS) {
                    const label = `${taps} taps ${gap} ms apart`;
                    const place = await middleOf(page.getByRole('button', { name: HIDE }));

                    for (let tap = 1; tap <= taps; tap += 1) {
                        if (tap > 1) await page.waitForTimeout(gap);
                        await (hasTouch ? page.touchscreen.tap(...place) : page.mouse.click(...place));
                    }

                    await expect(page.getByRole('button', { name: SHOW }).first(), label).toBeVisible();
                    await expect.poll(openPresses, label).toBe(0);
                    expect((await stored()).hidden, label).toBe(true);
                    expect(commands.filter((command) => command === 'resume'), label).toHaveLength(shows);

                    await showTheGame(page);
                    shows += 1;
                    expect((await stored()).hidden, label).toBe(false);
                    expect(commands.filter((command) => command === 'resume'), label).toHaveLength(shows);
                }
            }
        });
    });
}

test.describe('at 360x440', () => {
    test.use({ viewport: { width: 360, height: 440 }, hasTouch: true, isMobile: true });

    test('Show cannot be confirmed in the first two seconds of its dialog, however often the place is tapped', async ({ page }) => {
        await openPage(page, HIDE);
        await page.getByRole('button', { name: HIDE }).tap();
        await expect(page.getByRole('button', { name: SHOW })).toBeVisible();

        const waited = await tapUntilCarriedOut(page, { name: SHOW, command: 'resume', answersAfter: 2700 });

        expect(commands).toEqual(['hide', 'resume']);
        expect(waited).toBeGreaterThanOrEqual(2000);
        await expect(page.getByRole('button', { name: HIDE })).toBeVisible();
    });
});

test('a lost connection does not put a carried out command in doubt', async ({ page }) => {
    const alert = page.locator('.admin-live-bar [role="alert"]');

    await openPage(page, HIDE);
    await page.getByRole('button', { name: HIDE }).click();
    await expect(page.getByRole('button', { name: SHOW })).toBeVisible();

    await page.context().setOffline(true);
    await expect(alert).toContainText(NO_CONNECTION);
    await expect(alert).toContainText(OUTDATED);
    await expect(alert).not.toContainText('bajarilma');

    await page.context().setOffline(false);
    await showTheGame(page);
});

const answerWith = (status) => (page) => page.route(UPDATES, (route) => route.fulfill({ status, contentType: 'text/html', body: `<h1>${status}</h1>` }));

for (const [name, problem, cut, mend] of [
    ['offline', NO_CONNECTION, (page) => page.context().setOffline(true), (page) => page.context().setOffline(false)],
    ['answered with 502', NO_CONNECTION, answerWith(502), (page) => page.unroute(UPDATES)],
    ['answered with 500', SITE_ERROR, answerWith(500), (page) => page.unroute(UPDATES)],
]) {
    test(`a Hide that was lost while ${name} is named and not sent again`, async ({ page }) => {
        const alert = page.locator('.admin-live-bar [role="alert"]');
        const dialogs = [];

        page.on('dialog', (dialog) => {
            dialogs.push(dialog.message());
            dialog.dismiss();
        });
        await openPage(page, HIDE);
        const before = await stored();

        await cut(page);
        await page.getByRole('button', { name: HIDE }).click();
        await expect(alert).toContainText(problem);
        await expect(alert).toContainText(UNCERTAIN);
        await expect(alert.getByRole('link')).toHaveAttribute('href', 'https://studio.youtube.com');
        await expect(page.locator('#livewire-error')).toHaveCount(0);

        await mend(page);
        await expect(alert).toContainText(NOT_CARRIED_OUT, { timeout: 10_000 });
        await expect(alert).not.toContainText(problem);
        await page.waitForResponse((response) => response.url().endsWith('/update') && response.ok());
        await expect(alert).toContainText(NOT_CARRIED_OUT);
        await expect(page.getByRole('button', { name: HIDE })).toBeVisible();
        expect(await stored()).toMatchObject({ hidden: false, revision: before.revision });
        expect(commands).toEqual([]);
        expect(dialogs).toEqual([]);

        await page.getByRole('button', { name: END }).click();
        await expect(page.locator('.fi-modal').getByRole('button', { name: END })).toBeVisible();
        await expect(alert).toContainText(NOT_CARRIED_OUT);
    });
}

test.describe('at 360x440, as the last case because it ends the broadcast', () => {
    test.use({ viewport: { width: 360, height: 440 }, hasTouch: true, isMobile: true });

    test('taps every half second at the place of End are refused for a moment only', async ({ page }) => {
        await openPage(page, END);

        const waited = await tapUntilCarriedOut(page, { name: END, command: 'stop', answersAfter: 1700 });

        expect(commands).toEqual(['stop']);
        expect(waited).toBeGreaterThanOrEqual(800);
        expect(waited).toBeLessThan(5000);
        expect((await stored()).desired).toBe('off');

        await expect(page.locator('.fi-modal').getByRole('button', { name: END })).toBeHidden();
        await page.waitForTimeout(500);
        await expect(page.locator('#live-state-heading')).toBeFocused();
    });
});
