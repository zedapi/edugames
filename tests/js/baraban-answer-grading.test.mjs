import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8');

const libSource = read('../../resources/js/lib/csrf-session.js').replace(/^export /gm, '');
const source = `${libSource}\n${read('../../resources/js/baraban.js').replace(/^import[\s\S]*?;\s*$/gm, '')}`;

const IDLE_THRESHOLD_MS = 45 * 60 * 1000;

const ANSWER_URL = 'https://edugames.test/uz/games/baraban/answer';
const SESSION_TOKEN_URL = '/session-token';
const GRADE_TOKEN = 'a'.repeat(40);

const ANSWER_CHECK_FAILED = 'Javobni tekshirib bo\'lmadi.';

function jsonResponse(status, body = {}) {
    return {
        ok: status >= 200 && status < 300,
        status,
        json: async () => body,
    };
}

const csrfRefusal = jsonResponse(419, { message: 'CSRF token mismatch.' });
const gradedCorrect = jsonResponse(200, { success: true, correct: true, correct_option_ids: ['o1'] });
const gradedWrong = jsonResponse(200, { success: true, correct: false, correct_option_ids: ['o1'] });
const freshToken = jsonResponse(200, { token: 'csrf-new' });

function choiceQuestion() {
    return {
        id: 'q1',
        type: 'single_choice',
        gradeToken: GRADE_TOKEN,
        options: [{ id: 'o1' }, { id: 'o2' }],
    };
}

function loadApp(handlers = {}) {
    const calls = [];
    const toasts = [];
    const listeners = { window: {}, document: {} };
    const clock = { now: 1_000_000 };
    const meta = {
        content: 'csrf-old',
        getAttribute(name) {
            return name === 'content' ? this.content : null;
        },
        setAttribute(name, value) {
            if (name === 'content') {
                this.content = value;
            }
        },
    };
    const storage = {
        getItem: () => null,
        setItem: () => {},
        removeItem: () => {},
    };
    const window = {
        __BARABAN__: { answerUrl: ANSWER_URL },
        addEventListener: (type, handler) => {
            (listeners.window[type] ||= []).push(handler);
        },
        setTimeout: (callback) => {
            callback();

            return 0;
        },
        clearTimeout: () => {},
        localStorage: storage,
    };
    const document = {
        addEventListener: (type, handler) => {
            (listeners.document[type] ||= []).push(handler);
        },
        visibilityState: 'visible',
        documentElement: { classList: { add: () => {}, remove: () => {} } },
        querySelector: (selector) => (selector === 'meta[name="csrf-token"]' ? meta : null),
        querySelectorAll: () => [],
        createElement: () => ({ classList: {}, style: {}, remove: () => {} }),
    };
    const context = {
        window,
        document,
        localStorage: storage,
        Date: { now: () => clock.now },
        URL,
        AbortController,
        Uint8Array,
        crypto: globalThis.crypto,
        renderRich: (value) => String(value ?? ''),
        goHomeOrBack: () => {},
        fetch: async (url, options = {}) => {
            const target = String(url) === SESSION_TOKEN_URL ? SESSION_TOKEN_URL : ANSWER_URL;
            calls.push({ url: target, token: options.headers?.['X-CSRF-TOKEN'] ?? null });
            const handler = handlers[target];
            const queue = Array.isArray(handler) ? handler : [handler];
            const step = queue.length > 1 ? queue.shift() : queue[0];

            if (step === undefined) {
                throw new Error(`unexpected fetch ${target}`);
            }

            return typeof step === 'function' ? step() : step;
        },
    };

    vm.runInNewContext(`${source}\nglobalThis.BarabanApp = BarabanApp;`, context);

    const app = Object.create(context.BarabanApp.prototype);

    app.config = { answerUrl: ANSWER_URL };
    app.i18n = { answer_check_failed: ANSWER_CHECK_FAILED, question_error: 'Savollarni yuklab bo\'lmadi.' };
    app.elements = { questionAnswerInput: null };
    app.state = {
        currentQuestion: choiceQuestion(),
        currentRoundEffect: null,
        selectedOptionId: '',
        answerResolved: false,
        answerPending: false,
        answerResult: null,
        answerEffectMessage: '',
        correctAnswersCount: 0,
        wrongAnswersCount: 0,
        consumedQuestionIds: new Set(),
        wheelSource: 'questions',
        activeStudents: [],
    };
    app.markAudioUserActivated = () => {};
    app.renderQuestion = () => {};
    app.renderCounts = () => {};
    app.refreshWheelEntries = () => {};
    app.playSoundEffect = () => {};
    app.toast = (message, type) => toasts.push({ message, type });

    return {
        app,
        calls,
        meta,
        toasts,
        idle(ms) {
            clock.now += ms;
        },
        wake() {
            (listeners.document.visibilitychange || []).forEach((handler) => handler({ type: 'visibilitychange' }));
        },
        listeners,
    };
}

const settle = () => new Promise((resolve) => setImmediate(resolve));

const answerCalls = (calls) => calls.filter((call) => call.url === ANSWER_URL);
const refreshCalls = (calls) => calls.filter((call) => call.url === SESSION_TOKEN_URL);

describe('baraban choice grading never scores a refusal as a wrong answer', () => {
    it('refreshes the token and keeps the correct answer when the session was recycled', async () => {
        const { app, calls, meta } = loadApp({
            [ANSWER_URL]: [csrfRefusal, gradedCorrect],
            [SESSION_TOKEN_URL]: freshToken,
        });

        await app.answerQuestion('o1');

        assert.equal(app.state.answerResolved, true);
        assert.equal(app.state.answerResult.correct, true);
        assert.equal(app.state.correctAnswersCount, 1);
        assert.equal(app.state.wrongAnswersCount, 0);
        assert.equal(refreshCalls(calls).length, 1);
        assert.deepEqual(answerCalls(calls).map((call) => call.token), ['csrf-old', 'csrf-new']);
        assert.equal(meta.content, 'csrf-new');
    });

    // The defect this closes: a 419 left the answer check returning correct: false, so a
    // student's correct pick was counted wrong with no retry and no message.
    it('reports a refused check instead of counting a wrong answer when the refresh cannot help', async () => {
        const { app, calls, toasts } = loadApp({
            [ANSWER_URL]: csrfRefusal,
            [SESSION_TOKEN_URL]: freshToken,
        });

        await app.answerQuestion('o1');

        assert.equal(app.state.wrongAnswersCount, 0);
        assert.equal(app.state.correctAnswersCount, 0);
        assert.equal(app.state.answerResolved, false);
        assert.equal(app.state.answerResult, null);
        assert.equal(app.state.selectedOptionId, '');
        assert.equal(app.state.consumedQuestionIds.has('q1'), false);
        assert.deepEqual(toasts, [{ message: ANSWER_CHECK_FAILED, type: 'danger' }]);
        assert.equal(answerCalls(calls).length, 2);
    });

    it('stops refreshing for a browser that stores no session cookie', async () => {
        const { app, calls } = loadApp({
            [ANSWER_URL]: csrfRefusal,
            [SESSION_TOKEN_URL]: freshToken,
        });

        for (let attempt = 0; attempt < 5; attempt += 1) {
            app.state.answerResolved = false;
            app.state.answerPending = false;
            await app.answerQuestion('o1');
        }

        assert.equal(app.state.wrongAnswersCount, 0);
        assert.equal(refreshCalls(calls).length, 2);
        assert.equal(answerCalls(calls).length, 7);
    });

    it('asks a guest page for a token only once', async () => {
        const { app, calls } = loadApp({
            [ANSWER_URL]: csrfRefusal,
            [SESSION_TOKEN_URL]: jsonResponse(401, { message: 'Unauthenticated.' }),
        });

        for (let attempt = 0; attempt < 3; attempt += 1) {
            app.state.answerResolved = false;
            app.state.answerPending = false;
            await app.answerQuestion('o1');
        }

        assert.equal(app.state.wrongAnswersCount, 0);
        assert.equal(refreshCalls(calls).length, 1);
        assert.equal(answerCalls(calls).length, 3);
    });

    it('reports a transport failure and a spent grade token instead of a wrong answer', async () => {
        for (const refusal of [() => { throw new TypeError('Failed to fetch'); }, jsonResponse(409, { success: false }), jsonResponse(500)]) {
            const { app, calls, toasts } = loadApp({ [ANSWER_URL]: refusal });

            await app.answerQuestion('o1');

            assert.equal(app.state.wrongAnswersCount, 0);
            assert.equal(app.state.answerResolved, false);
            assert.deepEqual(toasts, [{ message: ANSWER_CHECK_FAILED, type: 'danger' }]);
            assert.equal(refreshCalls(calls).length, 0);
        }
    });

    it('clears the bound on a plainly accepted grade, not only after a refresh', async () => {
        const { app, calls } = loadApp({
            [ANSWER_URL]: [csrfRefusal, csrfRefusal, csrfRefusal, csrfRefusal, gradedCorrect, csrfRefusal, gradedCorrect],
            [SESSION_TOKEN_URL]: freshToken,
        });

        for (let attempt = 0; attempt < 2; attempt += 1) {
            app.state.answerResolved = false;
            app.state.answerPending = false;
            await app.answerQuestion('o1');
        }

        assert.equal(refreshCalls(calls).length, 2);

        app.state.answerResolved = false;
        app.state.answerPending = false;
        await app.answerQuestion('o1');
        assert.equal(app.state.answerResolved, true);

        app.state.answerResolved = false;
        app.state.answerPending = false;
        await app.answerQuestion('o1');

        assert.equal(refreshCalls(calls).length, 3);
        assert.equal(app.state.answerResolved, true);
    });

    it('still counts a genuinely wrong pick', async () => {
        const { app, calls, toasts } = loadApp({ [ANSWER_URL]: gradedWrong });

        await app.answerQuestion('o2');

        assert.equal(app.state.answerResolved, true);
        assert.equal(app.state.wrongAnswersCount, 1);
        assert.equal(app.state.correctAnswersCount, 0);
        assert.deepEqual(app.state.answerResult.correctOptionIds, ['o1']);
        assert.equal(app.state.consumedQuestionIds.has('q1'), true);
        assert.deepEqual(toasts, []);
        assert.equal(refreshCalls(calls).length, 0);
    });
});

// The wheel is a standalone Vite entry: its page does not load app.js, so the
// pre-emptive refresh only reaches it because the bundle starts the watcher itself.
describe('the question wheel starts the idle refresh watcher', () => {
    it('refreshes the token when the tab wakes after an idle period', async () => {
        const harness = loadApp({ [SESSION_TOKEN_URL]: freshToken });

        assert.equal((harness.listeners.document.visibilitychange || []).length, 1);
        assert.equal((harness.listeners.window.pageshow || []).length, 1);
        assert.equal((harness.listeners.window.online || []).length, 1);

        harness.idle(IDLE_THRESHOLD_MS);
        harness.wake();
        await settle();

        assert.equal(refreshCalls(harness.calls).length, 1);
        assert.equal(harness.meta.content, 'csrf-new');
    });
});
