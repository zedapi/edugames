import { existsSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { ROOT, read, viteTags } from './play-page.mjs';

export const ORIGIN = 'https://online-tug-match.test';
export const LOCALES = ['uz', 'ru', 'en', 'de', 'es'];
export const inSafari = (chosen) => (chosen ? ' @turn' : '');

const FIXTURE = JSON.parse(read('tests/browser/support/online-tug-match.fixture.json'));
const TYPES = { '.css': 'text/css', '.js': 'text/javascript', '.webp': 'image/webp', '.woff2': 'font/woff2', '.svg': 'image/svg+xml' };
const STYLES = ['css/lobby.css', 'css/room.css', 'arena/arena.css', 'css/panel.css', 'css/score.css', 'css/watch.css', 'css/result.css'];

const svg = (width, height) => `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}" viewBox="0 0 ${width} ${height}"><rect width="${width}" height="${height}" fill="#ffe7ae"/><circle cx="${width / 2}" cy="${height / 2}" r="${Math.min(width, height) / 3}" fill="#465fff"/></svg>`;

const PICTURES = {
    '/pictures/scale.webp': () => readFileSync(path.join(ROOT, 'database/official-sets/pictures/math-uz-scale-04.webp')),
    '/pictures/square.webp': () => readFileSync(path.join(ROOT, 'database/official-sets/pictures/apple.webp')),
    '/pictures/tall.svg': () => svg(400, 1200),
    '/pictures/wide.svg': () => svg(1600, 260),
};

const GERMAN = {
    question: 'Welcher dieser Sätze beschreibt am genauesten, warum die Blätter vieler Laubbäume im Herbst ihre grüne Farbe verlieren und gelb oder rot werden?',
    options: ['Das Chlorophyll wird abgebaut, andere Farbstoffe werden sichtbar', 'Die Blätter nehmen im Herbst mehr Wasser aus dem Boden auf', 'Der Baum bildet neue rote Blüten zwischen den Blättern', 'Die Sonne scheint im Herbst länger als im Sommer'],
};
const UZBEK = {
    question: "Tarozining chap pallasida 3 ta bir xil quti va 200 g tosh, o'ng pallasida 1 kg 400 g yuk turibdi. Tarozi teng. Bitta quti necha gramm keladi?",
    options: ["To'rt yuz gramm, chunki 1400 dan 200 ni ayirib 3 ga bo'lamiz", 'Besh yuz gramm', 'Olti yuz gramm', 'Yetti yuz gramm, chunki yarmini olamiz'],
};
const DRAWN = "Tarozi teng: ? + 5 = 9 + 7. So'roq belgisi o'rnida qaysi son turadi?";
const PICTURE = { imageUrl: '/pictures/scale.webp' };

export const QUESTIONS = {
    plain: { question: '48 + 27 = ?', options: ['75', '65', '74', '85'] },
    picture: { question: DRAWN, options: ['21', '16', '12', '11'], ...PICTURE },
    long: GERMAN,
    longPicture: { ...GERMAN, ...PICTURE },
    uzbekPicture: { ...UZBEK, ...PICTURE },
    sum: { question: '6000 + 8000 = ?', options: ['14000', '1400', '68000', '2000'] },
    chain: { question: '125 x 8 + 375 : 5 - 100 = ?', options: ['975', '1/8', '100', '875'] },
    compare: { question: '7 + 5 ... 13', options: ['<', '=', '>'] },
    two: { question: "Yer Quyosh atrofida bir yilda bir marta to'liq aylanib chiqadimi?", options: ["Ha, to'g'ri", "Yo'q"] },
    twoLongPicture: { question: UZBEK.question, options: UZBEK.options.slice(0, 2), ...PICTURE },
    threeLong: { question: GERMAN.question, options: GERMAN.options.slice(0, 3) },
    threePicture: { question: DRAWN, options: ['16', '12', '11'], ...PICTURE },
    words: { question: "O'zbekistonning qaysi shahrida Registon maydoni joylashgan?", options: ['Samarqand', 'Buxoro', 'Xiva', 'Shahrisabz'] },
    numbers: { question: UZBEK.question, options: ['400', '500', '600', '1 200'] },
    tall: { question: 'Bu nima?', options: ['Olma', 'Nok', 'Uzum', 'Behi'], imageUrl: '/pictures/tall.svg' },
    wide: { question: DRAWN, options: ['21', '16', '12', '11'], imageUrl: '/pictures/wide.svg' },
    lost: { question: DRAWN, options: ['21', '16', '12', '11'], imageUrl: '', imageUnavailable: true },
};

const CONFIG = {
    isAuthenticated: true,
    watchPageUrl: '/uz/games/online/watch',
    localeOptions: [['uz', "O'zbekcha"], ['ru', 'Русский'], ['en', 'English'], ['de', 'Deutsch'], ['es', 'Español']].map(([code, label]) => ({ code, label })),
};

export const SPECTATOR = 'spectator';
export const NAMES = { host: 'Aziza', guest: 'Bekzod' };
export const LONG_NAMES = { host: 'Muhammadyusuf Abdurahmonov-Karim', guest: 'Konstantin Wolkenstein-Trostburg' };

export function scriptedPlayer(name, score) {
    return { name, score, connected: true, ready: true, exhausted: false, voiceEnabled: false, nextAt: null, wrong: 0, answered: score, total: 20, away: false, left: false };
}

export function scriptedRoom({ status, phase, players, lead = 0, setName = '', limit = 180, over = {} }) {
    return {
        code: '627248', mode: 'subject', status, phase, matchId: 'm1', serverNow: Date.now(), startsAt: null,
        endsAt: status === 'active' && phase === 'play' && limit ? Date.now() + 162_000 : null, pausedUntil: null, lead, stepsToWin: 6,
        rematch: null, rematchUntil: null, attemptUsed: false, absenceMs: 45_000, winner: '', finishReason: '', timeLimitSec: limit,
        remainingSec: limit && 162, visibility: 'private', voiceAllowed: false, waitTimeoutSec: 0, waitDeadlineAt: 0, waitRemainingSec: 0,
        ropePosition: 0, ropeLimit: 6, spectatorCount: 0, spectatorQuestion: null, spectatorQuestions: null, canStart: false,
        subject: { id: 1, name: setName, language: 'uz' }, math: null, opponentType: 'human', bot: null,
        players: { host: players.host, guest: { ...players.guest, isBot: false } }, ...over,
    };
}

const document = ({ locale, theme, scale, side, notice, config }) => `<!doctype html>
<html lang="${locale}" class="${theme === 'dark' ? 'dark' : ''}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, interactive-widget=resizes-content">
${viteTags(['resources/css/app.css'], { scripts: false })}
${STYLES.map((file) => `<link rel="stylesheet" href="/resources/game-online/${file}">`).join('\n')}
${scale === 1 ? '' : `<style>html{font-size:${scale * 100}%!important}</style>`}
</head>
<body>
${notice ? FIXTURE.cookie : ''}
<main id="online-game">${FIXTURE[side === SPECTATOR ? 'watch' : 'match'][locale]}${FIXTURE.result[locale]}${FIXTURE.notes}</main>
<script type="application/json" id="messages">${JSON.stringify(FIXTURE.messages[locale]).replaceAll('<', '\\u003c')}</script>
<script type="module">
import { createI18n } from '/resources/game-online/i18n.js';
import { initialState, reduce } from '/resources/game-online/room/state.js';
import { createMatchView } from '/resources/game-online/room/match.js';
import { createResultView } from '/resources/game-online/room/result.js';
import { createSound } from '/resources/game-online/room/sound.js';

const root = document.querySelector('[data-view="match"]');
const i18n = createI18n({ messages: JSON.parse(document.querySelector('#messages').textContent), locale: document.documentElement.lang });
const clock = { now: () => Date.now(), remaining: (at) => (at ? Math.max(0, at - Date.now()) : 0) };
const said = [];
const announce = { polite: (line) => said.push(line), assertive: (line) => said.push(line), note: (line) => said.push(line) };
const heard = [];
const sound = createSound({ baseUrl: '/sounds', tracks: [], createAudio: (src) => ({ async play() { heard.push(src.split('/').pop()); }, pause() {} }) });
const requests = [];
const connection = { on() {}, request: async (event) => (requests.push(event), window.game.replies[event] || { ok: false }) };
const pressed = [];
window.scriptedPlayer = ${scriptedPlayer.toString()};
window.scriptedRoom = ${scriptedRoom.toString()};
const press = (name) => async (...given) => {
    pressed.push([name, ...given]);
    return window.game.replies[name] || { ok: true };
};
const actions = Object.fromEntries(['answer', 'leave', 'setLocale', 'offerRematch', 'acceptRematch', 'declineRematch', 'newGame', 'report', 'takeSeatBack'].map((name) => [name, press(name)]));
const shared = { t: i18n.t, i18n, clock, config: ${JSON.stringify({ ...CONFIG, ...config })}, actions, announce, connection, sound, openOverlay: () => () => {} };
const view = createMatchView({ root, ...shared });
const ending = document.querySelector('[data-view="result"]');
const resultView = createResultView({ root: ending, ...shared });
let state = initialState();
view.render(state, null);
resultView.render(state, null);
window.game = {
    sit(side) {
        state = { ...state, mySide: side };
    },
    said,
    heard,
    requests,
    pressed,
    replies: {},
    text: i18n.t,
    sound,
    state: () => state,
    send(type, payload = {}) {
        const previous = state;
        state = reduce(state, { type, payload, at: clock.now() });
        root.hidden = !view.shows(state);
        view.render(state, previous);
        ending.hidden = !resultView.screens.includes(state.screen);
        resultView.render(state, previous);
        return state.screen;
    },
};
</script>
</body>
</html>`;

export async function openMatch(page, { locale = 'uz', theme = 'light', scale = 1, side = 'host', names = NAMES, set = "3-sinf matematika: qo'shish va ayirish", timeLimitSec = 180, notice = false, config = {}, font = null } = {}) {
    const errors = [];

    page.on('pageerror', (error) => errors.push(String(error)));
    await page.unrouteAll();
    await page.route(`${ORIGIN}/**`, async (route) => {
        const request = route.request();
        const { pathname } = new URL(request.url());

        if (pathname === '/') {
            return route.fulfill({ contentType: 'text/html', body: document({ locale, theme, scale, side, notice, config }) });
        }

        if (PICTURES[pathname]) {
            return route.fulfill({ contentType: TYPES[path.extname(pathname)], body: PICTURES[pathname]() });
        }

        if (pathname.endsWith('.css') && request.resourceType() === 'script') {
            return route.fulfill({ contentType: 'text/javascript', body: '' });
        }

        if (pathname.endsWith('.woff2')) {
            await font;
        }

        const file = pathname.startsWith('/resources/') ? path.join(ROOT, pathname) : path.join(ROOT, 'public', pathname);

        return existsSync(file)
            ? route.fulfill({ contentType: TYPES[path.extname(file)], body: readFileSync(file) })
            : route.fulfill({ status: 404, body: '' });
    });

    await page.goto(`${ORIGIN}/`, { waitUntil: font ? 'domcontentloaded' : 'load' });
    await page.waitForFunction(() => window.game);
    await page.evaluate(async ([seat, given, setName, limit, lettered]) => {
        const players = { host: 0, guest: 0 };
        const person = (key) => window.scriptedPlayer(given[key], players[key]);
        let seq = 0;
        const room = (status, phase, over = {}) => window.scriptedRoom({ status, phase, over, limit, setName, players: { host: person('host'), guest: person('guest') }, lead: players.host - players.guest });
        const { send } = window.game;
        const here = seat === 'guest' ? 'guest' : 'host';
        const watched = { activeSide: '', host: null, guest: null };
        const uncovered = (side) => watched[side] && { ...watched[side], ...watched[side].key };
        const seen = (event, side, entry) => {
            watched[side] = { side, answered: false, selectedIndex: -1, correctIndex: -1, isCorrect: false, playerName: given[side], ...entry };
            watched.activeSide = side;
            return send(event, watched[side]);
        };

        window.stage = {
            watch(side, question) {
                seq += 1;
                return seen('game:question:spectator', side, { seq, ...question });
            },
            outcome(side, isCorrect, key = { selectedIndex: 0, correctIndex: isCorrect ? 0 : 1 }) {
                players[side] += Number(isCorrect);
                seen('game:answer:spectator', side, { ...watched[side], answered: true, isCorrect, key });
                return window.stage.play({ spectatorQuestions: watched });
            },
            clear: () => window.stage.play({ spectatorQuestions: { activeSide: '', host: null, guest: null } }),
            wait: (status = 'waiting') => send('room:state', room(status, null)),
            score(host, guest) {
                Object.assign(players, { host, guest });
            },
            countdown(why = 'start', left = 2500) {
                send('match:countdown', { startsAt: Date.now() + left, why, matchId: 'm1' });
            },
            play(over = {}) {
                return send('room:state', room('active', 'play', over));
            },
            ask(question) {
                seq += 1;
                return send('game:question', { side: seat, seq, total: 20, matchId: 'm1', ...question });
            },
            choose: (optionIndex) => send('answer:chosen', { optionIndex }),
            answer: (selectedIndex, correctIndex, waitMs = 60_000) => send('game:answer:self', {
                seq, selectedIndex, correctIndex, isCorrect: selectedIndex === correctIndex, nextAt: Date.now() + waitMs, waitMs, matchId: 'm1',
            }),
            pause(left = 38_000, both = false) {
                const state = room('paused', null, { pausedUntil: Date.now() + left });
                state.players[here === 'host' ? 'guest' : 'host'].away = true;
                state.players[here].away = both;
                return send('room:state', state);
            },
            unanswered(waitMs = 60_000) {
                window.stage.pause();
                const state = room('active', 'play');
                state.players[seat].nextAt = Date.now() + waitMs;
                return send('room:state', state);
            },
            connection: (status) => send('connection', { status }),
            back() {
                send('connection', { status: 'online' });

                return send('room:sync', { ok: true, side: seat, state: room('active', 'play') });
            },
            finished() {
                send('game:question', { side: seat, exhausted: true, matchId: 'm1' });
                const state = room('active', 'play');
                state.players[seat].exhausted = true;
                return send('room:state', state);
            },
            after(over = {}, gone = '', left = false) {
                const spectatorQuestions = seat === 'spectator' ? { activeSide: watched.activeSide, host: uncovered('host'), guest: uncovered('guest') } : null;
                const state = room('finished', null, { spectatorQuestions, ...window.stage.ended, ...over });

                Object.entries({ host: 1, guest: 3 }).forEach(([key, wrong]) => {
                    state.players[key].wrong = wrong;
                    state.players[key].answered += wrong;
                });

                if (gone) {
                    Object.assign(state.players[gone], { connected: false, away: true, left });
                }

                return send('room:state', state);
            },
            offer: (offeredBy, left = 18_000) => window.stage.after({ rematch: { offeredBy, expiresAt: Date.now() + left } }),
            close(why, by, gone = '') {
                window.stage.after({}, gone, why === 'left');

                return send('room:rematch:closed', { why, by });
            },
            end({ winner = '', reason = 'rope', forfeitSide = '', mistakes = [], over = {}, ...rest } = {}) {
                window.stage.ended = { winner, finishReason: reason, remainingSec: 95, endsAt: null, ...over };
                window.stage.after();

                return send('game:ended', { matchId: 'm1', winner, reason, forfeitSide, scores: { ...players }, mistakes, ...rest });
            },
            tiebreak(intro = true) {
                return send('match:countdown', { startsAt: Date.now() + (intro ? 2000 : -1000), why: 'tiebreak', matchId: 'm1' });
            },
            deciding(question) {
                send('room:state', room('active', 'tiebreak', { startsAt: Date.now() - 1000, endsAt: Date.now() + 15_000 }));
                return window.stage.ask(question);
            },
        };
        send('room:you', { side: seat, code: '627248' });
        send('connection', { status: 'online' });
        window.stage.play();

        if (lettered) {
            await document.fonts.ready;
        }
    }, [side, names, set, timeLimitSec, ! font]);

    return errors;
}

const pictured = (page) => page.evaluate(async () => {
    const image = document.querySelector('[data-picture-image]');

    if (image.getAttribute('src') && !image.hidden && !image.complete) {
        await new Promise((resolve) => ['load', 'error'].forEach((name) => image.addEventListener(name, resolve, { once: true })));
    }
});

export const settled = async (page) => {
    await pictured(page);
    await page.evaluate(async () => {
        await Promise.all([...document.querySelectorAll('[data-frame][src], .og-arena__ground img')].map((frame) => frame.decode().catch(() => {})));
        await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    });
};

export const ask = async (page, question) => {
    await page.evaluate((value) => {
        window.stage.play();
        window.stage.ask(value);
    }, question);
    await pictured(page);
};

export const turn = async (page, width, height) => {
    await page.setViewportSize({ width, height });
    await settled(page);
};
