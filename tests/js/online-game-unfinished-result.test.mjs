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

function page() {
    const els = Object.fromEntries(
        [
            'winnerModal', 'winnerModalHeader', 'winnerCaptionText', 'winnerNameText', 'winnerHostCol', 'winnerGuestCol',
            'winnerHostName', 'winnerGuestName', 'winnerHostScore', 'winnerGuestScore', 'questionCard',
            'hostCard', 'guestCard', 'hostScore', 'guestScore',
        ].map((name) => [name, node()]),
    );
    const videos = [];
    const sounds = [];
    const known = {
        els,
        state: { roomCode: '123456', roomState: null, lastFinishedSignature: '', winnerModalOpen: false },
        translateText: (text) => text,
        getYouSide: () => 'host',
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
    for (const name of ['removeWinnerOverlay', 'showWinnerCelebration', 'playMatchEndSound', 'handleRoomState']) {
        known[name] = load(functionSource(source, name));
    }

    return { els, videos, sounds, state: known.state, onEnded: load(endedHandlerSource()), onState: known.handleRoomState };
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

function assertNobodyWon({ els, videos }) {
    assert.equal(els.winnerCaptionText.textContent, "O'yin natijasi");
    assert.equal(els.winnerNameText.textContent, UNFINISHED_TEXT);
    assert.equal(els.winnerModal.classList.contains('hidden'), false);
    assert.equal(els.winnerModalHeader.classList.contains('is-draw'), true);
    for (const name of ['winnerHostCol', 'winnerGuestCol', 'hostScore', 'guestScore']) {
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
    const view = page();
    view.onState(room('disconnect', 'guest'));
    assert.equal(view.els.winnerCaptionText.textContent, "G'olib");
    assert.equal(view.els.winnerNameText.textContent, 'Malika');
    assert.equal(view.els.winnerModalHeader.classList.contains('is-draw'), false);
    assert.deepEqual(view.videos, ['guest']);
});

test('a draw keeps its own text', () => {
    const view = page();
    view.onState(room('time', 'draw'));
    assert.equal(view.els.winnerCaptionText.textContent, "O'yin natijasi");
    assert.equal(view.els.winnerNameText.textContent, 'Durang');
    assert.deepEqual(view.videos, []);
});

test('the unfinished text is translated in all five locales', () => {
    const key = "'" + UNFINISHED_TEXT.replaceAll("'", "\\'") + "' => '";
    for (const locale of ['en', 'uz', 'ru', 'de', 'es']) {
        const lang = readFileSync(new URL(`../../lang/${locale}/online-game.php`, import.meta.url), 'utf8');
        assert.equal(lang.split(key).length, 2, locale);
    }
});
