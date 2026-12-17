import {test} from 'node:test';
import assert from 'node:assert/strict';

const listeners = {};
const store = new Map();
const played = [];

globalThis.document = {
    addEventListener(type, handler) {
        listeners[type] = handler;
    },
    removeEventListener(type) {
        delete listeners[type];
    },
};
globalThis.window = {
    localStorage: {
        getItem: (key) => (store.has(key) ? store.get(key) : null),
        setItem: (key, value) => store.set(key, value),
    },
};
globalThis.Audio = class {
    constructor(url) {
        this.url = url;
    }

    play() {
        played.push(this.url);
        return Promise.resolve();
    }
};

const {SOUND_NAMES, SOUND_STORAGE_KEY, isSoundEnabled, playSound, setSoundEnabled, soundForMove} = await import('../../../resources/chess/sound.js');

test('sound for a move follows game end, check, capture, then plain move', () => {
    assert.equal(soundForMove({over: true, check: true, captured: true}), 'end');
    assert.equal(soundForMove({check: true, captured: true}), 'check');
    assert.equal(soundForMove({captured: true}), 'capture');
    assert.equal(soundForMove({}), 'move');
});

test('nothing plays before a user gesture', () => {
    playSound('move');
    assert.deepEqual(played, []);
});

test('plays after a gesture, ignores unknown names and respects the mute setting', () => {
    listeners.pointerdown();
    playSound('move');
    playSound('nonsense');
    assert.deepEqual(played, ['/assets/chess/sound/move.wav']);
    setSoundEnabled(false);
    assert.equal(store.get(SOUND_STORAGE_KEY), '0');
    assert.equal(isSoundEnabled(), false);
    playSound('capture');
    assert.equal(played.length, 1);
    setSoundEnabled(true);
    playSound('capture');
    assert.equal(played.length, 2);
    assert.deepEqual(SOUND_NAMES, ['move', 'capture', 'check', 'end']);
});
