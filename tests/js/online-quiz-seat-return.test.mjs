import assert from 'node:assert/strict';
import test from 'node:test';
import { loadOnlineQuizFunctions } from './support/online-quiz-source.mjs';

const SEAT = { pin: '123456', participantId: 'pl-1', reconnectToken: 'token', role: 'player' };
const RATE_LIMIT = { ok: false, error: "Juda ko'p urinish." };
const BUSY = { ok: false, error: "Server band. Birozdan so'ng qayta urinib ko'ring." };
const RESTORED = { ok: true, role: 'player', pin: '123456', state: { status: 'question' } };

function page({ answers, stored = SEAT, role = 'player', joinPin = '', showsRoom = true }) {
    const calls = [];
    const timers = [];
    const applied = [];
    const page = { calls, timers, applied, stored, cleared: 0 };
    const state = { socket: { connected: true }, joining: false, seatRetryTimer: null, seatRetryCount: 0, seatRetryTurn: 0, seatNoticeTarget: null };
    const functions = loadOnlineQuizFunctions(
        [
            'isMissingRoomError',
            'isSeatGone',
            'isTemporaryRefusal',
            'clearSeatRetry',
            'scheduleSeatRetry',
            'retrySeatReturn',
            'endSeatReturn',
            'isRoomShown',
            'showSeatReturning',
            'tryReconnectStored',
            'tryRestoreHostFromQuery',
        ],
        {
            state,
            el: { room: null, lobbyAlert: {}, roomAlert: {} },
            tr: (key) => key,
            showAlert: () => {},
            hideAlert: () => {},
            tryAutoCheckJoinPin: async () => false,
            cfg: { joinPin, isAuthenticated: role === 'host' },
            SEAT_RETRY_MAX: 6,
            SEAT_RETRY_BASE_MS: 5000,
            SEAT_RETRY_CAP_MS: 60000,
            loadSession: () => page.stored,
            clearSession: () => {
                page.stored = null;
                page.cleared += 1;
            },
            saveSession: () => {},
            sanitizePin: (value) => String(value || '').replace(/[^0-9]/g, '').slice(0, 6),
            canRestoreRoleOnCurrentPage: () => true,
            pageRoleMode: () => role,
            emitAck: async (event) => {
                calls.push(event);
                const answer = answers.length > 1 ? answers.shift() : answers[0];
                if (answer instanceof Error) throw answer;
                return answer;
            },
            applyRoomState: (packet) => {
                applied.push(packet);
                functions.clearSeatRetry();
                if (!showsRoom) throw new Error('render failed');
            },
            setTimeout: (run, delay) => {
                timers.push({ run, delay, live: true });
                return timers.length;
            },
            clearTimeout: (id) => {
                if (id) timers[id - 1].live = false;
            },
        },
    );

    page.state = state;
    page.functions = functions;
    page.pending = () => timers.filter((timer) => timer.live);
    page.runTimer = async () => {
        const [timer] = page.pending();
        timer.live = false;
        await timer.run();
        await new Promise((resolve) => setImmediate(resolve));
    };

    return page;
}

for (const [name, answer] of [
    ['the rate limit', RATE_LIMIT],
    ['a busy server', BUSY],
    ['no answer in time', new Error('server_timeout')],
]) {
    test(`a stored seat outlives ${name} and is asked for once more, later`, async () => {
        const quiz = page({ answers: [answer, RESTORED] });

        assert.equal(await quiz.functions.tryReconnectStored(), true);
        assert.equal(quiz.cleared, 0);
        assert.deepEqual(quiz.calls, ['quiz:reconnect']);
        assert.equal(quiz.pending().length, 1);
        assert.ok(quiz.pending()[0].delay >= 5000 && quiz.pending()[0].delay <= 10000);

        await quiz.runTimer();

        assert.deepEqual(quiz.calls, ['quiz:reconnect', 'quiz:reconnect']);
        assert.deepEqual(quiz.applied, [{ status: 'question' }]);
        assert.equal(quiz.state.pin, '123456');
        assert.equal(quiz.state.participantId, 'pl-1');
        assert.equal(quiz.pending().length, 0);
    });
}

for (const error of ['Room topilmadi.', "Reconnect ma'lumotlari noto'g'ri."]) {
    test(`a stored seat is dropped when the server says: ${error}`, async () => {
        const quiz = page({ answers: [{ ok: false, error }] });

        assert.equal(await quiz.functions.tryReconnectStored(), false);
        assert.equal(quiz.cleared, 1);
        assert.equal(quiz.pending().length, 0);
    });
}

test('a server that keeps refusing is asked a bounded number of times, each later than the last', async () => {
    const quiz = page({ answers: [RATE_LIMIT] });

    await quiz.functions.tryReconnectStored();
    while (quiz.pending().length > 0) {
        assert.equal(quiz.pending().length, 1);
        await quiz.runTimer();
    }

    assert.equal(quiz.calls.length, 7);
    assert.equal(quiz.cleared, 0);
    assert.deepEqual(quiz.timers.map((timer) => timer.delay >= 5000), Array(6).fill(true));
    assert.ok(quiz.timers.at(-1).delay >= 60000);
});

test('a retry waits for the connection instead of sending without one', async () => {
    const quiz = page({ answers: [RATE_LIMIT] });

    await quiz.functions.tryReconnectStored();
    quiz.state.socket.connected = false;
    await quiz.runTimer();

    assert.equal(quiz.calls.length, 1);
    assert.equal(quiz.cleared, 0);
    assert.equal(quiz.pending().length, 0);
});

test('a page that cannot show the returned room does not keep asking for it', async () => {
    const quiz = page({ answers: [RESTORED], showsRoom: false });

    assert.equal(await quiz.functions.tryReconnectStored(), false);
    assert.equal(quiz.pending().length, 0);
    assert.equal(quiz.calls.length, 1);
});

test('a retry does not interrupt a join or create that is under way', async () => {
    const quiz = page({ answers: [RATE_LIMIT] });

    await quiz.functions.tryReconnectStored();
    quiz.state.joining = true;
    await quiz.runTimer();

    assert.equal(quiz.calls.length, 1);
    assert.equal(quiz.cleared, 0);
});

test('a host page without a stored seat asks for its room again after the rate limit', async () => {
    const quiz = page({ answers: [RATE_LIMIT, { ...RESTORED, role: 'host' }], stored: null, role: 'host', joinPin: '123456' });

    assert.equal(await quiz.functions.tryRestoreHostFromQuery(), false);
    assert.equal(quiz.pending().length, 1);

    await quiz.runTimer();

    assert.deepEqual(quiz.calls, ['quiz:host:restore', 'quiz:host:restore']);
    assert.equal(quiz.state.role, 'host');
    assert.equal(quiz.pending().length, 0);
});

test('a host page does not ask again for a room that is not there', async () => {
    const quiz = page({ answers: [{ ok: false, error: 'Room topilmadi.' }], stored: null, role: 'host', joinPin: '123456' });

    assert.equal(await quiz.functions.tryRestoreHostFromQuery(), false);
    assert.equal(quiz.pending().length, 0);
});
