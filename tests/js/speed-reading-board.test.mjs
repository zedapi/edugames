import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8');
const source = read('../../resources/js/speed-reading.js').replace(/^import[\s\S]*?;\s*$/gm, '');

const CONFIG = {
    startUrl: '/uz/games/speed-reading/p/start',
    submitUrl: '/uz/games/speed-reading/p/probes',
    hubUrl: '/uz/games/speed-reading',
    messages: { signInToSave: 'sign-in', saveFailed: 'failed' },
};

function loadBoard(responses = {}) {
    const requests = [];
    const context = {
        window: {
            setInterval: () => 1,
            clearInterval: () => {},
            setTimeout: (callback) => callback(),
            location: { assign: () => {} },
        },
        document: {
            querySelector: () => ({ getAttribute: () => 'csrf' }),
        },
        fetch: async (url, options) => {
            requests.push({ url, body: JSON.parse(options.body || '{}') });
            const reply = responses[url] || { status: 200, payload: { data: {} } };

            return {
                ok: reply.status >= 200 && reply.status < 300,
                status: reply.status,
                json: async () => reply.payload,
            };
        },
    };

    vm.createContext(context);
    vm.runInContext(source, context);

    return { make: (overrides = {}) => context.window.speedReadingBoard({ ...CONFIG, ...overrides }), requests };
}

const startedOk = { status: 200, payload: { data: { play_token: 'a'.repeat(40) } } };

describe('speed reading board', () => {
    it('clears a carried error mode when a passage is opened', () => {
        const { make } = loadBoard();
        const board = make();

        board.errorArmed = true;
        board.init();

        assert.equal(board.errorArmed, false);
    });

    it('clears a carried error mode when the reading starts', async () => {
        const { make } = loadBoard({ [CONFIG.startUrl]: startedOk });
        const board = make();

        board.errorArmed = true;
        await board.start();

        assert.equal(board.errorArmed, false);
    });

    it('spends the error arm on one word and leaves the next tap correct', async () => {
        const { make } = loadBoard({ [CONFIG.startUrl]: startedOk });
        const board = make();
        board.init();
        await board.start();

        board.armError();
        assert.equal(board.errorArmed, true);
        board.mark(0);

        assert.equal(board.errorArmed, false);
        assert.equal(board.marks[0].state, 'error');
    });

    it('marks correct by default and spends the error arm on one word only', async () => {
        const { make } = loadBoard({ [CONFIG.startUrl]: startedOk });
        const board = make();
        board.init();
        await board.start();

        board.mark(0);
        board.armError();
        board.mark(1);
        board.mark(2);

        assert.deepEqual(Object.values(board.marks).map((mark) => mark.state), ['correct', 'error', 'correct']);
    });

    it('lets a later mark replace the earlier one on the same word', async () => {
        const { make } = loadBoard({ [CONFIG.startUrl]: startedOk });
        const board = make();
        board.init();
        await board.start();

        board.armError();
        board.mark(3);
        board.mark(3);

        assert.equal(board.markedCount, 1);
        assert.equal(board.marks[3].state, 'correct');
        assert.equal(board.errorCount, 0);
    });

    it('marks nothing before the reading was started', () => {
        const { make } = loadBoard();
        const board = make();
        board.init();

        board.mark(0);

        assert.equal(board.markedCount, 0);
    });

    it('renders no score when the submit is refused', async () => {
        const { make } = loadBoard({
            [CONFIG.startUrl]: startedOk,
            [CONFIG.submitUrl]: { status: 401, payload: { success: false } },
        });
        const board = make();
        board.init();
        await board.start();
        board.mark(0);

        await board.finish();

        assert.equal(board.result, null);
        assert.equal(board.message, 'sign-in');
    });

    it('shows the server totals when the submit is stored', async () => {
        const { make } = loadBoard({
            [CONFIG.startUrl]: startedOk,
            [CONFIG.submitUrl]: { status: 200, payload: { data: { wcpm: 7, accuracy: 83 } } },
        });
        const board = make();
        board.init();
        await board.start();
        board.mark(0);

        await board.finish();

        assert.equal(board.result.wcpm, 7);
        assert.equal(board.result.accuracy, 83);
    });
});
