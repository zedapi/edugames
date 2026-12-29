import { execFileSync, spawn } from 'node:child_process';
import { createHash, createHmac } from 'node:crypto';
import { existsSync, mkdirSync, mkdtempSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { ROOT } from './support/play-page.mjs';

const ORIGIN = 'http://127.0.0.1:8162';
const CONTROL_PORT = 8163;
const GAME_PORT = 8164;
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
const PUT_ON_AIR = 'Efirga chiqarish';
const TAKE_OFF_AIR = "O'yinni efirdan olish";
const SAVE_CAPTION = 'Yozuvni saqlash';
const MATCH_UNKNOWN = "O'yin hozir efirdami yoki yo'qmi, noma'lum.";
const MATCH = {
    room: 'a'.repeat(32), people: 'b'.repeat(32), status: 'ready', mode: 'math', created_at: 1, question_count: 0, too_long: [], questions: [],
    host: { name: 'Birinchi', connected: true, bot: false }, guest: { name: 'Ikkinchi', connected: true, bot: false }, subject: { id: 0, name: 'math' },
};
const OTHER = {
    ...MATCH, room: 'c'.repeat(32), people: 'd'.repeat(32), mode: 'subject', subject: { id: 0, name: 'Poytaxtlar' }, question_count: 1,
    host: { name: 'Abdurahmonjon Muhammadaliyev-Sinovov', connected: true, bot: false },
    guest: { name: 'Shahzodaxon Mirzarahimova-Sinovova', connected: true, bot: false },
    questions: [{ number: 1, text: 'Yaponiya poytaxti qaysi?', options: ['Tokio', 'Kioto'], correct: 'Tokio', image_url: '', image_unavailable: false }],
};
const GAPS_MS = [200, 500, 1000];
const TAP_EVERY_MS = 500;
const LATE_MS = 150;
const TURN = { tag: '@turn' };

let home;
let application;
let control;
let closed = null;
let gameServer;
let signedIn;
let commands = [];
let commandAt = null;
let hasSwitches = false;
let heard = null;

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
    LIVE_SHOW_LOCALES: 'uz',
    LIVE_CONTROL_URL: `http://127.0.0.1:${CONTROL_PORT}`,
    GAME_ONLINE_PORT: String(GAME_PORT),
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

function signedAnswer(request, response, label, payload, status = 200) {
    const answer = JSON.stringify(payload);
    const key = createHmac('sha256', SECRET).update(label).digest();
    const reply = ['res', status, request.headers['x-live-nonce'], createHash('sha256').update(answer).digest('hex')];

    response.writeHead(status, { 'Content-Type': 'application/json', 'X-Live-Signature': createHmac('sha256', key).update(reply.join('\n')).digest('hex') });
    response.end(answer);
}

function startGameServer() {
    gameServer = createServer(async (request, response) => {
        const { room } = JSON.parse(Buffer.concat(await request.toArray()).toString());

        if (room && room === closed) return signedAnswer(request, response, 'live-game:v2', { error: 'room_gone' }, 404);
        signedAnswer(request, response, 'live-game:v2', request.url.endsWith('/rooms') ? { rooms: [OTHER] } : { room: room === OTHER.room ? OTHER : MATCH });
    });

    return new Promise((resolve, reject) => gameServer.once('error', reject).listen(GAME_PORT, '127.0.0.1', resolve));
}

function changeSession(change) {
    execFileSync('php', ['-r', '(new PDO("sqlite:".$argv[1], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]))->exec("update live_sessions set ".$argv[2]);', path.join(home, 'database.sqlite'), change], { stdio: 'ignore' });
}

function startControl() {
    control = createServer(async (request, response) => {
        if (hasSwitches && request.url === '/state') return signedAnswer(request, response, 'live-control:v2', { version: 2, sound: true, game: true, sound_switches: true, show: ['uz'] });
        if (request.url !== '/control') return response.writeHead(404).end();

        const { session: command } = JSON.parse(Buffer.concat(await request.toArray()).toString());

        commands.push(command.desired === 'off' ? 'stop' : command.hidden ? 'hide' : 'resume');
        commandAt = Date.now();
        signedAnswer(request, response, 'live-control:v2', { version: 2, applied: true, shown: command.hidden ? 'card' : 'game', revision: command.revision, applied_at: Date.now(), sound: heard });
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

async function delayTimers(page) {
    await page.evaluate((late) => {
        const { setTimeout } = window;

        window.setTimeout = (callback, wait = 0, ...rest) => setTimeout(callback, Math.max(wait, late), ...rest);
    }, LATE_MS);
}

async function watchFirstFrame(page, selector) {
    await page.evaluate((shown) => {
        window.shownAt = new Promise((resolve) => {
            new MutationObserver((changes, observer) => {
                if (! document.querySelector(shown)) return;
                observer.disconnect();
                window.requestAnimationFrame(() => resolve(window.scrollY));
            }).observe(document.body, { childList: true, subtree: true });
        });
    }, selector);
}

async function expectFreeOfTopBar(page, name) {
    const button = page.getByRole('button', { name, exact: true });

    await page.waitForTimeout(500);
    await expect(button).toBeInViewport({ ratio: 1 });
    expect(await button.evaluate((element) => {
        const { left, top, width } = element.getBoundingClientRect();

        return element.contains(document.elementFromPoint(left + width / 2, top + 2));
    }), `${name} lies under the top bar`).toBe(true);
}

const scrolledIn = (dialog) => dialog.evaluate((element) => Math.max(...[...element.querySelectorAll('.fi-modal-window-ctn, .fi-modal-window')].map((part) => part.scrollTop)));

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
test.afterEach(({ page }) => page.unrouteAll({ behavior: 'ignoreErrors' }));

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
    await startGameServer();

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
    gameServer?.close();
    gameServer?.closeAllConnections();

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

test.describe('at 360x370', () => {
    test.use({ viewport: { width: 360, height: 370 }, hasTouch: true, isMobile: true });

    test('Show cannot be confirmed in the first two seconds of its dialog, however often the place is tapped', async ({ page }) => {
        await openPage(page, HIDE);
        await page.getByRole('button', { name: HIDE }).tap();
        await expect(page.getByRole('button', { name: SHOW })).toBeVisible();
        await expect(page.locator('#live-state-heading')).toBeFocused();
        await page.evaluate(() => window.scrollTo(0, 0));

        const waited = await tapUntilCarriedOut(page, { name: SHOW, command: 'resume', answersAfter: 2700 });

        expect(commands).toEqual(['hide', 'resume']);
        expect(waited).toBeGreaterThanOrEqual(2000);
        await expect(page.getByRole('button', { name: HIDE })).toBeVisible();
    });
});

test.describe('at 360x440', () => {
    test.use({ viewport: { width: 360, height: 440 }, hasTouch: true, isMobile: true });

    test('Hide moves a scrolled page in the step in which its buttons change', async ({ page }) => {
        await openPage(page, HIDE);
        await page.evaluate(() => window.scrollTo(0, 700));
        await watchFirstFrame(page, '[wire\\:click*="resume"]');
        await page.getByRole('button', { name: HIDE }).tap();
        await expect(page.locator('#live-state-heading')).toBeFocused();
        await page.waitForTimeout(500);

        const scrolled = await page.evaluate(() => window.scrollY);
        expect(scrolled).toBeLessThan(700);
        expect(await page.evaluate(() => window.shownAt)).toBe(scrolled);
        await showTheGame(page);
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

test.describe('in a real match broadcast', () => {
    const alert = (page) => page.locator('.admin-live-bar [role="alert"]');
    const offline = [(page) => page.context().setOffline(true), (page) => page.context().setOffline(false)];
    const press = {
        [PUT_ON_AIR]: (page) => page.locator('.fi-modal').getByRole('button', { name: PUT_ON_AIR }).click(),
        [TAKE_OFF_AIR]: (page) => page.getByRole('button', { name: TAKE_OFF_AIR }).click(),
        [SAVE_CAPTION]: (page) => page.getByRole('button', { name: SAVE_CAPTION }).click(),
    };

    async function prepare(page, command) {
        changeSession(command === TAKE_OFF_AIR ? `room_mark='${MATCH.room}', room_people='${MATCH.people}'` : 'room_mark=null, room_people=null');
        await openPage(page, HIDE);

        if (command === SAVE_CAPTION) await page.locator('#live-caption').fill('Yarim final');
        if (command !== PUT_ON_AIR) return;

        await page.locator('#live-room-pin').fill('123456');
        await page.locator('#live-room-pin').press('Enter');
        await page.getByRole('button', { name: PUT_ON_AIR }).click();
        await expect(page.locator('.fi-modal').getByRole('button', { name: PUT_ON_AIR })).toBeEnabled();
    }

    const chosen = `room_mark='${MATCH.room}', room_people='${MATCH.people}', room_state='on_air'`;
    const situation = (page) => page.locator('.admin-live-situation');
    const ownRoom = (page) => page.locator('.admin-live-room');

    test.beforeAll(() => changeSession("source='room', hidden=0"));
    test.afterAll(() => changeSession("source='demo', room_mark=null, room_people=null, room_state=null, caption=null"));

    for (const [name, command, problem, [cut, mend]] of [
        ['Put on air that was lost while offline', PUT_ON_AIR, NO_CONNECTION, offline],
        ['Put on air that was lost while answered with 500', PUT_ON_AIR, SITE_ERROR, [answerWith(500), (page) => page.unroute(UPDATES)]],
        ['Take off air that was lost while offline', TAKE_OFF_AIR, NO_CONNECTION, offline],
        ['a caption that was lost while offline', SAVE_CAPTION, NO_CONNECTION, offline],
    ]) {
        test(`${name} leaves the match in doubt until the site answers`, async ({ page }) => {
            await prepare(page, command);
            const before = await stored();

            await cut(page);
            await press[command](page);

            const places = command === PUT_ON_AIR ? [alert(page), page.locator('.fi-modal [role="alert"]')] : [alert(page)];
            for (const place of places) {
                await expect(place).toContainText(problem);
                await expect(place).toContainText(`"${command}" bajarilmagan bo'lishi mumkin.`);
                await page.waitForTimeout(300);
                await expect(place.getByText(MATCH_UNKNOWN)).toBeVisible({ visible: command !== SAVE_CAPTION });
                await expect(place.getByRole('link')).toHaveAttribute('href', 'https://studio.youtube.com');
            }

            await mend(page);
            await expect(alert(page)).toContainText(`"${command}" bajarilmadi.`, { timeout: 10_000 });
            await expect(alert(page)).not.toContainText(MATCH_UNKNOWN);
            expect(await stored()).toEqual(before);
            expect(commands).toEqual([]);
        });
    }

    test('Put on air that was carried out is not reported when only its answer was lost', async ({ page }) => {
        await prepare(page, PUT_ON_AIR);
        let isLost = false;
        await page.route(UPDATES, async (route) => {
            if (! isLost && /callMountedAction/.test(route.request().postData() ?? '')) {
                await route.fetch();
                isLost = true;
            }
            await (isLost ? route.abort() : route.continue());
        });

        await press[PUT_ON_AIR](page);
        await expect(alert(page).getByText(MATCH_UNKNOWN)).toBeVisible();
        expect((await stored()).room.mark).toBe(MATCH.room);

        await page.unroute(UPDATES);
        await expect(alert(page)).toHaveText('', { timeout: 10_000 });
        await expect(page.locator('.admin-live-situation')).toBeVisible();
        await expect(page.locator('.admin-live-situation').getByRole('button', { name: TAKE_OFF_AIR })).toBeVisible();
    });

    test('the focus goes to what a press has changed', async ({ page }) => {
        changeSession('room_mark=null, room_people=null, room_state=null');
        await openPage(page, HIDE);
        await page.locator('#live-room-pin').fill('123456');
        await page.locator('#live-room-pin').press('Enter');
        await expect(page.locator('#live-found-heading')).toBeFocused();

        await ownRoom(page).click();
        await expect(page.locator('#live-found-people')).toContainText(OTHER.host.name);
        await expect(page.locator('#live-found-heading')).toBeFocused();

        await page.getByText("Savollarni ko'rish").click();
        await expect(page.getByText(OTHER.questions[0].text)).toBeVisible();
        await page.getByRole('button', { name: PUT_ON_AIR }).click();
        await press[PUT_ON_AIR](page);
        await expect(situation(page)).toContainText(`${OTHER.host.name} va ${OTHER.guest.name}`);
        await expect(page.locator('#live-match-state')).toBeFocused();
        await page.getByText("Savollarni ko'rish").click();
        await expect(page.getByText(OTHER.questions[0].text)).toBeVisible();

        await press[TAKE_OFF_AIR](page);
        await expect(situation(page)).toContainText("O'yin tanlanmagan");
        await expect(page.locator('#live-match-state')).toBeFocused();
    });

    test('the page has moved to the found match before its button can be pressed', async ({ page }) => {
        changeSession('room_mark=null, room_people=null, room_state=null');
        await openPage(page, HIDE);
        await watchFirstFrame(page, '#live-found-heading');

        await page.locator('#live-room-pin').fill('123456');
        await page.locator('#live-room-pin').press('Enter');
        await expect(page.locator('#live-found-heading')).toBeFocused();
        await page.waitForTimeout(500);

        const scrolled = await page.evaluate(() => window.scrollY);
        expect(scrolled).toBeGreaterThan(0);
        expect(await page.evaluate(() => window.shownAt)).toBe(scrolled);
    });

    test('the focus goes to the notice of a refused match, however late the dialog gives it back', async ({ page }) => {
        const confirm = page.locator('.fi-modal').getByRole('button', { name: PUT_ON_AIR });
        const { people } = OTHER;

        changeSession('room_mark=null, room_people=null, room_state=null');
        await openPage(page, HIDE);
        await ownRoom(page).press('Enter');
        await expect(page.locator('#live-found-heading')).toBeFocused();
        await page.getByRole('button', { name: PUT_ON_AIR }).press('Enter');
        await expect(confirm).toBeEnabled();
        await delayTimers(page);
        OTHER.people = 'e'.repeat(32);
        await confirm.press('Enter');
        await expect(page.locator('#live-match-notice')).toContainText("O'yinchi yoki ism o'zgargan");
        OTHER.people = people;
        await page.waitForTimeout(LATE_MS * 5);
        await expect(page.locator('#live-match-notice')).toBeFocused();
    });

    test('a room that is being opened keeps the focus of its button', async ({ page }) => {
        changeSession('room_mark=null, room_people=null, room_state=null');
        await openPage(page, HIDE);
        let answer;
        await page.route(UPDATES, async (route) => {
            if (/chooseRoom/.test(route.request().postData() ?? '')) await new Promise((resolve) => { answer = resolve; });
            await route.continue();
        });

        await ownRoom(page).click();
        await expect(ownRoom(page)).toHaveAttribute('aria-busy', 'true');
        await expect(ownRoom(page)).toBeFocused();
        answer();
        await expect(page.locator('#live-found-heading')).toBeFocused();
        await expect(ownRoom(page)).not.toHaveAttribute('aria-busy');
    });

    test('hiding a match in a low window does not move the page', async ({ browser }) => {
        const context = await browser.newContext({ locale: 'uz', storageState: signedIn, viewport: { width: 1366, height: 650 } });
        const page = await context.newPage();

        changeSession(`${chosen}, hidden=0, last_report_at=datetime('now', '+1 day')`);
        await openPage(page, HIDE);
        await page.getByRole('button', { name: HIDE }).click();
        await expect(page.locator('#live-match-state')).toBeFocused();
        await page.waitForTimeout(500);
        expect(await page.evaluate(() => window.scrollY)).toBe(0);
        await expect(page.getByRole('button', { name: SHOW })).toBeInViewport({ ratio: 1 });
        changeSession("hidden=0, last_report_at=datetime('now')");
        await context.close();
    });

    for (const [width, height, isPhone] of [[390, 664, true], [390, 844, true], [1280, 900, false]]) {
        test(`the result of a press is on the screen and has the focus at ${width}x${height}`, async ({ browser }) => {
            test.setTimeout(60_000);
            const context = await browser.newContext({ locale: 'uz', storageState: signedIn, viewport: { width, height }, hasTouch: isPhone, isMobile: isPhone });
            const page = await context.newPage();
            const people = OTHER.people;
            const notice = page.locator('#live-match-notice');
            const isShown = async (...places) => {
                await page.waitForTimeout(300);
                for (const place of places) {
                    await expect(place).toBeInViewport({ ratio: 1 });
                    if (isPhone) expect((await place.boundingBox()).y).toBeGreaterThan(125);
                }
            };

            changeSession('room_mark=null, room_people=null, room_state=null');
            await openPage(page, HIDE);
            await ownRoom(page).click();
            await expect(page.locator('#live-found-heading')).toBeFocused();
            await isShown(page.locator('#live-found-heading'), page.locator('#live-found-people').getByText(OTHER.guest.name));

            await page.getByRole('button', { name: PUT_ON_AIR }).click();
            await expect(page.locator('.fi-modal').getByRole('button', { name: PUT_ON_AIR })).toBeEnabled();
            OTHER.people = 'e'.repeat(32);
            await press[PUT_ON_AIR](page);
            await expect(notice).toContainText("O'yinchi yoki ism o'zgargan");
            await expect(notice).toBeFocused();
            await isShown(notice, page.locator('#live-found-people').getByText(OTHER.guest.name));

            closed = OTHER.room;
            await page.locator('#live-found-heading').focus();
            await expect(page.locator('#live-found-heading')).toHaveCount(0, { timeout: 10_000 });
            await expect(notice).toBeFocused();
            closed = null;
            OTHER.people = people;

            changeSession(`${chosen}, last_report_at=datetime('now', '+1 day')`);
            await openPage(page, HIDE);
            await page.getByRole('button', { name: HIDE }).click();
            await expect(page.locator('#live-match-state')).toBeFocused();
            await isShown(page.locator('#live-match-state'), situation(page).getByText('Birinchi va Ikkinchi'));
            if (! isPhone) expect(await page.evaluate(() => window.scrollY)).toBe(0);

            await page.getByRole('button', { name: SHOW }).click();
            await page.locator('.fi-modal').getByRole('button', { name: SHOW }).click();
            await expect(page.getByRole('button', { name: HIDE })).toBeVisible();
            await expect(page.locator('#live-match-state')).toBeFocused();
            await isShown(page.locator('#live-match-state'));

            await page.locator('#live-caption').fill('Yarim final');
            await page.getByRole('button', { name: SAVE_CAPTION }).click();
            await expect.poll(async () => (await stored()).room.caption).toBe('Yarim final');
            await expect(page.locator('#live-caption')).toBeFocused();
            changeSession("caption=null, last_report_at=datetime('now')");
            await context.close();
        });

        test(`taps repeated at the place of Hide do not take the match off air at ${width}x${height}`, async ({ browser }) => {
            const context = await browser.newContext({ locale: 'uz', storageState: signedIn, viewport: { width, height }, hasTouch: isPhone, isMobile: isPhone });
            const page = await context.newPage();

            for (const gap of GAPS_MS) {
                changeSession(`${chosen}, hidden=0`);
                await openPage(page, HIDE);
                const place = await middleOf(page.getByRole('button', { name: HIDE }));

                for (let tap = 0; tap < 4; tap += 1) {
                    await (isPhone ? page.touchscreen.tap(...place) : page.mouse.click(...place));
                    await page.waitForTimeout(gap);
                }
                await page.waitForTimeout(500);
                expect((await stored())).toMatchObject({ hidden: true, room: { mark: MATCH.room } });
            }
            changeSession('hidden=0');
            await context.close();
        });
    }

    test('a caption that was stored before the connection broke is not reported', async ({ page }) => {
        changeSession(`${chosen}, caption='Final'`);
        await openPage(page, HIDE);
        await page.context().setOffline(true);
        await press[SAVE_CAPTION](page);
        await expect(alert(page)).toContainText(`"${SAVE_CAPTION}" bajarilmagan bo'lishi mumkin.`);

        await page.context().setOffline(false);
        await expect(alert(page)).toHaveText('', { timeout: 10_000 });
        changeSession('caption=null');
    });

    for (const [width, height] of [[360, 740], [768, 1024], [1280, 900]]) {
        test(`the sound switches say what is stored and what is on air at ${width}x${height}`, async ({ browser }) => {
            const context = await browser.newContext({ locale: 'uz', storageState: signedIn, viewport: { width, height } });
            const page = await context.newPage();
            const music = page.getByRole('switch', { name: 'Efirda musiqa' });
            const effects = page.getByRole('switch', { name: 'Efirda effektlar' });
            const status = page.locator('#live-sound-status');

            changeSession(`${chosen}, music_on=1, effects_on=1, last_report_at=datetime('now', '+1 day')`);
            await openPage(page, HIDE);
            await expect(music).toBeDisabled();
            await expect(status).toContainText('javob bermayapti');

            hasSwitches = true;
            await expect(music).toBeEnabled({ timeout: 10_000 });
            await expect(music).toHaveAttribute('aria-checked', 'true');
            heard = null;
            await music.focus();
            await page.keyboard.press('Space');
            await expect(music).toHaveAttribute('aria-checked', 'false');
            await expect(music).toBeFocused();
            await expect(status).toHaveText('Saqlandi.');
            expect((await stored()).sound).toEqual({ music: false, effects: true });

            heard = { music: false, effects: false };
            await effects.click();
            await expect(effects).toHaveAttribute('aria-checked', 'false');
            await expect(status).toHaveText('Efirda ham hozir shunday.');
            await expect(page.locator('.fi-no-notification')).toHaveCount(0);
            for (const item of [music, effects]) {
                const { x, width: wide, height: high } = await item.boundingBox();
                expect(high).toBeGreaterThanOrEqual(44);
                expect(x + wide).toBeLessThanOrEqual(width);
            }
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);

            hasSwitches = false;
            changeSession("music_on=1, effects_on=1, sound_on_air=null, last_report_at=datetime('now')");
            await context.close();
        });
    }

    test('a sound switch that was lost is judged by its own value', async ({ page }) => {
        const music = page.getByRole('switch', { name: 'Efirda musiqa' });
        const status = page.locator('#live-sound-status > span:visible');

        hasSwitches = true;
        for (const [stored, message] of [['music_on=0', ''], ['effects_on=0', '"Efir ovozi" bajarilmadi.']]) {
            changeSession(`${chosen}, music_on=1, effects_on=1`);
            await openPage(page, HIDE);
            await expect(music).toBeEnabled({ timeout: 10_000 });
            await page.context().setOffline(true);
            await music.click();
            await expect(alert(page)).toContainText('"Efir ovozi" bajarilmagan bo\'lishi mumkin.');
            await expect(status).toHaveText('"Efir ovozi" bajarilmagan bo\'lishi mumkin.');
            changeSession(stored);
            await page.context().setOffline(false);
            await expect(alert(page)).not.toContainText("bo'lishi mumkin", { timeout: 10_000 });
            await (message ? expect(alert(page)).toContainText(message) : expect(alert(page)).toHaveText(''));
            await (message ? expect(status).toContainText(message) : expect(status).toHaveText('Saqlandi.'));
        }

        await page.evaluate(() => {
            window.writes = 0;
            new MutationObserver((changes) => { window.writes += changes.length; }).observe(document.getElementById('live-sound-status'), { childList: true, characterData: true, subtree: true });
        });
        for (let poll = 0; poll < 3; poll++) await page.waitForResponse((response) => response.url().endsWith('/update'));
        await expect(status).toContainText('"Efir ovozi" bajarilmadi.');
        expect(await page.evaluate(() => window.writes)).toBe(0);
        hasSwitches = false;
        await music.click();
        await expect(status).toContainText('javob bermayapti');
        hasSwitches = true;
        await expect(status).toContainText('"Efir ovozi" bajarilmadi.', { timeout: 10_000 });
        await music.click();
        await expect(music).toHaveAttribute('aria-checked', 'false');
        await expect(status).toHaveText('Saqlandi.');

        await page.context().setOffline(true);
        await expect(status).toHaveText(OUTDATED);
        await page.context().setOffline(false);
        await expect(status).toHaveText('Saqlandi.', { timeout: 10_000 });
        hasSwitches = false;
        changeSession('music_on=1, effects_on=1');
    });

    test('a second tap or a held key does not turn a sound switch back', async ({ browser }) => {
        const context = await browser.newContext({ locale: 'uz', storageState: signedIn, viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });
        const page = await context.newPage();
        const music = page.getByRole('switch', { name: 'Efirda musiqa' });
        const isOn = async () => (await stored()).sound.music;

        hasSwitches = true;
        heard = null;
        changeSession(`${chosen}, music_on=1, effects_on=1, last_report_at=datetime('now', '+1 day')`);
        await openPage(page, HIDE);
        await expect(music).toBeEnabled({ timeout: 10_000 });

        for (const afterChange of [0, 300]) {
            const before = await isOn();

            await music.evaluate((button, wait) => {
                window.secondTap = new Promise((resolve) => {
                    new MutationObserver((changes, observer) => {
                        observer.disconnect();
                        window.setTimeout(() => resolve(button.click()), wait);
                    }).observe(button, { attributeFilter: ['aria-checked'] });
                });
            }, afterChange);
            await music.tap();
            await page.evaluate(() => window.secondTap);
            await page.waitForTimeout(1000);
            expect(await isOn()).toBe(! before);
            await expect(music).toHaveAttribute('aria-checked', String(! before));
        }

        commands = [];
        await music.focus();
        for (let held = 0; held < 40; held++) {
            await page.keyboard.down('Enter');
            await page.waitForTimeout(50);
        }
        await page.keyboard.up('Enter');
        await page.waitForTimeout(500);
        expect(commands).toHaveLength(1);
        expect(await isOn()).toBe(false);

        hasSwitches = false;
        changeSession('music_on=1, effects_on=1');
        await context.close();
    });

    test('a refused sound switch keeps the focus and works again when it is unlocked', async ({ page }) => {
        const music = page.getByRole('switch', { name: 'Efirda musiqa' });

        hasSwitches = true;
        changeSession(`${chosen}, music_on=1, effects_on=1, last_report_at=datetime('now', '+1 day')`);
        await openPage(page, HIDE);
        await expect(music).toBeEnabled({ timeout: 10_000 });
        await music.focus();
        hasSwitches = false;
        await page.keyboard.press('Space');
        await expect(music).toHaveAttribute('aria-disabled', 'true');
        await expect(music).toBeFocused();
        await expect(page.locator('.fi-no-notification')).toHaveCount(1);

        commands = [];
        await page.keyboard.press('Space');
        await page.waitForTimeout(500);
        expect(commands).toEqual([]);

        hasSwitches = true;
        await expect(music).not.toHaveAttribute('aria-disabled', 'true', { timeout: 10_000 });
        await expect(music).toBeFocused();
        await page.keyboard.press('Space');
        await expect(music).toHaveAttribute('aria-checked', 'false');
        hasSwitches = false;
        changeSession('music_on=1, effects_on=1');
    });

    test('a lost connection marks the match as old', async ({ page }) => {
        const mark = page.locator('.admin-live-match .admin-live-stale');

        changeSession(chosen);
        await openPage(page, HIDE);
        await expect(situation(page)).toContainText('Birinchi va Ikkinchi');
        await expect(mark).toBeHidden();

        await page.context().setOffline(true);
        await expect(mark).toBeVisible();
        await expect(situation(page)).toHaveCSS('filter', 'grayscale(1)');
        await page.context().setOffline(false);
        await expect(mark).toBeHidden();
    });

    for (const [width, height] of [[360, 640], [390, 664]]) {
        test(`the question before a match goes on air opens at its top at ${width}x${height}`, async ({ browser }) => {
            const context = await browser.newContext({ locale: 'uz', storageState: signedIn, viewport: { width, height }, hasTouch: true, isMobile: true });
            const page = await context.newPage();
            const dialog = page.locator('.fi-modal.fi-modal-open');

            changeSession(chosen);
            await openPage(page, HIDE);
            await ownRoom(page).tap();
            await page.getByRole('button', { name: PUT_ON_AIR }).tap();
            await expect(dialog.getByRole('button', { name: 'Orqaga' })).toBeFocused();
            await page.waitForTimeout(500);

            for (const text of ["Shu o'yin efirga chiqsinmi?", OTHER.host.name, OTHER.guest.name]) {
                await expect(dialog.getByText(text, { exact: true })).toBeInViewport({ ratio: 1 });
            }
            await expect(dialog).toContainText('(Birinchi va Ikkinchi)');
            await context.close();
        });
    }

    test('the names on air are on the first screen of a phone', async ({ browser }) => {
        const context = await browser.newContext({ locale: 'uz', storageState: signedIn, viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });
        const page = await context.newPage();

        changeSession(chosen);
        await openPage(page, HIDE);
        await expect(situation(page).getByText('Birinchi va Ikkinchi')).toBeInViewport({ ratio: 1 });
        expect((await page.locator('#live-caption').boundingBox()).width).toBeGreaterThan(250);

        await ownRoom(page).tap();
        await page.getByText("Savollarni ko'rish").tap();
        await expect(page.locator('.admin-live-questions')).toHaveCSS('max-height', 'none');
        await context.close();
    });

    test('a lost connection without a command does not name the match', async ({ page }) => {
        await prepare(page, TAKE_OFF_AIR);
        await page.context().setOffline(true);
        await expect(alert(page)).toContainText(OUTDATED);
        await expect(alert(page).getByText(MATCH_UNKNOWN)).toBeHidden();
        await page.context().setOffline(false);
    });
});

const TOURNAMENT = 'Botlar turniri';
const PLAN = {
    version: '1-0123456789ab', format: 'knockout4', rounds: 9, used: [10, 8],
    matches: [[90, 's', 'sage', 'swift', 21, 17], [230, 's', 'steady', 'hasty', 14, 0], [370, 'f', 'sage', 'steady', 19, 18]],
    champion: 'sage', finalist: 'steady', half: ['swift', 'hasty'], final_second: 500, end_second: 576,
};

const onAir = `source='room', hidden=0, room_mark='${MATCH.room}', room_people='${MATCH.people}', room_state='on_air'`;
const offAir = "source='demo', hidden=0, room_mark=null, room_people=null, room_state=null";

for (const [width, height] of [[844, 390], [1024, 600], [1366, 768]]) {
    test(`the commands are not under the top bar after a command at ${width}x${height}`, async ({ browser }) => {
        test.setTimeout(60_000);
        const context = await browser.newContext({ locale: 'uz', storageState: signedIn, viewport: { width, height } });
        const page = await context.newPage();
        const dialog = page.locator('.fi-modal.fi-modal-open');

        changeSession(`${onAir}, last_report_at=datetime('now', '+1 day')`);
        await openPage(page, HIDE);
        await page.getByRole('button', { name: TAKE_OFF_AIR }).click();
        await expect(page.getByRole('button', { name: TAKE_OFF_AIR })).toHaveCount(0);
        await expect(page.locator('#live-match-state')).toBeFocused();
        await expectFreeOfTopBar(page, HIDE);

        await page.locator('#live-room-pin').fill('123456');
        await page.locator('#live-room-pin').press('Enter');
        await page.getByRole('button', { name: PUT_ON_AIR }).click();
        await dialog.getByRole('button', { name: PUT_ON_AIR }).click();
        await expect(page.getByRole('button', { name: TAKE_OFF_AIR })).toBeVisible();
        await expect(page.locator('#live-match-state')).toBeFocused();
        await expectFreeOfTopBar(page, HIDE);

        await page.evaluate(() => window.scrollTo(0, 700));
        await page.getByRole('button', { name: HIDE }).dispatchEvent('click');
        await expect(page.getByRole('button', { name: SHOW })).toBeVisible();
        await expect(page.locator('#live-match-state')).toBeFocused();
        await expectFreeOfTopBar(page, SHOW);
        await expect(page.locator('#live-match-state')).toBeInViewport({ ratio: 1 });

        changeSession(offAir);
        await context.close();
    });
}

test('a held Enter does not open the question before a match goes on air at its end', async ({ browser }) => {
    const context = await browser.newContext({ locale: 'uz', storageState: signedIn, viewport: { width: 667, height: 375 } });
    const page = await context.newPage();
    const dialog = page.locator('.fi-modal.fi-modal-open');

    changeSession(onAir);
    await openPage(page, HIDE);
    await page.locator('.admin-live-room').click();
    await page.evaluate(() => document.addEventListener('x-modal-opened', () => {
        document.activeElement.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', repeat: true, bubbles: true }));
    }));
    await page.getByRole('button', { name: PUT_ON_AIR }).press('Enter');
    await expect(dialog.getByRole('button', { name: 'Orqaga' })).toBeFocused();
    await page.waitForTimeout(LATE_MS * 5);
    expect(await scrolledIn(dialog)).toBe(0);
    changeSession(offAir);
    await context.close();
});

test.describe('dialogs in both engines', TURN, () => {
    test.describe.configure({ mode: 'default' });

    test('the question before a match goes on air opens at its top on a phone held sideways', async ({ browser }) => {
        const context = await browser.newContext({ locale: 'uz', storageState: signedIn, viewport: { width: 667, height: 375 }, hasTouch: true, isMobile: true });
        const page = await context.newPage();
        const dialog = page.locator('.fi-modal.fi-modal-open');

        changeSession(`source='room', hidden=0, room_mark='${MATCH.room}', room_people='${MATCH.people}', room_state='on_air'`);
        await openPage(page, HIDE);
        await page.locator('.admin-live-room').tap();
        await page.getByRole('button', { name: PUT_ON_AIR }).tap();
        await expect(dialog.getByRole('button', { name: 'Orqaga' })).toBeFocused();
        await page.waitForTimeout(LATE_MS * 5);

        await expect(dialog.getByText("Shu o'yin efirga chiqsinmi?", { exact: true })).toBeInViewport({ ratio: 1 });
        expect(await scrolledIn(dialog)).toBe(0);
        changeSession("source='demo', room_mark=null, room_people=null, room_state=null");
        await context.close();
    });

    test('the length chosen before the answer to the kind keeps the focus and is the one that is sent', async ({ browser }) => {
        const context = await browser.newContext({ locale: 'uz', storageState: signedIn, viewport: { width: 1280, height: 800 } });
        const page = await context.newPage();
        const dialog = page.locator('.fi-modal.fi-modal-open');
        const minutes = dialog.locator('select').last();

        hasSwitches = true;
        changeSession("active_slot=null, phase='ended'");
        await openPage(page, 'Efirni boshlash');
        await page.getByRole('button', { name: 'Efirni boshlash' }).press('Enter');
        await expect(dialog.getByRole('radio').first()).toBeFocused();
        await page.route(UPDATES, async (route) => {
            await page.waitForTimeout(LATE_MS * 5);
            await route.continue();
        });
        await dialog.getByText(TOURNAMENT, { exact: true }).click();
        await page.keyboard.press('Tab');
        await page.keyboard.press('Tab');
        await page.keyboard.press('ArrowDown');
        await expect(minutes).toHaveValue('60');

        await expect(minutes.locator('option')).toHaveText([/15 daqiqa/, /30 daqiqa/, /45 daqiqa/]);
        await expect(minutes).toBeFocused();
        const shown = await minutes.inputValue();
        await expect.poll(() => page.evaluate(() => String(window.Livewire.all().map(({ ephemeral }) => ephemeral?.mountedActions?.at(-1)?.data?.minutes).find(Boolean)))).toBe(shown);

        await page.unrouteAll({ behavior: 'wait' });
        await dialog.getByRole('button', { name: 'Efirni boshlash' }).click();
        await expect(page.getByRole('button', { name: END })).toBeVisible();
        hasSwitches = false;
        await context.close();
    });

    test('an Enter held on the start through a refusal does not start what the refusal has put in the form', async ({ page }) => {
        const { dialog, start, minutes } = await startForm(page);
        const refusal = page.getByText("Efir vaqtini ro'yxatdan tanlang.");

        await minutes.selectOption('60');
        await page.route(UPDATES, (route) => route.abort());
        await dialog.getByText(TOURNAMENT, { exact: true }).click();
        await expect(dialog.getByRole('alert')).toContainText("aloqa yo'q", { timeout: 8000 });
        await expect(start).toBeEnabled();
        await page.unrouteAll({ behavior: 'wait' });
        await start.focus();

        let after = 0;
        for (let presses = 0; presses < 200 && after < 14; presses += 1) {
            await page.keyboard.down('Enter');
            await page.waitForTimeout(50);
            if (await refusal.isVisible()) after += 1;
        }
        await page.keyboard.up('Enter');

        await expect(refusal).toBeVisible();
        await expect(minutes).toHaveValue('30');
        await expect(start).toBeFocused();
        expect(started()).toBe(false);

        await page.keyboard.press('Enter');
        await expect(page.getByRole('button', { name: END })).toBeVisible();
        expect(started()).toEqual({ source: 'show', locale: 'uz', minutes: 30 });
        hasSwitches = false;
    });

    for (const name of [SHOW, END]) {
        test(`the focus stays in the question of "${name}" while its answer is awaited`, async ({ page }) => {
            const dialog = page.locator('.fi-modal.fi-modal-open');
            const confirm = dialog.getByRole('button', { name, exact: true });

            changeSession("source='demo', hidden=0, shown='game'");
            await openPage(page, HIDE);
            if (name === SHOW) {
                await page.getByRole('button', { name: HIDE }).click();
                await expect(page.locator('#live-state-heading, #live-show-state').first()).toBeFocused();
            }
            await page.getByRole('button', { name, exact: true }).press('Enter');
            await expect(confirm).toBeEnabled();
            await page.route(UPDATES, async (route) => {
                await page.waitForTimeout(LATE_MS * 5);
                await route.abort();
            });
            await confirm.press('Enter');
            await expect(confirm).toBeDisabled();
            await page.waitForTimeout(LATE_MS);
            expect(await dialog.evaluate((element) => element.contains(document.activeElement))).toBe(true);

            await expect(confirm).toBeEnabled();
            await expect(confirm).toBeFocused();
            changeSession("source='demo', hidden=0, shown='game'");
        });
    }
});

const startForm = async (page) => {
    const dialog = page.locator('.fi-modal.fi-modal-open');

    hasSwitches = true;
    changeSession("active_slot=null, phase='ended'");
    await openPage(page, 'Efirni boshlash');
    await page.getByRole('button', { name: 'Efirni boshlash' }).press('Enter');
    await expect(dialog.getByRole('radio').first()).toBeFocused();
    await page.waitForTimeout(1000);

    return { dialog, start: dialog.getByRole('button', { name: 'Efirni boshlash' }), locale: dialog.locator('select').first(), minutes: dialog.locator('select').last() };
};
const started = () => JSON.parse(execFileSync('php', ['-d', 'display_startup_errors=0', '-d', 'display_errors=stderr', '-r', 'echo json_encode((new PDO("sqlite:".$argv[1]))->query("select source, locale, cast(round((julianday(ends_at) - julianday(starts_at)) * 1440) as integer) as minutes from live_sessions where active_slot is not null")->fetch(PDO::FETCH_ASSOC));', path.join(home, 'database.sqlite')], { stdio: ['ignore', 'pipe', 'ignore'] }).toString().trim().split('\n').at(-1));

for (const language of ['uz', 'ru']) {
    test(`the start waits for the answer to the chosen kind and starts what is shown, ${language}`, async ({ page }) => {
        const { dialog, start, locale, minutes } = await startForm(page);

        await locale.selectOption(language);
        await minutes.selectOption('60');
        await page.route(UPDATES, async (route) => {
            await page.waitForTimeout(LATE_MS * 6);
            await route.continue();
        });
        const place = await middleOf(start);
        await dialog.getByText(TOURNAMENT, { exact: true }).click();
        await expect(start).toHaveAttribute('data-live-waits', 'yes');
        await expect(start).toBeDisabled();
        await page.mouse.click(...place);
        await dialog.getByRole('radio', { name: TOURNAMENT }).press('Enter');

        await expect(start).toBeEnabled();
        await expect(start).not.toHaveAttribute('data-live-waits', 'yes');
        await expect(minutes.locator('option')).toHaveCount(3);
        expect(started()).toBe(false);
        const shown = { source: 'show', locale: await locale.inputValue(), minutes: Number(await minutes.inputValue()) };
        expect(shown.locale).toBe('uz');

        await page.unrouteAll({ behavior: 'wait' });
        await start.click();
        await expect(page.getByRole('button', { name: END })).toBeVisible();
        expect(started()).toEqual(shown);
        hasSwitches = false;
    });
}

for (const [failure, answer] of [['the connection fails', (route) => route.abort()], ['the site answers with an error', (route) => route.fulfill({ status: 500, body: '' })], ['no answer comes', () => {}]]) {
    test(`the start comes free again when ${failure}, and a length of another kind is refused`, async ({ page }) => {
        const { dialog, start, minutes } = await startForm(page);

        await minutes.selectOption('60');
        await page.route(UPDATES, answer);
        await dialog.getByText(TOURNAMENT, { exact: true }).click();
        await expect(dialog.getByRole('alert')).toContainText(/aloqa yo'q|xato javob/, { timeout: 8000 });
        await expect(start).toBeEnabled();
        await page.unrouteAll({ behavior: 'ignoreErrors' });
        await expect(minutes).toHaveValue('60');
        await start.click();

        await expect(page.getByText("Efir vaqtini ro'yxatdan tanlang.")).toBeVisible();
        await expect(minutes).toHaveValue('30');
        expect(started()).toBe(false);
        await start.click();
        await expect(page.getByRole('button', { name: END })).toBeVisible();
        expect(started()).toEqual({ source: 'show', locale: 'uz', minutes: 30 });
        hasSwitches = false;
    });
}

test('the start waits for both answers when the kind is changed and changed back', async ({ page }) => {
    const { dialog, start, locale, minutes } = await startForm(page);
    const answers = [];

    await locale.selectOption('ru');
    await minutes.selectOption('60');
    await page.route(UPDATES, async (route) => {
        const response = await route.fetch();

        await new Promise((resolve) => { answers.push(resolve); });
        await route.fulfill({ response });
    });
    await dialog.getByText(TOURNAMENT, { exact: true }).click();
    await expect.poll(() => answers.length).toBe(1);
    await dialog.getByText("Haqiqiy o'yin", { exact: true }).click();
    await expect.poll(() => answers.length).toBe(2);

    answers[0]();
    await page.waitForTimeout(LATE_MS * 5);
    await expect(start).toBeDisabled();
    answers[1]();
    await expect(start).toBeEnabled();
    const shown = { source: await dialog.getByRole('radio', { checked: true }).inputValue(), locale: await locale.inputValue(), minutes: Number(await minutes.inputValue()) };
    expect(shown.source).toBe('room');

    await page.unrouteAll({ behavior: 'ignoreErrors' });
    await start.click();
    await expect(page.getByRole('button', { name: END })).toBeVisible();
    expect(started()).toEqual(shown);
    hasSwitches = false;
});

for (const [person, isMoved] of [['stays', false], ['moves', true]]) {
    test(`the focus is on the start again after a refused start when the person ${person}`, async ({ page }) => {
        const { dialog, start, minutes } = await startForm(page);
        const back = dialog.getByRole('button', { name: 'Orqaga' });

        await minutes.selectOption('60');
        await page.route(UPDATES, (route) => route.abort());
        await dialog.getByText(TOURNAMENT, { exact: true }).click();
        await expect(start).toBeEnabled();
        await page.unrouteAll({ behavior: 'wait' });
        await page.route(UPDATES, async (route) => {
            await page.waitForTimeout(LATE_MS * 5);
            await route.continue();
        });
        await start.press('Enter');
        await expect(start).toBeDisabled();
        await page.waitForTimeout(LATE_MS);
        expect(await dialog.evaluate((element) => element.contains(document.activeElement))).toBe(true);
        if (isMoved) await back.focus();

        await expect(page.getByText("Efir vaqtini ro'yxatdan tanlang.")).toBeVisible();
        await expect(start).toBeEnabled();
        await expect(isMoved ? back : start).toBeFocused();
        await page.waitForTimeout(LATE_MS * 2);
        await expect(isMoved ? back : start).toBeFocused();
        hasSwitches = false;
    });
}

test('the commands are not under the top bar after the start at 844x390', async ({ browser }) => {
    const context = await browser.newContext({ locale: 'uz', storageState: signedIn, viewport: { width: 844, height: 390 } });
    const page = await context.newPage();
    const { start } = await startForm(page);

    await start.click();
    await expect(page.locator('#live-match-state')).toBeFocused();
    await expectFreeOfTopBar(page, HIDE);
    hasSwitches = false;
    await context.close();
});

test('a turn of the wheel right after the start form opened is not undone', async ({ browser }) => {
    const context = await browser.newContext({ locale: 'uz', storageState: signedIn, viewport: { width: 360, height: 480 } });
    const page = await context.newPage();
    const dialog = page.locator('.fi-modal.fi-modal-open');

    changeSession("active_slot=null, phase='ended'");
    await openPage(page, 'Efirni boshlash');
    await page.mouse.move(180, 150);
    await page.getByRole('button', { name: 'Efirni boshlash' }).press('Enter');
    await expect.poll(() => dialog.locator(':focus').count(), { intervals: [10] }).toBe(1);
    await page.mouse.wheel(0, 120);
    await page.waitForTimeout(LATE_MS * 5);
    expect(await scrolledIn(dialog)).toBeGreaterThan(0);
    await context.close();
});

for (const [width, height] of [[1280, 600], [360, 640]]) {
    test(`the focused field of the start form is not behind its buttons at ${width}x${height}`, async ({ browser }) => {
        const context = await browser.newContext({ locale: 'uz', storageState: signedIn, viewport: { width, height } });
        const page = await context.newPage();
        const dialog = page.locator('.fi-modal.fi-modal-open');
        const focused = () => dialog.evaluate((element) => {
            const field = document.activeElement;
            const { top, bottom } = field.getBoundingClientRect();

            return field.matches('input, select')
                ? { name: field.type === 'radio' ? 'source' : field.id.split('.').pop(), isSeen: top >= 0 && bottom <= element.querySelector('.fi-modal-footer').getBoundingClientRect().top }
                : null;
        });

        changeSession("active_slot=null, phase='ended'");
        await openPage(page, 'Efirni boshlash');
        await page.getByRole('button', { name: 'Efirni boshlash' }).click();

        for (const kind of ["Haqiqiy o'yin", "Botlar o'yini", TOURNAMENT]) {
            await dialog.getByText(kind, { exact: true }).click();
            await expect(dialog.getByText('Faqat savollari tasdiqlangan tillar.')).toHaveCount(kind === TOURNAMENT ? 1 : 0);

            for (const key of ['Tab', 'Shift+Tab']) {
                const fields = new Map();

                for (let press = 0; press < 8; press += 1) {
                    await page.keyboard.press(key);
                    await page.waitForTimeout(100);
                    const field = await focused();
                    if (field) fields.set(field.name, field.isSeen && fields.get(field.name) !== false);
                }
                expect(Object.fromEntries(fields), `${kind}, ${key}`).toEqual({ source: true, locale: true, minutes: true });
            }
        }
        await context.close();
    });
}

test('a field reached by Tab right after the start form opened stays in view, however late the next frame', async ({ browser }) => {
    const context = await browser.newContext({ locale: 'uz', storageState: signedIn, viewport: { width: 360, height: 640 } });
    const page = await context.newPage();
    const locale = page.locator('.fi-modal.fi-modal-open select').first();

    changeSession("active_slot=null, phase='ended'");
    await openPage(page, 'Efirni boshlash');
    await page.evaluate((late) => {
        document.addEventListener('focusin', ({ target }) => {
            if (window.isDialogFocused || ! target.closest('.fi-modal')) return;
            const { requestAnimationFrame } = window;

            window.requestAnimationFrame = (callback) => window.setTimeout(() => requestAnimationFrame(callback), late);
            window.isDialogFocused = true;
        }, true);
    }, LATE_MS * 5);
    await page.getByRole('button', { name: 'Efirni boshlash' }).press('Enter');
    await expect.poll(() => page.evaluate(() => window.isDialogFocused)).toBe(true);

    for (let press = 0; press < 4 && ! await locale.evaluate((field) => field === document.activeElement); press += 1) await page.keyboard.press('Tab');
    await expect(locale).toBeFocused();
    await page.waitForTimeout(LATE_MS * 8);

    const { y, height } = await locale.boundingBox();
    expect(y).toBeGreaterThanOrEqual(0);
    expect(y + height).toBeLessThanOrEqual((await page.locator('.fi-modal.fi-modal-open .fi-modal-footer').boundingBox()).y);
    await context.close();
});

test('a press in the start form that comes before its first focus is not lost', async ({ browser }) => {
    const context = await browser.newContext({ locale: 'uz', storageState: signedIn, viewport: { width: 360, height: 640 } });
    const page = await context.newPage();
    const kind = page.locator('.fi-modal.fi-modal-open').getByText(TOURNAMENT, { exact: true });

    changeSession("active_slot=null, phase='ended'");
    await openPage(page, 'Efirni boshlash');
    await page.evaluate((late) => {
        const { setTimeout } = window;

        document.addEventListener('x-modal-opened', () => {
            window.setTimeout = (callback, wait = 0, ...rest) => setTimeout(callback, Math.max(wait, late), ...rest);
        });
    }, LATE_MS * 20);
    await page.getByRole('button', { name: 'Efirni boshlash' }).press('Enter');
    await expect(kind).toBeVisible();
    await page.waitForTimeout(500);
    await kind.evaluate((text) => text.scrollIntoView({ block: 'start' }));
    await expect(page.locator('.fi-modal.fi-modal-open :focus')).toHaveCount(0);
    await page.mouse.move(...await middleOf(kind));
    await page.mouse.down();
    await page.waitForTimeout(LATE_MS);
    await page.mouse.up();
    await expect(page.getByRole('radio', { name: TOURNAMENT })).toBeChecked();
    await context.close();
});

for (const [kind, situation] of [["Haqiqiy o'yin", '#live-match-state'], [TOURNAMENT, '#live-show-state'], ["Botlar o'yini", '#live-state-heading']]) {
    test(`the focus goes to the situation after the start, ${kind}`, async ({ page }) => {
        const dialog = page.locator('.fi-modal.fi-modal-open');
        const start = dialog.getByRole('button', { name: 'Efirni boshlash' });

        hasSwitches = true;
        changeSession("active_slot=null, phase='ended'");
        await openPage(page, 'Efirni boshlash');
        await page.getByRole('button', { name: 'Efirni boshlash' }).press('Enter');
        await dialog.getByText(kind, { exact: true }).click();
        await expect(start).toBeEnabled();
        await delayTimers(page);
        await start.press('Enter');
        await expect(page.getByRole('button', { name: END })).toBeVisible();
        await page.waitForTimeout(LATE_MS * 5);
        await expect(page.locator(situation)).toBeFocused();
        hasSwitches = false;
    });
}

for (const [width, height, isPhone] of [[1366, 768, false], [390, 844, true]]) {
    test(`the bot tournament is started in the form and followed on the page at ${width}x${height}`, async ({ browser }) => {
        test.setTimeout(60_000);
        const context = await browser.newContext({ locale: 'uz', storageState: signedIn, viewport: { width, height }, hasTouch: isPhone, isMobile: isPhone });
        const page = await context.newPage();
        const dialog = page.locator('.fi-modal.fi-modal-open');
        const show = page.locator('.admin-live-show');
        const fits = () => page.evaluate(() => document.documentElement.scrollWidth <= innerWidth);
        const report = async (begunAgo, more = {}) => {
            const session = await stored();

            await supervisor('report', {
                session_id: session.id, revision: session.revision, phase: 'live', reason: null, shown: 'game', restarts: 0, supervisor_started_at: 1,
                encoder: { fps: 30, speed: 1, dropped: 0, kbps: 6000 }, first_frame_at: Date.now() - begunAgo * 1000, show: { plan: PLAN }, ...more,
            });
        };

        hasSwitches = true;
        heard = null;
        changeSession("active_slot=null, phase='ended'");
        await openPage(page, 'Efirni boshlash');
        await page.getByRole('button', { name: 'Efirni boshlash' }).click();
        await dialog.locator('select').last().selectOption('60');
        await expect(dialog).toContainText("Tanlangan vaqt tugagach, efir o'zi tugaydi.");
        await dialog.getByText(TOURNAMENT, { exact: true }).click();
        await expect(dialog).toContainText("Turnir tugagach, efir o'zi tugaydi.");
        await expect(dialog.locator('select').last().locator('option')).toHaveText([[15, 11], [30, 24], [45, 42]].map(([time, length]) => `${time} daqiqa (turnir taxminan ${length} daqiqa)`));
        await expect(dialog.getByRole('button', { name: 'Efirni boshlash' })).toBeInViewport({ ratio: 1 });
        await dialog.locator('.fi-modal-window').evaluate((part) => { part.scrollTop = 0; });
        const lengthField = await dialog.locator('select').last().boundingBox();
        expect(lengthField.y + lengthField.height / 2).toBeLessThan((await dialog.locator('.fi-modal-footer').boundingBox()).y);
        await expect(dialog.locator('select').last()).toHaveValue('30');
        await expect(dialog.locator('select').first().locator('option')).toHaveCount(1);
        expect(await fits()).toBe(true);
        await dialog.locator('select').last().selectOption('45');
        await dialog.getByRole('button', { name: 'Efirni boshlash' }).click();

        await expect(show).toContainText('Turnir hali boshlanmadi');
        await expect(page.locator('.admin-live-match')).toHaveCount(0);
        expect(await stored()).toMatchObject({ source: 'show', locale: 'uz', picture_revision: 1, show: { plan: null, first_frame_at: null } });

        await report(100);
        await expect(show).toContainText("Yarim final: 1-o'yin, jami 3 ta", { timeout: 10_000 });
        await expect(show).toContainText('Donishmand va Chaqqon');
        await expect(show).toContainText("O'yin tugashiga");
        await expect(show).not.toContainText(/Sabrli|21|17/);
        expect(await fits()).toBe(true);

        await page.getByRole('switch', { name: 'Efirda musiqa' }).click();
        await expect(page.getByRole('switch', { name: 'Efirda musiqa' })).toHaveAttribute('aria-checked', 'false');
        await expect(page.getByText('Hali tasdiqlanmagan')).toHaveCount(0);
        expect(await stored()).toMatchObject({ revision: 2, picture_revision: 1, sound: { music: false, effects: true }, show: { plan: PLAN.version } });

        const jumps = async (press) => {
            await page.evaluate(() => window.scrollTo(0, 0));
            await press();
            await expect(page.locator('#live-show-state')).toBeFocused();
            await page.waitForTimeout(500);
            if (! isPhone) expect(await page.evaluate(() => window.scrollY)).toBe(0);
            for (const place of [page.locator('#live-show-state'), page.getByRole('button', { name: END })]) await expect(place).toBeInViewport({ ratio: 1 });
        };
        const showAgain = page.getByRole('button', { name: "Turnirni ko'rsatish" });

        await jumps(() => page.getByRole('button', { name: 'Turnirni yashirish' }).click());
        await expect(show).toContainText('Yashirilgan paytda ham turnir davom etadi.');
        await expect(showAgain).toBeInViewport({ ratio: 1 });
        await jumps(async () => {
            await showAgain.click();
            await dialog.getByRole('button', { name: "Turnirni ko'rsatish" }).click();
            await expect(page.getByRole('button', { name: 'Turnirni yashirish' })).toBeVisible();
        });

        await page.context().setOffline(true);
        await expect(show.locator('.admin-live-stale')).toBeVisible();
        await page.getByRole('button', { name: 'Turnirni yashirish' }).click();
        await expect(page.locator('.admin-live-bar [role="alert"]')).toContainText('"Turnirni yashirish" bajarilmagan bo\'lishi mumkin.');
        await page.context().setOffline(false);
        await expect(show.locator('.admin-live-stale')).toBeHidden({ timeout: 10_000 });

        hasSwitches = false;
        changeSession("source='demo', hidden=0");
        await context.close();
    });
}

test.describe('at 360x370, as the last case because it ends the broadcast', () => {
    test.use({ viewport: { width: 360, height: 370 }, hasTouch: true, isMobile: true });

    test('taps every half second at the place of End are refused for a moment only', async ({ page }) => {
        await openPage(page, END);
        await delayTimers(page);

        const waited = await tapUntilCarriedOut(page, { name: END, command: 'stop', answersAfter: 1700 });

        expect(commands).toEqual(['stop']);
        expect(waited).toBeGreaterThanOrEqual(800);
        expect(waited).toBeLessThan(5000);
        expect((await stored()).desired).toBe('off');

        await expect(page.locator('.fi-modal').getByRole('button', { name: END })).toBeHidden();
        await page.waitForTimeout(LATE_MS * 5);
        await expect(page.locator('#live-state-heading')).toBeFocused();
    });
});
