import { expect, test } from '@playwright/test';
import { createServer } from 'node:http';
import { createReadStream, existsSync, readFileSync, statSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { Server } from 'socket.io';
import { gamePages } from './support/game-pages.mjs';
import { ROOT } from './support/play-page.mjs';

const require = createRequire(import.meta.url);
const { fitsBroadcast, LIMITS } = require('../../realtime/lib/live-fit.cjs');
const { broadcastState } = require('../../realtime/lib/live-view.cjs');
const { decodeCode } = require('../../realtime/live/frame-code.cjs');

const TICKET = 'tkt_8f1c2d7e90ab4c55';
const RESULT_MS = 8000;
const SECRETS = { code: '739158', invite: 'airInvitation0815', watch: 'airWatching4711', account: 'Zulfizar Kapturova' };
const TYPES = { '.css': 'text/css', '.js': 'text/javascript', '.json': 'application/json', '.mp3': 'audio/mpeg', '.mp4': 'video/mp4', '.png': 'image/png', '.svg': 'image/svg+xml', '.ttf': 'font/ttf', '.webp': 'image/webp', '.woff2': 'font/woff2' };

test.use({ viewport: { width: 1920, height: 1080 }, launchOptions: { args: ['--autoplay-policy=no-user-gesture-required'] } });

const relay = { http: null, io: null, origin: '', pages: new Map(), requests: [], plain: 0, rooms: [], tickets: [], transports: [], sent: [], first: null };

const sendFile = (request, response, file) => {
    const { size } = statSync(file);
    const range = /^bytes=(\d+)-(\d*)$/.exec(request.headers.range ?? '');
    const from = range ? Number(range[1]) : 0;
    const to = range?.[2] ? Number(range[2]) : size - 1;

    response.writeHead(range ? 206 : 200, {
        'Accept-Ranges': 'bytes',
        'Content-Length': to - from + 1,
        'Content-Type': TYPES[path.extname(file)] ?? 'application/octet-stream',
        ...(range && { 'Content-Range': `bytes ${from}-${to}/${size}` }),
    });
    createReadStream(file, { start: from, end: to }).pipe(response);
};

const watchPage = (locale) => {
    if (! relay.pages.has(locale)) {
        const html = readFileSync(path.join(gamePages(), `online.${locale}.html`), 'utf8');

        relay.pages.set(locale, html
            .replace(/socketUrl: [^\n]*,\n/, `socketUrl: ${JSON.stringify(relay.origin)},\n`)
            .replace(/watchToken: [^\n]*,\n/, `watchToken: "${SECRETS.watch}",\n`)
            .replace(/inviteToken: [^\n]*,\n/, `inviteToken: "${SECRETS.invite}",\n`)
            .replace(/chosenName: [^\n]*,\n/, `chosenName: "${SECRETS.account}",\n`)
            .replace(/bootError: [^\n]*,\n/, 'bootError: "",\n'));
    }

    return relay.pages.get(locale);
};

test.beforeAll(async () => {
    test.setTimeout(150_000);
    gamePages();
    relay.http = createServer((request, response) => {
        const { pathname } = new URL(request.url, 'http://relay');
        const page = /^\/(\w\w)\/games\/online\/(watch|483920)$/.exec(pathname);
        const file = path.join(ROOT, 'public', pathname);

        if (page) {
            const html = watchPage(page[1]);
            response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
            response.end(page[2] === 'watch' ? html.replace('roomCode: ""', `roomCode: "${SECRETS.code}"`) : html.replace('screen: "watch"', 'screen: "room"').replace('roomCode: ""', `roomCode: "${page[2]}"`));
        } else if (! pathname.includes('..') && ! file.endsWith('.php') && existsSync(file) && statSync(file).isFile()) {
            sendFile(request, response, file);
        } else {
            response.writeHead(404).end();
        }
    });
    relay.io = new Server(relay.http, { serveClient: false });
    relay.io.on('connection', () => {
        relay.plain += 1;
    });
    relay.io.of('/live-broadcast').use((socket, next) => {
        relay.tickets.push(socket.handshake.auth);
        next(socket.handshake.auth.ticket === TICKET ? undefined : new Error('unauthorized'));
    });
    relay.io.of('/live-broadcast').on('connection', (socket) => {
        relay.transports.push(socket.conn.transport.name);
        socket.onAny((event) => relay.sent.push(event));

        if (relay.first) {
            socket.emit('room:state', relay.first);
            relay.beats = setInterval(() => socket.emit('live:beat', {}), 250);
            socket.on('disconnect', () => clearInterval(relay.beats));
        }
    });
    await new Promise((resolve) => relay.http.listen(0, '127.0.0.1', resolve));
    relay.origin = `http://127.0.0.1:${relay.http.address().port}`;
});

test.afterEach(() => {
    clearInterval(relay.beats);
    relay.io.of('/live-broadcast').disconnectSockets(true);
});

test.afterAll(() => new Promise((resolve) => relay.io.close(resolve)));

const entry = (side, seq, question, more = {}) => ({
    side, seq, question: question.text, options: question.options, imageUrl: question.imageUrl ?? '', imageUnavailable: question.imageUnavailable ?? false,
    answered: false, selectedIndex: -1, correctIndex: -1, isCorrect: false, playerName: side === 'host' ? 'Anvar' : 'Malika', ...more,
});
const SUM = { text: '7 + 5 = ?', options: ['11', '12', '13', '14'] };

const roomState = ({ status = 'active', phase = status === 'active' ? 'play' : null, startsAt = null, endsAt = null, scores = [4, 3], names = ['Anvar', 'Malika'], guest = {}, host = null, guestQuestion = null, winner = '', finishReason = '', mode = 'math', subject = 'Matematika', serverNow = Date.now() } = {}) => broadcastState({
    mode, status, phase, startsAt, endsAt, winner, finishReason, timeLimitSec: 300, remainingSec: 187, serverNow, lead: scores[0] - scores[1], stepsToWin: 6, ropePosition: (scores[1] - scores[0]) * 50, ropeLimit: 300, canStart: false,
    code: SECRETS.code, matchId: 'secret-match', attemptUsed: null,
    subject: { name: subject }, math: null, opponentType: 'human', bot: null,
    spectatorQuestion: host ?? guestQuestion,
    spectatorQuestions: { activeSide: host ? 'host' : guestQuestion ? 'guest' : '', host, guest: guestQuestion },
    players: {
        host: { name: names[0], score: scores[0], connected: true, ready: true, exhausted: false, voiceEnabled: false, isBot: false },
        guest: { name: names[1], score: scores[1], connected: true, ready: true, exhausted: false, voiceEnabled: false, isBot: false, ...guest },
    },
});
const playing = (question = SUM, more = {}) => roomState({ host: entry('host', 8, question), ...more });
const finished = (winner, more = {}) => roomState({ status: 'finished', winner, finishReason: winner ? 'rope' : 'unfinished', ...more });

const emit = (event, payload = {}) => relay.io.of('/live-broadcast').emit(event, payload);
const end = (winner, scores = [9, 3]) => {
    emit('room:state', finished(winner, { scores }));
    emit('game:ended', { winner, reason: winner ? 'rope' : 'unfinished', ropePosition: -300, ropeLimit: 300, scores: { host: scores[0], guest: scores[1] }, finishedAt: Date.now() });
};
const marks = (page) => page.evaluate(() => ({ ...document.documentElement.dataset }));

const usedStorage = (page) => page.evaluate(() => window.touched.filter((key) => /game-online|flash/i.test(key)));

const openBroadcast = async (page, { locale = 'uz', first = playing(), order = { version: 2, ticket: TICKET, caption: 'Bahor kubogi, yarim final' }, address = '/games/online/watch', dark = false } = {}) => {
    const errors = [];
    const requests = [];

    Object.assign(relay, { first, plain: 0, tickets: [], transports: [], sent: [] });
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('request', (request) => requests.push(request.url()));
    await page.route((url) => url.origin !== relay.origin, (route) => route.abort());
    await page.emulateMedia({ colorScheme: dark ? 'dark' : 'light' });
    await page.addInitScript(({ live, theme }) => {
        if (window.top !== window) return;
        navigator.serviceWorker.register = () => new Promise(() => {});
        window.touched = [];
        ['getItem', 'setItem', 'removeItem'].forEach((name) => {
            const real = Storage.prototype[name];
            Storage.prototype[name] = function (key, ...rest) {
                window.touched.push(key);

                return real.call(this, key, ...rest);
            };
        });
        if (theme) localStorage.setItem('edugames:theme', theme);
        if (live) window.__LIVE_BROADCAST__ = live;
    }, { live: order, theme: dark ? 'dark' : null });
    await page.goto(`${relay.origin}/${locale}${address}`);

    if (order && first) {
        await page.waitForFunction(() => document.documentElement.dataset.liveBeat);
        await page.evaluate(() => document.fonts.ready);
    }

    return { errors, requests };
};

const recordSound = (page) => page.addInitScript(() => {
    const context = new AudioContext();
    const meter = context.createScriptProcessor(1024, 2, 1);
    const wired = new WeakMap();
    const { play } = HTMLMediaElement.prototype;
    const note = (player, what) => window.sounds.push({ what, name: wired.get(player), url: player.currentSrc || player.src, volume: player.volume, at: performance.now() });

    window.players = [];
    window.sounds = [];
    window.levels = [];
    meter.onaudioprocess = ({ inputBuffer }) => {
        const [left, right] = [inputBuffer.getChannelData(0), inputBuffer.getChannelData(1)];
        window.levels.push({ at: performance.now(), peak: Math.max(...left.map(Math.abs), ...right.map(Math.abs)) });
    };
    meter.connect(context.destination);
    HTMLMediaElement.prototype.play = function () {
        if (this instanceof HTMLAudioElement) {
            if (! wired.has(this)) {
                const count = window.sounds.filter(({ what }) => what === 'play').length;
                window.players.push(this);
                wired.set(this, `${new URL(this.src).pathname.split('/').pop().split(/[.]|-[\w-]{8}[.]/)[0]}#${count}`);
                context.createMediaElementSource(this).connect(meter);
                ['pause', 'ended', 'volumechange'].forEach((what) => this.addEventListener(what, () => note(this, what)));
            }

            if (this.paused) note(this, 'play');
        }

        return play.call(this);
    };
});
const started = (page) => page.evaluate(() => window.sounds.filter(({ what }) => what === 'play').map(({ name }) => name.split('#')[0]));
const hush = (page) => page.evaluate(() => {
    window.sounds = [];
    window.levels = [];
});
const settle = (page, ms = 150) => page.waitForTimeout(ms);

const pixels = async (page, buffer) => {
    const reader = await page.context().newPage();
    const rows = await reader.evaluate(async (source) => {
        const image = await createImageBitmap(await (await fetch(`data:image/png;base64,${source}`)).blob());
        const canvas = new OffscreenCanvas(image.width, image.height);
        const context = canvas.getContext('2d');
        context.drawImage(image, 0, 0);
        const { data } = context.getImageData(0, 1064, image.width, 16);
        const at = (x, y) => Array.from(data.slice((y * image.width + x) * 4, (y * image.width + x) * 4 + 3));

        return {
            ground: new Set(Array.from({ length: 1920 * 16 }, (_, index) => at(index % 1920, Math.floor(index / 1920)).join())).size,
            cells: Array.from({ length: 120 }, (_, cell) => [at(cell * 16, 0), at(cell * 16 + 15, 15), at(cell * 16 + 8, 8)].map((rgb) => rgb.join())),
        };
    }, buffer.toString('base64'));
    await reader.close();

    return rows;
};
const readStrip = async (page) => {
    const { cells } = await pixels(page, await page.screenshot());
    expect(cells.every((points) => new Set(points).size === 1 && ['0,0,0', '255,255,255'].includes(points[0]))).toBe(true);
    const bytes = Buffer.alloc(15);
    cells.forEach(([colour], cell) => {
        bytes[cell >> 3] |= (colour === '0,0,0' ? 0 : 1) << (7 - (cell & 7));
    });

    return decodeCode(bytes);
};

const layout = (page) => page.evaluate(() => {
    const shell = document.getElementById('online-game');
    const seen = (node) => node.checkVisibility({ visibilityProperty: true });
    const own = (node) => [...node.childNodes].some((child) => child.nodeType === 3 && child.data.trim() !== '');
    const texts = [...document.body.querySelectorAll('*')].filter((node) => seen(node) && own(node) && ! node.closest('.sr-only'));
    const cut = (node) => {
        const box = node.getBoundingClientRect();

        for (let around = node.parentElement; around && around !== shell.parentElement; around = around.parentElement) {
            const edge = around.getBoundingClientRect();
            const clips = getComputedStyle(around).overflow !== 'visible';

            if (clips && (box.left < edge.left - 0.5 || box.right > edge.right + 0.5 || box.top < edge.top - 0.5 || box.bottom > edge.bottom + 0.5)) {
                return true;
            }
        }

        return node.scrollWidth > node.clientWidth + 1 && getComputedStyle(node).display !== 'inline';
    };

    return {
        scrolls: document.documentElement.scrollHeight > 1080 || document.documentElement.scrollWidth > 1920 || window.scrollY !== 0,
        width: document.querySelector('[data-panel]').getBoundingClientRect().width,
        outside: [...document.body.querySelectorAll('*')].filter((node) => seen(node) && ! node.closest('.game-result__confetti') && ! node.contains(shell) && node.getBoundingClientRect().bottom > 1064.5).map((node) => node.id || node.className),
        small: texts.filter((node) => parseFloat(getComputedStyle(node).fontSize) < 22).map((node) => node.textContent.trim()),
        cut: texts.filter(cut).map((node) => node.textContent.trim().slice(0, 40)),
        controls: [...document.querySelectorAll('button, a, input, select, [role="button"]')].filter(seen).map((node) => node.id || node.textContent.trim()),
    };
});
const CLEAN = { scrolls: false, width: 1880, outside: [], small: [], cut: [], controls: [] };

test('shows the room alone, from its first state, without a trace of the ticket', async ({ page }) => {
    const { errors, requests } = await openBroadcast(page, { first: roomState({ status: 'waiting', scores: [0, 0], guest: { connected: false, name: '' } }), dark: true });

    expect(relay.tickets).toEqual([{ ticket: TICKET }]);
    expect(relay.transports).toEqual(['websocket']);
    expect(relay.plain).toBe(0);
    expect(relay.sent).toEqual([]);
    expect(await marks(page)).toMatchObject({ liveBroadcast: '1', liveScene: '1' });
    expect(await page.evaluate(() => '__LIVE_BROADCAST__' in window)).toBe(false);
    expect(await layout(page)).toEqual(CLEAN);
    await expect(page.locator('.live-caption')).toHaveText('Bahor kubogi, yarim final');
    await expect(page.locator('[data-part="private"], .edugames-cookie-consent').filter({ visible: true })).toHaveCount(0);
    expect(await page.evaluate(() => [document.documentElement.classList.contains('dark'), document.documentElement.style.colorScheme])).toEqual([false, 'light']);
    await page.evaluate(() => document.documentElement.classList.add('dark'));
    await expect(page.locator('html')).not.toHaveClass(/dark/);

    const { ground } = await pixels(page, await page.screenshot());
    expect(ground).toBe(1);

    const kept = await page.evaluate(() => JSON.stringify([location.href, document.cookie, { ...localStorage }, { ...sessionStorage }, document.documentElement.outerHTML]));
    expect(kept).not.toContain(TICKET);
    expect(await usedStorage(page)).toEqual([]);
    expect(requests.filter((url) => url.includes(TICKET) || /bad-words|\/token|socket\.io|lobby/.test(url))).toEqual([]);
    expect(errors).toEqual([]);
});

test('draws the rope with pictures, moves it with the lead and loads no film', async ({ page }) => {
    const { requests } = await openBroadcast(page, { first: playing(SUM, { scores: [3, 3] }) });
    const middle = () => page.evaluate(() => {
        const { left, width } = document.querySelector('[data-stage] .og-arena__travel').getBoundingClientRect();

        return Math.round(left + width / 2);
    });

    await expect(page.locator('[data-stage] .og-arena__frame').first()).toBeVisible();
    expect(await middle()).toBe(960);
    emit('room:state', playing(SUM, { scores: [7, 3] }));
    await expect.poll(middle).toBeLessThan(900);
    emit('room:state', playing(SUM, { scores: [7, 11] }));
    await expect.poll(middle).toBeGreaterThan(1020);
    await expect(page.locator('video')).toHaveCount(0);
    expect(requests.filter((url) => url.includes('.mp4'))).toEqual([]);
});

test('shows the countdown, the pause and the deciding question of a match on air, each whole', async ({ page }) => {
    await openBroadcast(page, { first: roomState({ status: 'ready', scores: [0, 0] }) });
    const title = page.locator('[data-notice-title]');
    const count = page.locator('.og-count');
    const steps = [
        [roomState({ phase: 'countdown', startsAt: Date.now() + 2800, scores: [0, 0] }), "O'yin boshlanmoqda", /^[123]$/],
        [playing(SUM), null, null],
        [playing(SUM, { status: 'paused', guest: { connected: false } }), 'Malika qaytishini kutyapmiz', null],
        [() => roomState({ phase: 'countdown', startsAt: Date.now() + 2800 }), "Davom etamiz", /^[123]$/],
        [() => roomState({ phase: 'tiebreak', scores: [3, 3], startsAt: Date.now() + 1200 }), 'Hal qiluvchi savol', null],
    ];

    for (const [state, text, number] of steps) {
        emit('room:state', typeof state === 'function' ? state() : state);

        if (text === null) {
            await expect(page.locator('[data-question-text]')).toHaveText(SUM.text);
            continue;
        }

        await expect(title).toHaveText(text);
        if (number) await expect(count).toHaveText(number);
        else await expect(count).toBeHidden();
        await expect(page.locator('[data-question-text]')).toBeHidden();
        expect(await layout(page), text).toEqual(CLEAN);
    }

    emit('room:state', roomState({ phase: 'tiebreak', scores: [3, 3], startsAt: Date.now() - 100, host: entry('host', 9, PICTURE), guestQuestion: entry('guest', 9, PICTURE) }));
    await expect(page.locator('[data-question-text]')).toHaveText(PICTURE.text);
    expect(await layout(page)).toEqual(CLEAN);
});

test('runs the time of a match and the countdown by the clock of the server', async ({ page }) => {
    const ahead = () => Date.now() + 3_600_000;
    await openBroadcast(page, { first: playing(SUM, { serverNow: ahead(), endsAt: ahead() + 125_000 }) });
    await expect(page.locator('[data-clock-value]')).toHaveText(/^2:0[0-5]$/);
    const first = await page.locator('[data-clock-value]').textContent();
    await expect(page.locator('[data-clock-value]')).not.toHaveText(first);
    emit('room:state', roomState({ phase: 'countdown', serverNow: ahead(), startsAt: ahead() + 2800 }));
    await expect(page.locator('.og-count')).toHaveText(/^[23]$/);
    await expect(page.locator('.og-count')).toHaveText('1');
});

test('tells right and wrong on air, but which option was right only when the match is over', async ({ page }) => {
    await openBroadcast(page, { first: playing(SUM) });
    const turn = page.locator('[data-turn]');
    const marked = page.locator('[data-answer][data-mark]:not([data-mark=""])');

    await expect(turn).toHaveText(/Anvar/);
    const plain = await page.locator('[data-answers]').innerHTML();
    emit('game:answer:spectator', entry('host', 8, SUM, { answered: true, isCorrect: true }));
    await expect(turn).toHaveAttribute('data-outcome', 'right');
    expect(await page.locator('[data-answers]').innerHTML()).toBe(plain);
    emit('room:state', playing(SUM, { host: null, guestQuestion: entry('guest', 9, SUM) }));
    emit('game:answer:spectator', entry('guest', 9, SUM, { answered: true, isCorrect: false }));
    await expect(turn).toHaveAttribute('data-outcome', 'wrong');
    expect(await page.locator('[data-answers]').innerHTML()).toBe(plain);
    await expect(marked).toHaveCount(0);
    expect(await layout(page)).toEqual(CLEAN);
    emit('room:state', finished('host', { scores: [9, 3], host: entry('host', 10, SUM, { answered: true, isCorrect: true, selectedIndex: 1, correctIndex: 1 }) }));
    await expect(page.locator('[data-mark="right"]')).toHaveText(/12/);
    await expect(page.locator('#ogResult')).toBeVisible();
    await expect(page.locator('[data-result-fact-item]').filter({ visible: true })).toHaveText([/Vaqt\s*1:53/]);
});

const onAir = (page) => page.evaluate(() => {
    const seen = (node) => node.checkVisibility({ visibilityProperty: true });
    const own = (node) => [...node.childNodes].filter((child) => child.nodeType === 3).map((child) => child.data.trim()).join(' ').trim();
    const attributes = ['src', 'href', 'title', 'aria-label', 'alt', 'placeholder', 'value'];
    const nodes = [...document.querySelectorAll('html, body *')].filter((node) => seen(node) && ! node.closest('script, style, template'));

    return {
        words: nodes.flatMap((node) => [own(node), node.value ?? '', ...attributes.map((name) => node.getAttribute(name) ?? '')]).map(String).filter(Boolean),
        controls: nodes.filter((node) => node.matches('a, button, input, select, textarea, form, [href]')).map((node) => node.outerHTML.slice(0, 80)),
        labelled: nodes.filter((node) => (node.title || node.ariaLabel) && ! node.matches('[data-part="arena"], [data-panel], [data-answers], [data-set-name], .og-plate__name, .game-result__team')).map((node) => node.outerHTML.slice(0, 120)),
    };
});

test('puts no room code, invitation, watch link or account name on air, in any state', async ({ page }) => {
    const states = {
        waiting: () => roomState({ status: 'waiting', scores: [0, 0], names: ['Anvar', ''], guest: { connected: false } }),
        ready: () => roomState({ status: 'ready', scores: [0, 0] }),
        countdown: () => roomState({ phase: 'countdown', startsAt: Date.now() + 2800, scores: [0, 0] }),
        question: () => playing(SUM),
        picture: () => playing(PICTURE),
        missing: () => playing({ ...PICTURE, imageUrl: '', imageUnavailable: true }),
        answered: () => playing(SUM, { host: entry('host', 9, SUM, { answered: true, isCorrect: true }) }),
        next: () => roomState({}),
        paused: () => playing(SUM, { status: 'paused', guest: { connected: false } }),
        resumed: () => roomState({ phase: 'countdown', startsAt: Date.now() + 2800 }),
        tiebreak: () => roomState({ phase: 'tiebreak', scores: [3, 3], startsAt: Date.now() + 2000 }),
        result: () => finished('host', { scores: [9, 3] }),
        rematch: () => roomState({ status: 'ready', scores: [0, 0] }),
        draw: () => finished('draw', { scores: [3, 3], finishReason: 'time' }),
        unfinished: () => finished(''),
    };
    const clean = async (name) => {
        const { words, controls, labelled } = await onAir(page);

        expect(words.length, name).toBeGreaterThan(5);
        for (const [what, secret] of Object.entries(SECRETS)) {
            expect(words.filter((word) => word.includes(secret)), `${what} in ${name}`).toEqual([]);
        }
        expect({ controls, labelled }, name).toEqual({ controls: [], labelled: [] });
    };

    await openBroadcast(page, { first: states.waiting() });
    expect(await page.evaluate(() => { const { roomCode, inviteToken, watchToken, chosenName } = window.__GAME_ONLINE__; return [roomCode, inviteToken, watchToken, chosenName]; })).toEqual(Object.values(SECRETS));

    for (const [name, state] of Object.entries(states)) {
        emit('room:state', state());
        await settle(page, 200);
        await clean(name);
    }

    await page.evaluate(() => document.querySelectorAll('#online-game [hidden]').forEach((node) => {
        node.hidden = false;
    }));
    await clean('everything opened');
    expect(await page.locator('#onlineJoinName').inputValue()).toBe(SECRETS.account);
});

test('lets confetti fall for a win by answers, clears it before the next match and keeps the beat', async ({ page }) => {
    const confetti = page.locator('.game-result__confetti');
    const over = async (winner, finishReason) => {
        emit('room:state', playing(SUM));
        await expect(page.locator('#ogResult')).toBeHidden();
        await expect(confetti).toHaveCount(0);
        emit('room:state', finished(winner, { finishReason, scores: winner === 'draw' ? [4, 4] : [9, 3] }));
        await expect(page.locator('#ogResult')).toBeVisible();
    };

    const session = await page.context().newCDPSession(page);
    await session.send('Page.enable');
    await session.send('Page.addScriptToEvaluateOnNewDocument', { source: STRIP(7), worldName: 'strip', runImmediately: false });
    await openBroadcast(page, { first: playing(SUM) });
    await page.evaluate(() => {
        window.beats = [];
        new MutationObserver(() => window.beats.push(document.documentElement.dataset.liveBeat)).observe(document.documentElement, { attributeFilter: ['data-live-beat'] });
    });

    for (const reason of ['rope', 'time', 'questions', 'decided', 'tiebreak']) {
        await over('host', reason);
        await expect(confetti, reason).toHaveCount(1);
    }

    await page.evaluate(() => {
        window.beats = [];
    });
    await settle(page, 2500);
    const beats = await page.evaluate(() => new Set(window.beats).size);
    expect(beats).toBeGreaterThanOrEqual(8);

    await over('guest', 'time');
    const read = [];
    while (await confetti.count()) {
        read.push(await readStrip(page));
        await settle(page, 260);
    }
    expect(read.length).toBeGreaterThanOrEqual(3);
    expect(read.map((mark) => [mark?.generation, mark?.scene, mark?.revision])).toEqual(read.map(() => [41, 2, 7]));
    expect(read.every(({ tick }, index) => index === 0 || tick > read[index - 1].tick)).toBe(true);

    for (const [winner, reason] of [['host', 'forfeit'], ['guest', 'disconnect'], ['draw', 'time'], ['draw', 'tiebreak'], ['', 'unfinished']]) {
        await over(winner, reason);
        await settle(page, 200);
        await expect(confetti, `${winner} ${reason}`).toHaveCount(0);
    }
});

test('hides every private part by one rule, even one that a script opens', async ({ page }) => {
    await openBroadcast(page);
    const parts = page.locator('[data-part="private"]');
    expect(await parts.count()).toBeGreaterThan(10);
    await page.evaluate(() => document.querySelectorAll('[data-part="private"]').forEach((node) => {
        node.hidden = false;
        node.style.display = 'grid';
    }));
    await expect(parts.filter({ visible: true })).toHaveCount(0);
    expect(await layout(page)).toEqual(CLEAN);
    const css = readFileSync(path.join(ROOT, 'resources/game-online/broadcast.css'), 'utf8');
    expect(css.match(/!important/g)).toHaveLength(1);
    expect(css.match(/'private'/g)).toHaveLength(1);
});

test('SEC-15: the sign of the viewers never stands on the picture, not even with a number in the state', async ({ page }) => {
    await openBroadcast(page, { first: { ...playing(), spectatorCount: 7 } });
    const signs = page.locator('[data-watchers]');
    await expect(signs).toHaveCount(2);
    await expect(signs.filter({ visible: true })).toHaveCount(0);
    expect(await signs.evaluateAll((nodes) => nodes.map((node) => [node.hidden, node.dataset.part, node.title]))).toEqual(Array(2).fill([true, 'private', '']));
    emit('room:state', { ...finished('host'), spectatorCount: 7 });
    end('host');
    await expect(page.locator('#ogResult')).toBeVisible();
    await expect(signs.filter({ visible: true })).toHaveCount(0);
});

test('takes the caption from the service and changes it by the event', async ({ page }) => {
    await openBroadcast(page, { order: { version: 2, ticket: TICKET, caption: `  <b>Final</b>\n${'k'.repeat(80)}` } });
    const caption = page.locator('.live-caption');
    const say = (detail) => page.evaluate((text) => document.dispatchEvent(new CustomEvent('live:caption', { detail: text })), detail);

    await expect(caption).toHaveText(`<b>Final</b> ${'k'.repeat(47)}`);
    expect(await layout(page)).toEqual(CLEAN);
    await say('Yangi matn');
    await expect(caption).toHaveText('Yangi matn');
    await say('');
    await expect(caption).toBeHidden();
    await say(null);
    await expect(caption).toBeHidden();
});

for (const [name, address, order] of [
    ['an address and storage', `/games/online/watch?__LIVE_BROADCAST__=1&live=1&ticket=${TICKET}&version=2#live-broadcast`, null],
    ['another version', '/games/online/watch', { version: 1, ticket: TICKET, caption: '' }],
    ['an order without a ticket', '/games/online/watch', { version: 2, ticket: '', caption: '' }],
    ["the players' page", '/games/online/483920', { version: 2, ticket: TICKET, caption: '' }],
]) {
    test(`stays an ordinary page with ${name}`, async ({ page }) => {
        await page.addInitScript((ticket) => {
            const value = JSON.stringify({ version: 2, ticket, caption: '' });
            window.name = value;
            ['__LIVE_BROADCAST__', 'live-broadcast'].forEach((key) => {
                localStorage.setItem(key, value);
                sessionStorage.setItem(key, value);
            });
        }, TICKET);
        const { requests } = await openBroadcast(page, { address, order, first: null });
        await expect.poll(() => page.evaluate(() => '__LIVE_BROADCAST__' in window)).toBe(false);
        await expect.poll(() => relay.plain).toBeGreaterThan(0);
        expect(relay.tickets).toEqual([]);
        expect(Object.keys(await marks(page)).filter((key) => key.startsWith('live'))).toEqual([]);
        await expect(page.locator('.live-caption, .live-brand')).toHaveCount(0);
        expect(requests.filter((url) => /assets\/(broadcast-[\w-]+\.css|broadcast-fit|air-)/.test(url))).toEqual([]);
    });
}

test('runs the scenes of a match, its result and a rematch inside the eight seconds', async ({ page }) => {
    test.setTimeout(60_000);
    await openBroadcast(page, { first: roomState({ status: 'ready', scores: [0, 0] }) });
    const scene = () => page.locator('html').getAttribute('data-live-scene');
    await page.evaluate(() => {
        window.sceneChanges = [];
        new MutationObserver(() => window.sceneChanges.push({ scene: document.documentElement.dataset.liveScene, at: performance.now() })).observe(document.documentElement, { attributeFilter: ['data-live-scene'] });
    });

    expect(await scene()).toBe('1');
    emit('room:state', playing());
    await settle(page);
    expect(await scene()).toBe('1');
    end('host');
    await expect.poll(scene).toBe('2');
    await expect(page.locator('[data-result-title]')).toHaveText('Anvar yutdi');
    expect(await layout(page)).toEqual({ ...CLEAN, cut: expect.any(Array) });

    await page.waitForTimeout(3000);
    emit('room:state', playing());
    await expect.poll(scene).toBe('1');
    await expect(page.locator('#ogResult')).toBeHidden();
    await page.waitForTimeout(6000);
    expect(await scene()).toBe('1');

    end('guest');
    await expect.poll(scene).toBe('2');
    await expect.poll(scene, { timeout: 12_000 }).toBe('0');
    const [shown, over] = (await page.evaluate(() => window.sceneChanges)).slice(-2);
    expect([shown.scene, over.scene]).toEqual(['2', '0']);
    expect(over.at - shown.at).toBeGreaterThan(RESULT_MS - 50);
    expect(over.at - shown.at).toBeLessThan(RESULT_MS + 600);
    emit('room:state', playing());
    await expect.poll(scene).toBe('1');
    expect(await usedStorage(page)).toEqual([]);
});

test('opens on a finished match as an idle scene without a sound', async ({ page }) => {
    await recordSound(page);
    await openBroadcast(page, { first: finished('host') });
    await settle(page, 600);
    expect(await marks(page)).toMatchObject({ liveScene: '0' });
    expect(await started(page)).toEqual([]);
    emit('room:state', playing());
    await expect.poll(async () => (await marks(page)).liveScene).toBe('1');
    expect(await started(page)).toEqual(['intro', 'audio']);
});

test('moves the beat only with live:beat and tells how it was closed', async ({ page }) => {
    await openBroadcast(page);
    const beat = async () => Number((await marks(page)).liveBeat);
    const first = await beat();
    await expect.poll(beat).toBeGreaterThan(first);
    clearInterval(relay.beats);
    await settle(page, 300);
    const last = await beat();
    emit('game:tick', { remainingSec: 100 });
    emit('room:state', playing());
    emit('game:question:spectator', entry('guest', 4, SUM));
    await settle(page, 700);
    expect(await beat()).toBe(last);
    await expect(page.locator('[data-clock-value]')).toHaveText('3:07');

    emit('live:closed', { reason: 'people_changed' });
    await expect.poll(async () => (await marks(page)).liveClosed).toBe('people_changed');
    emit('live:beat');
    await settle(page);
    relay.io.of('/live-broadcast').disconnectSockets(true);
    await settle(page, 1500);
    expect(await marks(page)).toMatchObject({ liveClosed: 'people_changed', liveBeat: String(last) });
    expect(relay.tickets).toHaveLength(1);
});

test('neither counts the waiting time down nor leaves the room when it is over', async ({ page }) => {
    const waiting = { ...roomState({ status: 'waiting', guest: { connected: false } }), waitDeadlineAt: Date.now() + 2500, waitRemainingSec: 2 };
    await openBroadcast(page, { first: waiting });
    await expect(page.locator('[data-clock-value]')).toHaveText('3:07');
    await expect(page.locator('[data-notice-title]')).toHaveText("Ikkinchi o'yinchini kutyapmiz");
    await settle(page, 3500);
    emit('room:state', waiting);
    await settle(page, 1200);
    await expect(page.locator('[data-clock-value]')).toHaveText('3:07');
    expect(new URL(page.url()).pathname).toBe('/uz/games/online/watch');
});

test('has no beat before the first state', async ({ page }) => {
    await openBroadcast(page, { first: null });
    await expect.poll(() => relay.transports.length).toBe(1);
    emit('live:beat');
    await settle(page, 300);
    expect(await marks(page)).not.toHaveProperty('liveBeat');
    expect(await marks(page)).not.toHaveProperty('liveScene');
});

for (const [name, ticket] of [['a lost connection', TICKET], ['a refused ticket', 'other']]) {
    test(`ends for good after ${name}`, async ({ page }) => {
        await openBroadcast(page, { order: { version: 2, ticket, caption: '' }, first: ticket === TICKET ? playing() : null });
        if (ticket === TICKET) relay.io.of('/live-broadcast').disconnectSockets(true);
        await expect.poll(async () => (await marks(page)).liveClosed).toBe('lost');
        await settle(page, 1500);
        expect(relay.tickets).toHaveLength(1);
        expect(relay.plain).toBe(0);
        expect(new URL(page.url()).pathname).toBe('/uz/games/online/watch');
    });
}

for (const [name, chunk] of [['the part for the air', 'resources/game-online/room/air.js'], ['the socket', 'node_modules/socket.io-client/build/esm/index.js']]) {
    test(`tells the service at once that ${name} did not load`, async ({ page }) => {
        const { file } = JSON.parse(readFileSync(path.join(ROOT, 'public/build/manifest.json'), 'utf8'))[chunk];
        await page.route(`**/build/${file}`, (route) => route.abort());
        const { errors } = await openBroadcast(page, { first: null });
        await expect.poll(async () => (await marks(page)).liveClosed).toBe('lost');
        expect((await marks(page)).liveBeat).toBeUndefined();
        expect(relay.tickets).toEqual([]);
        expect(errors).toEqual([]);
    });
}

test('plays the sounds of a match once each and lets two answers overlap', async ({ page }) => {
    await recordSound(page);
    await openBroadcast(page, { first: roomState({ status: 'waiting', guest: { connected: false } }) });
    await settle(page, 300);
    expect(await started(page)).toEqual([]);

    emit('room:state', roomState({ status: 'ready' }));
    emit('room:state', roomState({ status: 'ready' }));
    await settle(page);
    expect(await started(page)).toEqual(['join']);

    emit('room:state', playing());
    emit('room:state', playing());
    await settle(page);
    expect(await started(page)).toEqual(['join', 'intro', 'audio']);

    await hush(page);
    const right = entry('host', 8, SUM, { answered: true, isCorrect: true });
    emit('game:answer:spectator', right);
    emit('game:answer:spectator', entry('guest', 8, SUM, { answered: true, isCorrect: true }));
    emit('game:answer:spectator', right);
    emit('game:answer:spectator', entry('host', 9, SUM, { answered: true, isCorrect: false }));
    await settle(page, 2500);
    expect(await started(page)).toEqual(['puntos', 'puntos', 'fallo']);

    const spans = await page.evaluate(() => window.sounds.filter(({ name }) => name.startsWith('puntos')));
    const [first, second] = [...new Set(spans.map(({ name }) => name))].map((name) => spans.filter((sound) => sound.name === name));
    expect(first.map(({ what }) => what)).toEqual(['play', 'pause', 'ended']);
    expect(second[0].at).toBeLessThan(first[1].at);
    expect(first[1].at - first[0].at).toBeGreaterThan(1200);

    await hush(page);
    const music = () => page.evaluate(() => window.sounds.filter(({ name }) => name.startsWith('audio')).map(({ what }) => what));
    emit('room:state', playing(SUM, { status: 'paused' }));
    await settle(page, 400);
    emit('room:state', roomState({ phase: 'countdown', startsAt: Date.now() + 600 }));
    await settle(page, 700);
    emit('room:state', playing());
    await settle(page);
    emit('game:answer:spectator', right);
    await settle(page);
    expect(await music()).toEqual([]);
    expect(await page.evaluate(() => window.levels.every(({ peak }) => peak > 0))).toBe(true);
    expect(await started(page)).toEqual(['intro']);

    await hush(page);
    end('');
    await settle(page, 600);
    expect(await started(page)).toEqual([]);
    expect(await marks(page)).toMatchObject({ liveScene: '2' });

    emit('room:state', playing());
    emit('game:answer:spectator', right);
    await settle(page);
    expect(await started(page)).toEqual(['intro', 'audio', 'puntos']);
    emit('live:closed', { reason: 'revoked' });
    await settle(page, 600);
    expect(await page.evaluate(() => window.levels.slice(-5).every(({ peak }) => peak === 0))).toBe(true);
});

test('plays the music when it opens in the middle of a match', async ({ page }) => {
    await recordSound(page);
    await openBroadcast(page);
    await expect.poll(() => page.evaluate(() => window.levels.slice(-20).some(({ peak }) => peak > 0.05))).toBe(true);
    expect(await started(page)).toEqual(['audio']);
});

for (const [winner, title] of [['guest', 'Malika yutdi'], ['draw', 'Durang']]) {
    test(`fades the winner's sound out inside the eight seconds: ${winner}`, async ({ page }) => {
        await recordSound(page);
        await openBroadcast(page);
        await settle(page, 300);
        await hush(page);
        end(winner, winner === 'draw' ? [6, 6] : [3, 9]);
        await expect(page.locator('[data-result-title]')).toHaveText(title);
        await page.waitForTimeout(8400);
        const { sounds, levels } = await page.evaluate(() => ({ sounds: window.sounds, levels: window.levels }));
        const win = sounds.filter(({ name }) => name.startsWith('winner'));
        const from = win[0].at;
        const loudest = (low, high) => Math.max(...levels.filter(({ at }) => at > from + low && at < from + high).map(({ peak }) => peak));

        expect(sounds.filter(({ what }) => what === 'play').map(({ name }) => name.split('#')[0])).toEqual(['winner']);
        expect(win.at(-1).what).toBe('pause');
        expect(win.at(-1).at - from).toBeLessThan(RESULT_MS);
        expect(loudest(1000, 6000)).toBeGreaterThan(0.2);
        expect(loudest(7300, 7800)).toBeLessThan(loudest(1000, 6000) / 2);
        expect(loudest(8050, 8400)).toBe(0);
        const fade = win.filter(({ what }) => what === 'volumechange').map(({ volume }) => volume);
        expect(fade.length).toBeGreaterThan(15);
        expect(fade.every((volume, index) => index === 0 || volume <= fade[index - 1])).toBe(true);
    });
}

const tell = (page, detail) => page.evaluate((order) => document.dispatchEvent(new CustomEvent('live:sound', { detail: order })), detail);
const told = async (page) => (await marks(page)).liveSound;
const withSound = (sound) => ({ version: 2, ticket: TICKET, caption: '', sound });
const place = (page) => page.evaluate(() => window.players[0].currentTime);
const silentSince = (page, from) => page.evaluate((at) => {
    const after = window.levels.filter((level) => level.at > at);

    return after.length > 10 && after.every(({ peak }) => peak === 0);
}, from);
const clock = (page) => page.evaluate(() => performance.now());

test('starts with the sound of the hand-over and names its number', async ({ page }) => {
    await recordSound(page);
    await openBroadcast(page, { order: withSound({ revision: 7, music: false, effects: true }) });
    await expect.poll(() => told(page)).toBe('7:0:1');
    await settle(page, 600);
    expect(await started(page)).toEqual(['audio']);
    expect(await silentSince(page, 0)).toBe(true);
    emit('game:answer:spectator', entry('host', 8, SUM, { answered: true, isCorrect: true }));
    await expect.poll(() => page.evaluate(() => window.levels.slice(-20).some(({ peak }) => peak > 0.05))).toBe(true);
    expect(await started(page)).toEqual(['audio', 'puntos']);
});

test('plays everything for a service that names no sound', async ({ page }) => {
    await recordSound(page);
    await openBroadcast(page);
    await expect.poll(() => told(page)).toBe('0:1:1');
    await expect.poll(() => page.evaluate(() => window.levels.slice(-20).some(({ peak }) => peak > 0.05))).toBe(true);
});

test('fades the music in 300 ms, lets it run on unheard and answers once it is so', async ({ page }) => {
    await recordSound(page);
    await openBroadcast(page, { order: withSound({ revision: 7, music: true, effects: true }) });
    await expect.poll(() => told(page)).toBe('7:1:1');
    await settle(page, 600);
    await hush(page);
    const at = await clock(page);
    const before = await place(page);
    await tell(page, { revision: 8, music: false, effects: true });
    expect(await told(page)).toBe('7:1:1');
    await expect.poll(() => told(page)).toBe('8:0:1');

    const fade = await page.evaluate(() => window.sounds);
    expect(fade.every(({ what }) => what === 'volumechange')).toBe(true);
    expect(fade.length).toBeGreaterThan(3);
    expect(fade.every(({ volume }, index) => index === 0 || volume <= fade[index - 1].volume)).toBe(true);
    expect(fade.at(-1).volume).toBe(0);
    expect(fade.at(-1).at - at).toBeLessThan(500);

    await tell(page, { revision: 7, music: true, effects: true });
    await tell(page, { revision: 8, music: true, effects: true });
    await settle(page, 700);
    expect(await told(page)).toBe('8:0:1');
    expect(await silentSince(page, at + 600)).toBe(true);
    emit('game:answer:spectator', entry('host', 8, SUM, { answered: true, isCorrect: true }));
    await expect.poll(() => page.evaluate(() => window.levels.slice(-20).some(({ peak }) => peak > 0.05))).toBe(true);

    await tell(page, { revision: 9, music: true, effects: true });
    await expect.poll(() => told(page)).toBe('9:1:1');
    const passed = (await clock(page)) - at;
    expect(Math.abs((await place(page)) - before - passed / 1000)).toBeLessThan(0.3);
    const sounds = await page.evaluate(() => window.sounds.filter(({ name }) => name.startsWith('audio')));
    expect(sounds.every(({ what }) => what === 'volumechange')).toBe(true);
    expect(sounds.at(-1).volume).toBeCloseTo(0.16);
});

test('fades a running effect although it sets its own level, and starts no new one while off', async ({ page }) => {
    await recordSound(page);
    await openBroadcast(page, { order: withSound({ revision: 7, music: false, effects: true }) });
    end('host');
    await settle(page, 1500);
    expect(await started(page)).toEqual(['audio', 'winner']);
    const at = await clock(page);
    await tell(page, { revision: 8, music: false, effects: false });
    await expect.poll(() => told(page)).toBe('8:0:0');
    const win = await page.evaluate((from) => window.sounds.filter((sound) => sound.name.startsWith('winner') && sound.at > from), at);
    const levels = win.filter(({ what }) => what === 'volumechange').map(({ volume }) => volume);
    expect(levels.length).toBeGreaterThan(3);
    expect(levels.every((volume, index) => index === 0 || volume <= levels[index - 1])).toBe(true);
    expect(win.at(-1).what).toBe('pause');

    emit('room:state', playing());
    emit('game:answer:spectator', entry('host', 8, SUM, { answered: true, isCorrect: true }));
    await settle(page, 1000);
    expect(await started(page)).toEqual(['audio', 'winner', 'audio']);
    expect(await silentSince(page, at + 500)).toBe(true);

    await tell(page, { revision: 9, music: false, effects: true });
    emit('game:answer:spectator', entry('host', 9, SUM, { answered: true, isCorrect: true }));
    await expect.poll(() => page.evaluate(() => window.levels.slice(-20).some(({ peak }) => peak > 0.05))).toBe(true);
});

test('names the teams in the language of the page and shows both names whole', async ({ page }) => {
    const name = 'Abdurahmon Abdullayev';
    await openBroadcast(page, { first: roomState({ status: 'ready', names: [name, name], scores: [0, 0] }) });
    const shown = await page.evaluate(() => document.getElementById('online-game').innerText);
    expect(shown).toContain("Ko'k jamoa");
    expect(shown).toContain('Qizil jamoa');
    expect(shown).not.toMatch(/owner|host|guest/i);
    expect(shown.split(name).length).toBeGreaterThan(2);
    expect(await layout(page)).toEqual(CLEAN);
    emit('room:state', playing(SUM, { names: [name, name] }));
    await settle(page);
    expect(await layout(page)).toEqual(CLEAN);
});

test('keeps music and three effects at once below -1 dBFS', async ({ page }) => {
    await recordSound(page);
    await openBroadcast(page, { first: roomState({ status: 'ready' }) });
    emit('room:state', playing());
    for (let seq = 1; seq <= 3; seq += 1) {
        emit('game:answer:spectator', entry('host', seq, SUM, { answered: true, isCorrect: true }));
        emit('game:answer:spectator', entry('guest', seq, SUM, { answered: true, isCorrect: false }));
        await settle(page, 1700);
    }
    end('host');
    await settle(page, 1500);

    const { recorded, worst } = await page.evaluate(async () => {
        const context = new OfflineAudioContext(1, 1, 44100);
        const loudness = {};
        const volume = {};
        const urls = { 'audio-1': '/assets/tug-of-war/audio-1.mp3' };

        for (const { name, url, volume: level } of window.sounds.filter((sound) => sound.what === 'play')) {
            volume[name.split('#')[0]] = level;
            urls[name.split('#')[0]] = url;
        }
        for (const [name, url] of Object.entries(urls)) {
            const sound = await context.decodeAudioData(await (await fetch(url)).arrayBuffer());
            let peak = 0;
            for (let channel = 0; channel < sound.numberOfChannels; channel += 1) {
                for (const value of sound.getChannelData(channel)) peak = Math.max(peak, Math.abs(value));
            }
            loudness[name] = peak;
        }
        const level = (name) => loudness[name] * volume[name];
        const answer = Math.max(level('puntos'), level('fallo'));

        return {
            recorded: Math.max(...window.levels.map(({ peak }) => peak)),
            worst: {
                start: Math.max(loudness.audio, loudness['audio-1']) * volume.audio + level('intro') + 2 * answer,
                running: Math.max(loudness.audio, loudness['audio-1']) * volume.audio + 3 * answer,
                end: level('winner') + 2 * answer,
            },
        };
    });
    const limit = 10 ** (-1 / 20);

    expect(recorded).toBeGreaterThan(0.2);
    expect(recorded).toBeLessThan(limit);
    expect(Math.max(...Object.values(worst))).toBeLessThan(limit);
    test.info().annotations.push({ type: 'levels', description: JSON.stringify({ recorded, ...worst }) });
});

test('lets every sound be heard over the music, at once, and leaves the limiter of the service rare work', async ({ page }) => {
    await recordSound(page);
    await openBroadcast(page, { first: roomState({ status: 'waiting', guest: { connected: false } }) });
    emit('room:state', roomState({ status: 'ready' }));
    await settle(page, 1200);
    emit('room:state', playing());
    await settle(page, 600);
    for (let seq = 1; seq <= 4; seq += 1) {
        emit('game:answer:spectator', entry('host', seq, SUM, { answered: true, isCorrect: true }));
        await settle(page, 200);
        emit('game:answer:spectator', entry('guest', seq, SUM, { answered: true, isCorrect: seq % 2 === 0 }));
        await settle(page, 1300);
    }
    end('host');
    await settle(page, 4000);

    const { sounds, share } = await page.evaluate(async () => {
        const RATE = 48000;
        const urls = {};
        const ceiling = 10 ** ((-2 - 6) / 20);
        window.sounds.filter(({ what }) => what === 'play').forEach(({ name, url, volume }) => {
            urls[name.split('#')[0]] = { url, volume };
        });
        const power = async (sound, volume, filters) => {
            const context = new OfflineAudioContext(2, Math.max(sound.length, RATE), RATE);
            const source = new AudioBufferSourceNode(context, { buffer: sound });
            filters.reduce((from, options) => from.connect(new BiquadFilterNode(context, options)), source).connect(new GainNode(context, { gain: volume })).connect(context.destination);
            source.start();
            const heard = await context.startRendering();
            const steps = [];
            for (let from = 0; from < heard.length; from += RATE / 100) {
                let sum = 0;
                for (let channel = 0; channel < 2; channel += 1) {
                    for (const value of heard.getChannelData(channel).subarray(from, from + RATE / 100)) sum += value * value;
                }
                steps.push(sum / (RATE / 100));
            }

            return steps;
        };
        const db = (value) => 10 * Math.log10(value);
        const over = (steps, count) => steps.slice(count).map((_, index) => steps.slice(index, index + count).reduce((sum, value) => sum + value, 0) / count);
        const median = (values) => values.toSorted((a, b) => a - b)[Math.floor(values.length / 2)];
        const LOUDNESS = [{ type: 'highshelf', frequency: 1500, gain: 4 }, { type: 'highpass', frequency: 38, Q: -6 }];
        const OWN = { intro: 160, join: 3200, puntos: 4000, fallo: 200, winner: 400 };
        const decode = async (url) => new OfflineAudioContext(2, 1, RATE).decodeAudioData(await (await fetch(url)).arrayBuffer());
        const music = await decode(urls.audio.url);
        const musicLoudness = await power(music, urls.audio.volume, LOUDNESS);
        const typical = db(median(over(musicLoudness, 40)));
        const sounds = { music: { loudness: db(musicLoudness.reduce((sum, value) => sum + value, 0) / musicLoudness.length) - 0.7 + 6 } };

        for (const [name, frequency] of Object.entries(OWN)) {
            const sound = await decode(urls[name].url);
            const band = [{ type: 'bandpass', frequency, Q: 1.4 }];
            const loudest = Math.max(...Array.from({ length: sound.numberOfChannels }, (_, channel) => sound.getChannelData(channel).reduce((most, value) => Math.max(most, Math.abs(value)), 0)));
            sounds[name] = {
                aboveMusicInItsBand: db(Math.max(...over(await power(sound, urls[name].volume, band), 20))) - db(median(over(await power(music, urls.audio.volume, band), 20))),
                aboveMusic: db(Math.max(...over(await power(sound, urls[name].volume, LOUDNESS), 40))) - typical,
                startsAfter: (sound.getChannelData(0).findIndex((value) => Math.abs(value) > loudest / 10) / RATE) * 1000,
            };
        }

        return { sounds, share: window.levels.filter(({ peak }) => peak > ceiling).length / window.levels.length };
    });
    test.info().annotations.push({ type: 'balance', description: JSON.stringify({ sounds, share }) });
    const { music, ...effects } = sounds;

    for (const [name, { aboveMusicInItsBand, aboveMusic }] of Object.entries(effects)) {
        expect(aboveMusicInItsBand, `${name} is heard`).toBeGreaterThan(5);
        expect(aboveMusic, `${name} does not startle`).toBeLessThan(6);
    }
    expect(effects.puntos.startsAfter).toBeLessThan(20);
    expect(effects.fallo.startsAfter).toBeLessThan(40);
    expect(Math.abs(music.loudness + 15)).toBeLessThan(1);
    expect(share).toBeLessThan(0.02);
});

const PICTURE = { text: 'Bu rasmda qaysi hayvon tasvirlangan?', options: ['Tipratikan', 'Quyon', 'Olmaxon', "Bo'rsiq"], imageUrl: '/images/maths/scene-thinking-v1.webp' };
const shownPicture = (page) => page.evaluate(() => {
    const image = document.querySelector('[data-picture-image]');

    return image.checkVisibility() && image.complete && image.naturalWidth > 0 ? Math.round(image.getBoundingClientRect().height) : 0;
});

test('shows the picture of a question first, after an answer, after a late opening and never of another question', async ({ page }) => {
    await openBroadcast(page, { first: playing(PICTURE) });
    await expect.poll(() => shownPicture(page)).toBeGreaterThanOrEqual(260);
    expect(await layout(page)).toEqual(CLEAN);
    emit('game:question:spectator', entry('guest', 2, SUM));
    await expect.poll(() => shownPicture(page)).toBe(0);
    emit('game:question:spectator', entry('host', 9, PICTURE));
    await expect.poll(() => shownPicture(page)).toBeGreaterThanOrEqual(260);
    emit('game:answer:spectator', entry('host', 9, PICTURE, { answered: true, isCorrect: true }));
    await expect(page.locator('[data-turn]')).toHaveAttribute('data-outcome', 'right');
    await expect.poll(() => shownPicture(page)).toBeGreaterThanOrEqual(260);
    emit('game:question:spectator', entry('host', 10, { ...SUM, imageUnavailable: true }));
    await expect(page.locator('[data-picture-missing]')).toBeVisible();
    expect(await layout(page)).toEqual(CLEAN);
    emit('room:state', roomState());
    await expect(page.locator('[data-picture-missing]')).toBeHidden();
});

test('keeps the name of the set whole on two lines, ends it with dots only when it cannot fit, and the answer line whole beside it', async ({ page }) => {
    const names = ['Ali', 'Shahzoda Abdurahmonova-Yusupova'];
    const longer = "Adabiyot va ona tili fanidan umumiy takrorlash savollari to'plami, sakkizinchi sinf uchun ikkinchi chorak";
    const head = () => page.evaluate(() => {
        const [set, turn, clock] = ['[data-set-name]', '[data-turn]', '[data-clock]'].map((name) => document.querySelector(name));
        const [name, middle] = [set, clock].map((node) => node.getBoundingClientRect());

        return {
            whole: set.scrollHeight <= set.clientHeight + 1,
            inBar: name.top >= 0 && name.bottom <= document.querySelector('[data-stage]').getBoundingClientRect().top,
            room: Math.round(name.left - middle.right) >= 14,
            turn: turn.checkVisibility() && [turn, ...turn.querySelectorAll('span, bdi')].every((node) => getComputedStyle(node).display === 'inline' || node.scrollWidth <= node.clientWidth),
        };
    });

    for (const [subject, whole] of [['Matematik savollar', true], ["Rasmli va uzun savollar to'plami", true], [longer.slice(0, 62), true], [longer, false]]) {
        await openBroadcast(page, { first: playing(SUM, { names, subject, mode: 'subject' }) });

        for (const [side, name, isCorrect] of [['host', names[0], true], ['guest', names[1], false]]) {
            emit('game:answer:spectator', entry(side, 8, SUM, { answered: true, isCorrect, playerName: name }));
            await expect(page.locator('[data-turn-text]')).toContainText(name);
            expect(await head(), `${subject} beside ${name}`).toEqual({ whole, inBar: true, room: true, turn: true });
        }
    }
});

test('stays whole with the longest names, subject and caption in every state', async ({ page }) => {
    const names = ['W'.repeat(32), 'Shahzoda Abdurahmonova-Yusupova '.trim()];
    const more = { names, subject: 'Adabiyot va ona tili fanidan umumiy takrorlash savollari', mode: 'subject' };
    await openBroadcast(page, { first: roomState({ status: 'ready', ...more }), order: { version: 2, ticket: TICKET, caption: 'W'.repeat(60) } });
    expect(await layout(page)).toEqual(CLEAN);
    emit('room:state', playing(PICTURE, more));
    await expect(page.locator('[data-question-text]')).toBeVisible();
    await settle(page);
    expect(await layout(page)).toEqual(CLEAN);
    emit('room:state', playing(PICTURE, { ...more, status: 'paused' }));
    await settle(page);
    expect(await layout(page)).toEqual(CLEAN);
    emit('game:answer:spectator', entry('host', 8, PICTURE, { answered: true, isCorrect: false, playerName: names[0] }));
    await expect(page.locator('[data-notice-title]')).toBeVisible();
    emit('room:state', playing(PICTURE, more));
    emit('game:answer:spectator', entry('host', 8, PICTURE, { answered: true, isCorrect: false, playerName: names[0] }));
    await expect(page.locator('[data-turn-text]')).toContainText('WWW');
    expect(await layout(page)).toEqual(CLEAN);
    end('host', [100, 99]);
    await expect(page.locator('#ogResult')).toBeVisible();
    await settle(page, 500);
    const { left, top, right, bottom } = await page.locator('.game-result__window').evaluate((node) => node.getBoundingClientRect().toJSON());
    expect([left >= 0, top >= 0, right <= 1920, bottom <= 1064]).toEqual([true, true, true, true]);
    expect((await layout(page)).small).toEqual([]);
    expect(await usedStorage(page)).toEqual([]);
});

const WORDS = {
    uz: "Oʻzbekiston Respublikasi hududidagi eng yirik suv ombori qaysi viloyatda joylashgan va u nechanchi yilda bunyod etilgan? ",
    ru: 'Какое водохранилище является крупнейшим на территории страны, в какой области оно расположено и в каком году построено? ',
    de: 'Donaudampfschifffahrtsgesellschaftskapitän und Geschwindigkeitsbegrenzung sind besonders lange zusammengesetzte Wörter. ',
    unbroken: 'WMЩЖ',
    sums: '12 345 + 6 789 - 1/8 = ? ',
};
const SCRIPTS = {
    uzbekCyrillic: 'Ўзбекистон Республикаси ҳудудидаги энг йирик сув омбори қайси вилоятда жойлашган ва у ғарбдан қандай тоғлар билан ўралган? ',
    kazakh: 'Қазақстан Республикасының ең үлкен өзені қай облыста орналасқан және оның ұзындығы шамамен қанша шақырымға тең болады? ',
    karakalpak: 'Қарақалпақстанның ең үлкен көли қайсы ҳәм ол қәйси районлардың аймағында жайласқан, оған қандай дәрьялар қуяды? ',
    greek: 'Ποια είναι η μεγαλύτερη λίμνη της χώρας, σε ποια περιοχή βρίσκεται και ποιοι ποταμοί καταλήγουν σε αυτήν σήμερα; ',
    armenian: 'Ո՞րն է երկրի ամենամեծ լիճը, ո՞ր մարզում է այն գտնվում և ի՞նչ գետեր են թափվում նրա մեջ տարվա ընթացքում: ',
    georgian: 'რომელია ქვეყნის ყველაზე დიდი ტბა, რომელ მხარეში მდებარეობს იგი და რომელი მდინარეები ჩაედინება მასში მთელი წლის განმავლობაში? ',
    hebrew: 'מהו האגם הגדול ביותר במדינה, באיזה מחוז הוא נמצא ואילו נהרות נשפכים אליו במשך השנה כולה? ',
    hebrewPoints: 'בְּרֵאשִׁית בָּרָא אֱלֹהִים אֵת הַשָּׁמַיִם וְאֵת הָאָרֶץ וְהָאָרֶץ הָיְתָה תֹהוּ וָבֹהוּ ',
    arabic: 'ما هي أكبر بحيرة في البلاد، وفي أي محافظة تقع، وما هي الأنهار التي تصب فيها على مدار السنة؟ ',
    arabicPoints: 'مَا هِيَ أَكْبَرُ بُحَيْرَةٍ فِي الْبِلَادِ، وَفِي أَيِّ مُحَافَظَةٍ تَقَعُ، وَمَا هِيَ الْأَنْهَارُ الَّتِي تَصُبُّ فِيهَا؟ ',
    persian: 'بزرگ‌ترین دریاچهٔ کشور کدام است، در کدام استان قرار دارد و چه رودخانه‌هایی در طول سال به آن می‌ریزند؟ ',
    urdu: 'ملک کی سب سے بڑی جھیل کون سی ہے، یہ کس صوبے میں واقع ہے اور سال بھر کون سے دریا اس میں گرتے ہیں؟ ',
    uyghur: 'مەملىكەتتىكى ئەڭ چوڭ كۆل قايسى، ئۇ قايسى ۋىلايەتكە جايلاشقان ۋە ئۇنىڭغا قايسى دەريالار قۇيۇلىدۇ؟ ',
    hindi: 'देश की सबसे बड़ी झील कौन सी है, वह किस राज्य में स्थित है और पूरे वर्ष उसमें कौन-कौन सी नदियाँ गिरती हैं? ',
    bengali: 'দেশের সবচেয়ে বড় হ্রদ কোনটি, এটি কোন জেলায় অবস্থিত এবং সারা বছর কোন কোন নদী এতে এসে মিশেছে? ',
    punjabi: 'ਦੇਸ਼ ਦੀ ਸਭ ਤੋਂ ਵੱਡੀ ਝੀਲ ਕਿਹੜੀ ਹੈ, ਇਹ ਕਿਸ ਰਾਜ ਵਿੱਚ ਸਥਿਤ ਹੈ ਅਤੇ ਕਿਹੜੀਆਂ ਨਦੀਆਂ ਇਸ ਵਿੱਚ ਡਿੱਗਦੀਆਂ ਹਨ? ',
    gujarati: 'દેશનું સૌથી મોટું સરોવર કયું છે, તે કયા રાજ્યમાં આવેલું છે અને આખું વર્ષ કઈ નદીઓ તેમાં ભળે છે? ',
    odia: 'ଦେଶର ସବୁଠାରୁ ବଡ଼ ହ୍ରଦ କେଉଁଟି, ଏହା କେଉଁ ରାଜ୍ୟରେ ଅବସ୍ଥିତ ଏବଂ କେଉଁ ନଦୀ ଏଥିରେ ମିଶିଥାଏ? ',
    tamil: 'நாட்டின் மிகப்பெரிய ஏரி எது, அது எந்த மாநிலத்தில் அமைந்துள்ளது, எந்த ஆறுகள் அதில் கலக்கின்றன? ',
    telugu: 'దేశంలో అతిపెద్ద సరస్సు ఏది, అది ఏ రాష్ట్రంలో ఉంది మరియు ఏ నదులు దానిలో కలుస్తాయి? ',
    kannada: 'ದೇಶದ ಅತಿದೊಡ್ಡ ಸರೋವರ ಯಾವುದು, ಅದು ಯಾವ ರಾಜ್ಯದಲ್ಲಿದೆ ಮತ್ತು ಯಾವ ನದಿಗಳು ಅದನ್ನು ಸೇರುತ್ತವೆ? ',
    malayalam: 'രാജ്യത്തെ ഏറ്റവും വലിയ തടാകം ഏതാണ്, അത് ഏത് സംസ്ഥാനത്താണ്, ഏതെല്ലാം നദികൾ അതിൽ ചേരുന്നു? ',
    sinhala: 'රටේ විශාලතම විල කුමක්ද, එය පිහිටා ඇත්තේ කුමන පළාතේද සහ එයට ගලා එන ගංගා මොනවාද? ',
    thai: 'ทะเลสาบที่ใหญ่ที่สุดในประเทศคือทะเลสาบใดตั้งอยู่ในจังหวัดใดและมีแม่น้ำสายใดไหลลงสู่ทะเลสาบแห่งนี้ตลอดทั้งปี ',
    lao: 'ທະເລສາບທີ່ໃຫຍ່ທີ່ສຸດໃນປະເທດແມ່ນຫຍັງຕັ້ງຢູ່ແຂວງໃດແລະມີແມ່ນ້ຳສາຍໃດໄຫຼລົງສູ່ທະເລສາບແຫ່ງນີ້ຕະຫຼອດປີ ',
    khmer: 'តើបឹងធំជាងគេនៅក្នុងប្រទេសមានឈ្មោះអ្វីស្ថិតនៅខេត្តណាហើយមានទន្លេណាខ្លះហូរចូលក្នុងបឹងនេះ ',
    burmese: 'နိုင်ငံ၏အကြီးဆုံးရေကန်မှာအဘယ်နည်းမည်သည့်ပြည်နယ်တွင်တည်ရှိပြီးမည်သည့်မြစ်များစီးဝင်သနည်း ',
    tibetan: 'རྒྱལ་ཁབ་ནང་གི་མཚོ་ཆེ་ཤོས་གང་ཡིན་ནམ། དེ་ཞིང་ཆེན་གང་དུ་ཡོད་དམ། གཙང་པོ་གང་དག་དེའི་ནང་དུ་འབབ་བམ། ',
    amharic: 'በአገሪቱ ውስጥ ትልቁ ሐይቅ የትኛው ነው፣ በየትኛው ክልል ይገኛል፣ ዓመቱን ሙሉ የትኞቹ ወንዞች ይፈስሱበታል? ',
    divehi: 'ގައުމުގެ އެންމެ ބޮޑު ފެންގަނޑަކީ ކޮބައިތޯ އަދި އެ އޮންނަނީ ކޮން ސަރަޙައްދެއްގައިތޯ؟ ',
    chinese: '全国最大的湖泊是哪一个，它位于哪个省份，一年四季有哪些河流注入其中？',
    korean: '전국에서 가장 큰 호수는 무엇이며 어느 지역에 있고 일 년 내내 어떤 강들이 그 호수로 흘러드는가? ',
    vietnamese: 'Hồ nước ngọt lớn nhất của đất nước là hồ nào, thuộc tỉnh nào và những con sông nào đổ vào hồ quanh năm? '.normalize('NFD'),
    yoruba: 'Adágún omi wo ló tóbi jùlọ ní orílẹ̀-èdè náà, ìpínlẹ̀ wo ló wà, àwọn odò wo ló sì ń ṣàn sínú rẹ̀? ',
    rounded: '5TyZS7д',
    longParts: 'mustaqillashtirishlar-',
    rareLetterFirst: 'ॸनदनदनदनद',
};
const write = (name, length) => {
    const text = WORDS[name] ?? SCRIPTS[name];

    return text.repeat(Math.ceil(length / text.length)).slice(0, length).trim();
};
const TWO_ROWS = ['Birinchi javob varianti', 'Ikkinchi javob varianti', 'Uchinchi javob varianti', "To'rtinchi javob varianti"];
const longest = (build, top) => {
    let [low, high] = [0, top + 1];

    while (high - low > 1) {
        const middle = Math.floor((low + high) / 2);
        if (fitsBroadcast(build(middle))) low = middle;
        else high = middle;
    }

    return low;
};
const whole = (page) => page.evaluate(() => {
    const card = document.querySelector('[data-panel]').getBoundingClientRect();
    const image = document.querySelector('[data-picture-image]');
    const boxes = [...document.querySelectorAll('[data-question-text], [data-answer]:not([hidden]), [data-answer]:not([hidden]) [data-answer-text]')].concat(image.hidden ? [] : image);

    return {
        smallest: Math.min(...boxes.map((node) => (node === image ? Infinity : parseFloat(getComputedStyle(node).fontSize)))),
        cut: boxes.map((node) => {
            const box = node.getBoundingClientRect();

            return [node.scrollWidth - node.clientWidth, node.scrollHeight - node.clientHeight - 1, card.left - box.left, box.right - card.right, card.top + 33 - box.top, box.bottom - card.bottom + 21];
        }).filter((over) => over.some((pixels) => pixels > 0)),
        picture: image.hidden ? null : image.parentElement.offsetHeight,
    };
});

for (const hasImage of [false, true]) {
    test(`shows everything the length rule accepts, up to its border${hasImage ? ', with a picture' : ''}`, async ({ page }) => {
        test.setTimeout(120_000);
        await openBroadcast(page);
        const imageUrl = hasImage ? PICTURE.imageUrl : '';
        const drawn = await page.evaluate((scripts) => {
            const pen = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
            const picture = (char) => {
                pen.clearRect(0, 0, 80, 80);
                pen.font = '800 40px Onest, sans-serif';
                pen.fillText(char, 10, 55);

                return pen.getImageData(0, 0, 80, 80).data.join();
            };
            const missing = picture('\u0378');

            return Object.keys(scripts).filter((name) => picture(scripts[name][0]) !== missing);
        }, SCRIPTS);
        test.info().annotations.push({ type: 'no font', description: Object.keys(SCRIPTS).filter((name) => ! drawn.includes(name)).join(', ') });
        const cases = [...Object.keys(WORDS), ...drawn].flatMap((name) => [
            [`${name}: question`, 1000, (length) => ({ text: write(name, length) || '?', options: TWO_ROWS, hasImage })],
            [`${name}: options`, 500, (length) => ({ text: write(name, 90), options: Array(4).fill(write(name, length) || '1'), hasImage })],
            [`${name}: one option`, 500, (length) => ({ text: write(name, WORDS[name] ? 200 : 100), options: ['1', '2', '3', write(name, length) || '4'], hasImage })],
            [`${name}: both`, 500, (length) => ({ text: write(name, length * 2) || '?', options: Array(4).fill(write(name, length) || '1'), hasImage })],
        ]);
        const refused = [];

        for (const [name, top, build] of cases) {
            const length = longest(build, top);
            const show = async (question) => {
                await page.evaluate(() => document.querySelector('[data-question-text]').replaceChildren());
                emit('room:state', playing({ ...question, imageUrl }));
                await expect(page.locator('[data-question-text]')).not.toBeEmpty();
                await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));

                return whole(page);
            };

            expect(length, name).toBeGreaterThan(10);
            const accepted = await show(build(length));
            expect(accepted, `${name} at ${length}`).toMatchObject({ cut: [] });
            expect(accepted.smallest, name).toBeGreaterThanOrEqual(22);
            if (hasImage) expect(accepted.picture, name).toBeGreaterThanOrEqual(260);

            if (length < top) {
                const beyond = Math.min(top, Math.ceil(length * 1.4) + 8);
                expect(fitsBroadcast(build(length + 1)), name).toBe(false);
                if (WORDS[name.split(':')[0]] && beyond > length * 1.2) refused.push([name, (await show(build(beyond))).cut.length]);
            }
        }

        expect(refused.length).toBeGreaterThan(5);
        expect(refused.filter(([, cut]) => cut === 0)).toEqual([]);
    });
}

test('measures the room of a question as the length rule counts it', async ({ page }) => {
    const long = write('uz', 60);
    const measured = async (question) => {
        emit('room:state', playing(question));
        await settle(page);

        return page.evaluate(() => {
            const match = document.querySelector('[data-match]');
            match.style.setProperty('--live-question', '22px');
            match.style.setProperty('--live-option', '22px');
            const [card, text, box, ...answers] = ['[data-body]', '[data-question-text]', '[data-answers]', '[data-answer="0"]', '[data-answer="1"]', '[data-answer="2"]'].map((name) => document.querySelector(name));
            const edges = (node) => node.getBoundingClientRect();
            const style = getComputedStyle(card);
            const words = answers[0].querySelector('[data-answer-text]');

            return {
                HEIGHT: Math.floor(card.clientHeight - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom)),
                GAP: Math.round(edges(box).top - edges(text).bottom),
                question: Math.floor(edges(text).width),
                option: Math.floor(edges(words).width),
                OPTION_GAP: Math.round(edges(answers[2]).top - edges(answers[0]).bottom),
                least: edges(answers[1]).height,
                line: parseFloat(getComputedStyle(words).lineHeight),
                padding: edges(answers[0]).height - edges(words).height,
                rows: Math.round(edges(words).height / parseFloat(getComputedStyle(words).lineHeight)),
            };
        });
    };
    await openBroadcast(page);
    const { HEIGHT, GAP, ALONE, BESIDE_PICTURE, OPTION_GAP, OPTION_MIN, OPTION_PADDING, LINE } = LIMITS;

    for (const [imageUrl, width] of [['', ALONE], [PICTURE.imageUrl, BESIDE_PICTURE]]) {
        const short = await measured({ text: long, options: [long, '1', '2', '3'], imageUrl });
        const tall = await measured({ text: long, options: [write('uz', 300), '1', '2', '3'], imageUrl });
        expect(short, imageUrl).toMatchObject({ HEIGHT, GAP, OPTION_GAP, line: LINE, ...width });
        expect(short.rows === 1 ? short.least : OPTION_MIN).toBeCloseTo(OPTION_MIN, 1);
        expect(tall.rows, imageUrl).toBeGreaterThan(2);
        expect(tall.padding, imageUrl).toBeCloseTo(OPTION_PADDING, 1);
    }
});

test('puts a long picture question beside its picture in letters read from afar', async ({ page }) => {
    const question = { text: `${'Bu rasmda qaysi hayvon tasvirlangan va u qayerda yashaydi? '.repeat(3).trim()}`, options: PICTURE.options, imageUrl: PICTURE.imageUrl };
    await openBroadcast(page, { first: playing(question) });
    await expect.poll(() => shownPicture(page)).toBeGreaterThan(0);
    await settle(page);

    expect(await page.evaluate(() => {
        const [picture, text, answers] = ['[data-picture-box]', '[data-question-text]', '[data-answers]'].map((name) => document.querySelector(name).getBoundingClientRect());

        return {
            beside: picture.right < text.left && picture.right < answers.left,
            pictureHeight: Math.round(picture.height),
            question: getComputedStyle(document.querySelector('[data-question-text]')).fontSize,
            answer: getComputedStyle(document.querySelector('[data-answer-text]')).fontSize,
            columns: getComputedStyle(document.querySelector('[data-answers]')).gridTemplateColumns.split(' ').length,
        };
    })).toEqual({ beside: true, pictureHeight: 446, question: '46px', answer: '33px', columns: 2 });
});

test('lets an ordinary question of every script on air, with a picture too', () => {
    const refused = Object.keys(SCRIPTS).filter((name) => ! fitsBroadcast({ text: write(name, 100), options: Array(4).fill(write(name, 16)), hasImage: true }));
    expect(refused).toEqual([]);
});

test('keeps the longest question the site allows inside its card, though the rule refuses it', async ({ page }) => {
    const question = { text: write('uz', 1000), options: Array(4).fill(write('ru', 500)) };
    expect(fitsBroadcast(question)).toBe(false);
    expect(fitsBroadcast({ ...question, hasImage: true })).toBe(false);
    await openBroadcast(page, { first: playing({ ...question, imageUrl: PICTURE.imageUrl }) });
    const { scrolls, small, controls } = await layout(page);
    expect({ scrolls, small, controls }).toEqual({ scrolls: false, small: [], controls: [] });
    expect((await pixels(page, await page.screenshot())).ground).toBe(1);
});

const STRIP = (choice) => `(() => {
    const LIVE_STRIP = ${JSON.stringify({ generation: 41, choice })};
    ${readFileSync(path.join(ROOT, 'realtime/live/stage/frame-code.js'), 'utf8').replace(/^export /gm, '')}
    ${readFileSync(path.join(ROOT, 'realtime/live/stage/room-strip.js'), 'utf8')}
})()`;

test('draws the frame code of the page over everything the page does', async ({ page }) => {
    const session = await page.context().newCDPSession(page);
    await session.send('Page.enable');
    await session.send('Page.addScriptToEvaluateOnNewDocument', { source: STRIP(70_000), worldName: 'strip', runImmediately: false });
    await openBroadcast(page, { first: null });
    await expect.poll(() => relay.transports.length).toBe(1);
    await settle(page);
    expect(await readStrip(page)).toEqual({ generation: 41, tick: 0, scene: 0, revision: 70_000 % 65_536 });

    emit('room:state', playing());
    await settle(page);
    expect(await readStrip(page)).toMatchObject({ tick: 0, scene: 0 });
    emit('live:beat');
    await settle(page);
    const beat = Number((await marks(page)).liveBeat);
    expect(await readStrip(page)).toEqual({ generation: 41, tick: beat % 2 ** 32, scene: 1, revision: 70_000 % 65_536 });

    end('host');
    await settle(page, 300);
    expect(await readStrip(page)).toMatchObject({ tick: beat % 2 ** 32, scene: 2 });

    for (const change of [
        () => document.querySelectorAll('html > canvas').forEach((canvas) => canvas.remove()),
        () => {
            const cover = document.createElement('div');
            cover.style.cssText = 'position:fixed;inset:0;z-index:2147483647;background:red;display:block!important';
            document.documentElement.append(cover);
        },
        () => {
            const dialog = document.createElement('dialog');
            dialog.style.cssText = 'inset:0;width:100vw;height:100vh;max-width:none;max-height:none;background:green;display:block!important';
            document.documentElement.append(dialog);
            dialog.showModal();
        },
    ]) {
        await page.evaluate(change);
        await settle(page);
        expect(await readStrip(page)).toMatchObject({ tick: beat % 2 ** 32, scene: 2 });
    }

    expect(await page.evaluate(() => typeof window.encodeFrameCode)).toBe('undefined');
});

test('runs the strip in the top frame only', async ({ page }) => {
    await page.addInitScript({ content: STRIP(1) });
    await page.route('**/frame', (route) => route.fulfill({ contentType: 'text/html', body: '<p>inside</p>' }));
    await page.route('**/top', (route) => route.fulfill({ contentType: 'text/html', body: '<iframe src="/frame"></iframe>' }));
    await page.goto(`${relay.origin}/top`);
    await settle(page, 300);
    expect(await Promise.all(page.frames().map((frame) => frame.locator('canvas').count()))).toEqual([1, 0]);
});

test('writes nothing for ordinary pages into the broadcast style sheet', () => {
    const css = readFileSync(path.join(ROOT, 'resources/game-online/broadcast.css'), 'utf8');
    const selectors = [...css.matchAll(/^([^\s}][^{}]*)\{/gm)].flatMap(([, list]) => list.split(/,\n(?=html)/));

    expect(selectors.length).toBeGreaterThan(40);
    expect(selectors.filter((selector) => ! selector.startsWith('html[data-live-broadcast]'))).toEqual([]);
});

test('has a waiting picture of the size of the broadcast for each language', () => {
    for (const language of ['en', 'uz', 'ru', 'de', 'es']) {
        const picture = readFileSync(path.join(ROOT, `realtime/live/waiting/${language}.png`));
        expect([picture.toString('latin1', 1, 4), picture.readUInt32BE(16), picture.readUInt32BE(20)]).toEqual(['PNG', 1920, 1080]);
    }
});
