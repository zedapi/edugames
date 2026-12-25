import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { fakeAlertTarget, loadOnlineQuizFunctions, onlineQuizSource } from './support/online-quiz-source.mjs';

const SEAT = { pin: '123456', participantId: 'pl-1', reconnectToken: 'token', role: 'player' };
const RATE_LIMIT = { ok: false, error: "Juda ko'p urinish." };
const BUSY = { ok: false, error: "Server band. Birozdan so'ng qayta urinib ko'ring." };
const GONE = { ok: false, error: 'Room topilmadi.' };
const RESTORED = { ok: true, role: 'player', pin: '123456', state: { status: 'question' } };
const ACCEPTED = { ok: true, state: {} };

const SOURCE = onlineQuizSource();
const NAMES = [
    'isMissingRoomError', 'isSeatGone', 'isTemporaryRefusal', 'clearSeatRetry', 'resetSeatState', 'scheduleSeatRetry',
    'retrySeatReturn', 'endSeatReturn', 'isRoomShown', 'showSeatReturning', 'holdForSeatReturn', 'tryReconnectStored',
    'tryRestoreHostFromQuery', 'tryAutoCheckJoinPin', 'handlePinNext', 'checkJoinPin', 'handleJoinRoom',
    'handleCreateRoom', 'openCreateConfirm', 'confirmPendingCreate', 'setLobbyLaunching', 'showAlert', 'hideAlert', 'alertMeta',
];

function quizPage({ reconnect = [RATE_LIMIT], check = [ACCEPTED], restore = [RATE_LIMIT], join = [ACCEPTED], stored = SEAT, role = 'player', joinPin = '123456' } = {}) {
    const calls = [];
    const timers = [];
    const room = fakeAlertTarget();
    const steps = [];
    const lobbyAlert = fakeAlertTarget();
    const answers = { 'quiz:reconnect': reconnect, 'quiz:pin:check': check, 'quiz:host:restore': restore, 'quiz:player:join': join };
    const quiz = { calls, timers, steps, stored, created: 0, confirmations: 0 };
    const el = {
        lobbyAlert,
        roomAlert: fakeAlertTarget(),
        room,
        lobby: null,
        joinPin: { value: joinPin, focus: () => {} },
        joinRoomBtn: { disabled: false },
        createConfirmModal: {},
    };
    const state = {
        socket: { connected: true },
        joining: false,
        pinChecking: false,
        pinVerified: '',
        autoPinCheckAttempted: false,
        selectedAvatar: 'rocket',
        seatRetryTimer: null,
        seatRetryCount: 0,
        seatRetryTurn: 0,
        seatNoticeTarget: null,
        pendingCreate: null,
    };
    const functions = loadOnlineQuizFunctions(NAMES, {
        state,
        el,
        cfg: { joinPin, isAuthenticated: role === 'host', userId: 7 },
        SEAT_RETRY_MAX: 6,
        SEAT_RETRY_BASE_MS: 5000,
        SEAT_RETRY_CAP_MS: 60000,
        alertTimers: new WeakMap(),
        tr: (key) => `[${key}]`,
        localizeMessage: (message) => String(message || ''),
        escapeHtml: String,
        icon: () => '',
        loadSession: () => quiz.stored,
        clearSession: () => {
            quiz.stored = null;
            functions.resetSeatState();
        },
        saveSession: () => {},
        sanitizePin: (value) => String(value || '').replace(/[^0-9]/g, '').slice(0, 6),
        canRestoreRoleOnCurrentPage: () => true,
        pageRoleMode: () => role,
        setPinNextBusy: (busy) => { state.pinChecking = busy; },
        setVerifiedPin: (pin) => { state.pinVerified = pin; },
        clearVerifiedPin: () => { state.pinVerified = ''; },
        showJoinStep: (step) => steps.push(step),
        syncJoinNameValidation: () => ({ ok: true, value: 'Pupil' }),
        readHostRoomRequest: () => ({ subjectId: 5 }),
        openModal: () => { quiz.confirmations += 1; },
        switchToLobby: () => {
            room.classList.add('hidden');
            quiz.lobbyShown = true;
            state.pinVerified = '';
            steps.push(1);
        },
        closeModal: () => {},
        newCreateAttemptId: () => 'attempt',
        writeCreateAttempt: () => {},
        executeHostRoomCreate: async () => { quiz.created += 1; },
        emitAck: async (event) => {
            calls.push(event);
            const queue = answers[event];
            const answer = queue.length > 1 ? queue.shift() : queue[0];
            return typeof answer === 'function' ? answer() : answer;
        },
        applyRoomState: () => {
            functions.clearSeatRetry();
            room.classList.remove('hidden');
        },
        setTimeout: (run, delay) => {
            timers.push({ run, delay, live: true });
            return timers.length;
        },
        clearTimeout: (id) => {
            if (id) timers[id - 1].live = false;
        },
    });

    const live = (match) => timers.filter((timer) => timer.live && match(timer.delay));
    const run = async (timer) => {
        timer.live = false;
        await timer.run();
        await new Promise((resolve) => setImmediate(resolve));
    };

    return Object.assign(quiz, functions, {
        state,
        el,
        count: (event) => calls.filter((call) => call === event).length,
        retries: () => live((delay) => delay !== 5200),
        retry: () => run(live((delay) => delay !== 5200)[0]),
        closeAlertByTime: () => run(live((delay) => delay === 5200)[0]),
        notice: (target = lobbyAlert) => (target.classList.contains('hidden') ? '' : target.innerHTML.match(/oq-toast-text">(.*?)<\/p>/)[1]),
        kind: () => ['info', 'error', 'success'].find((name) => lobbyAlert.classList.contains(name)) || '',
    });
}

async function runOut(quiz) {
    for (let turn = 0; turn < 20 && quiz.retries().length > 0; turn += 1) await quiz.retry();
    assert.equal(quiz.retries().length, 0);
}

for (const [name, answer] of [['too many attempts', RATE_LIMIT], ['a busy server', BUSY]]) {
    test(`a delayed return after ${name} is announced until the seat is back`, async () => {
        const quiz = quizPage({ reconnect: [answer, answer, RESTORED] });

        assert.equal(await quiz.tryReconnectStored(), true);
        assert.equal(quiz.notice(), '[seat_returning]');
        assert.equal(quiz.kind(), 'info');
        assert.equal(quiz.retries().length, 1);

        await quiz.retry();
        assert.equal(quiz.notice(), '[seat_returning]');

        await quiz.retry();
        assert.equal(quiz.notice(), '');
        assert.equal(quiz.state.participantId, 'pl-1');
        assert.equal(quiz.retries().length, 0);
    });
}

test('a return that works at once announces nothing', async () => {
    const quiz = quizPage({ reconnect: [RESTORED] });

    assert.equal(await quiz.tryReconnectStored(), true);
    assert.equal(quiz.notice(), '');
    assert.equal(quiz.timers.length, 0);
});

test('when the retries run out the page says so and checks the PIN as for a first visit', async () => {
    const quiz = quizPage();

    await quiz.tryReconnectStored();
    assert.equal(quiz.count('quiz:pin:check'), 0);
    await runOut(quiz);

    assert.equal(quiz.count('quiz:reconnect'), 7);
    assert.equal(quiz.count('quiz:pin:check'), 1);
    assert.equal(quiz.state.pinVerified, '123456');
    assert.equal(quiz.steps.at(-1), 2);
    assert.equal(quiz.notice(), '[seat_return_failed]');
    assert.equal(quiz.kind(), 'error');

    await quiz.handleJoinRoom();
    assert.equal(quiz.count('quiz:player:join'), 1);
});

test('the failure is still said when the PIN check fails too', async () => {
    const quiz = quizPage({ check: [GONE] });

    await quiz.tryReconnectStored();
    await runOut(quiz);

    assert.equal(quiz.count('quiz:pin:check'), 1);
    assert.equal(quiz.steps.at(-1), 1);
    assert.equal(quiz.notice(), '[seat_return_failed]');
});

test('a seat that is gone by the next retry ends the wait in the same way', async () => {
    const quiz = quizPage({ reconnect: [RATE_LIMIT, GONE] });

    await quiz.tryReconnectStored();
    await quiz.retry();

    assert.equal(quiz.stored, null);
    assert.equal(quiz.retries().length, 0);
    assert.equal(quiz.count('quiz:pin:check'), 1);
    assert.equal(quiz.notice(), '[seat_return_failed]');
});

test('the join and PIN buttons take no second seat in the same room while the return is pending', async () => {
    const quiz = quizPage({ reconnect: [RATE_LIMIT, RESTORED] });
    quiz.state.pinVerified = '123456';

    await quiz.tryReconnectStored();
    quiz.hideAlert(quiz.el.lobbyAlert);
    await quiz.handleJoinRoom();
    assert.equal(quiz.notice(), '[seat_returning]');

    quiz.hideAlert(quiz.el.lobbyAlert);
    await quiz.handlePinNext();
    assert.equal(quiz.notice(), '[seat_returning]');
    assert.deepEqual(quiz.calls, ['quiz:reconnect']);

    await quiz.retry();
    assert.equal(quiz.state.participantId, 'pl-1');
});

test('the join form stays closed while a retry is waiting for its answer', async () => {
    let answer;
    const quiz = quizPage({ reconnect: [RATE_LIMIT, () => new Promise((resolve) => { answer = resolve; })] });
    await quiz.tryReconnectStored();
    quiz.state.pinVerified = '123456';
    const pending = quiz.retry();
    await quiz.handleJoinRoom();
    await quiz.handlePinNext();
    quiz.el.joinPin.value = '654321';
    await quiz.handlePinNext();
    assert.equal(quiz.notice(), '[seat_returning]');
    answer(RESTORED);
    await pending;

    assert.deepEqual(quiz.calls, ['quiz:reconnect', 'quiz:reconnect']);
    assert.equal(quiz.state.participantId, 'pl-1');
});

test('another room can be entered while the return is pending, and the return is given up', async () => {
    const quiz = quizPage();

    await quiz.tryReconnectStored();
    quiz.el.joinPin.value = '654321';
    await quiz.handlePinNext();

    assert.equal(quiz.state.pinVerified, '654321');
    assert.equal(quiz.notice(), '');
    assert.equal(quiz.retries().length, 0);

    await quiz.handleJoinRoom();
    assert.equal(quiz.count('quiz:player:join'), 1);
});

test('the join form opens for the same room when the saved seat is no longer there', async () => {
    const quiz = quizPage();

    await quiz.tryReconnectStored();
    quiz.stored = null;
    await quiz.handlePinNext();
    await quiz.handleJoinRoom();

    assert.equal(quiz.count('quiz:player:join'), 1);
    assert.equal(quiz.retries().length, 0);
});

test('a room whose PIN was checked before the connection dropped can be joined, and the return is given up', async () => {
    const quiz = quizPage({ join: [{ ok: false, error: 'full' }] });
    quiz.el.joinPin.value = '654321';
    quiz.state.pinVerified = '654321';

    await quiz.tryReconnectStored();
    await quiz.handleJoinRoom();

    assert.equal(quiz.count('quiz:player:join'), 1);
    assert.equal(quiz.retries().length, 0);
    assert.equal(quiz.notice(), 'full');
});

test('a mistyped PIN shows its own error and then the notice of the return again', async () => {
    const quiz = quizPage({ check: [GONE] });

    await quiz.tryReconnectStored();
    quiz.el.joinPin.value = '123457';
    await quiz.handlePinNext();
    assert.equal(quiz.notice(), 'Room topilmadi.');
    assert.equal(quiz.retries().length, 1);

    await quiz.closeAlertByTime();
    assert.equal(quiz.notice(), '[seat_returning]');

    quiz.showAlert(quiz.el.lobbyAlert, '', '');
    assert.equal(quiz.notice(), '[seat_returning]');
    quiz.showAlert(quiz.el.roomAlert, '', '');
    assert.ok(quiz.el.roomAlert.classList.contains('hidden'));
});

for (const busy of ['joining', 'pinChecking']) {
    test(`a retry waits its turn while the page is busy: ${busy}`, async () => {
        const quiz = quizPage({ reconnect: [RATE_LIMIT, RESTORED] });

        await quiz.tryReconnectStored();
        quiz.state[busy] = true;
        await quiz.retry();
        assert.equal(quiz.count('quiz:reconnect'), 1);
        assert.equal(quiz.retries().length, 1);

        quiz.state[busy] = false;
        await quiz.retry();
        assert.equal(quiz.count('quiz:reconnect'), 2);
        assert.equal(quiz.notice(), '');
    });
}

test('a person still looking at the room sees the notice there and is taken to the join form when the retries run out', async () => {
    const quiz = quizPage();
    quiz.el.room.classList.remove('hidden');
    quiz.state.autoPinCheckAttempted = true;
    quiz.state.role = 'player';

    await quiz.tryReconnectStored();
    assert.equal(quiz.notice(quiz.el.roomAlert), '[seat_returning]');
    assert.equal(quiz.notice(), '');

    await runOut(quiz);
    assert.equal(quiz.notice(quiz.el.roomAlert), '');
    assert.equal(quiz.lobbyShown, true);
    assert.equal(quiz.state.role, 'guest');
    assert.equal(quiz.stored, SEAT);
    assert.equal(quiz.count('quiz:pin:check'), 1);
    assert.equal(quiz.steps.at(-1), 2);
    assert.equal(quiz.notice(), '[seat_return_failed]');
});

test('an answer that comes too late for its connection starts no new wait', async () => {
    let quiz;
    const late = () => {
        quiz.clearSeatRetry();
        throw new Error('server_timeout');
    };
    quiz = quizPage({ reconnect: [late] });

    assert.equal(await quiz.tryReconnectStored(), true);
    assert.equal(quiz.notice(), '');
    assert.equal(quiz.retries().length, 0);

    quiz = quizPage({ reconnect: [RATE_LIMIT], restore: [RATE_LIMIT, late], role: 'host' });
    await quiz.tryRestoreHostFromQuery();
    await quiz.retry();
    assert.equal(quiz.count('quiz:reconnect'), 0);
    assert.equal(quiz.notice(), '');
});

test('a PIN check that was under way when the return was delayed does not give the seat up', async () => {
    let quiz;
    const check = async () => {
        await quiz.tryReconnectStored();
        return ACCEPTED;
    };
    quiz = quizPage({ check: [check] });

    await quiz.handlePinNext();
    assert.equal(quiz.retries().length, 1);
    assert.equal(quiz.notice(), '[seat_returning]');
    await quiz.handleJoinRoom();
    assert.equal(quiz.count('quiz:player:join'), 0);
});

test('a failure is not announced over a wait that began during the PIN check', async () => {
    let quiz;
    const check = async () => {
        quiz.clearSeatRetry();
        await quiz.tryReconnectStored();
        return ACCEPTED;
    };
    quiz = quizPage({ check: [check] });
    await quiz.tryReconnectStored();
    for (let turn = 0; turn < 6; turn += 1) await quiz.retry();

    assert.equal(quiz.notice(), '[seat_returning]');
});

test('the end of the opening notice brings the notice of the return back', async () => {
    const quiz = quizPage({ role: 'host', stored: null });
    quiz.setLobbyLaunching(true);
    await quiz.tryRestoreHostFromQuery();
    quiz.setLobbyLaunching(false);

    assert.equal(quiz.notice(), '[seat_returning]');
});

test('a retry without a connection leaves the return to the next connection', async () => {
    const quiz = quizPage();

    await quiz.tryReconnectStored();
    quiz.state.socket.connected = false;
    await quiz.retry();

    assert.equal(quiz.notice(), '');
    assert.equal(quiz.retries().length, 0);
    assert.equal(quiz.count('quiz:pin:check'), 0);
});

test('a host whose return is delayed sees the notice and opens no second room', async () => {
    const quiz = quizPage({ role: 'host', stored: null });

    await quiz.tryRestoreHostFromQuery();
    assert.equal(quiz.notice(), '[seat_returning]');

    quiz.hideAlert(quiz.el.lobbyAlert);
    await quiz.handleCreateRoom();
    assert.equal(quiz.confirmations, 0);
    assert.equal(quiz.notice(), '[seat_returning]');

    quiz.state.pendingCreate = { request: { subjectId: 5 }, alertNode: quiz.el.lobbyAlert };
    await quiz.confirmPendingCreate();
    assert.equal(quiz.created, 0);
    assert.equal(quiz.state.pendingCreate, null);

    await runOut(quiz);
    assert.equal(quiz.count('quiz:host:restore'), 7);
    assert.equal(quiz.count('quiz:pin:check'), 0);
    assert.equal(quiz.notice(), '[seat_return_failed]');

    await quiz.handleCreateRoom();
    assert.equal(quiz.confirmations, 1);
});

test('a first visit checks its PIN and joins as before', async () => {
    const quiz = quizPage({ stored: null });

    assert.equal(await quiz.tryReconnectStored(), false);
    assert.equal(await quiz.tryAutoCheckJoinPin(), true);
    assert.equal(quiz.notice(), '');
    await quiz.handleJoinRoom();
    assert.deepEqual(quiz.calls, ['quiz:pin:check', 'quiz:player:join']);
});

test('a dropped connection and a shown room both end the wait', () => {
    const applied = SOURCE.slice(SOURCE.indexOf('function applyRoomState(packet) {'));
    const dropped = SOURCE.slice(SOURCE.indexOf('state.socket.on("disconnect"'));

    assert.match(applied.slice(0, 200), /clearSeatRetry\(\);/);
    assert.match(dropped.slice(0, 250), /clearSeatRetry\(\);/);
});

test('both notices exist once in every language', () => {
    const seen = { seat_returning: new Set(), seat_return_failed: new Set() };
    for (const locale of ['en', 'uz', 'ru', 'de', 'es']) {
        const lang = readFileSync(new URL(`../../lang/${locale}/online-quiz.php`, import.meta.url), 'utf8');
        for (const key of Object.keys(seen)) {
            const found = [...lang.matchAll(new RegExp(`'${key}' => (.+),`, 'g'))];
            assert.equal(found.length, 1, `${locale} ${key}`);
            seen[key].add(found[0][1]);
        }
    }
    assert.equal(seen.seat_returning.size, 5);
    assert.equal(seen.seat_return_failed.size, 5);
});
