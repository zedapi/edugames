import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/js/speed-reading.js', import.meta.url), 'utf8')
    // the module imports its stylesheet, which only the bundler resolves
    .replace(/^import .*$/m, '');

function loadBoard(config = {}, { startOk = true, submit = { wcpm: 42 }, storage = new Map(), now = { value: 1_000_000 }, offline = false, failure = null } = {}) {
    const timers = [];
    const context = {
        document: {
            querySelector: () => ({ getAttribute: () => 'csrf' }),
            addEventListener: () => {},
            removeEventListener: () => {},
            fullscreenElement: null,
        },
        fetch: async (url) => {
            if (offline) {
                throw new TypeError('Failed to fetch');
            }

            if (failure && ! String(url).endsWith('/start')) {
                return {
                    ok: false,
                    status: failure.status,
                    json: async () => ({ message: failure.message, code: failure.code }),
                };
            }

            return {
                ok: String(url).endsWith('/start') ? startOk : true,
                status: 200,
                json: async () => ({
                    data: String(url).endsWith('/start') ? { play_token: 'token' } : submit,
                }),
            };
        },
    };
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
        localStorage: {
            getItem: (key) => storage.get(key) ?? null,
            setItem: (key, value) => storage.set(key, value),
        },
        setInterval: (fn) => {
            timers.push(fn);

            return timers.length;
        },
        setTimeout: (fn) => {
            timers.push(fn);

            return timers.length;
        },
        clearInterval: () => {},
        clearTimeout: () => {},
    };
    context.globalThis = context;
    vm.createContext(context);
    vm.runInContext(source, context);

    const board = context.window.speedReadingBoard({
        startUrl: '/uz/games/speed-reading/x/start',
        submitUrl: '/uz/games/speed-reading/x/probes',
        hubUrl: '/uz/games/speed-reading',
        wordTotal: 4,
        soundBase: '/assets/speed-reading/sound',
        durations: [60, 120, 180, 300],
        messages: {
            signInToSave: 'sign-in',
            saveFailed: 'failed',
            noWordsMarked: 'nothing-marked',
            correct: 'correct',
            error: 'error',
            current: 'next',
            go: 'Go',
        },
        ...config,
    });

    board.init();

    return { board, timers, storage, now, played };
}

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
        assert.equal(board.message, 'failed');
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
        assert.equal(board.message, 'failed');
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

    it('keeps a refused reading in hand instead of losing it', async () => {
        const { board } = loadBoard({}, { offline: true });

        board.phase = 'running';
        board.playToken = 'token';
        board.marks = { 0: { index: 0, state: 'correct' } };

        await board.finish();

        // the server never saw the run, so the same reading can be handed in again
        assert.equal(board.phase, 'running');
        assert.equal(board.playToken, 'token');
        assert.equal(board.message, 'failed');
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
        const { board } = loadBoard({}, { failure: { status: 422, message: 'The reading ran too long.' } });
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
