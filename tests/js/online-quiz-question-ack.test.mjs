import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { functionSource, loadOnlineQuizFunctions, onlineQuizSource } from './support/online-quiz-source.mjs';

function harness() {
    return loadOnlineQuizFunctions(
        ['nextActionLabel', 'splitDisplayNameLines', 'wrappedDisplayName', 'answerRequestPayload', 'hostNextRequestPayload', 'escapeHtml'],
        { tr: (key) => key },
    );
}

test('a failed room-settings save keeps the dialog open and writes into it', async () => {
    const state = {
        settingsDraft: { showQuestionsOnDevices: true, theme: 'sunny' },
        role: 'host',
        roomSettings: { showQuestionsOnDevices: false },
        roomTheme: 'sunny',
    };
    const alerts = [];
    let closed = 0;
    const el = { settingsAlert: { id: 'oqSettingsAlert' }, roomAlert: { id: 'oqRoomAlert' } };
    const { saveSettingsModal } = loadOnlineQuizFunctions(['saveSettingsModal'], {
        state,
        el,
        tr: (key) => key,
        showAlert: (target, message, type, sticky) => alerts.push({ target: target && target.id, message, type, sticky }),
        closeSettingsModal: () => { closed += 1; },
        updateRoomSettings: async () => false,
        roomThemeSettingsKey: (theme) => String(theme || ''),
        roomThemePayload: (theme) => String(theme || ''),
    });

    await saveSettingsModal();

    assert.equal(closed, 0);
    assert.equal(alerts.length, 1);
    assert.equal(alerts[0].target, 'oqSettingsAlert');
    assert.equal(alerts[0].message, 'settings_device_visibility_failed');
    assert.equal(alerts[0].type, 'error');
    assert.equal(alerts[0].sticky, true);
});

test('a saved room setting closes the dialog and reports on the room', async () => {
    const state = {
        settingsDraft: { showQuestionsOnDevices: true, theme: 'sunny' },
        role: 'host',
        roomSettings: { showQuestionsOnDevices: false },
        roomTheme: 'sunny',
    };
    const alerts = [];
    let closed = 0;
    const el = { settingsAlert: { id: 'oqSettingsAlert' }, roomAlert: { id: 'oqRoomAlert' } };
    const { saveSettingsModal } = loadOnlineQuizFunctions(['saveSettingsModal'], {
        state,
        el,
        tr: (key) => key,
        showAlert: (target, message, type, sticky) => alerts.push({ target: target && target.id, message, type, sticky }),
        closeSettingsModal: () => { closed += 1; },
        updateRoomSettings: async () => true,
        roomThemeSettingsKey: (theme) => String(theme || ''),
        roomThemePayload: (theme) => String(theme || ''),
    });

    await saveSettingsModal();

    assert.equal(closed, 1);
    assert.equal(alerts.length, 1);
    assert.equal(alerts[0].target, 'oqRoomAlert');
});

test('the settings dialog carries its own alert node, not the room toast', () => {
    const blade = readFileSync(resolve(dirname(fileURLToPath(import.meta.url)), '../../resources/views/pages/games/online-quiz-live.blade.php'), 'utf8');
    const modal = blade.slice(blade.indexOf('id="oqSettingsModal"'), blade.indexOf('id="oqCreateConfirmModal"'));

    assert.match(modal, /id="oqSettingsAlert"/);
    assert.equal(modal.includes('id="oqRoomAlert"'), false);
});

test('phase labels follow the three host actions', () => {
    const { nextActionLabel } = harness();

    assert.equal(nextActionLabel('show_leaderboard'), 'next_action_show_leaderboard');
    assert.equal(nextActionLabel('next_question'), 'next_action_next_question');
    assert.equal(nextActionLabel('finish'), 'next_action_finish');
    assert.equal(nextActionLabel(''), 'next_action_next_question');
    assert.equal(nextActionLabel('unknown_action'), 'next_action_next_question');
});

test('names are not hard-broken at 10 characters', () => {
    const { splitDisplayNameLines, wrappedDisplayName } = harness();
    const multi = 'Mansurbek Ahmadaliev';
    const unbroken = 'Ahmadalievichqobilbek';
    const longer = 'A very long accepted display name';

    assert.deepEqual(splitDisplayNameLines(multi), [multi]);
    assert.equal(wrappedDisplayName(multi).markup.includes('<br>'), false);
    assert.equal(wrappedDisplayName(unbroken).markup, unbroken);
    assert.equal(wrappedDisplayName(longer).markup, longer);
    assert.equal(wrappedDisplayName(multi).markup.includes('v</'), false);
});

test('new answer and host-next payloads carry the question index only when it is known', () => {
    const { answerRequestPayload, hostNextRequestPayload } = harness();

    assert.deepEqual(answerRequestPayload(0, 2), { optionIndex: 2 });
    assert.deepEqual(answerRequestPayload(3, 1), { optionIndex: 1, questionIndex: 3 });
    assert.deepEqual(hostNextRequestPayload('123456', 0, ''), { pin: '123456' });
    assert.deepEqual(hostNextRequestPayload('123456', 4, 'finish'), {
        pin: '123456',
        questionIndex: 4,
        expectedAction: 'finish',
    });
});

test('a confirm marker older than the hop is dropped instead of opening a room later', () => {
    const store = new Map();
    const scope = {
        window: {
            sessionStorage: {
                getItem: (key) => (store.has(key) ? store.get(key) : null),
                setItem: (key, value) => store.set(key, value),
                removeItem: (key) => store.delete(key),
            },
        },
        cfg: { userId: 7 },
        // Both constants sit at module scope in the source, so the extracted functions take them here.
        CREATE_ATTEMPT_ID: /^[A-Za-z0-9_-]{16,80}$/,
        CREATE_ATTEMPT_TTL_MS: 10 * 60 * 1000,
    };
    const { pendingCreateAttempt, writeCreateAttempt } = loadOnlineQuizFunctions(
        ['readCreateAttempt', 'writeCreateAttempt', 'clearCreateAttempt', 'pendingCreateAttempt'],
        scope,
    );

    writeCreateAttempt({ id: 'attempt-edu-quiz-0001', subjectId: 3, accountId: 7, createdAt: Date.now(), submitted: false });
    assert.equal(pendingCreateAttempt().id, 'attempt-edu-quiz-0001');

    writeCreateAttempt({ id: 'attempt-edu-quiz-0001', subjectId: 3, accountId: 7, createdAt: Date.now() - 11 * 60 * 1000, submitted: false });
    assert.equal(pendingCreateAttempt(), null);
    assert.equal(store.size, 0);

    writeCreateAttempt({ id: 'attempt-edu-quiz-0002', subjectId: 3, accountId: 7, submitted: false });
    assert.equal(pendingCreateAttempt(), null);
});

test('a refused answer hands the options back while the question is still open', () => {
    const buttons = [0, 1, 2, 3].map((index) => {
        const classes = new Set(index === 1 ? ['oq-option', 'is-selected'] : ['oq-option']);
        return {
            disabled: true,
            getAttribute: () => String(index),
            classList: {
                add: (name) => classes.add(name),
                remove: (name) => classes.delete(name),
                contains: (name) => classes.has(name),
                toggle: (name, on) => (on ? classes.add(name) : classes.delete(name)),
            },
        };
    });
    const state = { currentStatus: 'question', questionIndex: 2, myAnswerIndex: -1 };
    const { releasePendingOptions, questionStillOpen } = loadOnlineQuizFunctions(
        ['releasePendingOptions', 'questionStillOpen'],
        { el: { options: { querySelectorAll: () => buttons } }, state },
    );

    assert.equal(questionStillOpen(2), true);
    assert.equal(questionStillOpen(3), false);

    releasePendingOptions(1);

    assert.equal(buttons.every((button) => button.disabled === false), true);
    assert.equal(buttons[1].classList.contains('is-selected'), false);

    state.myAnswerIndex = 1;
    assert.equal(questionStillOpen(2), false);
    state.myAnswerIndex = -1;
    state.currentStatus = 'question_result';
    assert.equal(questionStillOpen(2), false);
});

function answerHarness(ackResult) {
    const buttons = [0, 1, 2, 3].map((index) => {
        const classes = new Set(['oq-option']);
        return {
            disabled: false,
            getAttribute: () => String(index),
            classList: {
                add: (name) => classes.add(name),
                remove: (name) => classes.delete(name),
                contains: (name) => classes.has(name),
                toggle: (name, on) => (on ? classes.add(name) : classes.delete(name)),
            },
        };
    });
    const state = {
        role: 'player',
        pendingAnswer: null,
        currentStatus: 'question',
        canAnswer: true,
        questionIndex: 2,
        myAnswerIndex: -1,
        pin: '123456',
        socket: { connected: true },
    };
    const outcomes = [];
    const statuses = [];
    const api = loadOnlineQuizFunctions(
        ['submitAnswer', 'releasePendingOptions', 'questionStillOpen', 'markPendingOption', 'answerRequestPayload'],
        {
            state,
            el: { options: { querySelectorAll: () => buttons } },
            tr: (key) => key,
            emitAck: async () => ackResult,
            showAnswerOutcome: (message, canRetry) => outcomes.push({ message, canRetry }),
            showAnswerStatus: (message) => statuses.push(message),
        },
    );

    return { api, state, buttons, outcomes, statuses };
}

test('a server refusal re-opens the options and a success leaves them locked', async () => {
    const refused = answerHarness({ ok: false, error: 'answer_not_accepted' });
    await refused.api.submitAnswer(1);

    assert.equal(refused.state.pendingAnswer, null);
    assert.equal(refused.buttons.every((button) => button.disabled === false), true);
    assert.equal(refused.buttons[1].classList.contains('is-selected'), false);
    assert.equal(refused.outcomes.length, 1);
    assert.equal(refused.statuses[0], 'answer_pending');

    const accepted = answerHarness({ ok: true });
    await accepted.api.submitAnswer(2);

    assert.equal(accepted.buttons.every((button) => button.disabled === true), true);
    assert.equal(accepted.buttons[2].classList.contains('is-selected'), true);
    assert.deepEqual(accepted.statuses, ['answer_pending', 'answer_accepted']);
    assert.equal(accepted.outcomes.length, 0);
});
