import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8');

const libSource = read('../../resources/js/lib/csrf-session.js').replace(/^export /gm, '');
const source = `${libSource}\n${read('../../resources/js/baraban.js').replace(/^import[\s\S]*?;\s*$/gm, '')}`;

const IDLE_THRESHOLD_MS = 45 * 60 * 1000;

const ANSWER_URL = 'https://edugames.test/uz/games/baraban/answer';
const SESSION_TOKEN_URL = '/session-token';
const QUESTIONS_URL = 'https://edugames.test/uz/games/baraban/questions';
const GRADE_TOKEN = 'a'.repeat(40);

const NEXT_GRADE_TOKEN = 'b'.repeat(40);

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

const spentToken = jsonResponse(409, { success: false });
const gradedAs = (correct, ...ids) => jsonResponse(200, { success: true, correct, correct_option_ids: ids });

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
        TextEncoder,
        crypto: globalThis.crypto,
        renderRich: (value) => String(value ?? ''),
        goHomeOrBack: () => {},
        fetch: async (url, options = {}) => {
            const target = [SESSION_TOKEN_URL, QUESTIONS_URL].includes(String(url)) ? String(url) : ANSWER_URL;
            calls.push({
                url: target,
                token: options.headers?.['X-CSRF-TOKEN'] ?? null,
                body: options.body ? JSON.parse(options.body) : null,
            });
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

    app.config = { answerUrl: ANSWER_URL, questionsUrl: QUESTIONS_URL };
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
        knownAnswers: new Map(),
        questions: [],
        questionQueue: [],
        answerSalt: 'salt-old',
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
const renewalCalls = (calls) => calls.filter((call) => call.url === QUESTIONS_URL);

const openHash = (salt, value) => createHash('sha256').update(`${salt}:${value}`).digest('hex');

function bundle(generation, salt, token) {
    const option = (id, text) => ({ id: `${generation}-${id}`, text });

    return {
        answer_salt: salt,
        questions: [
            {
                id: `${generation}-q1`,
                type: 'single_choice',
                prompt: 'Two plus two?',
                grade_token: token,
                options: [option('o1', 'Four'), option('o2', 'Five'), option('o3', 'Six')],
            },
            {
                id: `${generation}-q2`,
                type: 'open',
                prompt: 'Capital?',
                answer_hashes: [openHash(salt, 'tashkent')],
            },
            {
                id: `${generation}-q3`,
                type: 'single_choice',
                prompt: 'Three plus three?',
                grade_token: `${token.slice(0, -1)}3`,
                options: [option('p1', 'Six'), option('p2', 'Nine')],
            },
        ],
    };
}

function renewedBundle(change = () => {}) {
    const next = bundle('new', 'salt-new', NEXT_GRADE_TOKEN);

    next.questions[0].options.reverse();
    change(next);

    return jsonResponse(200, next);
}

function seedQuestions(app, index = 0) {
    const first = bundle('old', 'salt-old', GRADE_TOKEN);

    app.state.questions = first.questions
        .map((question, position) => app.normalizeQuestion(question, position))
        .map((question, position) => ({ ...question, number: position + 1 }));
    openQuestion(app, index);
}

function openQuestion(app, index) {
    app.state.currentQuestionSource = app.state.questions[index];
    app.state.currentQuestion = app.prepareQuestionForPlay(app.state.currentQuestionSource);
    app.state.selectedOptionId = '';
    app.state.answerResolved = false;
    app.state.answerResult = null;
}

const optionId = (app, text) => app.state.currentQuestion.options.find((option) => option.text === text).id;

const snapshot = (app) => JSON.stringify({
    ...app.state,
    consumedQuestionIds: [...app.state.consumedQuestionIds],
    knownAnswers: [...app.state.knownAnswers],
});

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
        for (const refusal of [() => { throw new TypeError('Failed to fetch'); }, spentToken, jsonResponse(500)]) {
            const { app, calls, toasts } = loadApp({ [ANSWER_URL]: refusal, [QUESTIONS_URL]: jsonResponse(500) });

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
        app.state.knownAnswers.clear();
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

describe('baraban grades a question that comes back', () => {
    it('grades a kept question again, right and wrong, without a second request', async () => {
        const { app, calls, toasts } = loadApp({ [ANSWER_URL]: [gradedWrong, spentToken] });
        app.state.currentRoundEffect = 'keep_question';

        await app.answerQuestion('o2');
        assert.equal(app.state.consumedQuestionIds.has('q1'), false);

        app.state.answerResolved = false;
        await app.answerQuestion('o2');
        assert.equal(app.state.answerResolved, true);
        assert.equal(app.state.answerResult.correct, false);
        assert.equal(app.state.wrongAnswersCount, 2);
        assert.equal(app.state.consumedQuestionIds.has('q1'), false);

        app.state.answerResolved = false;
        await app.answerQuestion('o1');
        assert.equal(app.state.answerResult.correct, true);
        assert.deepEqual(app.state.answerResult.correctOptionIds, ['o1']);
        assert.equal(app.state.correctAnswersCount, 1);
        assert.equal(app.state.consumedQuestionIds.has('q1'), true);
        assert.equal(answerCalls(calls).length, 1);
        assert.deepEqual(toasts, []);
    });

    it('renews a spent token once and grades the chosen text in the new questions', async () => {
        const { app, calls, toasts } = loadApp({
            [ANSWER_URL]: [spentToken, gradedAs(true, 'new-o1')],
            [QUESTIONS_URL]: renewedBundle(),
        });
        seedQuestions(app);
        app.state.consumedQuestionIds.add('old-q3');
        app.state.questionQueue = [app.state.questions[1], app.state.questions[0]];

        const questions = [...app.state.questions];
        const queue = app.state.questionQueue;
        const order = app.state.currentQuestion.options.map((option) => `${option.key}:${option.text}`);

        await app.answerQuestion(optionId(app, 'Four'));

        assert.equal(renewalCalls(calls).length, 1);
        assert.deepEqual(answerCalls(calls).map((call) => call.body), [
            { grade_token: GRADE_TOKEN, option_id: 'old-o1' },
            { grade_token: NEXT_GRADE_TOKEN, option_id: 'new-o1' },
        ]);
        assert.equal(app.state.selectedOptionId, 'new-o1');
        assert.equal(app.state.answerResult.correct, true);
        assert.equal(app.state.correctAnswersCount, 1);
        assert.equal(app.state.wrongAnswersCount, 0);
        assert.deepEqual(toasts, []);
        assert.equal(app.state.answerSalt, 'salt-new');
        assert.deepEqual([...app.state.consumedQuestionIds], ['old-q3', 'old-q1']);
        assert.equal(app.state.questionQueue, queue);
        assert.equal(queue[0], questions[1]);
        assert.equal(queue[1], questions[0]);
        questions.forEach((question, index) => assert.equal(app.state.questions[index], question));
        assert.equal(app.state.questions.map((question) => question.id).join(), 'old-q1,old-q2,old-q3');
        assert.equal(app.state.questions[0].options.map((option) => option.id).join(), 'new-o1,new-o2,new-o3');
        assert.equal(app.state.currentQuestion.id, 'old-q1');
        assert.deepEqual(app.state.currentQuestion.options.map((option) => `${option.key}:${option.text}`), order);
        assert.equal(optionId(app, 'Five'), 'new-o2');
    });

    it('reports the refusal when the questions cannot be loaded', async () => {
        const { app, calls, toasts } = loadApp({ [ANSWER_URL]: spentToken, [QUESTIONS_URL]: jsonResponse(500) });
        seedQuestions(app);

        await app.answerQuestion(optionId(app, 'Four'));

        assert.equal(renewalCalls(calls).length, 1);
        assert.equal(answerCalls(calls).length, 1);
        assert.equal(app.state.wrongAnswersCount, 0);
        assert.equal(app.state.answerResolved, false);
        assert.deepEqual(toasts, [{ message: ANSWER_CHECK_FAILED, type: 'danger' }]);
    });

    it('renews only once when the new token is refused too', async () => {
        const { app, calls, toasts } = loadApp({ [ANSWER_URL]: spentToken, [QUESTIONS_URL]: renewedBundle() });
        seedQuestions(app);

        await app.answerQuestion(optionId(app, 'Four'));

        assert.equal(renewalCalls(calls).length, 1);
        assert.equal(answerCalls(calls).length, 2);
        assert.equal(app.state.wrongAnswersCount, 0);
        assert.equal(app.state.answerResolved, false);
        assert.equal(app.state.selectedOptionId, '');
        assert.deepEqual(toasts, [{ message: ANSWER_CHECK_FAILED, type: 'danger' }]);
    });

    it('changes nothing when the new questions do not fit', async () => {
        const misfits = [
            (next) => next.questions.pop(),
            (next) => { next.questions[2].prompt = 'Another prompt?'; },
            (next) => { next.questions[2].options[1].text = 'Ten'; },
        ];

        for (const misfit of misfits) {
            const { app, calls, toasts } = loadApp({ [ANSWER_URL]: spentToken, [QUESTIONS_URL]: renewedBundle(misfit) });
            seedQuestions(app);
            app.state.knownAnswers.set('old-q3', ['old-p1']);
            const chosen = optionId(app, 'Four');
            const before = snapshot(app);

            await app.answerQuestion(chosen);

            assert.equal(renewalCalls(calls).length, 1);
            assert.equal(answerCalls(calls).length, 1);
            assert.equal(snapshot(app), before);
            assert.deepEqual(toasts, [{ message: ANSWER_CHECK_FAILED, type: 'danger' }]);
        }
    });

    it('does not renew after a transport failure or a server error', async () => {
        for (const refusal of [() => { throw new TypeError('Failed to fetch'); }, jsonResponse(500)]) {
            const { app, calls } = loadApp({ [ANSWER_URL]: refusal, [QUESTIONS_URL]: renewedBundle() });
            seedQuestions(app);

            await app.answerQuestion(optionId(app, 'Four'));

            assert.equal(renewalCalls(calls).length, 0);
            assert.equal(answerCalls(calls).length, 1);
            assert.equal(app.state.answerResolved, false);
        }
    });

    it('keeps open questions and already answered ones gradable after a renewal', async () => {
        const { app, calls, toasts } = loadApp({
            [ANSWER_URL]: [gradedAs(true, 'old-o1'), spentToken, gradedAs(true, 'new-p1'), gradedAs(true, 'new-o1')],
            [QUESTIONS_URL]: renewedBundle(),
        });
        seedQuestions(app);
        await app.answerQuestion(optionId(app, 'Four'));

        openQuestion(app, 2);
        await app.answerQuestion(optionId(app, 'Six'));
        assert.equal(app.state.answerResolved, true);
        assert.equal(renewalCalls(calls).length, 1);

        openQuestion(app, 1);
        app.elements.questionAnswerInput = { value: 'Tashkent' };
        await app.answerQuestion();
        assert.equal(app.state.answerResult.correct, true);

        openQuestion(app, 0);
        await app.answerQuestion(optionId(app, 'Four'));
        assert.equal(app.state.answerResult.correct, true);
        assert.deepEqual(answerCalls(calls).at(-1).body, { grade_token: NEXT_GRADE_TOKEN, option_id: 'new-o1' });
        assert.equal(app.state.correctAnswersCount, 4);
        assert.deepEqual(toasts, []);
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
