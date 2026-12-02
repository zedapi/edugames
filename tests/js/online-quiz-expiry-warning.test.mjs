import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { describe, it } from 'node:test';

import { fakeAlertTarget, loadOnlineQuizFunctions, onlineQuizSource } from './support/online-quiz-source.mjs';

const { MINUTE, loadQuizServer } = createRequire(import.meta.url)('../../realtime/tests/support/quiz-server-harness.cjs');

const TRANSLATIONS = {
    room_expiry_title: 'Time limit',
    room_expiry_title_idle: 'No activity',
    room_expiry_title_lobby: 'Game not started',
    room_expiry_idle: 'idle in :minutes',
    room_expiry_hard_cap: 'cap after :hours h, in :minutes',
    room_expiry_hard_cap_unknown: 'cap reached, in :minutes',
    room_expiry_lobby: 'start within :minutes',
    room_expiry_lobby_empty: 'nobody joined, closes in :minutes',
    room_keep_open: 'Keep open',
    room_keep_open_failed: 'keep failed',
    room_keep_open_done: 'kept open',
    toast_info: 'Info',
    toast_error: 'Error',
    toast_success: 'Done',
    toast_close: 'Close',
};

function fakeDocument() {
    return { activeElement: null };
}

function fakeClassList(initial = []) {
    const classes = new Set(initial);

    return {
        add: (...names) => names.forEach((name) => classes.add(name)),
        remove: (...names) => names.forEach((name) => classes.delete(name)),
        toggle: (name, force) => {
            const on = force === undefined ? !classes.has(name) : !!force;
            if (on) classes.add(name);
            else classes.delete(name);
            return on;
        },
        contains: (name) => classes.has(name),
    };
}

function fakeFocusable(document, { hidden = false, disabled = false, rendered = true } = {}) {
    const attributes = {};

    return {
        disabled,
        classList: fakeClassList(hidden ? ['hidden'] : []),
        attributes,
        setAttribute: (name, value) => {
            attributes[name] = String(value);
        },
        getClientRects: () => (rendered ? [{}] : []),
        focus() {
            document.activeElement = this;
        },
    };
}

function fakeRegion(document) {
    let html = '';
    let children = [];
    const listeners = {};
    const region = {
        writes: 0,
        listeners,
        parentNode: null,
        classList: fakeClassList(['hidden']),
        textNode: null,
        keepButton: null,
        get innerHTML() {
            return html;
        },
        set innerHTML(value) {
            html = value;
            region.writes += 1;
            const text = value.match(/<p class="oq-toast-text"[^>]*>([^<]*)<\/p>/);
            region.textNode = text ? { textContent: text[1] } : null;
            region.keepButton = value.includes('data-room-keep-open') ? fakeFocusable(document) : null;
            children = [region.textNode, region.keepButton].filter(Boolean);
        },
        querySelector: (selector) => (selector === '.oq-toast-text' ? region.textNode : null),
        querySelectorAll(selector) {
            const attribute = selector.slice(1, -1);
            if (!html.includes(attribute)) return [];
            return [{ addEventListener: (type, handler) => { listeners[selector] = handler; } }];
        },
        contains: (node) => !!node && children.includes(node),
    };

    return region;
}

function fakeLive() {
    let text = '';
    const writes = [];

    return {
        writes,
        get textContent() {
            return text;
        },
        set textContent(value) {
            text = value;
            writes.push(value);
        },
    };
}

function fakeParent(name) {
    const inserted = [];

    return {
        name,
        inserted,
        insertBefore(node, before) {
            inserted.push(before);
            node.parentNode = this;
        },
    };
}

function harness({ ack = { ok: true }, reject = false, nextVisible = true, nextDisabled = false, nextRendered = true, titleRendered = true, pinRendered = true } = {}) {
    const timers = [];
    const document = fakeDocument();
    const roomAlert = fakeAlertTarget();
    const roomParent = fakeParent('room');
    const afterAlert = { marker: 'after-alert' };
    roomAlert.parentNode = roomParent;
    roomAlert.nextSibling = afterAlert;
    const roomExpiry = fakeRegion(document);
    roomExpiry.parentNode = roomParent;
    const grid = { marker: 'waiting-grid' };
    const waitingPanel = fakeParent('waiting');
    waitingPanel.querySelector = (selector) => (selector === '.oq-waiting-grid' ? grid : null);
    const roomExpiryLive = fakeLive();
    const topNextBtn = fakeFocusable(document, { hidden: !nextVisible, disabled: nextDisabled, rendered: nextRendered });
    const nextBtn = fakeFocusable(document, { hidden: true });
    const topStartBtn = fakeFocusable(document, { hidden: !(nextDisabled || !nextRendered) });
    const startBtn = fakeFocusable(document, { hidden: true });
    const subjectName = fakeFocusable(document, { rendered: titleRendered });
    const waitingPin = fakeFocusable(document, { rendered: pinRendered });
    const emits = [];
    const state = { role: 'host', roomExpiryKey: '', roomExpiryCardKey: '', roomExpiryDismissed: false };
    const functions = loadOnlineQuizFunctions(
        [
            'renderRoomExpiryWarning',
            'roomExpiryContext',
            'roomExpiryMessage',
            'roomExpiryTitle',
            'placeRoomExpiry',
            'roomFocusTarget',
            'focusRoomAfterExpiry',
            'limitHours',
            'handleKeepRoomOpen',
            'showAlert',
            'hideAlert',
            'alertMeta',
            'localizeMessage',
            'tr',
            'escapeHtml',
        ],
        {
            document,
            el: { roomAlert, roomExpiry, roomExpiryLive, waitingPanel, topNextBtn, nextBtn, topStartBtn, startBtn, subjectName, waitingPin },
            state,
            translations: TRANSLATIONS,
            serverMessageMap: { 'Room yakunlangan.': 'room_finished' },
            alertTimers: new WeakMap(),
            icon: (name) => `<i data-icon="${name}"></i>`,
            emitAck: (event, payload) => {
                emits.push([event, payload]);
                return reject ? Promise.reject(new Error('Failed to fetch')) : Promise.resolve(ack);
            },
            setTimeout: (callback) => {
                timers.push(callback);
                return timers.length;
            },
            clearTimeout: () => {},
        },
    );

    return {
        ...functions,
        document,
        roomAlert,
        roomExpiry,
        roomExpiryLive,
        roomParent,
        afterAlert,
        waitingPanel,
        grid,
        topNextBtn,
        topStartBtn,
        subjectName,
        waitingPin,
        timers,
        emits,
        state,
    };
}

const idle = (minutesLeft) => ({ reason: 'idle_timeout', endsAt: 0, minutesLeft, limitMinutes: 20 });
const lobby = (minutesLeft) => ({ reason: 'lobby_ttl', endsAt: 0, minutesLeft, limitMinutes: 30 });
const running = { status: 'question_result', hasPlayers: true };

describe('online quiz room expiry warning', () => {
    it('shows the idle warning as a warning with its own title, the minutes left and a keep-open control', () => {
        const { renderRoomExpiryWarning, roomExpiry, roomExpiryLive, timers } = harness();

        renderRoomExpiryWarning(idle(2), running);

        assert.equal(roomExpiry.classList.contains('hidden'), false);
        assert.match(roomExpiry.innerHTML, /data-icon="toast-warning"/);
        assert.match(roomExpiry.innerHTML, /<strong class="oq-toast-title">No activity<\/strong>/);
        assert.match(roomExpiry.innerHTML, /idle in 2/);
        assert.match(roomExpiry.innerHTML, /data-room-keep-open/);
        assert.match(roomExpiry.innerHTML, /Keep open/);
        assert.equal(roomExpiryLive.textContent, 'idle in 2');
        assert.equal(timers.length, 0);
    });

    it('names the three-hour rule from the enforced limit under the time-limit title and offers no keep-open control', () => {
        const { renderRoomExpiryWarning, roomExpiry, roomExpiryLive } = harness();

        renderRoomExpiryWarning({ reason: 'hard_cap', endsAt: 0, minutesLeft: 3, limitMinutes: 180 }, running);

        assert.equal(roomExpiryLive.textContent, 'cap after 3 h, in 3');
        assert.match(roomExpiry.innerHTML, /<strong class="oq-toast-title">Time limit<\/strong>/);
        assert.doesNotMatch(roomExpiry.innerHTML, /data-room-keep-open/);
    });

    it('never shows NaN hours when the warning carries no limit', () => {
        for (const limitMinutes of [undefined, null, 0, 'x', -180]) {
            const { renderRoomExpiryWarning, roomExpiry, roomExpiryLive } = harness();

            renderRoomExpiryWarning({ reason: 'hard_cap', endsAt: 0, minutesLeft: 3, limitMinutes }, running);

            assert.equal(roomExpiryLive.textContent, 'cap reached, in 3', String(limitMinutes));
            assert.doesNotMatch(roomExpiry.innerHTML, /NaN/);
        }
    });

    it('asks the host to start a lobby with players, and only warns a lobby nobody joined', () => {
        const withPlayers = harness();
        withPlayers.renderRoomExpiryWarning(lobby(1), { status: 'waiting', hasPlayers: true });
        assert.equal(withPlayers.roomExpiryLive.textContent, 'start within 1');
        assert.match(withPlayers.roomExpiry.innerHTML, /<strong class="oq-toast-title">Game not started<\/strong>/);
        assert.doesNotMatch(withPlayers.roomExpiry.innerHTML, /data-room-keep-open/);

        const empty = harness();
        empty.renderRoomExpiryWarning(lobby(2), { status: 'waiting', hasPlayers: false });
        assert.equal(empty.roomExpiryLive.textContent, 'nobody joined, closes in 2');
        assert.match(empty.roomExpiry.innerHTML, /<strong class="oq-toast-title">Game not started<\/strong>/);
    });

    it('puts the lobby warning in the waiting panel above the PIN and QR, and back in its toast slot once the game runs', () => {
        const { renderRoomExpiryWarning, roomExpiry, waitingPanel, grid, roomParent, afterAlert } = harness();

        renderRoomExpiryWarning(lobby(3), { status: 'waiting', hasPlayers: true });
        assert.equal(roomExpiry.parentNode, waitingPanel);
        assert.deepEqual(waitingPanel.inserted, [grid]);
        assert.equal(roomExpiry.classList.contains('is-inline'), true);

        renderRoomExpiryWarning(null, running);
        assert.equal(roomExpiry.parentNode, roomParent);
        assert.deepEqual(roomParent.inserted, [afterAlert]);
        assert.equal(roomExpiry.classList.contains('is-inline'), false);

        renderRoomExpiryWarning(idle(3), running);
        renderRoomExpiryWarning(idle(2), running);
        assert.equal(roomExpiry.parentNode, roomParent);
        assert.equal(roomExpiry.classList.contains('is-inline'), false);
        assert.deepEqual(roomParent.inserted, [afterAlert], 'a card already in place is never moved again, which would drop its focus');
    });

    it('keeps a dismissed card dismissed and silent through minute ticks until the warning itself changes or the first pupil joins', () => {
        const { renderRoomExpiryWarning, roomExpiry, roomExpiryLive } = harness();

        renderRoomExpiryWarning(lobby(3), { status: 'waiting', hasPlayers: false });
        roomExpiry.listeners['[data-close-toast]']();
        assert.equal(roomExpiry.classList.contains('hidden'), true);

        renderRoomExpiryWarning(lobby(2), { status: 'waiting', hasPlayers: false });
        renderRoomExpiryWarning(lobby(1), { status: 'waiting', hasPlayers: false });
        assert.equal(roomExpiry.classList.contains('hidden'), true);
        assert.deepEqual(roomExpiryLive.writes, ['nobody joined, closes in 3']);

        renderRoomExpiryWarning(lobby(1), { status: 'waiting', hasPlayers: true });
        assert.equal(roomExpiry.classList.contains('hidden'), false);
        assert.equal(roomExpiryLive.textContent, 'start within 1');
    });

    it('shows the next warning after a dismissed one cleared', () => {
        const { renderRoomExpiryWarning, roomExpiry } = harness();

        renderRoomExpiryWarning(idle(3), running);
        roomExpiry.listeners['[data-close-toast]']();
        renderRoomExpiryWarning(null, running);
        renderRoomExpiryWarning(idle(3), running);

        assert.equal(roomExpiry.classList.contains('hidden'), false);
    });

    it('updates the minutes in place, so a focused Keep open keeps focus', () => {
        const { renderRoomExpiryWarning, roomExpiry, roomExpiryLive, document } = harness();

        renderRoomExpiryWarning(idle(3), running);
        const keep = roomExpiry.keepButton;
        const text = roomExpiry.textNode;
        keep.focus();

        renderRoomExpiryWarning(idle(2), running);

        assert.equal(roomExpiry.writes, 1);
        assert.equal(roomExpiry.keepButton, keep);
        assert.equal(document.activeElement, keep);
        assert.equal(text.textContent, 'idle in 2');
        assert.equal(roomExpiryLive.textContent, 'idle in 2');
    });

    it('hides the card text from screen readers, which hear it once from the live region', () => {
        const { renderRoomExpiryWarning, roomExpiry } = harness();

        renderRoomExpiryWarning(idle(3), running);

        assert.match(roomExpiry.innerHTML, /<p class="oq-toast-text" aria-hidden="true">idle in 3<\/p>/);
    });

    it('never shows the host fewer than one minute', () => {
        const { renderRoomExpiryWarning, roomExpiryLive } = harness();

        renderRoomExpiryWarning({ reason: 'idle_timeout', endsAt: 0, minutesLeft: 0 }, running);
        assert.equal(roomExpiryLive.textContent, 'idle in 1');
    });

    it('announces a warning once and rewrites the live region only when its text changes', () => {
        const { renderRoomExpiryWarning, roomExpiryLive } = harness();

        renderRoomExpiryWarning(idle(3), running);
        renderRoomExpiryWarning(idle(3), running);
        renderRoomExpiryWarning(idle(3), running);
        assert.deepEqual(roomExpiryLive.writes, ['idle in 3']);

        renderRoomExpiryWarning(idle(2), running);
        renderRoomExpiryWarning(null, running);
        renderRoomExpiryWarning(null, running);
        assert.deepEqual(roomExpiryLive.writes, ['idle in 3', 'idle in 2', '']);
    });

    it('clears the warning when the room state carries none', () => {
        const { renderRoomExpiryWarning, roomExpiry } = harness();

        renderRoomExpiryWarning(idle(3), running);
        renderRoomExpiryWarning(null, running);

        assert.equal(roomExpiry.classList.contains('hidden'), true);
        assert.equal(roomExpiry.innerHTML, '');
    });

    it('keeps the room open through the host-only server event, then moves focus to the next step and says so politely', async () => {
        const { renderRoomExpiryWarning, roomExpiry, roomExpiryLive, emits, roomAlert, document, topNextBtn } = harness();

        renderRoomExpiryWarning(idle(3), running);
        roomExpiry.keepButton.focus();
        await roomExpiry.listeners['[data-room-keep-open]']();

        assert.deepEqual(emits, [['quiz:host:keep-alive', {}]]);
        assert.equal(roomAlert.classList.contains('hidden'), true);
        assert.equal(document.activeElement, topNextBtn);
        assert.equal(roomExpiry.classList.contains('hidden'), true);
        assert.equal(roomExpiryLive.textContent, 'kept open');

        renderRoomExpiryWarning(null, running);
        assert.equal(roomExpiryLive.textContent, 'kept open');
    });

    it('moves focus out of the card when the cleared state arrives before the keep-open answer', async () => {
        const { renderRoomExpiryWarning, roomExpiry, roomExpiryLive, document, topNextBtn, handleKeepRoomOpen } = harness();

        renderRoomExpiryWarning(idle(3), running);
        roomExpiry.keepButton.focus();
        renderRoomExpiryWarning(null, running);
        assert.equal(document.activeElement, topNextBtn);

        await handleKeepRoomOpen();
        assert.equal(document.activeElement, topNextBtn);
        assert.equal(roomExpiryLive.textContent, 'kept open');
    });

    it('falls back to the room title when no next or start control is shown', async () => {
        const { renderRoomExpiryWarning, roomExpiry, document, subjectName } = harness({ nextVisible: false });

        renderRoomExpiryWarning(idle(3), running);
        roomExpiry.keepButton.focus();
        await roomExpiry.listeners['[data-room-keep-open]']();

        assert.equal(document.activeElement, subjectName);
        assert.equal(subjectName.attributes.tabindex, '-1');
    });

    it('skips a disabled or unrendered next control for the next one shown', async () => {
        for (const options of [{ nextDisabled: true }, { nextRendered: false }]) {
            const { renderRoomExpiryWarning, roomExpiry, document, topStartBtn } = harness(options);

            renderRoomExpiryWarning(idle(3), running);
            roomExpiry.keepButton.focus();
            await roomExpiry.listeners['[data-room-keep-open]']();

            assert.equal(document.activeElement, topStartBtn, JSON.stringify(options));
        }
    });

    it('moves focus to the next step when the host dismisses the card', () => {
        const { renderRoomExpiryWarning, roomExpiry, document, topNextBtn } = harness();

        renderRoomExpiryWarning(idle(3), running);
        roomExpiry.keepButton.focus();
        roomExpiry.listeners['[data-close-toast]']();

        assert.equal(document.activeElement, topNextBtn);
    });

    it('falls back to the lobby PIN when the room title has no box, as at 320 and 360 px', () => {
        const { renderRoomExpiryWarning, roomExpiry, document, subjectName, waitingPin } = harness({ nextVisible: false, titleRendered: false });

        renderRoomExpiryWarning(lobby(3), { status: 'waiting', hasPlayers: false });
        roomExpiry.listeners['[data-close-toast]']();

        assert.equal(document.activeElement, waitingPin);
        assert.equal(subjectName.attributes.tabindex, undefined);
    });

    it('never focuses a fallback that is not rendered', () => {
        const { renderRoomExpiryWarning, roomExpiry, document, subjectName, waitingPin } = harness({ nextVisible: false, titleRendered: false, pinRendered: false });

        renderRoomExpiryWarning(lobby(3), { status: 'waiting', hasPlayers: false });
        roomExpiry.listeners['[data-close-toast]']();

        assert.notEqual(document.activeElement, subjectName);
        assert.notEqual(document.activeElement, waitingPin);
        assert.equal(document.activeElement, null);
    });

    it('keeps a dismissed lobby card dismissed and silent while a joined pupil drops off, on real server states', async () => {
        const server = loadQuizServer();
        try {
            server.addSubject(50, 5);
            const host = server.connect({ uid: 5 });
            const created = await host.call('quiz:host:create', { subjectId: 50, hostName: 'Teacher' });
            const pupil = server.connect({});
            await pupil.call('quiz:player:join', { pin: created.pin, nickname: 'Pupil' });
            const start = server.clock.now;
            server.clock.now = start + 27 * MINUTE + 1000;
            server.sweep();
            const joined = host.lastState();
            assert.equal(joined.hostCanStart, true);

            const { renderRoomExpiryWarning, roomExpiryContext, roomExpiry, roomExpiryLive } = harness();
            renderRoomExpiryWarning(joined.expiryWarning, roomExpiryContext(joined));
            assert.equal(roomExpiryLive.textContent, 'start within 3');
            roomExpiry.listeners['[data-close-toast]']();

            const mark = server.mark();
            pupil.disconnect();
            const dropped = host.statesSince(mark).pop();
            assert.equal(dropped.hostCanStart, false, 'the pupil left no connected player');
            assert.equal(dropped.players.length, 1);
            renderRoomExpiryWarning(dropped.expiryWarning, roomExpiryContext(dropped));

            server.clock.now = start + 28 * MINUTE + 1000;
            server.sweep();
            const tick = host.lastState();
            renderRoomExpiryWarning(tick.expiryWarning, roomExpiryContext(tick));

            assert.equal(roomExpiry.classList.contains('hidden'), true);
            assert.deepEqual(roomExpiryLive.writes, ['start within 3']);
            assert.doesNotMatch(roomExpiry.innerHTML, /nobody joined/);
        } finally {
            server.dispose();
        }
    });

    it('reads an empty lobby only when nobody has joined, whatever the connected count', () => {
        const { roomExpiryContext } = harness();

        assert.deepEqual(roomExpiryContext({ status: 'waiting', players: [], hostCanStart: false }), { status: 'waiting', hasPlayers: false });
        assert.deepEqual(roomExpiryContext({ status: 'waiting', players: [{ connected: false }], hostCanStart: false }), { status: 'waiting', hasPlayers: true });
        assert.deepEqual(roomExpiryContext({ status: 'waiting' }), { status: 'waiting', hasPlayers: false });
    });

    it('sends nothing when a player reaches the keep-open handler', async () => {
        const player = harness();
        player.state.role = 'player';

        await player.handleKeepRoomOpen();
        assert.deepEqual(player.emits, []);
    });

    it('shows a translated refusal and never the browser error text when keeping the room open fails', async () => {
        const refused = harness({ ack: { ok: false, error: 'Room yakunlangan.' } });
        refused.renderRoomExpiryWarning(idle(3), running);
        await refused.handleKeepRoomOpen();
        assert.match(refused.roomAlert.innerHTML, /room_finished|Room yakunlangan|keep failed/);
        assert.doesNotMatch(refused.roomAlert.innerHTML, /Room yakunlangan/);
        assert.equal(refused.roomExpiry.classList.contains('hidden'), false);
        assert.notEqual(refused.roomExpiryLive.textContent, 'kept open');

        const offline = harness({ reject: true });
        await offline.handleKeepRoomOpen();
        assert.match(offline.roomAlert.innerHTML, /keep failed/);
        assert.doesNotMatch(offline.roomAlert.innerHTML, /Failed to fetch/);
    });

    it('still closes an ordinary toast on its timer', () => {
        const { showAlert, roomAlert, timers } = harness();

        showAlert(roomAlert, 'saved', 'success');

        assert.equal(timers.length, 1);
        timers[0]();
        assert.equal(roomAlert.classList.contains('hidden'), true);
    });

    it('is raised from every room state with its status and joined players, for the host only, and cleared on the way back to the lobby', () => {
        const source = onlineQuizSource();

        assert.match(
            source,
            /state\.role = String\(packet\.role \|\| state\.role \|\| "guest"\);\s*renderRoomExpiryWarning\(state\.role === "host" \? packet\.expiryWarning : null, roomExpiryContext\(packet\)\);/,
        );
        assert.match(source, /function switchToLobby\(\) \{\s*renderRoomExpiryWarning\(null\);/);
    });
});
