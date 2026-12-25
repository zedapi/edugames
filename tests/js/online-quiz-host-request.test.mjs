import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { describe, it } from 'node:test';

import { loadOnlineQuizFunctions, onlineQuizSource } from './support/online-quiz-source.mjs';

const { MINUTE, loadQuizServer, startedRoom } = createRequire(import.meta.url)('../../realtime/tests/support/quiz-server-harness.cjs');

function option(value, canPlay) {
    return {
        value: String(value),
        getAttribute: (name) => (name === 'data-can-play' && canPlay !== undefined ? canPlay : null),
    };
}

function select(options) {
    let selectedIndex = options.length > 0 ? 0 : -1;

    return {
        options,
        get selectedIndex() {
            return selectedIndex;
        },
        get value() {
            return selectedIndex >= 0 ? options[selectedIndex].value : '';
        },
        set value(next) {
            selectedIndex = options.findIndex((item) => item.value === String(next));
        },
    };
}

function harness({ options, hostSubjectId = 0 }) {
    const alerts = [];
    const hostSubject = select(options);
    const { readHostRoomRequest } = loadOnlineQuizFunctions(['readHostRoomRequest', 'showSubjectMissing'], {
        el: { hostSubject, hostName: { value: 'Teacher' }, lobbyAlert: {} },
        cfg: { isAuthenticated: true, username: 'Teacher' },
        state: { hostSubjectId },
        tr: (key) => key,
        showAlert: (target, message) => alerts.push(message),
        sanitizeName: (value) => value,
    });

    return { readHostRoomRequest, hostSubject, alerts };
}

function fakeToastTarget() {
    const body = { children: [], appendChild(node) { this.children.push(node); } };

    return { body, querySelector: (selector) => (selector === '.oq-toast-body' ? body : null) };
}

function replayHarness({ hostSubjectId = 42 } = {}) {
    const shown = [];
    const hidden = [];
    const left = [];
    const document = {
        createElement: (tag) => {
            const attributes = {};
            const listeners = {};

            return {
                tag,
                attributes,
                listeners,
                setAttribute: (name, value) => {
                    attributes[name] = value;
                },
                addEventListener: (type, handler) => {
                    listeners[type] = handler;
                },
            };
        },
    };
    const { readHostRoomRequest } = loadOnlineQuizFunctions(['readHostRoomRequest', 'showSubjectMissing', 'escapeHtml'], {
        document,
        el: { hostSubject: select([option('', undefined), option(11, '1')]), hostName: { value: 'Teacher' }, lobbyAlert: fakeToastTarget() },
        cfg: { isAuthenticated: true, username: 'Teacher' },
        state: { hostSubjectId },
        tr: (key) => `[${key}]`,
        icon: (name) => `<i data-icon="${name}"></i>`,
        showAlert: (target, message, type, sticky) => shown.push({ target, message, type, sticky }),
        hideAlert: (target) => hidden.push(target),
        leaveRoom: () => left.push(true),
        sanitizeName: (value) => value,
    });

    return { readHostRoomRequest, shown, hidden, left };
}

function fakeToastNode() {
    const classes = new Set(['hidden']);
    let html = '';
    let appended = [];
    const body = { appendChild(node) { appended.push(node); } };

    return {
        get innerHTML() {
            return html;
        },
        set innerHTML(value) {
            html = value;
            appended = [];
        },
        get appended() {
            return appended;
        },
        classList: {
            add: (...names) => names.forEach((name) => classes.add(name)),
            remove: (...names) => names.forEach((name) => classes.delete(name)),
            contains: (name) => classes.has(name),
        },
        querySelector(selector) {
            if (selector === '.oq-toast-body') return html.includes('oq-toast-body') ? body : null;
            if (selector === '[data-replay-back]') return appended.find((node) => 'data-replay-back' in node.attributes) || null;
            return null;
        },
        querySelectorAll: () => [],
    };
}

function roomAlertHarness() {
    const roomAlert = fakeToastNode();
    const left = [];
    const document = {
        createElement: (tag) => {
            const attributes = {};
            const listeners = {};

            return {
                tag,
                attributes,
                listeners,
                setAttribute: (name, value) => {
                    attributes[name] = value;
                },
                addEventListener: (type, handler) => {
                    listeners[type] = handler;
                },
            };
        },
    };
    const functions = loadOnlineQuizFunctions(
        ['clearRoomAlertFor', 'showSubjectMissing', 'showAlert', 'hideAlert', 'alertMeta', 'localizeMessage', 'tr', 'escapeHtml'],
        {
            document,
            state: { seatNoticeTarget: null },
            el: { roomAlert, lobbyAlert: fakeToastNode() },
            translations: { replay_subject_unavailable: 'That set is gone.', replay_back_to_lobby: 'Back to lobby', room_opened: 'Room opened.', toast_error: 'Error', toast_success: 'Done', toast_close: 'Close' },
            serverMessageMap: {},
            alertTimers: new Map(),
            icon: (name) => `<i data-icon="${name}"></i>`,
            leaveRoom: () => left.push(true),
            setTimeout: () => 0,
            clearTimeout: () => {},
        },
    );

    return { ...functions, roomAlert, left };
}

async function finishedRoomStates() {
    const server = loadQuizServer();
    try {
        const room = await startedRoom(server);
        await room.host.call('quiz:host:start');
        server.clock.now += 21 * MINUTE;
        server.sweep();
        const finished = room.host.lastState();
        const mark = server.mark();
        room.player.disconnect();
        const pupilLeft = room.host.statesSince(mark).pop();

        return { finished, pupilLeft };
    } finally {
        server.dispose();
    }
}

describe('online quiz host room request', () => {
    it('puts a Back to lobby control in the replay refusal, which stays until the host acts on it', () => {
        const { readHostRoomRequest, shown, hidden, left } = replayHarness();
        const roomAlert = fakeToastTarget();

        assert.equal(readHostRoomRequest(roomAlert, true), null);
        assert.deepEqual(shown.map(({ message, type, sticky }) => [message, type, sticky]), [['[replay_subject_unavailable]', 'error', true]]);
        assert.equal(roomAlert.body.children.length, 1);

        const [button] = roomAlert.body.children;
        assert.equal(button.tag, 'button');
        assert.equal(button.type, 'button');
        assert.match(button.innerHTML, /\[replay_back_to_lobby\]/);
        assert.match(button.innerHTML, /data-icon="leave"/);

        button.listeners.click();
        assert.deepEqual(hidden, [roomAlert]);
        assert.deepEqual(left, [true]);
    });

    it('keeps the replay refusal and its Back to lobby control through a later finished-room state, as when a pupil leaves', async () => {
        const { finished, pupilLeft } = await finishedRoomStates();
        assert.equal(finished.status, 'finished');
        assert.equal(pupilLeft.status, 'finished', 'the server pushes the finished room again when a pupil disconnects');

        const { clearRoomAlertFor, showSubjectMissing, roomAlert, left } = roomAlertHarness();
        clearRoomAlertFor(finished.status);
        showSubjectMissing(roomAlert, true);
        assert.equal(roomAlert.classList.contains('hidden'), false);

        clearRoomAlertFor(pupilLeft.status);
        clearRoomAlertFor(pupilLeft.status);

        assert.equal(roomAlert.classList.contains('hidden'), false);
        assert.match(roomAlert.innerHTML, /That set is gone\./);
        const back = roomAlert.querySelector('[data-replay-back]');
        assert.ok(back, 'the Back to lobby control is still there');
        back.listeners.click();
        assert.deepEqual(left, [true]);
        assert.equal(roomAlert.classList.contains('hidden'), true);
    });

    it('clears the replay refusal once the room is no longer finished, and clears any other notice on every state', () => {
        const { clearRoomAlertFor, showSubjectMissing, showAlert, roomAlert } = roomAlertHarness();

        showSubjectMissing(roomAlert, true);
        clearRoomAlertFor('waiting');
        assert.equal(roomAlert.classList.contains('hidden'), true);
        assert.equal(roomAlert.innerHTML, '');

        showAlert(roomAlert, 'Room opened.', 'success');
        clearRoomAlertFor('finished');
        assert.equal(roomAlert.classList.contains('hidden'), true);
    });

    it('clears the room notice through the refusal-aware helper on every room state', () => {
        const source = onlineQuizSource();

        assert.match(source, /function applyRoomState\(packet\) \{[\s\S]*?switchToRoom\(\);\s*clearRoomAlertFor\(nextStatus\);/);
        assert.doesNotMatch(source.slice(source.indexOf('function applyRoomState(packet) {'), source.indexOf('state.role = String(packet.role')), /showAlert\(el\.roomAlert, "", "error"\)/);
    });

    it('puts the same control in the replay refusal when no set is remembered at all', () => {
        const { readHostRoomRequest, shown } = replayHarness({ hostSubjectId: 0 });
        const roomAlert = fakeToastTarget();

        assert.equal(readHostRoomRequest(roomAlert, true), null);
        assert.deepEqual(shown.map(({ message, sticky }) => [message, sticky]), [['[replay_subject_unavailable]', true]]);
        assert.equal(roomAlert.body.children.length, 1);
    });

    it('adds no lobby control when the lobby picker itself has nothing selected', () => {
        const { readHostRoomRequest, shown } = replayHarness();
        const lobbyAlert = fakeToastTarget();

        assert.equal(readHostRoomRequest(lobbyAlert), null);
        assert.deepEqual(shown.map(({ message, sticky }) => [message, sticky]), [['[subject_select_error]', undefined]]);
        assert.equal(lobbyAlert.body.children.length, 0);
    });

    it('refuses a replay whose subject is no longer in the picker', () => {
        const { readHostRoomRequest, hostSubject, alerts } = harness({
            options: [option('', undefined), option(11, '1')],
            hostSubjectId: 42,
        });
        hostSubject.value = '';

        assert.equal(readHostRoomRequest({}, true), null);
        assert.equal(hostSubject.selectedIndex, -1);
        assert.deepEqual(alerts, ['replay_subject_unavailable']);
    });

    it('asks the lobby to pick a set when its own picker has none selected', () => {
        const { readHostRoomRequest, hostSubject, alerts } = harness({
            options: [option('', undefined), option(11, '1')],
            hostSubjectId: 42,
        });
        hostSubject.value = '';

        assert.equal(readHostRoomRequest({}), null);
        assert.deepEqual(alerts, ['subject_select_error']);
    });

    it('refuses a replay of a listed subject that is not ready', () => {
        const { readHostRoomRequest, hostSubject, alerts } = harness({
            options: [option('', undefined), option(42, '0')],
            hostSubjectId: 42,
        });
        hostSubject.value = '';

        assert.equal(readHostRoomRequest(), null);
        assert.deepEqual(alerts, ['subject_not_ready']);
    });

    it('refuses a listed subject that carries no readiness flag', () => {
        const { readHostRoomRequest, alerts } = harness({ options: [option(42, undefined)] });

        assert.equal(readHostRoomRequest(), null);
        assert.deepEqual(alerts, ['subject_not_ready']);
    });

    it('replays a listed ready subject', () => {
        const { readHostRoomRequest, hostSubject, alerts } = harness({
            options: [option('', undefined), option(42, '1')],
            hostSubjectId: 42,
        });
        hostSubject.value = '';

        assert.deepEqual(readHostRoomRequest(), { subjectId: 42, hostName: 'Teacher' });
        assert.equal(hostSubject.value, '42');
        assert.deepEqual(alerts, []);
    });

    it('refuses a replay when the page has no subject picker', () => {
        const alerts = [];
        const { readHostRoomRequest } = loadOnlineQuizFunctions(['readHostRoomRequest', 'showSubjectMissing'], {
            el: { hostSubject: null, hostName: { value: 'Teacher' }, lobbyAlert: {} },
            cfg: { isAuthenticated: true, username: 'Teacher' },
            state: { hostSubjectId: 42 },
            tr: (key) => key,
            showAlert: (target, message) => alerts.push(message),
            sanitizeName: (value) => value,
        });
        let request;

        assert.doesNotThrow(() => {
            request = readHostRoomRequest({}, true);
        });
        assert.equal(request, null);
        assert.deepEqual(alerts, ['replay_subject_unavailable']);
    });

    it('marks only the play-again path as a replay', () => {
        const source = onlineQuizSource();

        assert.match(source, /async function handleReplayRoom\(\) \{[\s\S]*?readHostRoomRequest\(el\.roomAlert, true\)/);
        assert.match(source, /async function handleCreateRoom\(\) \{[\s\S]*?readHostRoomRequest\(el\.lobbyAlert\);/);
    });

    it('hosts the subject picked in the list', () => {
        const { readHostRoomRequest, hostSubject } = harness({ options: [option(7, '0'), option(9, '1')] });
        hostSubject.value = '9';

        assert.deepEqual(readHostRoomRequest(), { subjectId: 9, hostName: 'Teacher' });
    });
});
