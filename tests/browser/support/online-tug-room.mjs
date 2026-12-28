import { spawnSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { openGame } from './game-pages.mjs';
import { ROOT } from './play-page.mjs';

const VIEW_KEY = 'edugames:game-online:view-settings';
const ROOM_KEY = 'edugames:game-online:room-session';

let publicPages = null;

const publicPage = (locale) => {
    if (! publicPages) {
        publicPages = mkdtempSync(path.join(tmpdir(), 'online-tug-public-'));
        process.on('exit', () => rmSync(publicPages, { recursive: true, force: true }));

        const php = process.env.GAME_PAGES_PHP ?? (existsSync('/usr/bin/php83') ? '/usr/bin/php83' : 'php');
        const run = spawnSync(php, ['vendor/bin/pest', 'tests/Feature/GamePlayPagesRenderTest.php'], {
            cwd: ROOT,
            encoding: 'utf8',
            timeout: 120_000,
            env: {
                ...process.env,
                APP_ENV: 'testing',
                APP_KEY: process.env.APP_KEY || `base64:${randomBytes(32).toString('base64')}`,
                DB_CONNECTION: 'sqlite',
                DB_DATABASE: ':memory:',
                REDIS_PORT: '1',
                GAME_ONLINE_PUBLIC_ROOMS_ENABLED: 'true',
                GAME_PAGES_OUT: publicPages,
                GAME_PAGES_LOCALES: 'ru,de',
            },
        });

        if (run.status !== 0) {
            throw new Error(`Rendering the public room failed (status ${run.status}).\n${run.stdout ?? ''}\n${run.stderr ?? ''}`);
        }
    }

    return readFileSync(path.join(publicPages, `online.${locale}.html`), 'utf8');
};

function scriptedRelay({ side, mode, status, names, scores, winner, finishReason, visibility, view, viewKey, roomKey }) {
    if (view) {
        localStorage.setItem(viewKey, JSON.stringify(view));
    }

    if (side !== 'spectator') {
        localStorage.setItem(roomKey, JSON.stringify({ mode: 'player', roomCode: '123456', side, updatedAt: Date.now() }));
    }

    const listeners = {};
    const sent = [];
    const room = {
        code: '123456',
        mode,
        status,
        visibility,
        winner,
        finishReason,
        remainingSec: 60,
        timeLimitSec: 60,
        ropePosition: 0,
        ropeLimit: 300,
        spectatorCount: 0,
        subject: { name: 'Matematika' },
        players: Object.fromEntries(['host', 'guest'].map((seat, index) => [seat, { name: names[index], score: scores[index], connected: true, ready: true }])),
    };
    let seq = 0;

    const state = () => structuredClone({ ...room, canStart: room.status === 'ready' });
    const push = (event, payload) => (listeners[event] ?? []).forEach((listener) => listener(payload));
    const ask = () => {
        seq += 1;
        push('game:question', { side, seq, question: `${seq} + 1 = ?`, options: [seq, seq + 1, seq + 2, seq + 3].map(String) });
    };
    const begin = () => {
        Object.assign(room, { status: 'active', winner: '', finishReason: '' });
        room.players.host.score = 0;
        room.players.guest.score = 0;
        seq = 0;
        push('room:state', state());
        ask();
    };
    const finish = (won, reason = 'rope') => {
        Object.assign(room, { status: 'finished', winner: won, finishReason: reason });
        push('room:state', state());
        push('game:ended', { winner: won, reason, ropePosition: 0, ropeLimit: 300, scores: { host: room.players.host.score, guest: room.players.guest.score } });
    };
    const replies = {
        'room:sync': () => ({ ok: true, side, state: state() }),
        'room:watch:join': () => ({ ok: true, code: room.code, state: state() }),
        'room:start': () => {
            begin();

            return { ok: true };
        },
        'room:rematch': () => {
            begin();

            return { ok: true, state: state() };
        },
        'room:leave': () => ({ ok: true }),
        'game:answer': ({ optionIndex }) => {
            push('game:answer:self', { side, seq, selectedIndex: optionIndex, correctIndex: 1, isCorrect: optionIndex === 1 });
            room.players[optionIndex === 1 ? side : 'guest'].score += 1;

            if (seq === 3) {
                finish(room.players.host.score > room.players.guest.score ? 'host' : 'guest');
            } else {
                push('room:state', state());
                ask();
            }

            return { ok: true };
        },
    };
    const socket = {
        connected: false,
        on(event, listener) {
            (listeners[event] ??= []).push(listener);
        },
        removeAllListeners() {},
        disconnect() {},
        timeout: () => ({
            emit(event, payload, ack) {
                sent.push(event === 'room:report' ? `${event}:${payload.reason}` : event);
                queueMicrotask(() => event === 'room:report' && ack(null, { ok: true }));
            },
        }),
        connect() {
            queueMicrotask(() => {
                socket.connected = true;
                push('connect');
                push('session:ready', { authenticated: true });
            });
        },
        emit(event, payload, ack) {
            sent.push(event);
            queueMicrotask(() => {
                const reply = replies[event]?.(payload);

                if (reply) {
                    ack?.(reply);
                }
            });
        },
    };

    let boot;
    Object.defineProperty(window, 'io', { get: () => () => socket, set() {} });
    Object.defineProperty(window, '__GAME_ONLINE__', {
        get: () => boot,
        set(value) {
            boot = { ...value, socketUrl: 'https://relay.test', bootError: '', spectatorMode: side === 'spectator', watchToken: side === 'spectator' ? 'watch' : '' };
        },
    });
    window.relay = {
        sent,
        finish,
        reconnect() {
            socket.connected = false;
            push('disconnect', 'transport close');
            socket.connect();
        },
        put(question) {
            seq += 1;

            if (side === 'spectator') {
                const entry = { side: 'host', seq, playerName: names[0], answered: false, ...question };
                Object.assign(room, { spectatorQuestion: entry, spectatorQuestions: { activeSide: 'host', host: entry, guest: null } });
                push('game:question:spectator', structuredClone(entry));
            } else {
                push('game:question', { side, seq, ...question });
            }
        },
        answer(selectedIndex) {
            if (side === 'spectator') {
                Object.assign(room.spectatorQuestion, { answered: true, selectedIndex, correctIndex: 1, isCorrect: selectedIndex === 1 });
                push('game:answer:spectator', structuredClone(room.spectatorQuestion));
            } else {
                push('game:answer:self', { side, seq, selectedIndex, correctIndex: 1, isCorrect: selectedIndex === 1 });
            }
        },
        tick: (remainingSec) => push('game:tick', { remainingSec }),
        send(change = {}) {
            Object.assign(room.players.guest, change.guest);
            room.spectatorCount = change.spectatorCount ?? room.spectatorCount;
            room.status = change.status ?? room.status;

            if (change.question === null) {
                Object.assign(room, { spectatorQuestion: null, spectatorQuestions: { activeSide: '', host: null, guest: null } });
            }

            push('room:state', state());
        },
    };
}

export async function openRoom(page, { side = 'host', mode = 'math', status = 'ready', names = ['Anvar', 'Malika'], scores = [0, 0], winner = '', finishReason = '', isPublic = false, view = null, ...options } = {}) {
    await page.addInitScript(scriptedRelay, { side, mode, status, names, scores, winner, finishReason, visibility: isPublic ? 'public' : 'private', view, viewKey: VIEW_KEY, roomKey: ROOM_KEY });
    const opened = await openGame(page, { game: 'online', ...(isPublic && { edit: () => publicPage(options.locale) }), ...options });
    await page.locator('#viewControls').waitFor();

    return opened;
}

export const storedView = (page) => page.evaluate((key) => JSON.parse(localStorage.getItem(key)), VIEW_KEY);
