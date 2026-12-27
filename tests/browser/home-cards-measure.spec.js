import { execFileSync, spawn, spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { ROOT } from './support/play-page.mjs';

const ORIGIN = 'http://127.0.0.1:8161';
const EVENTS_PATH = '/api/v1/home-cards/events';
const CARD_PATH = '/uz/games/tug-of-war/math';
const EXPERIMENT = 'five-games-browser-spec';
const ID = /^[0-9a-f]{32}$/;
const SHARED_SCRIPT = /^\/build\/assets\/home-cards-events-[\w-]+\.js$/;
const CARDS_BELOW_THE_FOLD = { width: 1280, height: 560 };
const CARDS = '[aria-labelledby="home-subjects-title"] a.group';
const HAS_REDIS = spawnSync('redis-server', ['--version']).status === 0;

let home;
let running = [];

const today = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Tashkent' }).format(new Date());

function start(command, args, options) {
    const child = spawn(command, args, { stdio: 'ignore', detached: true, ...options });

    running.push(child);

    return child;
}

async function until(ready, label) {
    for (let attempt = 0; attempt < 100; attempt += 1) {
        if (await ready()) return;
        await new Promise((resolve) => setTimeout(resolve, 100));
    }

    throw new Error(`${label} did not start`);
}

const settings = ({ enabled }) => ({
    ...process.env,
    PHP_CLI_SERVER_WORKERS: '4',
    APP_ENV: 'local',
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
    LOG_CHANNEL: 'single',
    REDIS_CLIENT: 'phpredis',
    REDIS_HOST: path.join(home, 'redis.sock'),
    REDIS_PORT: '0',
    REDIS_PASSWORD: '',
    ANALYTICS_VISITOR_COOKIE_ENABLED: 'true',
    GUEST_ROUND_QUOTA_GATE_ENABLED: 'false',
    HOME_CARDS_LAYOUT: 'daily',
    HOME_CARDS_EXPERIMENT_ENABLED: String(enabled),
    HOME_CARDS_EXPERIMENT_ID: EXPERIMENT,
    HOME_CARDS_EXPERIMENT_SALT: 'browser-spec-salt',
});

async function serve({ enabled, redis }) {
    const env = settings({ enabled });

    if (await fetch(ORIGIN).then(() => true, () => false)) throw new Error(`${ORIGIN} is taken`);

    execFileSync('php', ['artisan', 'migrate', '--database=sqlite', '--force', '--no-interaction'], { cwd: ROOT, env, stdio: 'ignore' });

    if (redis) {
        start('redis-server', ['--port', '0', '--unixsocket', env.REDIS_HOST, '--dir', home, '--save', '', '--appendonly', 'no']);
        await until(() => existsSync(env.REDIS_HOST), 'redis-server');
    }

    start('php', ['-d', 'variables_order=EGPCS', '-S', new URL(ORIGIN).host, path.join(ROOT, 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')], {
        cwd: path.join(ROOT, 'public'),
        env,
    });
    await until(() => fetch(`${ORIGIN}/uz`).then(({ status }) => status === 200, () => false), 'the application');
    expect(readdirSync(path.join(home, 'storage/framework/sessions')), 'the application does not run on the settings of this spec').not.toEqual([]);
}

function watch(page) {
    const seen = { messages: [], scripts: [], errors: [] };

    page.on('pageerror', (error) => seen.errors.push(error.message));
    page.on('request', (request) => {
        const { pathname } = new URL(request.url());

        if (pathname.includes('home-cards') && !SHARED_SCRIPT.test(pathname)) seen.scripts.push(pathname);
        if (pathname === EVENTS_PATH) seen.messages.push({ request, body: request.postDataJSON(), status: null, answer: undefined });
    });
    page.on('response', async (response) => {
        const message = seen.messages.find(({ request }) => request === response.request());

        if (!message) return;

        message.status = response.status();
        message.answer = await response.json().catch(() => null);
    });

    seen.events = () => seen.messages.flatMap(({ body }) => body.events);
    seen.names = () => seen.events().map(({ event }) => event);
    seen.unread = () => seen.messages.filter(({ body, answer }) => body.events[0].event !== 'click' && answer === undefined).map(({ body }) => body.events[0].event);

    return seen;
}

async function openHome(page) {
    await page.clock.install({ time: new Date(`${today()}T12:00:00+05:00`) });
    await page.addInitScript(() => {
        window.localStorage.setItem('edugames:cookie-consent', JSON.stringify({ version: '9999-12-31', analytics: true, decidedAt: new Date(0).toISOString() }));
    });
    await page.goto(`${ORIGIN}/uz`);
}

async function expectDemoCards(page) {
    const hrefs = await page.locator(CARDS).evaluateAll((links) => links.map((link) => link.href));

    expect(hrefs).toHaveLength(12);
    expect(new Set(hrefs).size).toBe(12);
    expect(hrefs).toContain(`${ORIGIN}${CARD_PATH}`);
    expect(hrefs.filter((href) => !href.startsWith(`${ORIGIN}/uz/games/tug-of-war/`))).toEqual([]);
}

async function playRound(page) {
    const next = page.locator('#setupNextBtn');

    while (await next.isVisible()) await next.click();

    await page.locator('#startGameBtn').click();
    await expect(page.locator('#startScreen')).toBeHidden();
    await page.clock.runFor(3_800);
    await expect(page.locator('#countdown')).toBeHidden();

    const [left, sign, right] = (await page.locator('#leftProblemText').textContent()).match(/(\d+)\s*(\D+?)\s*(\d+)/).slice(1);
    const answer = { '+': (a, b) => a + b, '-': (a, b) => a - b, '−': (a, b) => a - b, '×': (a, b) => a * b, '÷': (a, b) => a / b }[sign](Number(left), Number(right));

    for (const digit of String(answer)) await page.locator(`.key-btn[data-side="left"][data-value="${digit}"]`).click();

    await page.locator('.key-btn[data-side="left"][data-action="submit"]').click();
    await expect(page.locator('#leftScore')).toHaveText('1');
}

test.beforeEach(() => {
    expect(existsSync(path.join(ROOT, 'bootstrap/cache/config.php')), 'a cached configuration would replace the settings of this spec').toBe(false);

    home = mkdtempSync(path.join(existsSync('/dev/shm') ? '/dev/shm' : tmpdir(), 'home-cards-'));
    for (const directory of ['app/public', 'logs', 'framework/cache/data', 'framework/sessions', 'framework/views']) {
        mkdirSync(path.join(home, 'storage', directory), { recursive: true });
    }
    writeFileSync(path.join(home, 'database.sqlite'), '');
});

test.afterEach(async () => {
    await Promise.all(running.map((child) => new Promise((resolve) => {
        if (child.exitCode !== null || child.signalCode !== null) return resolve();

        child.once('exit', resolve);
        process.kill(-child.pid, 'SIGTERM');
    })));
    running = [];
    rmSync(home, { recursive: true, force: true });
});

test('a card opened on the home page and played to its end is counted at every step', async ({ page }) => {
    test.skip(!HAS_REDIS, 'redis-server is not installed, and the counting endpoint keeps nothing without it');
    await serve({ enabled: true, redis: true });

    const seen = watch(page);

    await page.setViewportSize(CARDS_BELOW_THE_FOLD);
    await openHome(page);

    const card = page.locator(`a[data-home-card-slot][href="${ORIGIN}${CARD_PATH}"]`);
    const slot = Number(await card.getAttribute('data-home-card-slot'));
    const context = await page.locator('[data-home-cards]').getAttribute('data-home-cards');

    await expect(page.locator('[data-home-card-slot]')).toHaveCount(12);
    await expectDemoCards(page);
    expect(seen.messages).toEqual([]);
    await page.setViewportSize({ width: 1280, height: 720 });
    await card.evaluate((node) => node.scrollIntoView({ block: 'center' }));
    await expect.poll(seen.names).toEqual(['exposed']);
    await page.clock.runFor(2_000);
    await expect.poll(seen.names).toEqual(['exposed', 'seen']);
    await expect.poll(seen.unread).toEqual([]);

    await card.click();
    await page.waitForURL(`${ORIGIN}${CARD_PATH}`);
    await expect.poll(seen.names).toContain('arrived');
    await playRound(page);
    await expect.poll(seen.names).toContain('round_started');
    await page.clock.runFor(55_000);
    expect(seen.names()).not.toContain('played_60s');
    await page.clock.runFor(5_000);
    await expect(page.locator('#winnerDisplay')).toBeVisible();
    await expect.poll(seen.names).toContain('finished');

    const events = seen.events();
    const { visit } = events.find(({ event }) => event === 'click');
    const { round } = events.find(({ event }) => event === 'round_started');
    const { slots } = events.find(({ event }) => event === 'seen');

    expect(visit).toMatch(ID);
    expect(round).toMatch(ID);
    expect(slots).toContain(slot);
    expect(events).toEqual([
        { event: 'exposed' },
        { event: 'seen', slots },
        { event: 'click', slot, visit },
        { event: 'arrived', slot, visit },
        { event: 'round_started', game: 'tug_of_war', round, slot, visit },
        { event: 'played_60s', game: 'tug_of_war' },
        { event: 'card_played_60s', game: 'tug_of_war', slot, visit },
        { event: 'finished', game: 'tug_of_war', round, slot, visit },
    ]);

    await expect.poll(seen.unread).toEqual([]);

    const cohort = `${EXPERIMENT}|${today().replaceAll('-', '')}`;

    for (const { body, status, answer } of seen.messages) {
        const [{ event }] = body.events;

        expect(Object.keys(body).sort(), event).toEqual(['context', 'events']);
        expect(body.context, event).toBe(event === 'played_60s' ? null : context);

        if (event === 'click') {
            expect([200, null], event).toContain(status);
            continue;
        }

        expect(status, event).toBe(200);
        expect(answer, event).toEqual({ accepted: body.events.length, ignored: 0, refused: 0, cohort });
    }

    expect(await page.evaluate(() => [window.sessionStorage.getItem('home-card-visit'), window.location.search])).toEqual([null, '']);
    expect(seen.errors).toEqual([]);
});

test('a round is played to its end while the counting store is down', async ({ page }) => {
    await serve({ enabled: true, redis: false });

    const seen = watch(page);

    await openHome(page);
    await page.locator(`a[data-home-card-slot][href="${ORIGIN}${CARD_PATH}"]`).click();
    await page.waitForURL(`${ORIGIN}${CARD_PATH}`);
    await playRound(page);
    await page.clock.runFor(60_000);
    await expect(page.locator('#winnerDisplay')).toBeVisible();

    await expect.poll(() => seen.messages.filter(({ body }) => body.events[0].event === 'arrived').map(({ status }) => status)).toEqual([503, 503]);
    expect(seen.messages.filter(({ status }) => status !== null && status !== 503)).toEqual([]);
    expect(seen.errors).toEqual([]);
});

test('with the switch off the home page loads no script of the experiment and nothing is sent', async ({ page }) => {
    await serve({ enabled: false, redis: false });

    const seen = watch(page);

    await openHome(page);

    const card = page.locator(`${CARDS}[href="${ORIGIN}${CARD_PATH}"]`);

    await expectDemoCards(page);
    await expect(page.locator('[data-home-cards], [data-home-card-slot]')).toHaveCount(0);
    await card.evaluate((node) => node.scrollIntoView({ block: 'center' }));
    await page.clock.runFor(10_000);
    expect(seen.scripts).toEqual([]);

    await card.click();
    await page.waitForURL(`${ORIGIN}${CARD_PATH}`);
    await expect(page.locator('script[data-home-cards-play]')).toHaveCount(0);
    await page.clock.runFor(10_000);

    expect(seen.messages).toEqual([]);
    expect(seen.errors).toEqual([]);
});
