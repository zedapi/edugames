import assert from 'node:assert/strict';
import test from 'node:test';
import { startHomeSound } from '../../resources/js/lib/home-sound.js';

const listeners = () => {
    const heard = {};

    return {
        addEventListener: (name, listener) => (heard[name] ??= []).push(listener),
        emit: (name, event = {}) => (heard[name] ?? []).forEach((listener) => listener(event)),
    };
};

function fakeAudio() {
    const audio = {
        ...listeners(),
        paused: true,
        volume: 1,
        loop: false,
        error: null,
        plays: [],
        play() {
            audio.paused = false;

            return new Promise((resolve, reject) => audio.plays.push({ resolve, reject }));
        },
        pause() {
            audio.paused = true;
        },
    };

    return audio;
}

function mount(t) {
    t.mock.timers.enable({ apis: ['setInterval', 'setTimeout'] });

    const attributes = {};
    const button = {
        ...listeners(),
        dataset: { titlePlay: 'play', titleStop: 'stop', failed: 'failed' },
        title: '',
        setAttribute: (name, value) => {
            attributes[name] = value;
        },
        removeAttribute: (name) => {
            delete attributes[name];
        },
    };
    const status = { textContent: '' };
    const root = { hidden: true, dataset: { src: '/sound.mp3' }, querySelector: (selector) => (selector === 'button' ? button : status) };
    const doc = { ...listeners(), hidden: false };
    const win = listeners();
    const made = [];
    let time = 0;

    startHomeSound(root, {
        doc,
        win,
        createAudio: (source) => {
            const audio = fakeAudio();

            made.push({ source, audio });

            return audio;
        },
    });

    return {
        root,
        button,
        status,
        attributes,
        made,
        press: (gap = 300) => {
            time += gap;
            button.emit('click', { timeStamp: time });
        },
        hide: (isHidden) => {
            doc.hidden = isHidden;
            doc.emit('visibilitychange');
        },
        leave: () => win.emit('pagehide'),
        tick: (time) => t.mock.timers.tick(time),
        audio: () => made.at(-1).audio,
    };
}

const settle = () => new Promise((done) => setImmediate(done));

async function playing(t) {
    const sound = mount(t);

    sound.press();
    sound.audio().plays[0].resolve();
    await settle();
    sound.tick(400);

    return sound;
}

test('creates nothing until the first press', (t) => {
    const sound = mount(t);

    assert.equal(sound.root.hidden, false);
    assert.equal(sound.made.length, 0);
    assert.equal(sound.attributes['aria-pressed'], 'false');
    assert.equal(sound.button.title, 'play');
});

test('loads, then fades the looping sound in', async (t) => {
    const sound = mount(t);

    sound.press();
    assert.equal(sound.attributes['aria-busy'], 'true');
    assert.equal(sound.attributes['aria-pressed'], 'true');
    assert.equal(sound.made[0].source, '/sound.mp3');
    assert.equal(sound.audio().loop, true);
    assert.equal(sound.audio().volume, 0);

    sound.audio().plays[0].resolve();
    await settle();

    assert.equal(sound.button.dataset.state, 'on');
    assert.equal('aria-busy' in sound.attributes, false);
    sound.tick(200);
    assert.ok(sound.audio().volume > 0 && sound.audio().volume < 1);
    sound.tick(200);
    assert.equal(sound.audio().volume, 1);
});

test('fades out, pauses and goes on from the same element', async (t) => {
    const sound = await playing(t);

    sound.press();
    assert.equal(sound.attributes['aria-pressed'], 'false');
    assert.equal(sound.audio().paused, false);
    sound.tick(400);
    assert.equal(sound.audio().paused, true);

    sound.press();
    assert.equal(sound.made.length, 1);
    assert.equal(sound.audio().paused, false);
});

test('a late play promise does not turn a cancelled sound back on', async (t) => {
    const sound = mount(t);

    sound.press();
    sound.press();
    sound.audio().plays[0].resolve();
    await settle();

    assert.equal(sound.button.dataset.state, 'off');
    assert.equal(sound.audio().paused, true);
});

test('ends in the state the last of many quick presses asked for', async (t) => {
    const sound = mount(t);

    sound.press();
    sound.press();
    sound.press();
    sound.audio().plays[0].reject(new Error('aborted'));
    sound.audio().plays[1].resolve();
    await settle();

    assert.equal(sound.button.dataset.state, 'on');
    assert.equal(sound.status.textContent, '');
});

test('takes a press right after another one for the same press', (t) => {
    const sound = mount(t);

    sound.press();
    sound.press(249);
    assert.equal(sound.attributes['aria-pressed'], 'true');

    sound.press(1);
    assert.equal(sound.attributes['aria-pressed'], 'false');
});

test('returns to off and says so when the sound does not start', async (t) => {
    const sound = mount(t);

    sound.press();
    sound.audio().error = { code: 4 };
    sound.audio().plays[0].reject(new Error('refused'));
    await settle();

    assert.equal(sound.button.dataset.state, 'off');
    assert.equal(sound.status.textContent, 'failed');
    sound.tick(4000);
    assert.equal(sound.status.textContent, '');

    sound.press();
    assert.equal(sound.made.length, 2);
});

test('pauses in a hidden tab and goes on only if it was on', async (t) => {
    const sound = await playing(t);

    sound.hide(true);
    assert.equal(sound.audio().paused, true);
    assert.equal(sound.attributes['aria-pressed'], 'true');
    sound.hide(false);
    assert.equal(sound.audio().paused, false);

    sound.press();
    sound.tick(100);
    sound.hide(true);
    sound.hide(false);
    assert.equal(sound.audio().paused, true);
    assert.equal(sound.button.dataset.state, 'off');
});

test('keeps loading through a hidden tab', async (t) => {
    const sound = mount(t);

    sound.press();
    sound.hide(true);
    sound.audio().plays[0].reject(new Error('aborted'));
    await settle();
    assert.equal(sound.status.textContent, '');

    sound.hide(false);
    sound.audio().plays[1].resolve();
    await settle();
    assert.equal(sound.button.dataset.state, 'on');
});

test('is off after the page was left', async (t) => {
    const sound = await playing(t);

    sound.leave();
    sound.hide(true);
    sound.hide(false);

    assert.equal(sound.audio().paused, true);
    assert.equal(sound.attributes['aria-pressed'], 'false');
});

test('follows a pause and a play that came from outside the button', async (t) => {
    const sound = await playing(t);

    sound.audio().pause();
    sound.audio().emit('pause');
    assert.equal(sound.button.dataset.state, 'off');

    sound.audio().paused = false;
    sound.audio().emit('play');
    assert.equal(sound.button.dataset.state, 'on');
});
