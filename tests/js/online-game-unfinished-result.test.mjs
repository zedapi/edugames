import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { functionSource } from './support/online-quiz-source.mjs';

const source = readFileSync(new URL('../../resources/game-online/script.js', import.meta.url), 'utf8');
const UNFINISHED_TEXT = "O'yin yarim qoldi, g'olib yo'q";

function node() {
    const classes = new Set();

    return {
        textContent: '',
        classList: {
            add: (name) => classes.add(name),
            remove: (...names) => names.forEach((name) => classes.delete(name)),
            toggle: (name, on) => (on ? classes.add(name) : classes.delete(name)),
            contains: (name) => classes.has(name),
        },
    };
}

function endedHandlerSource() {
    const start = source.indexOf('socket.on("game:ended", ') + 'socket.on("game:ended", '.length;
    const end = source.indexOf('socket.on("room:closed"', start);

    return source.slice(start, source.lastIndexOf(');', end));
}

function resolverSource() {
    const start = source.indexOf(': function (serverWinner') + 2;

    return source.slice(start, source.indexOf('\n        };', start) + '\n        }'.length);
}

function page({ side = 'host', spectatorMode = false } = {}) {
    const els = Object.fromEntries(
        [
            'hostCard', 'guestCard', 'hostScore', 'guestScore',
        ].map((name) => [name, node()]),
    );
    const videos = [];
    const sounds = [];
    const shown = [];
    const winnerWindow = {
        isOpen: false,
        open(data) {
            this.isOpen = true;
            shown.push(data);
        },
        close() {
            this.isOpen = false;
        },
    };
    const known = {
        els,
        winnerWindow,
        state: { roomCode: '123456', roomState: null, lastFinishedSignature: '', winnerSide: '', spectatorMode },
        translateText: (text) => text,
        getYouSide: () => side,
        showWinVideo: (side) => videos.push(side),
        playSoundEffect: (name) => sounds.push(name),
        setTimeout: (run) => run(),
        String,
        Number,
    };
    const scope = new Proxy(known, {
        has: () => true,
        get: (target, name) => (name === Symbol.unscopables ? undefined : name in target ? target[name] : () => undefined),
    });
    const load = (code) => new Function('scope', `with (scope) { return (${code}); }`)(scope);
    known.resolveDisplayedWinner = load(resolverSource());
    for (const name of ['removeWinnerOverlay', 'winnerSummary', 'showWinnerCelebration', 'playMatchEndSound', 'handleRoomState']) {
        known[name] = load(functionSource(source, name));
    }

    return { els, videos, sounds, shown, winnerWindow, state: known.state, scope: known, onEnded: load(endedHandlerSource()), onState: known.handleRoomState };
}

function room(finishReason, winner) {
    return {
        code: '123456',
        status: 'finished',
        finishReason,
        winner,
        players: { host: { name: 'Anvar', score: 5 }, guest: { name: 'Malika', score: 2 } },
    };
}

function assertNobodyWon({ els, shown, videos, winnerWindow }) {
    assert.equal(winnerWindow.isOpen, true);
    assert.equal(shown.at(-1).tone, 'finished');
    assert.equal(shown.at(-1).title, UNFINISHED_TEXT);
    assert.equal(shown.at(-1).message, '');
    for (const name of ['hostScore', 'guestScore']) {
        assert.equal(els[name].classList.contains('is-winner'), false);
    }
    assert.deepEqual(videos, []);
}

test('a player who returns to an unfinished match sees that nobody won', () => {
    const view = page();
    view.onState(room('unfinished', ''));
    assertNobodyWon(view);
});

test('a page that is open when the match ends unfinished shows that nobody won', () => {
    const view = page();
    view.state.roomState = { ...room('', ''), status: 'paused' };
    view.onEnded({ winner: '', reason: 'unfinished', scores: { host: 5, guest: 2 } });
    assertNobodyWon(view);
    assert.deepEqual(view.sounds, []);
});

test('a decided match still names its winner', () => {
    const view = page({ side: 'guest' });
    view.onState(room('disconnect', 'guest'));
    assert.equal(view.shown[0].tone, 'won');
    assert.equal(view.shown[0].title, 'Malika');
    assert.equal(view.shown[0].message, "G'olib");
    assert.deepEqual(view.shown[0].teams, [{ name: 'Anvar', score: 5 }, { name: 'Malika', score: 2 }]);
    assert.deepEqual(view.videos, ['guest']);
});

test('the player who lost gets no victory window, a watcher of the same match does', () => {
    for (const [who, tone] of [[{ side: 'host' }, 'lost'], [{ side: 'guest' }, 'won'], [{ side: '', spectatorMode: true }, 'won'], [{ side: 'host', spectatorMode: true }, 'won']]) {
        const view = page(who);
        view.onState(room('rope', 'guest'));
        assert.deepEqual([view.shown[0].tone, view.shown[0].title], [tone, 'Malika'], JSON.stringify(who));
    }
});

test('a draw keeps its own text', () => {
    const view = page();
    view.onState(room('time', 'draw'));
    assert.equal(view.shown[0].tone, 'finished');
    assert.equal(view.shown[0].title, 'Durang');
    assert.deepEqual(view.videos, []);
});

test('the state and the end message of one match play the win clip once', () => {
    const view = page();
    view.onState(room('rope', 'host'));
    view.onEnded({ winner: 'host', reason: 'rope', scores: { host: 5, guest: 2 } });
    assert.deepEqual(view.videos, ['host']);
});

test('an end message that lands after the room moved on opens no window', () => {
    const view = page();
    const late = [];
    view.scope.setTimeout = (run) => late.push(run);
    view.state.roomState = { ...room('', ''), status: 'active' };
    view.onEnded({ winner: 'host', reason: 'rope', scores: { host: 5, guest: 2 } });
    view.state.roomState = null;
    late.forEach((run) => run());
    assert.equal(view.winnerWindow.isOpen, false);
});

test('the unfinished text is translated in all five locales', () => {
    const key = "'" + UNFINISHED_TEXT.replaceAll("'", "\\'") + "' => '";
    for (const locale of ['en', 'uz', 'ru', 'de', 'es']) {
        const lang = readFileSync(new URL(`../../lang/${locale}/online-game.php`, import.meta.url), 'utf8');
        assert.equal(lang.split(key).length, 2, locale);
    }
});
