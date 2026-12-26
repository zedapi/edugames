import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';
import { isCsrfMismatch } from '../../resources/js/lib/csrf-session.js';
import { SPEAK_FAILED, createBoardSpeech } from '../../resources/js/speech/board-speech.js';

const source = readFileSync(new URL('../../resources/js/speed-reading.js', import.meta.url), 'utf8')
    // the stylesheet and the worklet url only the bundler resolves; the modules the board
    // imports are put in the context instead, because this harness runs it as a script
    .replace(/^import .*$/gm, '');

function loadBoard(config = {}, { startOk = true, refusal = {}, submit = { wcpm: 42 }, storage = new Map(), now = { value: 1_000_000 }, offline = false, failure = null, speech = null, clock = null, session = false } = {}) {
    const timers = [];
    const posted = [];
    // A timer keeps its due moment, so a case can either fire one by hand or let time pass.
    const schedule = (fn, delay, every) => {
        const timer = () => {
            if (timer.cleared) {
                return undefined;
            }

            timer.cleared = ! every;

            return fn();
        };
        timer.at = now.value + (delay || 0);
        timer.every = every ? delay : 0;
        timer.cleared = false;
        timers.push(timer);

        return timers.length;
    };
    const cancel = (id) => {
        if (timers[id - 1]) {
            timers[id - 1].cleared = true;
        }
    };
    const advance = async (ms) => {
        const until = now.value + ms;
        await settled();

        for (;;) {
            const due = timers.filter((timer) => ! timer.cleared && timer.at <= until).sort((left, right) => left.at - right.at)[0];

            if (! due) {
                break;
            }

            now.value = Math.max(now.value, due.at);
            due.at += due.every;
            due();
            await settled();
        }

        now.value = until;
        await settled();
    };
    const context = {
        document: {
            querySelector: () => ({ getAttribute: () => 'csrf' }),
            addEventListener: () => {},
            removeEventListener: () => {},
            fullscreenElement: null,
        },
        fetch: async (url, options) => {
            posted.push({
                method: options?.method,
                at: now.value,
                url: String(url),
                body: options?.body ? JSON.parse(options.body) : null,
                keepalive: options?.keepalive === true,
            });

            if (offline) {
                throw new TypeError('Failed to fetch');
            }

            if (String(url).endsWith('/clock')) {
                const answer = clock ? clock(JSON.parse(options.body).event) : true;

                return { ok: answer, status: answer ? 200 : 503, json: async () => ({ code: 'clock' }) };
            }

            if (String(url).endsWith('/speech/token') && refusal.code) {
                return { ok: false, status: 503, json: async () => refusal };
            }

            if (String(url).includes('/speech/')) {
                return { ok: true, status: 200, json: async () => ({ data: { token: 'speech-token' } }) };
            }

            if (failure && ! failure.spent && ! String(url).endsWith('/start')) {
                failure.spent = failure.once === true;

                return {
                    ok: false,
                    status: failure.status,
                    json: async () => ({ message: failure.message, code: failure.code }),
                };
            }

            return {
                ok: String(url).endsWith('/start') ? startOk : true,
                status: 200,
                json: async () => (String(url).endsWith('/start') && ! startOk ? refusal : {
                    data: String(url).endsWith('/start') ? { play_token: 'token' } : submit,
                }),
            };
        },
    };
    context.createBoardSpeech = speech ? speech.factory : createBoardSpeech;
    context.isCsrfMismatch = isCsrfMismatch;
    context.sendWithCsrfRetry = async (send) => {
        const first = await send('');

        return first.csrfMismatch && session ? send('fresh') : first;
    };
    context.speechWorkletUrl = 'worklet.js';
    context.SPEAK_FAILED = SPEAK_FAILED;
    context.bindPressFeedback = () => {};
    context.Date = { now: () => now.value };
    const played = [];
    context.Audio = class {
        constructor(src) {
            this.src = src;
            this.currentTime = 0;
        }

        play() {
            played.push(this.src);

            return Promise.resolve();
        }
    };
    context.window = {
        innerHeight: 800,
        matchMedia: () => ({ matches: false }),
        location: { assign: () => {} },
        localStorage: {
            getItem: (key) => storage.get(key) ?? null,
            setItem: (key, value) => storage.set(key, value),
        },
        setInterval: (fn, delay) => schedule(fn, delay, true),
        setTimeout: (fn, delay) => schedule(fn, delay, false),
        clearInterval: cancel,
        clearTimeout: cancel,
    };
    context.globalThis = context;
    vm.createContext(context);
    vm.runInContext(source, context);

    const board = context.window.speedReadingBoard({
        startUrl: '/uz/games/speed-reading/x/start',
        clockUrl: '/uz/games/speed-reading/x/clock',
        submitUrl: '/uz/games/speed-reading/x/probes',
        hubUrl: '/uz/games/speed-reading',
        wordTotal: 4,
        soundBase: '/assets/speed-reading/sound',
        durations: [60, 120, 180, 300],
        messages: {
            signInToSave: 'sign-in',
            saveFailed: 'failed',
            startFailed: 'not started',
            noWordsMarked: 'nothing-marked',
            correct: 'correct',
            error: 'error',
            current: 'next',
            go: 'Go',
        },
        ...config,
    });

    board.init();

    return { board, timers, storage, now, played, posted, advance };
}

const settled = () => new Promise((resolve) => { setImmediate(resolve); });
const clockEvents = (posted) => posted.filter((call) => call.url.endsWith('/clock')).map((call) => call.body.event);

async function startRun(board, seconds = 60) {
    board.chooseDuration(seconds);
    await board.beginRun();
}

describe('speedReadingBoard', () => {
    it('opens on the preparation dialog with the shortest reading chosen', () => {
        const { board } = loadBoard();

        assert.equal(board.prepareOpen, true);
        assert.equal(board.phase, 'ready');
        assert.equal(board.durationSeconds, 60);
        assert.equal(board.remainingLabel, '1:00');
    });

    it('declares tap mode and the chosen length for a reading that chose no microphone', async () => {
        const { board, posted } = loadBoard();
        await startRun(board, 30);

        assert.deepEqual(posted.find((call) => call.url.endsWith('/start')).body, { marking_mode: 'tap', duration: 30 });
    });

    it('counts the chosen duration down and does not mark before the start', async () => {
        const { board, now } = loadBoard();

        board.mark(0);
        assert.equal(board.markedCount, 0);

        await startRun(board, 120);

        assert.equal(board.phase, 'running');
        assert.equal(board.remaining, 120);
        assert.equal(board.remainingLabel, '2:00');

        now.value += 1000;
        board.tick();
        assert.equal(board.remainingLabel, '1:59');
    });

    it('marks only the word the reader is on', async () => {
        const { board } = loadBoard();
        await startRun(board);

        // a word further down the passage is refused, so nothing between is scored
        board.mark(3);
        assert.equal(board.markedCount, 0);
        assert.equal(board.isMarkable(3), false);
        assert.equal(board.isMarkable(0), true);

        board.mark(0);
        assert.equal(board.stateOf(0), 'correct');
        assert.equal(board.cursor, 1);

        // and a word already behind the cursor is refused too
        board.mark(0);
        assert.equal(board.markedCount, 1);
    });

    it('marks the current word as an error and moves on', async () => {
        const { board } = loadBoard();
        await startRun(board);

        board.mark(0);
        board.markError();

        assert.equal(board.stateOf(1), 'error');
        assert.equal(board.errorCount, 1);
        assert.equal(board.cursor, 2);
    });

    it('finishes by itself when the chosen time runs out', async () => {
        const { board, now } = loadBoard();
        await startRun(board, 2);

        board.mark(0);
        now.value += 1000;
        board.tick();
        assert.equal(board.phase, 'running');

        now.value += 1000;
        board.tick();
        await Promise.resolve();
        await Promise.resolve();

        assert.equal(board.remaining, 0);
        assert.equal(board.phase, 'finished');
    });

    it('finishes by itself once the last word is marked', async () => {
        const { board } = loadBoard({ wordTotal: 2 });
        await startRun(board);

        board.mark(0);
        board.mark(1);

        assert.equal(board.phase, 'finished');
        assert.equal(board.cursor, 2);
    });

    it('ends on the deadline even when the tab fired no tick in between', async () => {
        const { board, now } = loadBoard();
        await startRun(board, 60);
        board.mark(0);

        now.value += 65_000;
        board.tick();
        await Promise.resolve();
        await Promise.resolve();

        assert.equal(board.remaining, 0);
        assert.equal(board.phase, 'finished');
    });

    it('does not submit a reading in which nothing was marked', async () => {
        const { board } = loadBoard();
        await startRun(board, 1);

        await board.finish();

        assert.equal(board.result, null);
        assert.equal(board.message, 'nothing-marked');
    });

    it('sends the reader name with the marks and keeps the stored result', async () => {
        const { board } = loadBoard({}, { submit: { wcpm: 42, reader_name: 'Anvar' } });
        board.readerName = ' Anvar ';
        await startRun(board);

        board.mark(0);
        await board.finish();

        assert.equal(board.result.wcpm, 42);
        assert.equal(board.result.reader_name, 'Anvar');
    });

    it('reopens the dialog when the start request is refused', async () => {
        const { board } = loadBoard({}, { startOk: false });
        await startRun(board);

        assert.equal(board.phase, 'ready');
        assert.equal(board.prepareOpen, true);
        assert.equal(board.message, 'not started');
    });

    it('repeats a refusal the application worded and no bare framework text', async () => {
        for (const [refusal, stated] of [
            [{ message: 'Two minutes left', errors: { play: ['Two minutes left'] } }, 'Two minutes left'],
            [{ message: 'Closed for you', code: 'closed' }, 'Closed for you'],
            [{ message: 'CSRF token mismatch.' }, 'not started'],
        ]) {
            const { board } = loadBoard({}, { startOk: false, refusal });
            await startRun(board);

            assert.equal(board.message, stated);
        }
    });

    it('keeps the chosen text size between readings', () => {
        const storage = new Map();
        const { board } = loadBoard({}, { storage });

        board.growFont();
        board.growFont();

        assert.equal(board.fontScale > 1, true);
        assert.equal(storage.get('edugames:speed-reading:font-step'), '3');

        // the next reading in the same browser opens at the size the teacher chose
        const next = loadBoard({}, { storage });
        assert.equal(next.board.fontStep, 3);
        assert.equal(next.board.fontScale, board.fontScale);
    });

    it('stops at the ends of the text size range', () => {
        const { board } = loadBoard();

        for (let step = 0; step < 10; step += 1) {
            board.growFont();
        }

        assert.equal(board.canGrowFont, false);
        const largest = board.fontScale;

        for (let step = 0; step < 10; step += 1) {
            board.shrinkFont();
        }

        assert.equal(board.canShrinkFont, false);
        assert.equal(board.fontScale < largest, true);
    });

    it('answers a correct word with the point sound and the start with the intro', async () => {
        const { board, played, timers } = loadBoard();

        board.confirmPrepare();
        // the countdown's three steps, then the hold that hands over to the run
        timers[0]();
        timers[0]();
        timers[0]();
        timers[timers.length - 1]();
        // the hold hands over to beginRun(), which awaits the start request
        await new Promise((resolve) => { setTimeout(resolve, 0); });

        assert.equal(played.includes('/assets/speed-reading/sound/intro.mp3'), true);
        assert.equal(board.phase, 'running');

        board.mark(0);
        assert.equal(played.includes('/assets/speed-reading/sound/puntos.mp3'), true);
    });

    it('plays nothing once the sound is turned off, and keeps that choice', async () => {
        const storage = new Map();
        const { board, played } = loadBoard({}, { storage });

        board.toggleSound();
        assert.equal(board.soundOn, false);

        await startRun(board);
        board.mark(0);

        assert.equal(played.length, 0);
        assert.equal(storage.get('edugames:speed-reading:sound'), '0');
        assert.equal(loadBoard({}, { storage }).board.soundOn, false);
    });

    it('opens the result dialog on a saved reading and reopens it after a close', async () => {
        const { board } = loadBoard();
        await startRun(board);
        board.mark(0);
        await board.finish();

        assert.equal(board.resultOpen, true);

        board.closeResult();
        assert.equal(board.resultOpen, false);
        assert.equal(board.result.wcpm, 42);

        board.openResult();
        assert.equal(board.resultOpen, true);

        board.restart();
        assert.equal(board.resultOpen, false);
        assert.equal(board.result, null);
    });

    it('states a dropped connection instead of freezing the board', async () => {
        const { board } = loadBoard({}, { offline: true });

        await startRun(board);

        // the start is refused in the page's own words, and the dialog is usable again
        assert.equal(board.starting, false);
        assert.equal(board.phase, 'ready');
        assert.equal(board.prepareOpen, true);
        assert.equal(board.message, 'not started');
    });

    it('states a dropped connection when the reading is handed in', async () => {
        const { board } = loadBoard({}, { offline: true });

        // the run is already open when the connection goes; only the submit fails
        board.phase = 'running';
        board.playToken = 'token';
        board.marks = { 0: { index: 0, state: 'correct' } };

        await board.finish();

        assert.equal(board.saving, false);
        assert.equal(board.message, 'failed');
        assert.equal(board.result, null);
    });

    it('moves focus to the word the reader is on', async () => {
        const { board } = loadBoard();
        const focused = [];
        board.$nextTick = (callback) => callback();
        board.$el = {
            querySelector: (selector) => ({
                focus: () => focused.push(selector),
                scrollIntoView: () => {},
            }),
        };

        await startRun(board);
        board.mark(0);

        // marking disables the word that was read, so the next one has to take focus
        assert.deepEqual(focused, ['[data-sread-index="1"]']);
    });

    it('keeps a refused reading in the dialog and hands it in again without starting its clock', async () => {
        const { board, posted } = loadBoard({ messages: { saveFailed: 'not saved' } }, { failure: { status: 503, message: 'Server Error', once: true } });
        await startRun(board);
        board.mark(0);

        await board.finish();

        assert.equal(board.phase, 'finished');
        assert.equal(board.failure, 'unsent');
        assert.equal(board.resultOpen, true);
        assert.equal(board.message, 'not saved');
        assert.equal(board.playToken, 'token');

        await board.submit();

        assert.equal(board.result.wcpm, 42);
        assert.equal(board.failure, '');
        assert.equal(board.message, '');
        // The end is one fact of one reading: asked again it would move the time read.
        assert.deepEqual(clockEvents(posted), ['end']);
    });

    it('keeps a reading whose page expired, and sends it with the new session by itself', async () => {
        const expired = { status: 419, message: 'CSRF token mismatch.' };
        const kept = loadBoard({ messages: { saveFailed: 'not saved' } }, { failure: { ...expired } });
        await startRun(kept.board);
        kept.board.mark(0);
        await kept.board.finish();
        assert.equal(kept.board.failure, 'unsent');
        assert.equal(kept.board.message, 'not saved');
        assert.equal(kept.board.playToken, 'token');

        const renewed = loadBoard({}, { failure: { ...expired, once: true }, session: true });
        await startRun(renewed.board);
        renewed.board.mark(0);
        await renewed.board.finish();
        assert.equal(renewed.board.failure, '');
        assert.equal(renewed.board.result.wcpm, 42);
    });

    it('starts no reading over one that has ended', async () => {
        const { board, posted } = loadBoard();
        await startRun(board);
        board.mark(0);
        await board.finish();
        await board.beginRun();

        assert.equal(board.markedCount, 1);
        assert.equal(posted.filter((call) => call.url.endsWith('/start')).length, 1);
    });

    it('asks before a new reading throws an unsent one away', async () => {
        const { board } = loadBoard({}, { failure: { status: 503, message: 'busy' } });
        await startRun(board);
        board.mark(0);
        await board.finish();

        board.closeResult();
        board.openPrepare();
        assert.equal(board.restartOpen, true);
        assert.equal(board.markedCount, 1);

        board.cancelRestart();
        assert.equal(board.resultOpen, true);

        board.restart();
        assert.equal(board.restartOpen, true);
        board.confirmRestart();
        assert.equal(board.markedCount, 0);
        assert.equal(board.failure, '');
        assert.equal(board.prepareOpen, true);
    });

    it('tells the server when a tapped reading ended, before it hands the marks in', async () => {
        const { board, posted } = loadBoard();
        await startRun(board);
        board.mark(0);
        await board.finish();

        assert.deepEqual(posted.map((call) => call.url.split('/').at(-1)), ['start', 'clock', 'probes']);
        // The adult marked these words one by one: there is no guess of a computer to check.
        board.result = { ...board.result, saved: true, probe_id: 'probe' };
        assert.equal(board.canCorrect, false);
        assert.deepEqual(clockEvents(posted), ['end']);
        assert.equal('clock_lost' in posted.at(-1).body, false);
    });

    it('says so when the end of a reading never reached the server', async () => {
        const { board, posted } = loadBoard({}, { clock: () => false });
        await startRun(board);
        board.mark(0);
        await board.finish();

        assert.deepEqual(clockEvents(posted), ['end', 'end']);
        assert.equal(posted.at(-1).body.clock_lost, true);
    });

    it('ends a reading the server refused after spending its run', async () => {
        const { board } = loadBoard({}, {
            failure: { status: 422, message: 'too long', code: 'reading_run_too_long' },
        });
        await startRun(board);
        board.mark(0);

        await board.finish();

        assert.equal(board.phase, 'finished');
        assert.equal(board.playToken, '');
        assert.equal(board.message, 'too long');
    });

    it('renders the reason the server gave for refusing a reading', async () => {
        const { board } = loadBoard({}, { failure: { status: 422, code: 'reading_run_too_long', message: 'The reading ran too long.' } });
        await startRun(board);
        board.mark(0);

        await board.finish();

        assert.equal(board.message, 'The reading ran too long.');
    });

    it('restarts into the dialog with an empty board', async () => {
        const { board } = loadBoard();
        await startRun(board);
        board.mark(0);

        board.restart();

        assert.equal(board.markedCount, 0);
        assert.equal(board.cursor, 0);
        assert.equal(board.phase, 'ready');
        assert.equal(board.prepareOpen, true);
        // the bar shows the reading it is about to time again, not a spent clock
        assert.equal(board.remainingLabel, '1:00');
    });
});

function speechStub({ openFails = null, acquireFails = null, onOpen = null, transcript = '', requestId = '', ready = true, expecting = false, asking = null } = {}) {
    const calls = [];
    let bound = null;
    const stub = {
        factory: ({ handlers }) => {
            bound = handlers;

            return {
                acquire: async () => {
                    calls.push('acquire');
                    await asking;

                    if (acquireFails) {
                        handlers.onRefused(acquireFails);

                        return false;
                    }

                    handlers.onCapture(true);

                    return true;
                },
                open: async (mint) => {
                    calls.push('open');

                    try {
                        await mint();
                    } catch (error) {
                        handlers.onRefused(error.code);

                        return false;
                    }

                    if (openFails) {
                        handlers.onRefused(openFails);

                        return false;
                    }

                    if (onOpen) {
                        onOpen();
                    }

                    handlers.onCapture(true);

                    if (ready) {
                        handlers.onHearing(true);
                        handlers.onReady();
                    }

                    return true;
                },
                stop: () => {
                    calls.push('stop');

                    return expecting;
                },
                abandon: () => calls.push('abandon'),
                transcript,
                requestId,
                speak: async (word) => {
                    calls.push(`speak:${word}`);

                    return true;
                },
                warm: async (from, ahead) => {
                    calls.push(`warm:${from}:${ahead ?? ''}`);

                    return 0;
                },
            };
        },
        get handlers() {
            return bound;
        },
        calls,
    };

    return stub;
}

const READ_ALOUD = {
    readAloudState: 'open',
    words: ['Bir', 'ikki', 'uch', 'kitob'],
    speech: {
        token_url: '/uz/games/speech/token',
        release_url: '/uz/games/speech/release',
        socket_url: 'wss://example.test/speech/v1/stt/live',
        speak_path: '/speech/v1/tts',
        passage: 'passage-id',
        language: 'uz',
        voice: 'uz-m1',
        matcher: { window: 4, span: 3, ratio: 0.75, stem_floor: 4, reanchor_after: 3, anchor: 2 },
    },
};

async function startReadAloud(board, stub) {
    board.chooseMode('read_aloud');
    await board.beginRun();

    return stub.handlers;
}

async function finishedReading(stub, marks, misses, cursor, submit = { wcpm: 30, saved: true, probe_id: 'probe' }, options = {}) {
    const loaded = loadBoard({ ...READ_ALOUD, messages: { correctionFailed: 'not corrected' } }, { speech: stub, submit, ...options });
    const handlers = await startReadAloud(loaded.board, stub);

    handlers.onMarks(marks, misses, cursor);
    await loaded.board.stopReading();

    return { ...loaded, handlers };
}

describe('speedReadingBoard read aloud', () => {
    it('opens the microphone only for a reading that chose the mode', async () => {
        const stub = speechStub();
        const { board } = loadBoard(READ_ALOUD, { speech: stub });

        await board.beginRun();
        assert.deepEqual(stub.calls, []);
        assert.equal(board.effectiveMode, 'tap');
        assert.equal(board.capturing, false);
    });

    it('marks what it hears and moves the cursor with it', async () => {
        const stub = speechStub();
        const { board } = loadBoard(READ_ALOUD, { speech: stub });

        const handlers = await startReadAloud(board, stub);
        assert.equal(board.effectiveMode, 'read_aloud');
        assert.equal(board.capturing, true);

        handlers.onMarks([0, 1], [], 2);
        assert.equal(board.markedCount, 2);
        assert.equal(board.stateOf(0), 'correct');
        assert.equal(board.cursor, 2);
    });

    it('says that no word was heard, and hands in no zero', async () => {
        const stub = speechStub();
        const { board, posted } = loadBoard({ ...READ_ALOUD, messages: { nothingHeard: 'nothing heard.' } }, { speech: stub });

        await startReadAloud(board, stub);
        await board.stopReading();

        assert.equal(board.phase, 'finished');
        assert.equal(board.failure, 'nothing_heard');
        assert.equal(board.resultOpen, true);
        assert.equal(board.result, null);
        assert.equal(board.message, 'nothing heard.');
        assert.ok(stub.calls.includes('stop'));
        assert.deepEqual(clockEvents(posted), ['begin', 'end']);
        assert.equal(posted.filter((call) => call.url.endsWith('/speech/release') && call.body.play_token === 'token').length, 1);
        assert.ok(! posted.some((call) => call.url.endsWith('/probes')));
    });

    it('releases nothing for a tap-mode reading, which holds no claim', async () => {
        const stub = speechStub();
        const { board, posted } = loadBoard(READ_ALOUD, { speech: stub });

        await board.beginRun();
        board.finish();

        assert.deepEqual(stub.calls, []);
        assert.ok(! posted.some((call) => call.url.endsWith('/speech/release')));
    });

    it('corrects any word of a finished reading, and keeps the correction apart until it is saved', async () => {
        const stub = speechStub();
        const { board, posted } = await finishedReading(stub, [0, 1], [], 2);

        assert.equal(board.canCorrect, true);
        board.openReview();
        assert.equal(board.phase, 'review');
        assert.equal(board.resultOpen, false);

        // nobody heard the last word, and it can still be marked
        assert.equal(board.isMarkable(3), true);
        board.chooseReviewState('error');
        board.mark(1);
        assert.equal(board.stateOf(1), 'error');
        assert.equal(board.cursor, 2);

        // Opened twice, it still knows the marks it started from.
        board.openReview();
        board.cancelReview();
        assert.equal(board.stateOf(1), 'correct');
        assert.equal(board.resultOpen, true);
        assert.ok(! posted.some((call) => call.method === 'PATCH'));
    });

    it('shows a word left open before the last mark as an error, and clears only from the end', async () => {
        const stub = speechStub();
        const { board } = await finishedReading(stub, [0], [], 1);

        board.openReview();
        board.mark(3);
        assert.deepEqual([0, 1, 2, 3].map((index) => board.stateOf(index)), ['correct', 'error', 'error', 'correct']);

        board.chooseReviewState('clear');
        board.mark(0);
        assert.equal(board.stateOf(0), 'error');
        board.mark(3);
        assert.equal(board.stateOf(3), '');
        assert.equal(board.markedCount, 0);
    });

    it('opens the words again that only the mark behind them had closed', async () => {
        const stub = speechStub();
        const { board } = await finishedReading(stub, [0, 1], [], 2);

        board.openReview();
        board.mark(5);
        assert.equal(board.markedCount, 6);
        board.chooseReviewState('clear');
        board.mark(5);

        assert.equal(board.markedCount, 2);
        assert.deepEqual([0, 1, 2].map((index) => board.stateOf(index)), ['correct', 'correct', '']);
    });

    it('takes no mark while the correction is being saved', async () => {
        const stub = speechStub();
        const { board } = await finishedReading(stub, [0, 1], [], 2);

        board.openReview();
        board.chooseReviewState('error');
        board.mark(1);
        const saved = board.saveReview();
        board.mark(0);
        assert.equal(board.isTappable(0), false);
        assert.equal(board.stateOf(0), 'correct');
        await saved;
    });

    it('saves the corrected marks to the stored result and shows its new numbers', async () => {
        const stub = speechStub();
        const submit = { wcpm: 30, saved: true, probe_id: 'probe', time_is_limit: true };
        const { board, posted } = await finishedReading(stub, [0, 1], [], 2, submit);

        // The answer to a correction knows the marks only, not how the time was found.
        board.result = { ...board.result };
        delete submit.time_is_limit;
        submit.wcpm = 28;
        board.openReview();
        board.chooseReviewState('error');
        board.mark(1);
        await board.saveReview();

        const sent = posted.at(-1);
        assert.equal(sent.method, 'PATCH');
        assert.equal(sent.url, '/uz/games/speed-reading/x/probes/probe');
        assert.deepEqual(sent.body, { marks: [{ index: 0, state: 'correct' }, { index: 1, state: 'error' }] });
        assert.equal(board.phase, 'finished');
        assert.equal(board.resultOpen, true);
        assert.equal(board.result.wcpm, 28);
        assert.equal(board.result.time_is_limit, true);
    });

    it('keeps the correction on the screen when it could not be saved', async () => {
        const stub = speechStub();
        const failure = { status: 503, message: 'raw', spent: true };
        const { board } = await finishedReading(stub, [0, 1], [], 2, undefined, { failure });

        board.openReview();
        board.chooseReviewState('error');
        board.mark(1);
        failure.spent = false;
        await board.saveReview();

        assert.equal(board.phase, 'review');
        assert.equal(board.stateOf(1), 'error');
        assert.equal(board.saveFailure, 'not corrected');

        failure.code = 'reading_correction_closed';
        failure.message = 'too late';
        await board.saveReview();
        assert.equal(board.saveFailure, 'too late');
        board.mark(0);
        assert.equal(board.saveFailure, '');
    });

    it('leaves nothing of a finished reading when it is started again from the result', async () => {
        const stub = speechStub();
        const { board } = await finishedReading(stub, [0, 1], [], 2);

        assert.equal(board.markedCount, 2);
        board.closeResult();
        board.cancelRestart();
        assert.equal(board.resultOpen, false);

        board.openResult();
        board.restartFromResult();
        assert.equal(board.resultOpen, false);
        assert.equal(board.markedCount, 0);
        assert.equal(board.prepareOpen, true);
    });

    it('hands the window the numbers of the reading, and none for a reading without a result', () => {
        const { board } = loadBoard({ messages: { resultTitle: 'Result' } });
        const plain = (value) => JSON.parse(JSON.stringify(value));

        board.durationSeconds = 120;
        board.resultOpen = true;
        board.result = { wcpm: 42, accuracy: 75, words_read: 4, correct_count: 3, errors_count: 1, elapsed_seconds: 65, saved: false, time_is_limit: true, reader_name: null };
        assert.deepEqual(plain(board.resultNumbers), {
            tone: 'won',
            title: 'Result',
            score: 42,
            facts: { accuracy: '75%', words: '4 / 4', correct: 3, errors: 1, time: '1:05 / 2:00', reader: null },
        });
        assert.deepEqual(plain(board.resultLines), { failure: false, unsaved: true, limit: true, heard: false });

        board.exitOpen = true;
        assert.equal(board.resultShown, false);
        board.cancelExit();
        assert.equal(board.resultShown, true);

        board.result = { ...board.result, words_read: 0, reader_name: 'Anvar' };
        assert.equal(board.resultNumbers.tone, 'finished');
        assert.equal(board.resultNumbers.facts.reader, 'Anvar');

        board.failure = 'unsent';
        assert.deepEqual(plain(board.resultNumbers), {
            tone: 'finished',
            title: 'Result',
            score: null,
            facts: { accuracy: null, words: null, correct: null, errors: null, time: null, reader: null },
        });
        assert.deepEqual(plain(board.resultLines), { failure: true, unsaved: false, limit: false, heard: false });
    });

    it('offers no correction for a result that belongs to nobody', async () => {
        const stub = speechStub();
        const { board } = await finishedReading(stub, [0, 1], [], 2, { wcpm: 30, saved: false, probe_id: null });

        assert.equal(board.canCorrect, false);
        board.openReview();
        assert.equal(board.phase, 'finished');
    });

    it('speaks the word a tap lands on while the reading runs', async () => {
        const stub = speechStub();
        const { board } = loadBoard(READ_ALOUD, { speech: stub });

        const handlers = await startReadAloud(board, stub);
        handlers.onMarks([0], [], 1);

        board.mark(0);
        assert.deepEqual(stub.calls.filter((call) => call.startsWith('speak')), ['speak:Bir']);
        assert.equal(board.stateOf(0), 'correct');
        assert.equal(board.cursor, 1);
    });

    it('keeps the reading on taps when the microphone is refused, and stops offering the mode', async () => {
        const stub = speechStub({ openFails: 'mic_denied' });
        const { board } = loadBoard(READ_ALOUD, { speech: stub });

        await startReadAloud(board, stub);

        assert.equal(board.effectiveMode, 'tap');
        assert.equal(board.refusal, 'mic_denied');
        assert.equal(board.micRefusedHere, true);
        assert.equal(board.readAloudAvailable, false);

        board.chooseMode('read_aloud');
        assert.equal(board.readAloudChosen, false);

        board.mark(0);
        assert.equal(board.stateOf(0), 'correct');
    });

    it('asks for the microphone in the confirm click, before the clock runs', async () => {
        const stub = speechStub();
        const { board } = loadBoard(READ_ALOUD, { speech: stub });

        board.chooseMode('read_aloud');
        board.openPrepare();
        await board.confirmPrepare();

        assert.deepEqual(stub.calls, ['acquire']);
        assert.equal(board.capturing, true);
        assert.equal(board.prepareOpen, false);
        assert.notEqual(board.phase, 'running');
    });

    it('keeps the dialog open and the clock unstarted when the permission is refused', async () => {
        const stub = speechStub({ acquireFails: 'mic_denied' });
        const { board } = loadBoard(READ_ALOUD, { speech: stub });

        board.chooseMode('read_aloud');
        board.openPrepare();
        await board.confirmPrepare();

        assert.deepEqual(stub.calls, ['acquire']);
        assert.equal(board.prepareOpen, true);
        assert.equal(board.phase, 'ready');
        assert.equal(board.refusal, 'mic_denied');
        assert.equal(board.micRefusedHere, true);
        assert.equal(board.readAloudAvailable, false);
    });

    it('lights the word that was tapped, not every place the passage repeats it', async () => {
        const stub = speechStub();
        const { board } = loadBoard({
            ...READ_ALOUD,
            words: ['kitob', 'yangi', 'kitob', 'uch'],
        }, { speech: stub });

        const handlers = await startReadAloud(board, stub);
        await board.speakWord(2);
        handlers.onSpeaking('kitob');

        assert.equal(board.isSpeaking(2), true);
        assert.equal(board.isSpeaking(0), false);

        handlers.onSpeaking('');
        assert.equal(board.isSpeaking(2), false);
    });

    it('declares the marking mode and the chosen length in the start request', async () => {
        const stub = speechStub();
        const { board, posted } = loadBoard(READ_ALOUD, { speech: stub });

        await startReadAloud(board, stub);

        // The mode and the length are the server's facts from here on: the submit carries
        // nothing about either, and the mint reserves the length this request declared.
        const start = posted.find((call) => call.url.endsWith('/start'));
        assert.deepEqual(start.body, { marking_mode: 'read_aloud', duration: 60 });

        const submitted = posted.find((call) => call.url.endsWith('/probes'));
        assert.equal(submitted, undefined);
    });

    it('hands in the recognized text and the recording id, and neither on a tap reading', async () => {
        const stub = speechStub({ transcript: 'bir ikki uch', requestId: 'a'.repeat(32) });
        const { board, posted } = loadBoard(READ_ALOUD, { speech: stub });

        const handlers = await startReadAloud(board, stub);
        handlers.onMarks([0, 1, 2], [], 3);
        await board.stopReading();

        // finish() drops the speech session before it posts, so the two values are read
        // ahead of it or they are gone.
        const submitted = posted.find((call) => call.url.endsWith('/probes'));
        assert.equal(submitted.body.transcript, 'bir ikki uch');
        assert.equal(submitted.body.speech_request_id, 'a'.repeat(32));
    });

    it('sends no transcript for a reading the recognizer never ran', async () => {
        const stub = speechStub({ transcript: 'bir ikki uch', requestId: 'b'.repeat(32) });
        const { board, posted } = loadBoard(READ_ALOUD, { speech: stub });

        // Tap chosen on the same page: the fields would be refused by the submit, and the
        // board does not send what the server recorded no recognition for.
        board.chooseMode('tap');
        await board.beginRun();
        board.mark(0);
        await board.finish();

        const submitted = posted.find((call) => call.url.endsWith('/probes'));
        assert.equal('transcript' in submitted.body, false);
        assert.equal('speech_request_id' in submitted.body, false);
    });

    it('releases the microphone when the server refuses the start', async () => {
        const stub = speechStub();
        const { board } = loadBoard(READ_ALOUD, { speech: stub, startOk: false });

        board.chooseMode('read_aloud');
        board.openPrepare();
        await board.confirmPrepare();
        assert.equal(board.capturing, true);

        // No reading follows the refusal, so nothing may hold the microphone open behind
        // the dialog the reader is sent back to.
        await board.beginRun();

        assert.equal(board.prepareOpen, true);
        assert.equal(board.phase, 'ready');
        assert.equal(board.capturing, false);
        assert.equal(board.effectiveMode, 'tap');
        assert.deepEqual(stub.calls, ['acquire', 'abandon']);
    });

    it('leaves an open microphone alone when a dialog that is not open is cancelled', async () => {
        const stub = speechStub();
        const { board, advance } = loadBoard(READ_ALOUD, { speech: stub });
        board.chooseMode('read_aloud');
        board.openPrepare();
        await board.confirmPrepare();
        await advance(4_000);
        assert.equal(board.phase, 'running');
        const before = [...stub.calls];

        board.cancelPrepare();
        board.cancelRestart();

        assert.deepEqual(stub.calls, before);
        assert.notEqual(board.speech, null);
        assert.equal(board.resultOpen, false);
    });

    it('names the control that ends the reading when the microphone fails mid-run', async () => {
        const stub = speechStub();
        const { board } = loadBoard({
            ...READ_ALOUD,
            messages: { refusal_socket_lost: 'cause.', continueTap: 'tap-on.', continueStop: 'stop-first.' },
        }, { speech: stub });

        const handlers = await startReadAloud(board, stub);
        handlers.onMarks([0], [], 1, {});

        // A reading stays read-aloud to its end, so copy that sends the adult to tapping
        // names something the running board refuses.
        handlers.onRefused('socket_lost');
        assert.equal(board.message, 'cause. stop-first.');
        assert.equal(board.phase, 'running');
    });

    it('promises no marks when the microphone fails before a word was heard', async () => {
        const stub = speechStub();
        const { board } = loadBoard({
            ...READ_ALOUD,
            messages: { refusal_socket_lost: 'heard words stay.', speechStopped: 'stopped.', continueStop: 'stop-first.', continueRestart: 'read-again.' },
        }, { speech: stub });

        const handlers = await startReadAloud(board, stub);
        handlers.onRefused('socket_lost');

        assert.equal(board.message, 'stopped. read-again.');
    });

    it('sends the adult to tapping when the microphone never opened at all', async () => {
        const stub = speechStub({ openFails: 'speech_daily_limit' });
        const { board } = loadBoard({
            ...READ_ALOUD,
            messages: { refusal_speech_daily_limit: 'cause.', continueTap: 'tap-on.', continueStop: 'stop-first.' },
        }, { speech: stub });

        board.chooseMode('read_aloud');
        await board.beginRun();

        // The refusal fires inside open(), before the fallback: the copy may not name a
        // Stop button the reading no longer has.
        assert.equal(board.effectiveMode, 'tap');
        assert.equal(board.message, 'cause. tap-on.');
    });

    it('speaks a word with the cue on that word, past the clearing announcement', async () => {
        const stub = speechStub();
        const { board } = loadBoard({ ...READ_ALOUD, messages: { speaking: 'being read.' } }, { speech: stub });

        const handlers = await startReadAloud(board, stub);

        // speak() clears the previous word before announcing the new one, and that empty
        // announcement must not leave the cue pointing at nothing.
        board.speakWord(2);
        handlers.onSpeaking('');
        handlers.onSpeaking('uchinchi');

        assert.equal(board.isSpeaking(2), true);
        assert.equal(board.isSpeaking(1), false);

        // The reader who cannot see the outline is told which word is being read.
        assert.equal(board.wordLabel(2, 'uchinchi'), 'uchinchi — being read.');
        assert.equal(board.wordLabel(1, 'ikkinchi'), 'ikkinchi');
    });

    it('keeps a refused reading in the failure tone and the correction hint neutral', async () => {
        const stub = speechStub();
        const { board } = loadBoard({
            ...READ_ALOUD,
            messages: { reviewOpened: 'review.', nothingHeard: 'nothing heard.' },
        }, { speech: stub, submit: { wcpm: 30, saved: true, probe_id: 'probe' } });

        const handlers = await startReadAloud(board, stub);
        await board.stopReading();
        assert.equal(board.message, 'nothing heard.');
        assert.equal(board.messageTone, 'warning');

        board.restart();
        await board.beginRun();
        handlers.onMarks([0], [], 1);
        await board.stopReading();
        board.openReview();
        assert.equal(board.message, 'review.');
        assert.equal(board.messageTone, 'info');
    });

    it('releases the claim when the page goes away mid-reading', async () => {
        const stub = speechStub();
        const { board, posted } = loadBoard(READ_ALOUD, { speech: stub });

        await startReadAloud(board, stub);
        posted.length = 0;
        board.destroy();

        // The document is going: a request that cannot outlive it leaves the claim and
        // the day's reservation standing until the token expires.
        const release = posted.filter((call) => call.url.endsWith('/speech/release'));
        assert.equal(release.length, 1);
        assert.equal(release[0].keepalive, true);
        assert.deepEqual(release[0].body, { play_token: 'token' });
    });

    it('releases a capture whose socket opened after the run was left', async () => {
        let leave = null;
        const stub = speechStub({ onOpen: () => leave && leave() });
        const { board, posted } = loadBoard(READ_ALOUD, { speech: stub });

        // The run ends while the handshake is still in flight: nothing will listen for
        // what the microphone hears, so the capture must not survive the await.
        leave = () => {
            board.phase = 'finished';
            stub.handlers.onRefused('socket_lost');
            board.settleSpeech(false);
        };

        board.chooseMode('read_aloud');
        await board.beginRun();

        assert.ok(stub.calls.includes('abandon'));
        assert.equal(board.effectiveMode, 'tap');
        assert.equal(board.phase, 'finished');
        assert.deepEqual(clockEvents(posted), []);
    });

    it('keeps the adult\'s corrections when the recognizer answers after the result', async () => {
        const stub = speechStub();
        const { board, handlers } = await finishedReading(stub, [0, 1], [], 2);

        board.openReview();
        board.chooseReviewState('error');
        board.mark(1);
        handlers.onMarks([0, 1, 2], [], 3);

        assert.equal(board.stateOf(1), 'error');
        assert.equal(board.stateOf(2), '');
    });

    it('leaves the recording pill standing when a word cannot be spoken', async () => {
        const stub = speechStub();
        const { board } = loadBoard(READ_ALOUD, { speech: stub });

        const handlers = await startReadAloud(board, stub);
        assert.equal(board.capturing, true);

        handlers.onRefused('speak_failed');

        assert.equal(board.capturing, true);
        assert.equal(board.micOff, false);
        assert.equal(board.micRefusedHere, false);
        assert.equal(board.readAloudAvailable, true);
    });

    it('opens the result when the chosen time is over', async () => {
        const stub = speechStub();
        const { board, advance, posted } = loadBoard(READ_ALOUD, { speech: stub, submit: { wcpm: 2 } });

        const handlers = await startReadAloud(board, stub);
        handlers.onMarks([0], [], 1);
        await advance(59_000);
        assert.equal(board.phase, 'running');

        await advance(1_500);
        assert.equal(board.phase, 'finished');
        assert.equal(board.resultOpen, true);
        assert.deepEqual(clockEvents(posted), ['begin', 'end']);
    });

    it('offers a refused reading again without opening the microphone', async () => {
        const stub = speechStub();
        const { board } = loadBoard(READ_ALOUD, { speech: stub, failure: { status: 429, code: 'too_many_requests', message: 'slow down' } });

        const handlers = await startReadAloud(board, stub);
        handlers.onMarks([0, 1], [], 2);
        await board.stopReading();

        assert.equal(board.phase, 'finished');
        assert.equal(board.failure, 'unsent');
        assert.equal(board.message, 'slow down');
        assert.equal(board.resultOpen, true);
        assert.equal(stub.calls.filter((call) => call === 'open').length, 1);
    });

    it('writes a red mark on a word the tracker passed over', async () => {
        const stub = speechStub();
        const { board } = loadBoard(READ_ALOUD, { speech: stub });

        const handlers = await startReadAloud(board, stub);
        handlers.onMarks([0, 2], [1], 3);

        assert.equal(board.stateOf(0), 'correct');
        assert.equal(board.stateOf(1), 'error');
        assert.equal(board.stateOf(2), 'correct');
        assert.equal(board.errorCount, 1);
        assert.equal(board.markedCount, 3);
    });

    it('takes a red mark back when the next audio explains the word', async () => {
        const stub = speechStub();
        const { board } = loadBoard(READ_ALOUD, { speech: stub });

        const handlers = await startReadAloud(board, stub);
        handlers.onMarks([0, 2], [1], 3);
        assert.equal(board.errorCount, 1);

        handlers.onMarks([0, 1, 2], [], 3);
        assert.equal(board.stateOf(1), 'correct');
        assert.equal(board.errorCount, 0);
    });

    it('hands a red mark to the submit, so the score counts the word as missed', async () => {
        const stub = speechStub();
        const { posted } = await finishedReading(stub, [0, 2], [1], 3);

        const { marks } = posted.find((call) => call.url.endsWith('/probes')).body;
        assert.deepEqual(
            marks.map((mark) => [mark.index, mark.state]).sort((left, right) => left[0] - right[0]),
            [[0, 'correct'], [1, 'error'], [2, 'correct']],
        );
    });

    it('answers a tap on any word of the passage with the word, not only the few by the cursor', async () => {
        const stub = speechStub();
        const { board } = loadBoard(READ_ALOUD, { speech: stub });

        const handlers = await startReadAloud(board, stub);
        handlers.onMarks([0], [], 1);

        for (const index of [0, 1, 2, 3]) {
            assert.equal(board.isListenable(index), true);
            assert.equal(board.isTappable(index), true);
        }

        await board.mark(3);
        assert.ok(stub.calls.includes('speak:kitob'));
        // a tap in a read-aloud run never writes a mark: the recognizer owns them
        assert.equal(board.stateOf(3), '');
        assert.equal(board.markedCount, 1);
    });

    it('warms the words just past the one it spoke', async () => {
        const stub = speechStub();
        const { board } = loadBoard(READ_ALOUD, { speech: stub });

        await startReadAloud(board, stub);
        board.mark(1);
        await new Promise((resolve) => { setTimeout(resolve, 0); });

        assert.ok(stub.calls.includes('speak:ikki'));
        assert.ok(stub.calls.some((call) => call.startsWith('warm:2')));
    });

    it('opens the correction on correct, because the microphone already wrote the red', async () => {
        const stub = speechStub();
        const { board } = await finishedReading(stub, [0, 2], [1], 3);

        board.openReview();
        assert.equal(board.reviewState, 'correct');
        board.mark(1);
        assert.equal(board.stateOf(1), 'correct');
    });
    it('frees the claim of a run that was left while its socket was still opening', async () => {
        // The mint has already taken the reader's one claim by the time the socket answers,
        // and a run that is over by then drops the session: the claim outlives the object
        // it used to be read from, and the next reading was refused for the token's life.
        const held = {};
        const stub = speechStub({ onOpen: () => held.end() });
        const { board, posted } = loadBoard(READ_ALOUD, { speech: stub });

        held.end = () => {
            board.phase = 'finished';
            board.settleSpeech(false);
        };

        await startReadAloud(board, stub);
        assert.equal(board.effectiveMode, 'tap');
        assert.equal(board.speech, null);

        board.confirmExit();

        assert.equal(posted.filter((call) => call.url === '/uz/games/speech/release').length, 1);
    });

    it('releases the claim once, however many ways the page is left', async () => {
        const stub = speechStub();
        const { board, posted } = loadBoard(READ_ALOUD, { speech: stub });

        await startReadAloud(board, stub);
        board.stopReading();
        board.destroy();

        assert.equal(posted.filter((call) => call.url === '/uz/games/speech/release').length, 1);
    });

    it('a tap-mode reading posts no release, because it holds no claim', async () => {
        const stub = speechStub();
        const { board, posted } = loadBoard(READ_ALOUD, { speech: stub });

        await board.beginRun();
        board.confirmExit();

        assert.equal(posted.filter((call) => call.url === '/uz/games/speech/release').length, 0);
    });
});

describe('speedReadingBoard ends a read-aloud run by itself', () => {
    const TEN = {
        ...READ_ALOUD,
        wordTotal: 10,
        words: ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j'],
    };
    const upTo = (count) => [...Array(count).keys()];
    const running = async (options = {}, stubOptions = {}) => {
        const stub = speechStub(stubOptions);
        const loaded = loadBoard(TEN, { speech: stub, submit: { wcpm: 50, saved: true, probe_id: 'probe' }, ...options });
        const handlers = await startReadAloud(loaded.board, stub);

        assert.equal(loaded.board.phase, 'running');

        return { ...loaded, stub, handlers };
    };

    it('starts the clock when the microphone is heard, not when the reading is asked for', async () => {
        const stub = speechStub({ ready: false });
        const { board, posted, advance, now } = loadBoard(TEN, { speech: stub });

        board.chooseMode('read_aloud');
        const begun = board.beginRun();
        await advance(3_000);
        assert.equal(board.phase, 'opening');
        assert.deepEqual(clockEvents(posted), []);

        stub.handlers.onHearing(true);
        stub.handlers.onReady();
        await begun;

        assert.equal(board.phase, 'running');
        assert.equal(board.effectiveMode, 'read_aloud');
        assert.equal(board.remaining, 60);
        assert.equal(board.deadline, now.value + 60_000);
        assert.deepEqual(clockEvents(posted), ['begin']);
    });

    it('goes on by tapping, with the whole time, when nobody listens within five seconds', async () => {
        const stub = speechStub({ ready: false });
        const { board, posted, advance } = loadBoard({
            ...TEN,
            messages: { refusal_speech_unavailable: 'cause.', continueTap: 'tap-on.', continueStop: 'stop-first.' },
        }, { speech: stub });

        board.chooseMode('read_aloud');
        const begun = board.beginRun();
        await advance(4_900);
        assert.equal(board.phase, 'opening');
        await advance(200);
        await begun;

        assert.equal(board.phase, 'running');
        assert.equal(board.effectiveMode, 'tap');
        assert.equal(board.remaining, 60);
        assert.equal(board.message, 'cause. tap-on.');
        assert.deepEqual(clockEvents(posted), ['begin']);
        assert.ok(stub.calls.includes('abandon'));
        assert.equal(posted.filter((call) => call.url.endsWith('/speech/release')).length, 1);
    });

    it('asks for the microphone once, however often Start is pressed', async () => {
        let answer = null;
        const stub = speechStub({ asking: new Promise((resolve) => { answer = resolve; }) });
        const { board, timers } = loadBoard(TEN, { speech: stub });
        board.chooseMode('read_aloud');
        board.openPrepare();

        const first = board.confirmPrepare();
        const second = board.confirmPrepare();
        assert.equal(stub.calls.filter((call) => call === 'acquire').length, 1);
        answer();
        await Promise.all([first, second]);

        assert.equal(board.phase, 'countdown');
        assert.equal(timers.filter((timer) => timer.every && ! timer.cleared).length, 1);
    });

    it('counts down for nobody when the dialog was closed during the question', async () => {
        let answer = null;
        const stub = speechStub({ asking: new Promise((resolve) => { answer = resolve; }) });
        const { board } = loadBoard(TEN, { speech: stub });
        board.chooseMode('read_aloud');
        board.openPrepare();

        const asked = board.confirmPrepare();
        board.cancelPrepare();
        answer();
        await asked;

        assert.equal(board.phase, 'ready');
        assert.ok(stub.calls.includes('abandon'));

        board.openPrepare();
        await board.confirmPrepare();
        assert.equal(board.phase, 'countdown');
    });

    it('goes on by tapping when the microphone is refused while the clock is being started', async () => {
        const stub = speechStub();
        const { board, posted } = loadBoard({ ...TEN, messages: { speechStopped: 'cause.', continueTap: 'tap-on.' } }, {
            speech: stub,
            clock: (event) => {
                if (event === 'begin') {
                    stub.handlers.onRefused('socket_lost');
                }

                return true;
            },
        });

        await startReadAloud(board, stub);

        assert.equal(board.phase, 'running');
        assert.equal(board.effectiveMode, 'tap');
        assert.equal(board.message, 'cause. tap-on.');
        board.mark(0);
        assert.equal(board.stateOf(0), 'correct');
        assert.equal(posted.filter((call) => call.url.endsWith('/speech/release')).length, 1);
    });

    it('releases a claim the server took without giving a token', async () => {
        const stub = speechStub();
        const { board, posted } = loadBoard(TEN, { speech: stub, refusal: { code: 'speech_unavailable' } });
        await startReadAloud(board, stub);

        assert.equal(board.effectiveMode, 'tap');
        assert.equal(posted.filter((call) => call.url.endsWith('/speech/release')).length, 1);
    });

    it('lets go of the microphone and the claim when the page closes before anybody listens', async () => {
        for (const leave of ['destroy', 'confirmExit']) {
            const stub = speechStub({ ready: false });
            const { board, posted, advance } = loadBoard(TEN, { speech: stub });
            board.chooseMode('read_aloud');
            const begun = board.beginRun();
            await advance(100);
            assert.equal(board.phase, 'opening');

            board[leave]();
            assert.equal(posted.filter((call) => call.url.endsWith('/speech/release') && call.keepalive).length, 1);
            assert.ok(stub.calls.includes('abandon'));
            await advance(6_000);
            await begun;
        }
    });

    it('names a lost connection when it was the reason that no word was heard', async () => {
        const stub = speechStub();
        const { board } = loadBoard({ ...TEN, messages: { nothingHeard: 'nothing heard.', nothingHeardLost: 'connection lost.' } }, { speech: stub });
        const handlers = await startReadAloud(board, stub);

        handlers.onRefused('socket_lost');
        await board.stopReading();

        assert.equal(board.failure, 'nothing_heard');
        assert.equal(board.message, 'connection lost.');
    });

    it('gives a token back that arrives after the reading went on without it', async () => {
        const stub = speechStub();
        const { board, posted } = loadBoard(TEN, { speech: stub });
        await startReadAloud(board, stub);
        const released = () => posted.filter((call) => call.url.endsWith('/speech/release')).length;
        assert.equal(released(), 0);

        const minted = board.mintSpeechToken();
        board.speech = null;

        assert.equal(await minted, '');
        assert.equal(released(), 1);
    });

    it('goes back to the dialog when the clock cannot be started', async () => {
        const stub = speechStub();
        const { board, posted } = loadBoard({ ...TEN, messages: { startFailed: 'not started' } }, { speech: stub, clock: () => false });

        await startReadAloud(board, stub);

        assert.deepEqual(clockEvents(posted), ['begin', 'begin']);
        assert.equal(board.phase, 'ready');
        assert.equal(board.prepareOpen, true);
        assert.equal(board.message, 'not started');
        assert.equal(board.capturing, false);
        assert.equal(posted.filter((call) => call.url.endsWith('/speech/release')).length, 1);
    });

    it('ends at once when the last word is confirmed', async () => {
        const { board, handlers, advance } = await running();

        handlers.onMarks(upTo(10), [], 10, { confirmed: true, heard: 'all' });
        await advance(0);

        assert.equal(board.phase, 'finished');
        assert.equal(board.resultOpen, true);
        assert.equal(board.result.wcpm, 50);
    });

    it('waits a second for a guessed last word, and goes on when the guess is taken back', async () => {
        const { board, handlers, advance } = await running();

        handlers.onMarks(upTo(10), [], 10, { confirmed: false, heard: 'all' });
        await advance(900);
        assert.equal(board.phase, 'running');

        handlers.onMarks(upTo(6), [], 6, { confirmed: false, heard: 'six' });
        await advance(5_000);
        assert.equal(board.phase, 'running');

        // More talk after the last word does not start the second again.
        handlers.onMarks(upTo(10), [], 10, { confirmed: false, heard: 'all' });
        await advance(600);
        handlers.onMarks(upTo(10), [], 10, { confirmed: false, heard: 'all and more' });
        await advance(450);
        assert.equal(board.phase, 'finished');
    });

    it('ends after two silent seconds with one or two words missing, and leaves them open', async () => {
        for (const cursor of [9, 8]) {
            const { board, handlers, advance, posted } = await running();

            handlers.onMarks(upTo(cursor), [], cursor, { confirmed: true, heard: 'most' });
            await advance(1_900);
            // the same text again is still the same silence
            handlers.onMarks(upTo(cursor), [], cursor, { confirmed: true, heard: 'most' });
            assert.equal(board.phase, 'running');
            await advance(150);

            assert.equal(board.phase, 'finished');
            assert.equal(board.stateOf(cursor), '');
            assert.equal(posted.find((call) => call.url.endsWith('/probes')).body.marks.length, cursor);
        }
    });

    it('starts the two seconds again with every change of the recognized text, matched or not', async () => {
        const { board, handlers, advance } = await running();

        handlers.onMarks(upTo(9), [], 9, { confirmed: true, heard: 'most' });

        for (const sound of ['most k', 'most ki', 'most kit']) {
            await advance(1_500);
            handlers.onMarks(upTo(9), [], 9, { confirmed: false, heard: sound });
        }

        await advance(1_900);
        assert.equal(board.phase, 'running');
        await advance(150);
        assert.equal(board.phase, 'finished');
    });

    it('never ends on silence with three words missing, or before the first word', async () => {
        const { board, handlers, advance } = await running();

        handlers.onMarks(upTo(7), [], 7, { confirmed: true, heard: 'seven' });
        await advance(20_000);
        assert.equal(board.phase, 'running');

        const short = await running();
        short.board.wordTotal = 2;
        short.handlers.onMarks([], [], 0, { confirmed: false, heard: 'noise' });
        await short.advance(20_000);
        assert.equal(short.board.phase, 'running');
    });

    it('holds the silence while the reader cannot be heard', async () => {
        const { board, handlers, advance } = await running();

        handlers.onMarks(upTo(9), [], 9, { confirmed: true, heard: 'most' });
        await advance(1_000);
        // a word is played, or the socket is being opened again
        handlers.onHearing(false);
        await advance(6_000);
        assert.equal(board.phase, 'running');

        handlers.onHearing(true);
        await advance(1_900);
        assert.equal(board.phase, 'running');
        await advance(150);
        assert.equal(board.phase, 'finished');
    });

    it('takes the word that is confirmed after the stop, and waits for it no longer than it may', async () => {
        const { board, handlers, posted, advance, now } = await running({}, { expecting: true });

        handlers.onMarks(upTo(5), [], 5, { confirmed: false, heard: 'five' });
        const stoppedAt = now.value;
        const stopped = board.stopReading();
        assert.equal(board.phase, 'closing');
        assert.equal(board.finishing, true);
        const left = board.remaining;
        await advance(1_200);
        assert.equal(board.remaining, left);

        handlers.onMarks(upTo(6), [], 6, { confirmed: true, heard: 'six' });
        assert.equal(board.phase, 'closing');
        handlers.onFinal();
        await stopped;

        const submitted = posted.find((call) => call.url.endsWith('/probes'));
        assert.equal(submitted.body.marks.length, 6);
        // The end is the moment the reading stopped, not the moment its last word came.
        assert.equal(posted.find((call) => call.body?.event === 'end').at, stoppedAt);

        const silent = await running({}, { expecting: true });
        silent.handlers.onMarks(upTo(5), [], 5, { confirmed: false, heard: 'five' });
        const closing = silent.board.stopReading();
        await silent.advance(1_400);
        assert.equal(silent.board.phase, 'closing');
        await silent.advance(200);
        await closing;
        assert.equal(silent.board.phase, 'finished');
    });

    it('still waits for the last word when the time runs out meanwhile', async () => {
        const { board, handlers, posted, advance } = await running({}, { expecting: true });

        handlers.onMarks(upTo(5), [], 5, { confirmed: false, heard: 'five' });
        await advance(59_500);
        const stopped = board.stopReading();
        await advance(1_000);
        assert.equal(board.phase, 'closing');

        handlers.onMarks(upTo(6), [], 6, { confirmed: true, heard: 'six' });
        handlers.onFinal();
        await stopped;
        assert.equal(posted.find((call) => call.url.endsWith('/probes')).body.marks.length, 6);
    });

    it('states no refusal over a reading that is already closing', async () => {
        const { board, handlers } = await running({}, { expecting: true });

        handlers.onMarks(upTo(5), [], 5, { confirmed: false, heard: 'five' });
        const stopped = board.stopReading();
        handlers.onRefused('socket_lost');
        await stopped;

        assert.equal(board.refusal, '');
        assert.equal(board.message, '');
        assert.equal(board.result.wcpm, 50);
    });

    it('releases the claim once, before the marks are handed in', async () => {
        const { handlers, posted, advance } = await running();

        handlers.onMarks(upTo(10), [], 10, { confirmed: true, heard: 'all' });
        await advance(0);

        const order = posted.map((call) => call.url.split('/').at(-1));
        assert.equal(order.filter((name) => name === 'release').length, 1);
        assert.ok(order.indexOf('release') < order.indexOf('probes'));
        assert.ok(order.lastIndexOf('clock') < order.indexOf('probes'));
    });
});
