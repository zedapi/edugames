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
        createLiveSession: ({mint, handlers}) => {
            session.mint = mint;
            session.handlers = handlers;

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
        handlers: {
            onMarks: (marks, cursor) => events.push(`marks:${marks.join(',')}|${cursor}`),
            onRefused: (code) => events.push(`refused:${code}`),
            onCapture: (open) => events.push(`capture:${open}`),
            onSpeaking: (word) => events.push(`speaking:${word}`),
        },
    });

    return {board, session, events, stops, audio, captures, fetches, setAnswer: (next) => {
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
    assert.ok(events.includes('marks:0,1|2'));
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
    assert.ok(events.includes('marks:0,1,2,3|4'));
});

test('a rewrite after a reconnect never drops the marks made before it', async () => {
    const {board, session, events} = harness();
    await board.open(async () => 'tok');
    session.handlers.onCommit('bir ikki');
    session.handlers.onDropped();
    session.handlers.onCommit('uch kitob');
    session.handlers.onReplace('uch');
    assert.equal(events.filter((entry) => entry.startsWith('marks:')).pop(), 'marks:0,1,2|3');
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
