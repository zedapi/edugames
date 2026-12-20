import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

import { playClip } from '../../resources/free-games/shared/sound.js';

const source = readFileSync(new URL('../../resources/odd-one-out/script.js', import.meta.url), 'utf8');
const between = (from, to) => source.slice(source.indexOf(from), source.indexOf(to));
const methods = [
    between('    playSound(name) {', '    bindSoundToggle() {'),
    between('    bindSoundToggle() {', '    applySoundState(button) {'),
].join('\n');

function makeClip() {
    const clip = {
        volume: 1,
        paused: false,
        listeners: {},
        play: () => Promise.resolve(),
        pause() { clip.paused = true; },
        addEventListener(type, handler) { clip.listeners[type] = handler; },
    };

    return clip;
}

function makeAudio(volume) {
    const clips = [];
    const audio = {
        volume,
        paused: false,
        clips,
        cloneNode: () => {
            const clip = makeClip();
            clips.push(clip);

            return clip;
        },
        play: () => Promise.reject(new Error('NotAllowedError')),
        pause() { audio.paused = true; },
    };

    return audio;
}

function harness() {
    const played = [];
    const window = {
        listeners: {},
        addEventListener(type, handler) { window.listeners[type] = handler; },
        removeEventListener(type) { delete window.listeners[type]; },
    };
    const button = { addEventListener(type, handler) { button[type] = handler; } };
    const context = {
        window,
        localStorage: { setItem() {} },
        byId: () => button,
        playClip: (audio) => {
            played.push(audio);

            return audio ? audio.cloneNode(true) : null;
        },
    };
    vm.runInNewContext(`class Play { ${methods} }; this.Play = Play;`, context);

    const play = new context.Play();
    play.soundEnabled = true;
    play.liveClips = new Set();
    play.index = 0;
    play.locked = false;
    play.sounds = {};
    play.applySoundState = () => {};

    return { play, window, button, played };
}

describe('odd one out round sounds', () => {
    it('plays a clip at the volume the game set, not at full volume', () => {
        const audio = makeAudio(0.6);
        const clip = playClip(audio);

        assert.ok(clip, 'playClip returns the clip it started');
        assert.equal(clip.volume, 0.6);
    });

    it('pauses a clip that is still playing when the user mutes', () => {
        const { play, button } = harness();
        const audio = makeAudio(0.6);
        play.sounds = { correct: audio };

        play.playSound('correct');
        const [clip] = audio.clips;
        assert.equal(clip.paused, false);

        play.bindSoundToggle();
        button.click();

        assert.equal(clip.paused, true);
        assert.equal(play.liveClips.size, 0);
    });

    it('drops the deferred intro when the gesture that defers it is the first answer', async () => {
        const { play, window, played } = harness();
        const audio = makeAudio(0.6);
        play.sounds = { intro: audio };

        play.playSound('intro');
        await Promise.resolve();
        await Promise.resolve();

        assert.ok(window.listeners.click, 'the retry waits for a gesture the answer handler has already seen');
        assert.equal(window.listeners.pointerdown, undefined);

        play.locked = true;
        window.listeners.click();

        assert.deepEqual(played, []);
    });

    it('still plays the deferred intro on a gesture that answers nothing', async () => {
        const { play, window, played } = harness();
        const audio = makeAudio(0.6);
        play.sounds = { intro: audio };

        play.playSound('intro');
        await Promise.resolve();
        await Promise.resolve();
        window.listeners.click();

        assert.deepEqual(played, [audio]);
        assert.equal(play.liveClips.size, 1);
    });
});
