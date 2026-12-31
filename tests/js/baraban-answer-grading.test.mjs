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
const QUESTION_UPDATED = 'Savol yangilandi.';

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

            return typeof step === 'function' ? step(options) : step;
        },
    };

    vm.runInNewContext(`${source}\nglobalThis.BarabanApp = BarabanApp;`, context);

    const app = Object.create(context.BarabanApp.prototype);

    app.config = { answerUrl: ANSWER_URL, questionsUrl: QUESTIONS_URL };
    app.i18n = { answer_check_failed: ANSWER_CHECK_FAILED, question_updated: QUESTION_UPDATED, question_error: 'Savollarni yuklab bo\'lmadi.' };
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
    app.renderAll = () => {};
    app.openModal = () => {};
    app.closeModal = () => {};
    app.isCoarsePointer = () => false;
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
                revision: 'rev-q1',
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
                revision: 'rev-q3',
                grade_token: `${token.slice(0, -1)}3`,
                options: [option('p1', 'Six'), option('p2', 'Nine')],
            },
        ],
    };
}

function renewedBundle() {
    const next = bundle('new', 'salt-new', NEXT_GRADE_TOKEN);

    next.questions[0].options.reverse();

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

const choice = (prompt, options, extra = {}) => ({ type: 'single_choice', prompt, options, ...extra });
const openAnswer = (prompt, answer) => ({ type: 'open', prompt, answer });

const mediaOf = (imageUrl) => imageUrl?.split('?')[0];

function revisionOf(spec, options) {
    const graded = options.map((option, position) => JSON.stringify([option.text ?? '', option.media ?? null, position === (spec.correct ?? 0)])).sort();

    return JSON.stringify([spec.type, spec.prompt, mediaOf(spec.imageUrl) ?? null, graded]);
}

function oneUseServer(...bundles) {
    const valid = new Map();
    let served = 0;

    const questions = () => {
        const specs = bundles[Math.min(served, bundles.length - 1)];
        served += 1;
        const salt = `salt-${served}`;

        return jsonResponse(200, {
            answer_salt: salt,
            questions: specs.map((spec, index) => {
                const id = `g${served}-q${index + 1}`;

                if (spec.type === 'open') {
                    return { id, type: 'open', prompt: spec.prompt, answer_hashes: [openHash(salt, spec.answer)] };
                }

                const authored = spec.options.map((option) => (typeof option === 'string' ? { text: option } : { media: mediaOf(option.imageUrl), ...option }));
                const options = authored.map((option, position) => ({ id: `${id}-o${position + 1}`, ...option }));
                const correct = options[spec.correct ?? 0];
                const revision = 'revision' in spec ? spec.revision : revisionOf(spec, authored);

                valid.set(`${id}-token`, correct.id);

                return { id, type: spec.type, prompt: spec.prompt, imageUrl: spec.imageUrl, revision, grade_token: `${id}-token`, options };
            }),
        });
    };

    const answer = ({ body }) => {
        const { grade_token: token, option_id: chosen } = JSON.parse(body);
        const correct = valid.get(token);

        if (correct === undefined) {
            return spentToken;
        }

        valid.delete(token);

        return gradedAs(chosen === correct, correct);
    };

    return { expire: () => valid.clear(), handlers: { [QUESTIONS_URL]: questions, [ANSWER_URL]: answer } };
}

async function loadedApp(...bundles) {
    const server = oneUseServer(...bundles);
    const harness = loadApp(server.handlers);

    await harness.app.loadQuestions();
    server.expire();

    return { ...harness, server };
}

async function openByWheel(app, index) {
    app.clearRoundState();
    app.state.currentWinner = `Question ${index + 1}`;
    app.state.currentWheelEntry = { type: 'question', question: app.state.questions[index] };
    await app.openQuestionForWinner();
}

const press = (app, text) => app.answerQuestion(optionId(app, text));

const refusal = { message: ANSWER_CHECK_FAILED, type: 'danger' };
const updated = { message: QUESTION_UPDATED, type: 'info' };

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
        assert.equal(app.state.answerSalt, 'salt-old');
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

    it('renews each question on its own when one has another prompt and one another picture', async () => {
        const one = choice('One?', ['One', 'Ten']);
        const two = choice('Two?', ['Two', 'Ten']);
        const three = choice('Three?', ['Three', 'Ten'], { imageUrl: '/a.png' });
        const moved = choice('Three?', ['Ten', 'Three'], { imageUrl: '/b.png' });
        const { app, calls, toasts, server } = await loadedApp(
            [one, two, three],
            [one, two, moved],
            [one, choice('Two, reworded?', ['Deux', 'Dix']), moved],
        );

        await openByWheel(app, 2);
        await press(app, 'Three');
        assert.equal(app.state.answerResolved, false);
        assert.equal(app.state.currentQuestion.imageUrl, '/b.png');
        assert.equal(app.state.wrongAnswersCount, 0);
        assert.deepEqual(toasts.splice(0), [updated]);

        await press(app, 'Ten');
        assert.equal(app.state.answerResult?.correct, true);

        server.expire();
        await openByWheel(app, 1);
        const shown = app.state.currentQuestion;
        const before = answerCalls(calls).length;
        await press(app, 'Two');

        assert.equal(app.state.answerResolved, false);
        assert.deepEqual(toasts, [updated]);
        assert.equal(answerCalls(calls).length, before + 1);
        assert.notEqual(app.state.currentQuestion, shown);
        assert.equal(app.state.currentQuestion.prompt, 'Two, reworded?');
        assert.equal(app.state.currentQuestion.options.map((option) => option.text).sort().join(), 'Deux,Dix');
        assert.equal(app.state.currentQuestion.id, 'g1-q2');
        assert.equal(app.state.currentQuestion.number, 2);

        await press(app, 'Deux');
        assert.equal(app.state.answerResult.correct, true);

        server.expire();
        await openByWheel(app, 0);
        await press(app, 'One');
        assert.equal(app.state.answerResult?.correct, true);

        assert.equal(renewalCalls(calls).length, 4);
        assert.equal(app.state.correctAnswersCount, 3);
        assert.equal(app.state.wrongAnswersCount, 0);
        assert.deepEqual(toasts, [updated]);
    });

    it('grades the others when the new bundle has one question less', async () => {
        const all = [choice('One?', ['One', 'Ten']), choice('Two?', ['Two', 'Ten']), choice('Three?', ['Three', 'Ten'])];
        const { app, calls, toasts } = await loadedApp(all, all.slice(1));

        for (const [index, text] of [[1, 'Two'], [2, 'Three']]) {
            await openByWheel(app, index);
            await press(app, text);
            assert.equal(app.state.answerResult?.correct, true, text);
        }

        await openByWheel(app, 0);
        const before = answerCalls(calls).length;
        await press(app, 'One');

        assert.equal(answerCalls(calls).length, before + 1);
        assert.equal(app.state.answerResolved, false);
        assert.equal(app.state.correctAnswersCount, 2);
        assert.equal(app.state.wrongAnswersCount, 0);
        assert.equal(app.state.consumedQuestionIds.has('g1-q1'), false);
        assert.deepEqual(toasts, [refusal]);
    });

    it('does not take another type, number of options or option text as fitting', async () => {
        const old = choice('Two?', ['Two', 'Ten']);
        const misfits = [
            choice('Two?', ['Two', 'Ten'], { type: 'true_false' }),
            choice('Two?', ['Two', 'Ten', 'Six']),
            choice('Two?', ['Two', 'Nine']),
        ];

        for (const misfit of misfits) {
            const { app, calls, toasts } = await loadedApp([old], [misfit]);
            await openByWheel(app, 0);
            await press(app, 'Two');

            assert.equal(answerCalls(calls).length, 1);
            assert.equal(app.state.answerResolved, false);
            assert.deepEqual(toasts, [updated]);
            assert.equal(app.state.currentQuestion.type, misfit.type);
            assert.equal(app.state.currentQuestion.options.length, misfit.options.length);

            await press(app, 'Two');
            assert.equal(app.state.answerResult.correct, true);
        }
    });

    it('pairs equal options one to one and picture-only options by their picture', async () => {
        const cat = { text: '', imageUrl: '/cat.png' };
        const dog = { text: '', imageUrl: '/dog.png' };
        const { app } = await loadedApp([choice('Pick', ['Same', 'Same', cat, dog])], [{ ...choice('Pick', [dog, cat, 'Same', 'Same']), correct: 2 }]);

        await openByWheel(app, 0);
        await press(app, 'Same');

        assert.equal(app.state.questions[0].options.map((option) => option.id).join(), 'g2-q1-o3,g2-q1-o4,g2-q1-o2,g2-q1-o1');
    });

    it('retries the same choice once when only signed picture addresses and the order rotate', async () => {
        const card = (signature, options) => choice('', options.map((name) => ({ text: '', imageUrl: `/${name}.png?sig=${signature}` })), {
            imageUrl: `/card.png?sig=${signature}`,
            revision: 'rev-card',
        });
        const rotated = { ...card('2', ['dog', 'cat']), correct: 1 };
        const { app, calls, toasts } = await loadedApp([card('1', ['cat', 'dog'])], [rotated]);

        await openByWheel(app, 0);
        await app.answerQuestion(app.state.currentQuestion.options.find((option) => option.imageUrl.startsWith('/cat.png')).id);

        assert.equal(renewalCalls(calls).length, 2);
        assert.equal(answerCalls(calls).length, 2);
        assert.equal(app.state.answerResult?.correct, true);
        assert.equal(app.state.currentQuestion.imageUrl, '/card.png?sig=2');
        assert.equal(app.state.questions[0].options.map((option) => option.imageUrl).sort().join(), '/cat.png?sig=2,/dog.png?sig=2');
        assert.deepEqual(toasts, []);
    });

    it('asks for a fresh choice when the picture or the grading changed, and never scores the stale one', async () => {
        const animal = (imageUrl, correct, revision) => ({ ...choice('Animal?', ['Cat', 'Dog'], { imageUrl, revision }), correct });
        const old = animal('/cat.png', 0, 'rev-cat');
        const changes = {
            picture: animal('/dog.png', 1, 'rev-dog'),
            grading: animal('/cat.png', 1, 'rev-regraded'),
            unmarked: animal('/cat.png', 0, ''),
        };

        for (const [name, next] of Object.entries(changes)) {
            const { app, calls, toasts } = await loadedApp([old], [next]);
            await openByWheel(app, 0);
            await press(app, 'Cat');

            assert.equal(answerCalls(calls).length, 1, name);
            assert.equal(app.state.answerResolved, false, name);
            assert.equal(app.state.selectedOptionId, '', name);
            assert.equal(app.state.wrongAnswersCount, 0, name);
            assert.equal(app.state.correctAnswersCount, 0, name);
            assert.equal(app.state.consumedQuestionIds.size, 0, name);
            assert.equal(app.state.currentQuestion.imageUrl, next.imageUrl, name);
            assert.deepEqual(toasts, [updated], name);
        }
    });

    it('matches renewed picture cards by revision when one has left the set', async () => {
        const card = (name) => choice('', [name, 'other'], { imageUrl: `/${name}.png`, revision: `rev-${name}` });
        const { app, calls, toasts } = await loadedApp([card('cat'), card('dog'), card('fox')], [card('fox'), card('dog')]);

        await openByWheel(app, 2);
        await press(app, 'fox');
        assert.equal(app.state.answerResult?.correct, true);

        await openByWheel(app, 0);
        const before = answerCalls(calls).length;
        await press(app, 'cat');

        assert.equal(answerCalls(calls).length, before + 1);
        assert.equal(app.state.currentQuestion.imageUrl, '/cat.png');
        assert.equal(app.state.wrongAnswersCount, 0);
        assert.deepEqual(toasts, [refusal]);
    });

    it('drops remembered answers when the questions are loaded again', async () => {
        const served = (first, second) => jsonResponse(200, {
            answer_salt: 'salt',
            questions: [{ id: 'q1', type: 'single_choice', prompt: 'Two plus two?', grade_token: GRADE_TOKEN, options: [{ id: 'o1', text: first }, { id: 'o2', text: second }] }],
        });
        const { app } = loadApp({
            [QUESTIONS_URL]: [served('Four', 'Five'), served('Five', 'Four')],
            [ANSWER_URL]: [gradedAs(true, 'o1'), gradedAs(true, 'o2')],
        });

        for (let load = 0; load < 2; load += 1) {
            await app.loadQuestions();
            await openByWheel(app, 0);
            await press(app, 'Four');
            assert.equal(app.state.answerResult.correct, true, `load ${load + 1}`);
        }
    });

    it('checks an open answer with the salt of the loaded questions', async () => {
        const { app } = await loadedApp([openAnswer('Capital?', 'tashkent')]);

        await openByWheel(app, 0);
        app.elements.questionAnswerInput = { value: 'Tashkent' };
        await app.answerQuestion();

        assert.equal(app.state.answerResult.correct, true);
    });

    it('counts and marks nothing for a result that arrives after its round was closed', async () => {
        let respond;
        const { app, toasts } = loadApp({
            [QUESTIONS_URL]: oneUseServer([choice('One?', ['One', 'Ten']), choice('Two?', ['Two', 'Ten'])]).handlers[QUESTIONS_URL],
            [ANSWER_URL]: () => new Promise((resolve) => { respond = resolve; }),
        });
        await app.loadQuestions();
        await openByWheel(app, 0);

        const pending = press(app, 'One');
        await openByWheel(app, 1);
        respond(gradedAs(true, 'g1-q1-o1'));
        await pending;

        assert.equal(app.state.correctAnswersCount, 0);
        assert.equal(app.state.wrongAnswersCount, 0);
        assert.equal(app.state.consumedQuestionIds.size, 0);
        assert.equal(app.state.answerResolved, false);
        assert.equal(app.state.answerResult, null);
        assert.equal(app.state.currentQuestion.prompt, 'Two?');
        assert.deepEqual(toasts, []);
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

    it('keeps open questions on the salt of the page and regrades answered ones after a renewal', async () => {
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
        assert.equal(app.state.answerSalt, 'salt-old');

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
