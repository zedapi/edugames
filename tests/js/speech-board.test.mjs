import {test} from 'node:test';
import assert from 'node:assert/strict';
import {SPEAK_FAILED, createBoardSpeech, limitsFrom} from '../../resources/js/speech/board-speech.js';

function fakeSession() {
    const session = {
        started: false,
        ended: false,
        stopped: false,
        frames: [],
        handlers: null,
        mint: null,
        start: async () => {
            session.started = true;

            return (await session.mint()) !== '';
        },
        send: (frame) => session.frames.push(frame),
        end: () => {
            session.ended = true;
        },
        stop: () => {
            session.stopped = true;
        },
    };

    return session;
}

function harness({captureFails = null, speech = {}} = {}) {
    const session = fakeSession();
    const events = [];
    const stops = [];
    const audio = [];
    const captures = [];
    const fetches = [];
    const timers = [];
    let answer = {ok: true, blob: async () => 'audio-bytes'};

    const board = createBoardSpeech({
        words: ['Bir', 'ikki', 'uch', 'kitob'],
        speech: {
            socket_url: 'wss://example.test/speech/v1/stt/live',
            speak_path: '/speech/v1/tts',
            voice: 'uz-m1',
            language: 'uz',
            matcher: {window: 4, span: 3, ratio: 0.75, stem_floor: 4, reanchor_after: 3, anchor: 2},
            ...speech,
        },
        moduleUrl: 'worklet.js',
        createLiveSession: ({mint, handlers, attempts}) => {
            session.mint = mint;
            session.handlers = handlers;
            session.attempts = attempts;

            return session;
        },
        startCapture: async ({onFrame}) => {
            if (captureFails) {
                throw Object.assign(new Error('refused'), {code: captureFails});
            }
            captures.push({emit: (frame) => onFrame(frame)});

            return {
                open: true,
                stop: () => stops.push('capture'),
            };
        },
        audioFactory: (source) => {
            const clip = {source, played: false, play: async () => {
                clip.played = true;
            }, pause: () => stops.push('audio')};
            audio.push(clip);

            return clip;
        },
        fetcher: async (url, options) => {
            fetches.push({url, options});

            return answer;
        },
        objectUrl: () => 'blob:tts',
        revoke: () => stops.push('revoke'),
        // Held rather than run: the gate that reopens the microphone is fired by the case
        // that measures it, never by the clock.
        timer: {
            set: (fn) => {
                timers.push(fn);

                return timers.length;
            },
            clear: (id) => {
                if (id) {
                    timers[id - 1] = null;
                }
            },
        },
        handlers: {
            onMarks: (marks, misses, cursor) => events.push(`marks:${marks.join(',')}|${misses.join(',')}|${cursor}`),
            onRefused: (code) => events.push(`refused:${code}`),
            onCapture: (open) => events.push(`capture:${open}`),
            onSpeaking: (word) => events.push(`speaking:${word}`),
        },
    });

    return {board, session, events, stops, audio, captures, fetches, timers, setAnswer: (next) => {
        answer = next;
    }};
}

test('the thresholds come from the configuration, not from a literal', () => {
    const limits = limitsFrom({window: 6, span: 2, ratio: 0.9, stem_floor: 5, reanchor_after: 4, anchor: 3});
    assert.deepEqual(limits, {window: 6, span: 2, ratio: 0.9, stemFloor: 5, stems: true, reanchorAfter: 4, anchor: 3});
    assert.equal(limitsFrom(undefined).window, 4);
    assert.equal(limitsFrom({}).anchor, 2);
});

test('a heard word reaches the board as a mark and a cursor', async () => {
    const {board, session, events} = harness();
    assert.ok(await board.open(async () => 'tok'));
    assert.deepEqual(events, ['capture:true']);
    session.handlers.onCommit('bir ikki');
    assert.ok(events.includes('marks:0,1||2'));
});

test('a frame from the microphone goes down the socket', async () => {
    const {board, session, captures} = harness();
    await board.open(async () => 'tok');
    const frame = new Int16Array([1, 2]).buffer;
    captures[0].emit(frame);
    assert.deepEqual(session.frames, [frame]);

    board.abandon();
    captures[0].emit(new Int16Array([3]).buffer);
    assert.equal(session.frames.length, 1);
});

test('a refused microphone closes the socket it had opened', async () => {
    const {board, session, events} = harness({captureFails: 'mic_denied'});
    assert.equal(await board.open(async () => 'tok'), false);
    assert.equal(session.stopped, true);
    assert.deepEqual(events, ['refused:mic_denied']);
    assert.equal(board.capturing, false);
});

test('a dropped socket keeps the marks made before the drop', async () => {
    const {board, session, events} = harness();
    await board.open(async () => 'tok');
    session.handlers.onCommit('bir ikki');
    session.handlers.onDropped();
    session.handlers.onCommit('uch kitob');
    assert.ok(events.includes('marks:0,1,2,3||4'));
});

test('a rewrite after a reconnect never drops the marks made before it', async () => {
    const {board, session, events} = harness();
    await board.open(async () => 'tok');
    session.handlers.onCommit('bir ikki');
    session.handlers.onDropped();
    session.handlers.onCommit('uch kitob');
    session.handlers.onReplace('uch');
    assert.equal(events.filter((entry) => entry.startsWith('marks:')).pop(), 'marks:0,1,2||3');
});

test('a refusal from the service releases the microphone', async () => {
    const {board, session, events, stops} = harness();
    await board.open(async () => 'tok');
    session.handlers.onRefused('overloaded');
    assert.deepEqual(stops.filter((entry) => entry === 'capture'), ['capture']);
    assert.ok(events.includes('refused:overloaded'));
    assert.ok(events.includes('capture:false'));
});

test('the stop ends the socket and lets go of the microphone', async () => {
    const {board, session, stops} = harness();
    await board.open(async () => 'tok');
    board.stop();
    assert.equal(session.ended, true);
    assert.ok(stops.includes('capture'));
});

test('a spoken word carries the minted token and the voice', async () => {
    const {board, events, fetches, audio} = harness();
    await board.open(async () => 'tok');
    assert.equal(board.token, 'tok');
    assert.equal(await board.speak('kitob'), true);
    assert.equal(fetches.length, 1);
    assert.equal(fetches[0].options.headers.Authorization, 'Bearer tok');
    assert.deepEqual(JSON.parse(fetches[0].options.body), {text: 'kitob', voice: 'uz-m1'});
    assert.equal(audio[0].played, true);
    assert.ok(events.includes('speaking:kitob'));
});

test('the word is announced after the clearing announcement, never before it', async () => {
    const {board, events} = harness();
    await board.open(async () => 'tok');
    await board.speak('bir');
    events.length = 0;
    await board.speak('ikki');

    // The board keys its cue on the index it requested and clears on the empty
    // announcement, so swapping these two blanks the cue for every word.
    const speaking = events.filter((event) => event.startsWith('speaking:'));
    assert.deepEqual(speaking, ['speaking:', 'speaking:ikki']);
});

test('a second tap replaces the audio instead of queueing it', async () => {
    const {board, stops, audio} = harness();
    await board.open(async () => 'tok');
    await board.speak('bir');
    await board.speak('ikki');
    assert.equal(audio.length, 2);
    assert.ok(stops.includes('audio'));
});

test('a speaking failure says so and never goes silent', async () => {
    const {board, events, setAnswer} = harness();
    await board.open(async () => 'tok');
    setAnswer({ok: false});
    assert.equal(await board.speak('kitob'), false);
    assert.ok(events.includes(`refused:${SPEAK_FAILED}`));
    assert.equal(board.speaking, '');
});

test('a tap with no live token refuses rather than fetching', async () => {
    const {board, events, fetches} = harness();
    assert.equal(await board.speak('kitob'), false);
    assert.equal(fetches.length, 0);
    assert.deepEqual(events, [`refused:${SPEAK_FAILED}`]);
});

test('the synthesis call carries the bearer and no session cookie', async () => {
    const {board, fetches} = harness();
    await board.open(async () => 'token');
    await board.speak('kitob');

    assert.equal(fetches.length, 1);
    assert.equal(fetches[0].options.credentials, 'omit');
    assert.equal(fetches[0].options.headers.Authorization, 'Bearer token');
});

test('a word is fetched once however often it is tapped', async () => {
    const {board, fetches} = harness();
    assert.ok(await board.open(async () => 'tok'));

    assert.ok(await board.speak('kitob'));
    assert.ok(await board.speak('kitob'));

    assert.equal(fetches.filter((call) => call.url === '/speech/v1/tts').length, 1);
    assert.equal(board.warmed, 1);
});

test('the microphone stops feeding the recognizer while a word is spoken', async () => {
    const {board, session, captures} = harness();
    assert.ok(await board.open(async () => 'tok'));

    captures[0].emit('before');
    assert.deepEqual(session.frames, ['before']);

    assert.ok(await board.speak('kitob'));
    assert.equal(board.muted, true);
    captures[0].emit('while-speaking');
    assert.deepEqual(session.frames, ['before']);
});

test('the microphone is fed again the moment the word has been said', async () => {
    const {board, session, captures, audio} = harness();
    assert.ok(await board.open(async () => 'tok'));

    assert.ok(await board.speak('kitob'));
    audio.at(-1).onended();

    assert.equal(board.muted, false);
    captures[0].emit('after');
    assert.deepEqual(session.frames, ['after']);
});

test('a clip that never reports its end still gives the microphone back', async () => {
    const {board, session, captures, timers} = harness();
    assert.ok(await board.open(async () => 'tok'));

    assert.ok(await board.speak('kitob'));
    assert.equal(board.muted, true);

    // the guard the board armed instead of the clip's own end event
    timers.filter(Boolean).at(-1)();

    assert.equal(board.muted, false);
    captures[0].emit('after');
    assert.deepEqual(session.frames, ['after']);
});

test('warming asks the service for the words just past the one that was tapped', async () => {
    const {board, fetches} = harness();
    assert.ok(await board.open(async () => 'tok'));

    assert.equal(await board.warm(1, 2), 2);
    const asked = fetches
        .filter((call) => call.url === '/speech/v1/tts')
        .map((call) => JSON.parse(call.options.body).text);
    assert.deepEqual(asked, ['ikki', 'uch']);

    // the cache answers the tap the warming was for
    assert.ok(await board.speak('ikki'));
    assert.equal(fetches.filter((call) => call.url === '/speech/v1/tts').length, 2);
});

test('warming is refused without a token, so a tap-mode reading asks the service for nothing', async () => {
    const {board, fetches} = harness();

    assert.equal(await board.warm(0, 4), 0);
    assert.equal(await board.speak('bir'), false);
    assert.equal(fetches.length, 0);
});

test('a dropped socket may reconnect twice, because every credential is charged', async () => {
    const {board, session} = harness();
    assert.ok(await board.open(async () => 'tok'));
    assert.equal(session.attempts, 2);
});
